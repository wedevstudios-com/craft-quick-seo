/**
 * Clean steps for an axis of whole numbers that starts at zero, at most four of them.
 *
 * @param {number} most The largest number to show
 * @returns {number[]} From zero to a number that's at least as large
 */
export function steps(most) {
  const rough = Math.max(1, most) / 4;
  const size = 10 ** Math.floor(Math.log10(rough));
  const step = Math.max(1, [1, 2, 5, 10].map(factor => factor * size).find(candidate => candidate >= rough));
  const count = Math.ceil(Math.max(1, most) / step);

  return Array.from({ length: count + 1 }, (_, i) => i * step);
}

/**
 * The points of a line through numbers, from the left edge to the right one.
 *
 * @param {number[]} values
 * @param {number} most The number at the top
 * @param {number} width
 * @param {number} height
 * @returns {{x: number, y: number}[]}
 */
export function points(values, most, width, height) {
  const gap = values.length > 1 ? width / (values.length - 1) : 0;

  return values.map((value, i) => ({ x: values.length > 1 ? i * gap : width / 2, y: height - (value / most) * height }));
}

/**
 * Which days to name below a chart: the first, the last and some between them, evenly spread.
 *
 * @param {number} count How many days there are
 * @param {number} room How many names fit
 * @returns {number[]} Their places, from zero
 */
export function ticks(count, room) {
  const number = Math.min(count, Math.max(2, Math.min(room, 5)));

  return [...new Set(Array.from({ length: number }, (_, i) => Math.round((i * (count - 1)) / (number - 1))))];
}

/**
 * Moves two names apart when they'd lie on each other, and keeps them inside the chart.
 *
 * @param {number[]} heights
 * @param {number} least The smallest distance
 * @param {number} most The largest height
 * @returns {number[]}
 */
export function apart([first, second], least, most) {
  if (Math.abs(first - second) >= least) {
    return [first, second];
  }
  const middle = Math.min(most - least / 2, Math.max(least / 2, (first + second) / 2));
  const isFirstAbove = first <= second;

  return [middle + (isFirstAbove ? -least : least) / 2, middle + (isFirstAbove ? least : -least) / 2];
}
