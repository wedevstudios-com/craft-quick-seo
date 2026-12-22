import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fit, measure, message, render } from '../../src/web/assets/cp/dist/text.js';

// Every character is 10 pixels wide here.
globalThis.document = { createElement: () => ({ getContext: () => ({ measureText: (text) => ({ width: text.length * 10 }) }) }) };

// The same cases as tests/Unit/PlaceholdersTest.php.
for (const { name, template, values, expected } of JSON.parse(readFileSync(new URL('../fixtures/placeholders.json', import.meta.url)))) {
  test(`placeholders: ${name}`, () => assert.equal(render(template, values), expected));
}

test('shortens a text between words', () => {
  assert.equal(fit('one two three', 'x', 130), 'one two three');
  assert.equal(fit('one two three', 'x', 100), 'one two …');
  assert.equal(fit('incomprehensibilities', 'x', 50), 'incomprehensibilities …');
  assert.equal(measure('abc', 'x'), 30);
});

test('fills in messages', () => assert.equal(message('{number} of {total} {rest}', { number: 0, total: 3 }), '0 of 3 {rest}'));
