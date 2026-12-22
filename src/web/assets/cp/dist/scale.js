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
