/** The screens about redirects: lists with switches and bulk actions, and the form for one redirect. */
import { message } from './text.js';

/** Opens the form for a redirect, and calls back when it was saved. */
function edit(values, whenSaved) {
  const slideout = new Craft.CpScreenSlideout('quick-seo/redirects/edit', { params: values });
  slideout.on('submit', whenSaved);
}

// “New redirect” is in the page's header, outside the element.
document.addEventListener('click', event => {
  const link = event.target.closest?.('[data-edit-redirect]');
  if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey) {
    return;
  }
  event.preventDefault();
  const list = document.querySelector('quick-seo-redirects');
  edit(link.dataset.editRedirect ? JSON.parse(link.dataset.editRedirect) : {}, () => list.refresh(link));
});

class QuickSeoRedirects extends HTMLElement {
  #stop = null;

  connectedCallback() {
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.config = JSON.parse(this.dataset.config);

    this.addEventListener('change', event => {
      const { target } = event;
      if (target.matches('[data-select-all]')) {
        for (const box of this.querySelectorAll('[data-select]')) {
          box.checked = target.checked;
        }
      }
      if (target.matches('[data-select], [data-select-all]')) {
        this.#showSelection();
      } else if (target.matches('[data-switch]')) {
        this.#toggle(target);
      }
    }, { signal });
    this.addEventListener('click', event => {
      const button = event.target.closest('[data-act]');
      const toggle = event.target.closest('[data-test-toggle]');
      if (button) {
        this.#act(button);
      } else if (toggle) {
        const form = this.querySelector('[data-test]');
        form.hidden = !form.hidden;
        toggle.setAttribute('aria-expanded', String(!form.hidden));
        if (!form.hidden) {
          form.elements.address.focus();
        }
      }
    }, { signal });
    this.addEventListener('submit', event => {
      if (event.target.matches('[data-test]')) {
        event.preventDefault();
        this.#test(event.target);
      } else if (event.target.matches('[data-import]')) {
        event.preventDefault();
        this.#import(event.target);
      }
    }, { signal });
  }

  disconnectedCallback() {
    this.#stop?.abort();
  }

  /** Asks for the rows again. When what was used is gone with its row, the focus goes to the row in its place. */
  async refresh(used = null) {
    if (!this.config.rowsUrl) {
      return;
    }
    const place = [...this.querySelectorAll('[data-row]')].indexOf(used?.closest('[data-row]'));
    const params = Object.fromEntries(new URLSearchParams(location.search));
    const { data } = await Craft.sendActionRequest('GET', this.config.rowsUrl, { params });
    this.querySelector('[data-rows]').innerHTML = data.html;
    const count = this.querySelector('[data-missing-count]');
    count.textContent = `(${data.missing.toLocaleString()})`;
    count.hidden = data.missing === 0;
    if (!used?.isConnected) {
      const same = used?.id ? document.getElementById(used.id) : null;
      const rows = [...this.querySelectorAll('[data-row]')];
      const next = rows[Math.min(Math.max(place, 0), rows.length - 1)]?.querySelector('a, button, input');
      (same ?? next ?? this.querySelector('[data-rows] a, input[type="search"]'))?.focus();
    }
  }

