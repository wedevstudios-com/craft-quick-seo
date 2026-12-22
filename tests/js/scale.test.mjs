import assert from 'node:assert/strict';
import { test } from 'node:test';
import { points, steps } from '../../src/web/assets/cp/dist/scale.js';

test('an axis has clean whole numbers and room for the largest', () => {
  assert.deepEqual(steps(0), [0, 1]);
  assert.deepEqual(steps(1), [0, 1]);
  assert.deepEqual(steps(3), [0, 1, 2, 3]);
  assert.deepEqual(steps(9), [0, 5, 10]);
  assert.deepEqual(steps(37), [0, 10, 20, 30, 40]);
  assert.deepEqual(steps(1234), [0, 500, 1000, 1500]);
  for (let most = 1; most < 3000; most += 7) {
    const axis = steps(most);
    assert.ok(axis.at(-1) >= most && axis.length <= 5 && axis.every(Number.isInteger), String(most));
  }
});

test('a line goes from one edge to the other', () => {
  assert.deepEqual(points([0, 5, 10], 10, 100, 50), [{ x: 0, y: 50 }, { x: 50, y: 25 }, { x: 100, y: 0 }]);
  assert.deepEqual(points([5], 10, 100, 50), [{ x: 50, y: 25 }]);
});
