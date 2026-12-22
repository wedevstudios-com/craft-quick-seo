/*
 * Checks Quick SEO's control panel screens and its field with axe-core (WCAG 2.2 AA), at a desktop and a phone
 * width. Works on Craft 5 and Craft 6.
 *
 *   PLAYWRIGHT_CORE=/path/to/node_modules/playwright-core AXE_CORE=/path/to/node_modules/axe-core \
 *   QS_DEV_PASSWORD=… node tests/a11y/cp-axe.mjs <siteUrl> <username> [--dark]
 *
 * It signs in, starts at the plugin's section and follows the links to its own screens. Of screens whose
 * addresses differ only in IDs or values, it checks one. Only what the plugin prints is checked, not Craft's
 * interface around it. Set CHROME to use another browser than Playwright's own. Exits 1 if anything is serious
 * or critical.
 */
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const axeSource = readFileSync(path.join(process.env.AXE_CORE || path.dirname(require.resolve('axe-core')), 'axe.min.js'), 'utf8');
const [base, username] = process.argv.slice(2).filter((arg) => !arg.startsWith('--'));
const root = base.replace(/\/$/, '');
const section = `${root}/admin/quick-seo`;
const widths = [1280, 390];

const browser = await chromium.launch({ executablePath: process.env.CHROME });
const context = await browser.newContext({ colorScheme: process.argv.includes('--dark') ? 'dark' : 'light' });
const page = await context.newPage();
await page.goto(`${root}/admin/login`);
await page.locator('input[name="loginName"], input[name="username"]').first().fill(username);
await page.locator('input[type="password"]').first().fill(process.env.QS_DEV_PASSWORD ?? '');
await Promise.all([page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 20000 }), page.keyboard.press('Enter')]);

/** Screens that look the same have the same pattern. */
const patternOf = (url) => {
  const { pathname, searchParams } = new URL(url);
  const names = [...searchParams.keys()].filter((name) => name !== 'site').sort().join('&');
  return `${pathname.replace(/[0-9a-f]{8}-[0-9a-f-]{27}|\d+(-[a-z0-9-]+)?/g, '*')}?${names}`;
};

let bad = 0;
async function check(name, selector) {
  for (const width of widths) {
    // Tall enough for the whole screen: Craft's floating save bar would cover what is behind it.
    await page.setViewportSize({ width, height: 6000 });
    await page.waitForTimeout(250);
    await page.evaluate(axeSource);
    const violations = await page.evaluate((include) => window.axe
      .run({ include: [include] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })
      .then((result) => result.violations.map(({ id, impact, nodes }) => ({ id, impact, targets: nodes.slice(0, 5).map((node) => node.target.join(' ')) }))), selector);
    for (const { id, impact, targets } of violations) {
      bad += ['serious', 'critical'].includes(impact) ? 1 : 0;
      console.log(`${name} [${width}] ${impact} ${id}\n    ${targets.join('\n    ')}`);
    }
  }
}

const queue = [section];
const seen = new Set();
let editor = null;
let checked = 0;
while (queue.length > 0) {
  const url = queue.shift();
  const pattern = patternOf(url);
  if (seen.has(pattern)) {
    continue;
  }
  seen.add(pattern);
  await page.setViewportSize({ width: widths[0], height: 1000 });
  const response = await page.goto(url);
  if (!response?.ok()) {
    bad++;
    console.log(`${pattern} answered ${response?.status()}`);
    continue;
  }
  if (!await page.locator('.qs').first().waitFor({ timeout: 8000 }).then(() => true, () => false)) {
    console.log(`${pattern} has nothing of the plugin's`);
    continue;
  }
  await check(pattern, '.qs');
  checked++;
  const links = await page.locator('a[href]').evaluateAll((list) => list.map((link) => link.href));
  queue.push(...links.filter((link) => link.startsWith(section) && !/export|download/.test(link)));
  editor ??= links.find((link) => /\/entries\/[^/]+\/\d+/.test(link)) ?? null;
}

if (editor !== null) {
  await page.goto(editor);
  const field = page.locator('quick-seo-field').first();
  await field.waitFor();
  for (const tab of await field.getByRole('tab').all()) {
    await tab.click();
    await check(`SEO field, ${await tab.innerText()}`, 'quick-seo-field');
    checked++;
  }
}
await browser.close();
console.log(`${checked} screens checked at ${widths.join(' and ')} pixels: ${bad === 0 ? 'nothing serious or critical' : `${bad} serious or critical`}.`);
process.exit(bad === 0 && checked > 0 ? 0 : 1);
