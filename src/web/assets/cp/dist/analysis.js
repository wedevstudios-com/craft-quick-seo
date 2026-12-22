/**
 * Checks a page while someone types its title, description and keywords. The checks do the same as
 * analysis\SearchChecks, and tests/fixtures/analysis.json holds both to the same cases. What the text says comes
 * from the server: `facts` for these checks, and the results of the others.
 */
import { DESCRIPTION_SIZE, TITLE_SIZE, measure } from './text.js';

const TITLE_WIDTH = 580;
const DESCRIPTION_WIDTH = 920;
const SHORT_TITLE = 200;
const SHORT_DESCRIPTION = 450;
const LONG_KEYWORD = 4;

/** Scripts that have no spaces between words. */
const RUNS = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Thai}\p{Script=Lao}\p{Script=Khmer}\p{Script=Myanmar}]/u;
const LETTERS = { ß: 'ss', œ: 'oe', æ: 'ae', ø: 'o', ł: 'l' };

/** Lower case and without accents: search engines find “café” for “cafe”. */
export function fold(text) {
  return text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036F]/g, '').normalize('NFC').replace(/[ßœæøł]/g, letter => LETTERS[letter]);
}

/** The words to compare, without punctuation: “pour-over” is two. */
export function tokens(text) {
  return fold(text).match(/[\p{L}\p{M}\p{N}]+/gu) ?? [];
}

/** A focus keyword to look for. Other forms of its words count too: “bicycle chains” for “bicycle chain”. */
export class Phrase {
  constructor(text, forms) {
    this.forms = forms;
    this.tokens = tokens(text);
    this.run = RUNS.test(text) ? this.tokens.join('') : null;
  }

