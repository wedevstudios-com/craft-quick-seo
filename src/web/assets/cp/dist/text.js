/**
 * Fills in placeholders and measures text the way search results do. `render()` gives what
 * services\Placeholders::render() gives; tests/fixtures/placeholders.json holds both to the same cases.
 */
const PATTERN = /\{([a-z][a-zA-Z0-9.:_]*(?:\|[a-z][a-zA-Z0-9.:_]*)*)\}/g;

/**
 * @param {string} template
 * @param {Record<string, string>} values
 */
export function render(template, values) {
  const text = template.replace(PATTERN, (_, names) => {
    for (const name of names.split('|')) {
      // A marker, so separators next to an empty value can be found and left out.
      const value = name === 'separator' ? '\0' : (Object.hasOwn(values, name) ? values[name] : '');
      if (value !== '') {
        return value;
      }
    }
    return '';
  });

  return text
    .replace(/\s+/g, ' ')
    .replace(/\0(?:\s*\0)+/g, '\0')
    .trim()
    .replace(/^\s*\0|\0\s*$/g, '')
    .trim()
    .replaceAll('\0', () => values.separator ?? '–');
}

export const TITLE_FONT = '20px Arial, sans-serif';
export const DESCRIPTION_FONT = '14px Arial, sans-serif';

let context = null;

/** The width of a text in pixels. */
export function measure(text, font) {
  context ??= document.createElement('canvas').getContext('2d');
  context.font = font;
  return Math.round(context.measureText(text).width);
}

/** Shortens a text to a width, between words. */
export function fit(text, font, limit) {
  if (measure(text, font) <= limit) {
    return text;
  }
  const words = text.split(' ');
  while (words.length > 1 && measure(`${words.join(' ')} …`, font) > limit) {
    words.pop();
  }
  return `${words.join(' ')} …`;
}

/** Puts values into a translated sentence. */
export function message(text, values) {
  return text.replace(/\{(\w+)\}/g, (all, name) => values[name] ?? all);
}
