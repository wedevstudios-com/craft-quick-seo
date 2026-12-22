/**
 * The scores the SEO field would show, for tests/Integration/AnalysisTest.php: reads a list of what the field gets
 * from the server and writes a list of numbers.
 */
import { readFileSync } from 'node:fs';
import { score, searchChecks } from '../../src/web/assets/cp/dist/analysis.js';
import { pageTexts } from '../../src/web/assets/cp/dist/text.js';

const pages = JSON.parse(readFileSync(0, 'utf8'));
console.log(JSON.stringify(pages.map(({ config, analysis, rules, typed }) => {
  const page = { ...pageTexts(config, typed), keywords: typed.keywords };
  return score([...searchChecks(page, analysis.facts), ...analysis.checks], rules.weights);
})));
