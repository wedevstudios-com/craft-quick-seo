/** The defaults screens: buttons for placeholders, a live example, and the fields of the chosen type. */
import { DESCRIPTION_SIZE, TITLE_SIZE, fit, render } from './text.js';
import { updateMeter } from './ui.js';

class QuickSeoDefaults extends HTMLElement {
  #stop = null;

  connectedCallback() {
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.example = JSON.parse(this.dataset.config);
    this.inherited = JSON.parse(this.dataset.inherited);
    this.inputs = Object.fromEntries([...this.querySelectorAll('[data-seo]')].map(input => [input.dataset.seo, input]));

    this.addEventListener('input', () => this.update(), { signal });
    this.addEventListener('click', event => this.#insert(event.target.closest('[data-insert]')), { signal });
    this.addEventListener('change', event => {
      if (event.target.matches('[data-example]')) {
        this.#showExample(...event.target.value.split(':'));
      } else if (event.target.closest('[data-source]')) {
        this.#sourceChanged(event.target);
      } else if (event.target.matches('[data-schema-type]')) {
        this.#showMapping(event.target.value);
      }
    }, { signal });
    // An open menu closes when something else is clicked, or with Escape.
    document.addEventListener('click', event => {
      for (const menu of this.querySelectorAll('.qs-menu[open]')) {
        menu.open = menu.contains(event.target) && !event.target.closest('[data-insert]');
      }
    }, { signal });
    this.addEventListener('keydown', event => {
      const menu = event.target.closest('.qs-menu[open]');
      if (event.key === 'Escape' && menu) {
        event.stopPropagation();
        menu.open = false;
        menu.querySelector('summary').focus();
      }
    }, { signal });

    this.update();
  }

  disconnectedCallback() {
    this.#stop?.abort();
  }

  #insert(button) {
    if (!button) {
      return;
    }
    const input = button.closest('[data-insert-group]').querySelector('[data-seo]');
    // An empty input means the default, so that's what someone adds to.
    if (input.value === '' && this.inherited[input.dataset.seo]) {
      input.value = this.inherited[input.dataset.seo];
      input.setSelectionRange(input.value.length, input.value.length);
    }
    const before = input.value.slice(0, input.selectionStart);
    const space = before !== '' && !/[\s(]$/.test(before) ? ' ' : '';
    input.focus();
    input.setRangeText(`${space}{${button.dataset.insert}}`, input.selectionStart, input.selectionEnd, 'end');
    input.dispatchEvent(new Event('input', { bubbles: true }));
  }

  async #showExample(elementId, siteId) {
    const url = new URL(this.dataset.exampleUrl, location.href);
    url.searchParams.set('elementId', elementId);
    url.searchParams.set('siteId', siteId);
    this.example = await this.#get(url) ?? this.example;
    this.update();
  }

  async #showMapping(type) {
    const url = new URL(this.dataset.mappingUrl, location.href);
    url.searchParams.set('type', type);
    const answer = await this.#get(url);
    if (answer) {
      this.querySelector('[data-mapping]').innerHTML = answer.html;
    }
  }

  async #get(url) {
    const response = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    if (!response.ok) {
      Craft.cp.displayError();
      return null;
    }
    return response.json();
  }

  #sourceChanged(input) {
    const row = input.closest('[data-source]');
    const text = row.querySelector('[data-fixed-text]');
    if (input.matches('select')) {
      row.querySelector('[data-suggested]')?.remove();
      text.hidden = input.value !== 'text';
      if (!text.hidden) {
        text.querySelector('input').focus();
      }
    }
  }

  update() {
    if (!this.example) {
      return;
    }
    const { values, contentDescription, limits, strings, isWritten } = this.example;
    const separator = this.inputs.separator?.value.trim();
    const known = separator ? { ...values, separator } : values;
    const text = name => render(this.inputs[name].value.trim() || this.inherited[name], known);
    const title = text('title') || values['site.name'];
    const description = text('description') || contentDescription;

    Object.assign(this.querySelector('[data-serp]'), this.example.language);
    this.#show('place', this.example.place);
    this.#show('title', fit(title, TITLE_SIZE, limits.title));
    this.#show('description', fit(description, DESCRIPTION_SIZE, limits.description));
    updateMeter(this.querySelector('[data-meter="title"]'), title, TITLE_SIZE, limits.title, strings);
    updateMeter(this.querySelector('[data-meter="description"]'), description, DESCRIPTION_SIZE, limits.description, strings);
    this.querySelector('[data-written-note]').hidden = !isWritten.title && !isWritten.description;
  }

  #show(name, text) {
    this.querySelector(`[data-show="${name}"]`).textContent = text;
  }
}

customElements.get('quick-seo-defaults') ?? customElements.define('quick-seo-defaults', QuickSeoDefaults);