  /** How often the whole phrase is in a text. */
  countIn(words) {
    if (this.run !== null) {
      return this.run === '' ? 0 : words.join('').split(this.run).length - 1;
    }
    const { length } = this.tokens;
    let count = 0;
    for (let i = 0; length > 0 && i <= words.length - length; i++) {
      if (this.tokens.every((word, n) => this.#isSame(words[i + n], word))) {
        count++;
        i += length - 1;
      }
    }
    return count;
  }

  /** Whether a text has the `whole` phrase, only its `words`, or `none`. */
  in(words) {
    if (this.countIn(words) > 0) {
      return 'whole';
    }
    const isThere = this.run === null && this.tokens.length > 0 && this.tokens.every(word => words.some(other => this.#isSame(other, word)));
    return isThere ? 'words' : 'none';
  }

  #isSame(a, b) {
    if (a === b) {
      return true;
    }
    // Short words have too many lookalikes.
    if (a[0] !== b[0] || [...a].length < 4 || [...b].length < 4) {
      return false;
    }
    return this.forms.some(([one, other]) => [[a, b], [b, a]].some(([from, to]) => from.endsWith(one) && from.slice(0, from.length - one.length) + other === to));
  }
}

const split = words => words.split(' ');
const check = (id, state, finding, values = {}) => ({ id, state, finding, values });

function titleCheck(title) {
  const width = measure(title, TITLE_SIZE);
  if (width > TITLE_WIDTH) {
    return check('title', 'warn', 'long', { width, limit: TITLE_WIDTH });
  }
  return width < SHORT_TITLE ? check('title', 'warn', 'short') : check('title', 'good', 'good');
}

function descriptionCheck(description, source) {
  if (description === '') {
    return check('description', 'bad', 'missing');
  }
  if (source === 'content') {
    return check('description', 'warn', 'content');
  }
  const width = measure(description, DESCRIPTION_SIZE);
  if (width > DESCRIPTION_WIDTH) {
    return check('description', 'warn', 'long', { width, limit: DESCRIPTION_WIDTH });
  }
  return width < SHORT_DESCRIPTION ? check('description', 'warn', 'short') : check('description', 'good', 'good');
}

function textCheck(phrase, facts, values) {
  const counts = facts.sentences.map(sentence => phrase.countIn(split(sentence)));
  const sentences = counts.filter(Boolean).length;
  const isInHeading = facts.headings.some(heading => phrase.in(split(heading)) !== 'none');
  if (sentences === 0 && !isInHeading) {
    return check('keyword-text', 'bad', 'none', values);
  }
  if (counts.some(count => count >= 3) || (counts.length >= 6 && sentences * 2 > counts.length)) {
    return check('keyword-text', 'bad', 'repeated', values);
  }
  return facts.headings.length > 0 && !isInHeading ? check('keyword-text', 'warn', 'headings', values) : check('keyword-text', 'good', 'good', values);
}

function keywordChecks(page, facts) {
  const keyword = page.keywords[0] ?? '';
  const phrase = new Phrase(keyword, facts.forms);
  if (phrase.tokens.length === 0) {
    return [check('keyword', 'bad', 'none')];
  }
  const values = { keyword };
  const three = (id, words) => {
    const [state, finding] = { whole: ['good', 'good'], words: ['warn', 'words'], none: ['bad', 'none'] }[phrase.in(words)];
    return check(id, state, finding, values);
  };
  const two = (id, isThere) => (isThere ? check(id, 'good', 'good', values) : check(id, 'warn', 'none', values));

  return [
    phrase.tokens.length > LONG_KEYWORD && check('keyword-length', 'warn', 'long', values),
    three('keyword-title', tokens(page.title)),
    page.description !== '' && two('keyword-description', phrase.in(tokens(page.description)) !== 'none'),
    facts.intro !== '' && three('keyword-intro', split(facts.intro)),
    facts.address !== null && two('keyword-address', phrase.in(split(facts.address)) !== 'none'),
    facts.sentences.length > 0 && textCheck(phrase, facts, values),
    facts.alts.length > 0 && two('keyword-image', facts.alts.some(alt => phrase.in(split(alt)) !== 'none')),
  ].filter(Boolean);
}

/**
 * @param {{title: string, description: string, descriptionSource: string, keywords: string[]}} page
 * @param {{address: ?string, intro: string, sentences: string[], headings: string[], alts: string[], forms: string[][]}} facts
 */
export function searchChecks(page, facts) {
  return [titleCheck(page.title), descriptionCheck(page.description, page.descriptionSource), ...keywordChecks(page, facts)];
}

/** Where the other focus keywords are missing. They don't count in the score. */
export function otherKeywords(page, facts) {
  const places = { title: tokens(page.title), description: tokens(page.description) };
  if (facts.sentences.length > 0) {
    places.text = [...facts.sentences, ...facts.headings].flatMap(split);
  }
  return page.keywords.slice(1).map(keyword => {
    const phrase = new Phrase(keyword, facts.forms);
    return { keyword, missing: Object.keys(places).filter(place => phrase.in(places[place]) === 'none') };
  });
}

const POINTS = { good: 2, warn: 1, bad: 0 };

/** How much a check would add if it were fine. */
export function gain({ id, state }, weights) {
  return state in POINTS ? (weights[id] ?? 0) * (2 - POINTS[state]) : 0;
}

/** From 0 to 100, or null when nothing counts. The same as analysis\Check::score(). */
export function score(checks, weights) {
  let [sum, most] = [0, 0];
  for (const { id, state } of checks) {
    if (state in POINTS) {
      sum += (weights[id] ?? 0) * POINTS[state];
      most += (weights[id] ?? 0) * 2;
    }
  }
  return most > 0 ? Math.floor((sum * 200 + most) / (most * 2)) : null;
}

/** The fewest checks to fix for a score: 0 when it's reached already. */
export function stepsTo(goal, checks, weights) {
  const now = new Map(checks.map(item => [item, item.state]));
  const left = checks.filter(item => gain(item, weights) > 0).sort((a, b) => gain(b, weights) - gain(a, weights));
  let steps = 0;
  while (left.length > 0 && score([...now].map(([item, state]) => ({ id: item.id, state })), weights) < goal) {
    now.set(left.shift(), 'good');
    steps++;
  }
  return steps;
}
