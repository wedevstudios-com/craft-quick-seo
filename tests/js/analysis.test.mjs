import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { gain, otherKeywords, score, searchChecks, stepsTo, tokens } from '../../src/web/assets/cp/dist/analysis.js';

// The same cases as tests/Unit/AnalysisTest.php.
const cases = JSON.parse(readFileSync(new URL('../fixtures/analysis.json', import.meta.url)));
const weights = Object.fromEntries([...readFileSync(new URL('../../src/analysis/Check.php', import.meta.url), 'utf8').matchAll(/'([a-z-]+)' => (\d),/g)].map(([, id, weight]) => [id, Number(weight)]));

for (const [text, expected] of cases.tokens) {
  test(`words of “${text}”`, () => assert.deepEqual(tokens(text), expected));
}
for (const { name, page, facts, expected } of cases.checks) {
  test(`checks: ${name}`, () => {
    const checks = searchChecks(page, facts);
    assert.deepEqual(checks.map(({ id, finding }) => `${id}.${finding}`), expected);
    assert.deepEqual(checks.map(({ state }) => state), expected.map(name => cases.states[name]));
  });
}
for (const { name, page, facts, expected } of cases.others) {
  test(`other keywords: ${name}`, () => assert.deepEqual(otherKeywords(page, facts), expected));
}
for (const { name, checks, score: expected } of cases.scores) {
  test(`score: ${name}`, () => assert.equal(score(checks.map(([id, state]) => ({ id, state })), weights), expected));
}

test('finds the fewest things to fix', () => {
  const checks = [['title', 'good'], ['description', 'bad'], ['length', 'warn'], ['alt', 'warn'], ['age', 'info']].map(([id, state]) => ({ id, state }));
  // 11 of 24 points; the description alone brings 8 more.
  assert.equal(score(checks, weights), 46);
  assert.equal(gain(checks[1], weights), 8);
  assert.equal(gain(checks[4], weights), 0);
  assert.equal(stepsTo(70, checks, weights), 1);
  assert.equal(stepsTo(80, checks, weights), 2);
  assert.equal(stepsTo(40, checks, weights), 0);
});

test('keeps up with typing in a text of 5,000 words', () => {
  const sentences = Array.from({ length: 420 }, (_, i) => `we clean the chain of every bicycle in line ${i} before we ride home`);
  const facts = { address: 'guides bicycle chain', intro: sentences[0], sentences, headings: sentences.slice(0, 30), alts: sentences.slice(0, 20), forms: [['', 's'], ['', 'es'], ['y', 'ies']] };
  const page = { title: 'How to clean a bicycle chain', description: 'Clean your bicycle chain in ten minutes.', descriptionSource: 'own', keywords: ['bicycle chain', 'clean bicycle', 'chain oil', 'ride home', 'drive train'] };
  const times = Array.from({ length: 21 }, () => {
    const start = performance.now();
    searchChecks(page, facts);
    otherKeywords(page, facts);
    return performance.now() - start;
  }).sort((a, b) => a - b);
  // A frame is 16 ms, and the previews need some of it. The fastest run tells what the checks need
  // themselves, whatever else the computer is doing.
  assert.ok(times[0] < 8, `${times[0].toFixed(1)} ms`);
});
