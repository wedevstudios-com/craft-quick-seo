/** The list of suggestions written by AI: each is read, changed if need be, and used or dismissed. */
import { DESCRIPTION_SIZE, TITLE_SIZE, measure, message, render } from './text.js';

const EVERY = 3000;
const SIZES = { title: TITLE_SIZE, description: DESCRIPTION_SIZE };

class QuickSeoSuggestions extends HTMLElement {
  #stop = null;
  #timer = null;
  #seen = null;

  connectedCallback() {
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.config = JSON.parse(this.dataset.config);
    this.#seen = this.config.waiting;
    for (const input of this.querySelectorAll('[data-text]')) {
      this.#showFacts(input);
    }
    this.addEventListener('input', event => {
      if (event.target.matches('[data-text]')) {
        this.#showFacts(event.target);
      }
    }, { signal });
    this.addEventListener('keydown', event => {
      // Every one of them is one line, though it's shown on as many as it needs.
      if (event.target.matches('[data-text]') && event.key === 'Enter' && !event.isComposing) {
        event.preventDefault();
      }
    }, { signal });
    this.addEventListener('click', event => {
      const button = event.target.closest('[data-do]');
      if (button && button.ariaDisabled !== 'true') {
        this.#do(button);
      }
    }, { signal });
    if (this.config.waiting > 0) {
      Craft.cp.runQueue?.();
      this.#wait();
    }
  }

  disconnectedCallback() {
    this.#stop?.abort();
    clearTimeout(this.#timer);
  }

  /** How a text reads once its placeholders are filled in, and how much room it takes in search results. */
  #showFacts(input) {
    const { strings, limits } = this.config;
    const { property } = input.dataset;
    const row = input.closest('[data-row]');
    const text = render(input.value.trim(), JSON.parse(row.dataset.values));
    const reads = row.querySelector('[data-reads]');
    reads.hidden = text === input.value.trim() || text === '';
    reads.textContent = message(strings.reads, { text });
    const width = row.querySelector('[data-width]');
    if (SIZES[property]) {
      const size = measure(text, SIZES[property]);
      const isLong = size > limits[property];
      width.textContent = text === '' ? '' : `${message(strings.width, { width: size, limit: limits[property] })}${isLong ? ` ${strings.long}` : ''}`;
      width.dataset.state = isLong ? 'warn' : 'none';
    }
  }

  async #do(button) {
    const row = button.closest('[data-row]');
    const action = button.dataset.do;
    const ids = row ? [row.dataset.row] : JSON.parse(button.dataset.ids);
    const data = {
      accept: { id: ids[0], text: row?.querySelector('[data-text]')?.value },
      dismiss: { ids },
      request: { ids: [row?.dataset.page], properties: [row?.dataset.property] },
    }[action];
    button.ariaDisabled = 'true';
    try {
      const { data: answer } = await Craft.sendActionRequest('POST', `quick-seo/writer/${action}`, { data: { site: this.config.site, ...data } });
      this.#showError(row, null);
      Craft.cp.displayNotice(answer.message);
      this.#showCounts(answer);
      this.#remove(ids);
      if (action === 'request') {
        this.config.waiting = answer.waiting;
        this.#showWaiting(answer);
        Craft.cp.runQueue?.();
        this.#wait();
      }
    } catch (error) {
      const text = error.response?.data?.message ?? this.config.strings.failed;
      if (row) {
        this.#showError(row, text);
      } else {
        Craft.cp.displayError(text);
      }
    } finally {
      button.ariaDisabled = null;
    }
  }

  /** The focus goes to what takes the row's place. */
  #remove(ids) {
    const rows = [...this.querySelectorAll('[data-row]')];
    const gone = rows.filter(row => ids.includes(row.dataset.row));
    const next = rows.slice(rows.indexOf(gone.at(-1)) + 1).find(row => !gone.includes(row)) ?? rows.findLast(row => !gone.includes(row));
    gone.forEach(row => row.remove());
    if (next) {
      next.querySelector('[data-text], [data-do]').focus();
    } else {
      // There can be more of them on other pages of the list.
      const url = new URL(location.href);
      url.searchParams.delete('page');
      location.assign(url);
    }
  }

  #showError(row, text) {
    const error = row?.querySelector('[data-error]');
    if (error) {
      error.textContent = text ?? '';
      error.hidden = !text;
    }
  }

  #showCounts({ ready, failed }) {
    const count = this.querySelector('[data-suggestion-count]');
    if (count) {
      count.textContent = (ready + failed).toLocaleString();
    }
  }

  #showWaiting({ waiting, text }) {
    const box = this.querySelector('[data-waiting]');
    box.hidden = waiting === 0;
    if (waiting > 0) {
      box.querySelector('[data-waiting-text]').textContent = text;
    }
  }

  #wait() {
    clearTimeout(this.#timer);
    if (this.config.waiting > 0) {
      this.#timer = setTimeout(() => this.#look(), EVERY);
    }
  }

  async #look() {
    if (!document.hidden) {
      try {
        const { data } = await Craft.sendActionRequest('GET', 'quick-seo/writer/progress', { params: { site: this.config.site }, signal: this.#stop.signal });
        // Without a worker of its own, a site runs a job or two each time the browser asks for it.
        if (data.waiting === this.#seen) {
          Craft.cp.runQueue?.();
        }
        this.#seen = data.waiting;
        this.config.waiting = data.waiting;
        this.#showWaiting(data);
        this.#showCounts(data);
        if (data.waiting === 0) {
          this.querySelector('[data-new]').hidden = false;
        }
      } catch (error) {
        // The next look may work.
        console.error(error);
      }
    }
    if (this.isConnected) {
      this.#wait();
    }
  }
}

customElements.get('quick-seo-suggestions') ?? customElements.define('quick-seo-suggestions', QuickSeoSuggestions);