  #showSelection() {
    const boxes = [...this.querySelectorAll('[data-select]')];
    const number = boxes.filter(box => box.checked).length;
    const all = this.querySelector('[data-select-all]');
    all.checked = number > 0 && number === boxes.length;
    all.indeterminate = number > 0 && number < boxes.length;
    this.querySelector('[data-bulk]').hidden = number === 0;
    this.querySelector('[data-selected]').textContent = message(this.config.strings.selected, { number });
  }

  async #toggle(input) {
    const row = input.closest('[data-row]');
    row.toggleAttribute('data-off', !input.checked);
    try {
      const { data } = await Craft.sendActionRequest('POST', input.dataset.switch, { data: { ids: [row.dataset.row], enabled: input.checked ? 1 : 0 } });
      this.#say(data.message);
    } catch (error) {
      input.checked = !input.checked;
      row.toggleAttribute('data-off', !input.checked);
      this.#fail(error);
    }
  }

  /** Sends what a button is for: about its own row, or about those that are selected. */
  async #act(button) {
    const { act, values, confirm: question } = button.dataset;
    if (question && !confirm(this.config.strings[question])) {
      return;
    }
    const own = button.closest('[data-row]');
    const ids = own ? [own.dataset.row] : [...this.querySelectorAll('[data-row]:has([data-select]:checked)')].map(row => row.dataset.row);
    button.disabled = true;
    try {
      const { data } = await Craft.sendActionRequest('POST', act, { data: { ids, ...JSON.parse(values ?? '{}') } });
      await this.refresh(button);
      this.#say(data.message);
    } catch (error) {
      this.#fail(error);
    } finally {
      button.disabled = false;
    }
  }

  async #test(form) {
    const answer = form.querySelector('[data-answer]');
    const params = Object.fromEntries(new FormData(form));
    try {
      const { data } = await Craft.sendActionRequest('GET', form.dataset.test, { params });
      const text = document.createElement('p');
      text.className = 'qs-test-text';
      text.dataset.state = data.state;
      text.append(form.querySelector(`[data-icon-for="${data.state}"]`).content.cloneNode(true), data.text);
      const steps = document.createElement('ol');
      steps.className = 'qs-plain';
      steps.append(...data.steps.map(step => {
        const item = document.createElement('li');
        item.append(Object.assign(document.createElement('bdi'), { dir: 'ltr', textContent: step }));
        return item;
      }));
      answer.querySelectorAll(':scope > :not(template)').forEach(old => old.remove());
      answer.append(text, ...(data.steps.length > 1 ? [steps] : []));
    } catch (error) {
      this.#fail(error);
    }
  }

  async #import(form) {
    const button = form.querySelector('[type="submit"]');
    const result = this.querySelector('[data-imported]');
    button.disabled = true;
    try {
      const { data } = await Craft.sendActionRequest('POST', form.dataset.import, { data: new FormData(form) });
      result.innerHTML = data.html;
      result.hidden = false;
      result.focus();
      form.elements.file.value = '';
    } catch (error) {
      this.#fail(error);
    } finally {
      button.disabled = false;
    }
  }

  #say(text) {
    this.querySelector('[data-status]').textContent = text;
    Craft.cp.displayNotice(text);
  }

  #fail(error) {
    console.error(error);
    Craft.cp.displayError(error.response?.data?.message ?? this.config.strings.failed);
  }
}

class QuickSeoRedirect extends HTMLElement {
  #stop = null;
  #timer = null;
  #last = 0;

  connectedCallback() {
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.config = JSON.parse(this.dataset.config);
    this.addEventListener('input', event => {
      if (event.target.closest('[data-rule="target"]')) {
        this.#checkSoon();
      }
    }, { signal });
    this.addEventListener('change', () => this.#update(), { signal });
    this.#update();
  }

  disconnectedCallback() {
    this.#stop?.abort();
    clearTimeout(this.#timer);
  }

  /** A field's value. Craft 6 puts the attributes on its own elements too. */
  #value(name) {
    const field = this.querySelector(`:is(input, select)[data-rule="${name}"], [data-rule="${name}"] :is(input, select)`);
    return field?.value ?? '';
  }

  /** Shows what goes with the chosen kind and match. */
  #update() {
    const status = this.#value('statusCode');
    const match = this.#value('matchType');
    const isGone = this.config.gone.includes(Number(status));
    for (const part of this.querySelectorAll('[data-leads]')) {
      part.hidden = isGone;
    }
    this.querySelector('[data-several]').hidden = match === 'exact';
    for (const help of this.querySelectorAll('[data-for]')) {
      help.hidden = ![status, match].includes(help.dataset.for);
    }
    this.#checkSoon(0);
  }

  #checkSoon(delay = 400) {
    clearTimeout(this.#timer);
    this.#timer = setTimeout(() => this.#check(), delay);
  }

  /** Says what's at the address that visitors are sent to. */
  async #check() {
    const facts = this.querySelector('[data-facts]');
    const target = this.#value('target').trim();
    const turn = ++this.#last;
    let answer = { state: null };
    if (target !== '') {
      try {
        answer = (await Craft.sendActionRequest('GET', this.config.checkUrl, { params: { target, siteId: this.#value('siteId') } })).data;
      } catch (error) {
        console.error(error);
      }
    }
    // An answer that took longer than the next one is out of date.
    if (turn === this.#last) {
      facts.hidden = !answer.state;
      facts.dataset.state = answer.state ?? 'none';
      facts.querySelector('[data-text]').textContent = answer.text ?? '';
    }
  }
}

customElements.get('quick-seo-redirects') ?? customElements.define('quick-seo-redirects', QuickSeoRedirects);
customElements.get('quick-seo-redirect') ?? customElements.define('quick-seo-redirect', QuickSeoRedirect);
