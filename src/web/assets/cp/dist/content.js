/** The Content table: titles and descriptions that can be changed in place, and saved together. */
import { DESCRIPTION_SIZE, TITLE_SIZE, measure, message, render } from './text.js';

const SIZES = { title: TITLE_SIZE, description: DESCRIPTION_SIZE };

class QuickSeoContent extends HTMLElement {
  #stop = null;
  #isSaving = false;

  connectedCallback() {
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.config = JSON.parse(this.dataset.config);
    this.rows = [...this.querySelectorAll('[data-preview]')];
    for (const row of this.rows) {
      row.preview = JSON.parse(row.dataset.preview);
      for (const input of row.querySelectorAll('[data-edit]')) {
        this.#update(row, input);
      }
    }

    this.addEventListener('input', event => {
      const row = event.target.closest('[data-preview]');
      if (row && event.target.matches('[data-edit]')) {
        this.#update(row, event.target);
        this.#showChanges();
      }
    }, { signal });
    this.addEventListener('keydown', event => {
      // A title is one line, though it's shown on as many as it needs.
      if (event.target.matches('[data-edit="title"]') && event.key === 'Enter') {
        event.preventDefault();
      }
    }, { signal });
    this.addEventListener('change', event => {
      if (event.target.matches('[data-select-all]')) {
        for (const box of this.querySelectorAll('[data-select]')) {
          box.checked = event.target.checked;
        }
      }
      if (event.target.matches('[data-select], [data-select-all]')) {
        this.#showSelection();
      }
    }, { signal });
    this.querySelector('[data-save]')?.addEventListener('click', () => this.#save(this.#changes()), { signal });
    this.querySelector('[data-undo]')?.addEventListener('click', () => this.#undo(), { signal });
    this.querySelector('[data-bulk]')?.addEventListener('click', event => {
      const button = event.target.closest('[data-bulk-action]');
      const write = event.target.closest('[data-write]');
      if (button) {
        this.#applyToSelected(button.dataset.bulkAction);
      } else if (write && write.ariaDisabled !== 'true') {
        this.#write(write);
      }
    }, { signal });
    addEventListener('beforeunload', event => {
      if (Object.keys(this.#changes()).length > 0) {
        event.preventDefault();
      }
    }, { signal });
  }

  disconnectedCallback() {
    this.#stop?.abort();
  }

  /** Shows what a text means: whether it's the default, missing or changed, and how wide it is. */
  #update(row, input) {
    const { values, templates, summary } = row.preview;
    const name = input.dataset.edit;
    const written = input.value.trim();
    const inherited = render(templates[name], values) || (name === 'description' ? summary : '');
    const text = render(written, values) || inherited;
    const facts = row.querySelector(`[data-facts="${name}"]`);
    const width = measure(text, SIZES[name]);
    const limit = this.config.limits[name];
    const isTooLong = width > limit;

    if (written === '' && inherited !== '') {
      input.placeholder = inherited;
    }
    facts.querySelector('[data-unsaved]').hidden = input.value === input.defaultValue;
    facts.querySelector('[data-default]').hidden = written !== '' || text === '';
    facts.querySelector('[data-missing]').hidden = text !== '';
    const counter = facts.querySelector('[data-width]');
    counter.textContent = text === '' ? '' : `${message(this.config.strings.width, { width, limit })}${isTooLong ? ` ${this.config.strings.long}` : ''}`;
    counter.dataset.state = isTooLong ? 'warn' : 'none';
  }

  #changes() {
    const changes = {};
    for (const row of this.rows) {
      for (const input of row.querySelectorAll('[data-edit]')) {
        if (input.value !== input.defaultValue) {
          (changes[row.dataset.page] ??= {})[input.dataset.edit] = input.value;
        }
      }
    }
    return changes;
  }

  #showChanges() {
    const number = Object.values(this.#changes()).reduce((sum, change) => sum + Object.keys(change).length, 0);
    const { strings } = this.config;
    this.querySelector('[data-savebar]').hidden = number === 0;
    this.querySelector('[data-changes]').textContent = number === 1 ? strings.oneChange : message(strings.manyChanges, { number });
  }

  #undo() {
    for (const row of this.rows) {
      for (const input of row.querySelectorAll('[data-edit]')) {
        input.value = input.defaultValue;
        this.#update(row, input);
      }
      this.#showError(row, null);
    }
    this.#showChanges();
    this.rows[0]?.querySelector('[data-edit]').focus();
  }

