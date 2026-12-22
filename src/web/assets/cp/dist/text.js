import WIDTHS from './letter-widths.js';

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

/**
 * What a page will say, from what's typed and what it inherits.
 *
 * @param {object} config What services\Previews::forElement() gives
 * @param {Record<string, string>} typed The SEO field's inputs
 * @param {string} [elementTitle] The element's title as it's typed now
 */
export function pageTexts({ values, templates, contentDescription, contentSource }, typed, elementTitle = values.title) {
  const known = { ...values, title: elementTitle };
  const text = template => render(template ?? '', known);

  const defaultTitle = text(templates.title) || known['site.name'];
  const defaultDescription = text(templates.description) || contentDescription;
  const title = text(typed.title) || defaultTitle;
  const written = text(typed.description) || text(templates.description);
  const description = written || contentDescription;
  const defaultSocialTitle = text(templates.socialTitle) || (typed.title ? title : known.title);
  const defaultSocialDescription = text(templates.socialDescription) || description;

  return {
    title,
    description,
    descriptionSource: written !== '' ? 'own' : contentSource,
    socialTitle: text(typed.socialTitle) || defaultSocialTitle,
    socialDescription: text(typed.socialDescription) || defaultSocialDescription,
    defaults: {
      title: defaultTitle,
      description: defaultDescription,
      socialTitle: defaultSocialTitle,
      socialDescription: defaultSocialDescription,
      breadcrumbTitle: known.title,
    },
  };
}

/** The size of the letters in search results, in pixels. */
export const TITLE_SIZE = 20;
export const DESCRIPTION_SIZE = 14;

const LETTERS = new Map(Object.entries(WIDTHS).flatMap(([width, letters]) => [...letters].map(letter => [letter, Number(width)])));

/** In thousandths of the size of the letters. */
function letterWidth(letter) {
  const width = LETTERS.get(letter);
  if (width !== undefined) {
    return width;
  }
  // Marks sit on the letter before them.
  if (/[\p{M}\u200B-\u200F\uFE0F]/u.test(letter)) {
    return 0;
  }
  // Chinese, Japanese and Korean letters, and emoji, are as wide as they are high.
  return /[\u1100-\u115F\u2E80-\uA4CF\uAC00-\uD7A3\uF900-\uFAFF\uFE30-\uFE4F\uFF00-\uFF60\u{1F000}-\u{1FAFF}]/u.test(letter) ? 1000 : 556;
}

/**
 * The width of a text in pixels. It's added up from a table, as analysis\Widths does, so it doesn't depend on
 * the fonts a computer has.
 */
export function measure(text, size) {
  let width = 0;
  for (const letter of text) {
    width += letterWidth(letter);
  }
  return Math.floor((width * size + 500) / 1000);
}

/** Shortens a text to a width, between words. */
export function fit(text, size, limit) {
  if (measure(text, size) <= limit) {
    return text;
  }
  const words = text.split(' ');
  while (words.length > 1 && measure(`${words.join(' ')} …`, size) > limit) {
    words.pop();
  }
  return `${words.join(' ')} …`;
}

/** Puts values into a translated sentence. */
export function message(text, values) {
  return text.replace(/\{(\w+)\}/g, (all, name) => values[name] ?? all);
}
