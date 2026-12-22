import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import widths from '../../src/web/assets/cp/dist/letter-widths.js';
import { fit, measure, message, render } from '../../src/web/assets/cp/dist/text.js';

// The same cases as tests/Unit/PlaceholdersTest.php.
for (const { name, template, values, expected } of JSON.parse(readFileSync(new URL('../fixtures/placeholders.json', import.meta.url)))) {
  test(`placeholders: ${name}`, () => assert.equal(render(template, values), expected));
}

test('shortens a text between words', () => {
  assert.equal(measure('one two three', 20), 121);
  assert.equal(fit('one two three', 20, 121), 'one two three');
  assert.equal(fit('one two three', 20, 120), 'one two …');
  assert.equal(fit('incomprehensibilities', 20, 50), 'incomprehensibilities …');
});

test('the letters are as wide as on the server', () => {
  assert.deepEqual(widths, JSON.parse(readFileSync(new URL('../../src/data/letter-widths.json', import.meta.url))));
  // Marks have no width of their own; Chinese letters and emoji are as wide as they are high.
  assert.equal(measure('e\u0301', 20), measure('e', 20));
  assert.equal(measure('自行车', 20), 60);
  assert.equal(measure('🚲', 20), 20);
});

test('fills in messages', () => assert.equal(message('{number} of {total} {rest}', { number: 0, total: 3 }), '0 of 3 {rest}'));