  #selected() {
    return this.rows.filter(row => row.querySelector('[data-select]')?.checked);
  }

  #showSelection() {
    const number = this.#selected().length;
    const all = this.querySelector('[data-select-all]');
    all.checked = number > 0 && number === this.rows.length;
    all.indeterminate = number > 0 && number < this.rows.length;
    this.querySelector('[data-bulk]').hidden = number === 0;
    this.querySelector('[data-selected]').textContent = message(this.config.strings.selected, { number });
  }

  /** Emptied texts wait for “Save” like other changes; hiding pages has no input to show it, so it's saved at once. */
  #applyToSelected(action) {
    const rows = this.#selected();
    if (action === 'title' || action === 'description') {
      for (const row of rows) {
        const input = row.querySelector(`[data-edit="${action}"]`);
        input.value = '';
        this.#update(row, input);
      }
      this.#showChanges();
    } else {
      this.#save(Object.fromEntries(rows.map(row => [row.dataset.page, { noindex: action === 'hide' }])));
    }
  }

  /** Has suggestions written for the selected pages. They're read on a screen of their own. */
  async #write(button) {
    const ids = this.#selected().map(row => row.dataset.page);
    const note = this.querySelector('[data-written]');
    button.ariaDisabled = 'true';
    try {
      const { data } = await Craft.sendActionRequest('POST', 'quick-seo/writer/request', { data: { site: this.config.site, ids, properties: [button.dataset.write] } });
      note.hidden = false;
      note.querySelector('[data-written-text]').textContent = data.message;
      // Craft only looks for waiting jobs when a page is opened.
      Craft.cp.runQueue?.();
    } catch (error) {
      Craft.cp.displayError(error.response?.data?.message ?? this.config.strings.wrong);
    } finally {
      button.ariaDisabled = null;
    }
  }

  async #save(changes) {
    if (this.#isSaving || Object.keys(changes).length === 0) {
      return;
    }
    this.#isSaving = true;
    const { strings } = this.config;
    let hasFailed = false;
    try {
      const { data } = await Craft.sendActionRequest('POST', this.config.saveUrl, { data: { site: this.config.site, changes } });
      for (const row of this.rows) {
        const answer = data.pages[row.dataset.page];
        if (!answer) {
          continue;
        }
        this.#showError(row, answer.error);
        if (answer.error) {
          hasFailed = true;
          continue;
        }
        for (const input of row.querySelectorAll('[data-edit]')) {
          // What was typed since, or isn't part of this save, stays.
          const isUntouched = input.value === (changes[row.dataset.page][input.dataset.edit] ?? input.defaultValue);
          input.defaultValue = answer.own[input.dataset.edit];
          if (isUntouched) {
            input.value = input.defaultValue;
          }
          this.#update(row, input);
        }
        row.querySelector('[data-is-hidden]').hidden = !answer.isHidden;
      }
      for (const [filter, count] of Object.entries(data.counts)) {
        const number = this.querySelector(`[data-count="${filter}"]`);
        if (number) {
          number.textContent = count.toLocaleString();
        }
      }
    } catch (error) {
      hasFailed = true;
      console.error(error);
    } finally {
      this.#isSaving = false;
    }
    this.#showChanges();
    this.querySelector('[data-status]').textContent = hasFailed ? strings.failed : strings.saved;
    if (hasFailed) {
      Craft.cp.displayError(strings.failed);
    } else {
      Craft.cp.displayNotice(strings.saved);
    }
  }

  #showError(row, message) {
    const error = row.querySelector('[data-error]');
    error.textContent = message ?? '';
    error.hidden = !message;
  }
}

customElements.get('quick-seo-content') ?? customElements.define('quick-seo-content', QuickSeoContent);
