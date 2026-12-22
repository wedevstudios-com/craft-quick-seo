/** The “Checks” tab of the SEO field: what the checks found, sorted by how much there is to gain. */
import { gain, otherKeywords, score, searchChecks, stepsTo } from './analysis.js';
import { message } from './text.js';

/** The input that each of these checks is about. */
const INPUTS = {
  title: 'title',
  'keyword-title': 'title',
  description: 'description',
  'keyword-description': 'description',
  keyword: 'keywords',
  'keyword-length': 'keywords',
};

export class Checks {
  #rows = new Map();

  /**
   * @param {HTMLElement} field
   * @param {object} rules What services\Analysis::rules() gives
   * @param {{go: (input: string) => void, open: (image: object) => void}} actions
   */
  constructor(field, rules, actions) {
    this.field = field;
    this.rules = rules;
    this.actions = actions;
    this.root = field.querySelector('[data-checks]');
    // The field moves it next to its name.
    this.pill = field.querySelector('[data-score]');
    const list = type => new Intl.ListFormat(document.documentElement.lang || 'en', { type });
    this.and = list('conjunction');
    this.or = list('disjunction');
  }

  /**
   * @param {{title: string, description: string, descriptionSource: string, keywords: string[]}} page
   * @param {{facts: object, checks: object[]}} analysis What services\Analysis::forEditor() gives
   */
  update(page, analysis) {
    const { weights, messages, strings } = this.rules;
    const typed = searchChecks(page, analysis.facts).map(check => {
      const [title, detail] = messages[`${check.id}.${check.finding}`].map(text => message(text, check.values));
      return { ...check, title, detail };
    });
    const checks = [...typed, ...analysis.checks];
    const fixes = checks.filter(({ state }) => state === 'warn' || state === 'bad').sort((a, b) => gain(b, weights) - gain(a, weights));

    this.#showScore(score(checks, weights), fixes.length);
    this.root.querySelector('[data-summary]').textContent = this.#summary(checks, fixes.length);
    this.#show('fix', fixes);
    this.#show('others', otherKeywords(page, analysis.facts).map(({ keyword, missing }) => ({
      id: `other-${keyword}`,
      state: missing.length > 0 ? 'info' : 'good',
      title: keyword,
      detail: missing.length > 0 ? message(strings.missingIn, { places: this.or.format(missing.map(place => strings.missing[place])) }) : strings.missingNowhere,
    })));
    this.#show('know', checks.filter(({ state }) => state === 'info'));
    const fine = checks.filter(({ state }) => state === 'good');
    // “Easy to read” says that sentences are short already.
    this.#show('fine', this.#merged(fine.some(({ id }) => id === 'ease') ? fine.filter(({ id }) => id !== 'sentences') : fine));
  }

  #summary(checks, left) {
    const { weights, good, strings } = this.rules;
    if (left === 0) {
      return strings.isPerfect;
    }
    const steps = stepsTo(good, checks, weights);
    return steps === 0 ? strings.isGood : strings.toGood[steps - 1];
  }

  #showScore(value, left) {
    const { good, fair, strings } = this.rules;
    const state = value >= good ? 'good' : value >= fair ? 'warn' : 'bad';
    const { pill } = this;
    pill.hidden = value === null;
    pill.dataset.state = state;
    pill.querySelector('strong').textContent = value;
    pill.querySelector('[data-label]').textContent = strings[state];

    const badge = this.field.querySelector('[data-badge]');
    badge.hidden = left === 0;
    badge.dataset.state = state === 'good' ? 'none' : state;
    badge.firstElementChild.textContent = left;
    badge.lastElementChild.textContent = left > 0 ? strings.fixes[left - 1] : '';
  }

  /** One line for all the places the keyword is in. */
  #merged(checks) {
    const { places, keywordPlaces } = this.rules.strings;
    const found = checks.filter(({ id }) => id in places);
    if (found.length < 2) {
      return checks;
    }
    const line = { id: 'keyword-places', state: 'good', title: message(keywordPlaces, { places: this.and.format(found.map(({ id }) => places[id])) }) };
    return [line, ...checks.filter(check => !found.includes(check))];
  }

  #show(name, checks) {
    const group = this.root.querySelector(`[data-group="${name}"]`);
    const list = group.querySelector('ul');
    group.hidden = checks.length === 0;
    const rows = checks.map(check => this.#row(name, check));
    // Rows that stay where they are keep the focus.
    if (rows.length !== list.children.length || rows.some((row, i) => row !== list.children[i])) {
      list.replaceChildren(...rows);
    }
  }

  /** The row of a check: the one there is, as long as it says the same. */
  #row(group, check) {
    const key = `${group} ${check.id}`;
    const content = JSON.stringify([check.state, check.title, check.detail, check.images]);
    const known = this.#rows.get(key);
    if (known?.content === content) {
      return known.row;
    }
    const row = this.root.querySelector('template').content.firstElementChild.cloneNode(true);
    row.dataset.state = check.state;
    row.querySelector('strong').textContent = check.title;
    const detail = row.querySelector('[data-detail]');
    detail.textContent = check.detail ?? '';
    detail.hidden = !check.detail;
    if (group === 'fix') {
      this.#addActions(row.lastElementChild, check);
    }
    this.#rows.set(key, { content, row });
    return row;
  }

  #addActions(place, { id, images = [] }) {
    const { strings } = this.rules;
    const button = (label, action) => {
      const element = document.createElement('button');
      element.type = 'button';
      element.textContent = label;
      element.addEventListener('click', action);
      return element;
    };
    if (id in INPUTS && this.field.querySelector('[data-seo="title"]')?.disabled === false) {
      place.append(button(strings.go[INPUTS[id]], () => this.actions.go(INPUTS[id])));
    }
    for (const image of images) {
      const line = document.createElement('span');
      line.textContent = `${message(strings.image, { name: image.name, field: image.place })} ${image.note}`;
      place.append(line);
      if (image.id !== null) {
        const open = button(strings.openImage, () => this.actions.open(image));
        if (images.length > 1) {
          open.setAttribute('aria-label', message(strings.openNamed, image));
        }
        place.append(open);
      }
    }
  }
}
