import assert from 'node:assert/strict';
import { test } from 'node:test';
import { apart, points, steps, ticks } from '../../src/web/assets/cp/dist/scale.js';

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

test('the days named below a chart are the first, the last and some between', () => {
  assert.deepEqual(ticks(28, 9), [0, 7, 14, 20, 27]);
  assert.deepEqual(ticks(28, 3), [0, 14, 27]);
  assert.deepEqual(ticks(28, 0), [0, 27]);
  assert.deepEqual(ticks(2, 9), [0, 1]);
});

test('two names at the ends of lines never lie on each other', () => {
  assert.deepEqual(apart([10, 60], 15, 150), [10, 60]);
  assert.deepEqual(apart([50, 52], 15, 150), [43.5, 58.5]);
  assert.deepEqual(apart([52, 50], 15, 150), [58.5, 43.5]);
  assert.deepEqual(apart([150, 150], 15, 150), [135, 150]);
  assert.deepEqual(apart([0, 0], 15, 150), [0, 15]);
});
