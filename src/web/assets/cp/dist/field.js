/** The SEO field: tabs, and previews and checks that follow what's typed. */
import { Checks } from './checks.js';
import { setUpSuggest } from './suggest.js';
import { DESCRIPTION_SIZE, TITLE_SIZE, fit, pageTexts } from './text.js';
import { setUpChips, setUpTabs, updateMeter } from './ui.js';

/**
 * Craft 6 replaces a field's markup when a saved draft changes it, also while someone types in it. What a field
 * leaves here is picked up by the one that takes its place.
 */
const left = new Map();
const MOMENT = 3000;

class QuickSeoField extends HTMLElement {
  #stop = null;
  #focused = null;
  #blurred = 0;

  connectedCallback() {
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.config = JSON.parse(this.dataset.config);
    this.analysis = JSON.parse(this.dataset.analysis);
    this.inputs = Object.fromEntries([...this.querySelectorAll('[data-seo]')].map(input => [input.dataset.seo, input]));
    this.titleInput = this.#elementTitle();

    const select = setUpTabs(this, signal);
    this.chips = setUpChips(this.querySelector('[data-chips]'), this.config.strings, signal);
    this.#setUpPreviewSize(signal);
    if (this.dataset.writes) {
      setUpSuggest(this, () => this.#editor()?.getDraftElementId(this.dataset.element) ?? this.dataset.element, signal);
    }
    this.checks ??= new Checks(this, JSON.parse(this.dataset.rules), {
      go: name => {
        select(this.querySelector('[role="tab"]'));
        (this.inputs[name] ?? this.querySelector('[data-typing]:not([hidden]), [data-chips] button')).focus();
      },
      open: image => this.#openImage(image),
    });
    this.#placeScore();
    this.#followDrafts(signal);
    this.addEventListener('focusin', event => { this.#focused = event.target; this.#blurred = 0; }, { signal });
    this.addEventListener('focusout', () => { this.#blurred = performance.now(); }, { signal });

    this.addEventListener('input', () => this.update(), { signal });
    this.addEventListener('change', () => this.update(), { signal });
    this.titleInput?.addEventListener('input', () => this.update(), { signal });
    // Craft adds and removes the chosen image itself, without an event that both versions share.
    const picked = new MutationObserver(() => this.update());
    picked.observe(this.querySelector('[data-image]'), { childList: true, subtree: true });
    signal.addEventListener('abort', () => picked.disconnect());

    this.update();
    this.#pickUp(select);
  }

  disconnectedCallback() {
    this.#stop?.abort();
    this.prepend(this.checks.pill);
    this.#leave();
  }

  /** The place of an input or button among all of them, which is the same in the field that replaces this one. */
  #controls() {
    return [...this.querySelectorAll('button, input, select, textarea, summary')].filter(control => !control.closest('[data-checks], [data-chips] ul, [data-image], [data-suggestions]'));
  }

  #leave() {
    const focused = this.#focused;
    // Browsers differ in whether an input that's removed says that it lost the focus.
    const hadFocus = focused !== null && (this.#blurred === 0 || performance.now() - this.#blurred < 50);
    left.set(this.inputs.title.name, {
      at: performance.now(),
      tab: this.querySelector('[role="tab"][aria-selected="true"]').id,
      size: this.querySelector('[data-serp]').dataset.view,
      isOpen: this.querySelector('.qs-more')?.open ?? false,
      keyword: this.querySelector('[data-typing]').value,
      control: hadFocus ? this.#controls().indexOf(focused) : -1,
      selection: hadFocus && typeof focused.selectionStart === 'number' ? [focused.selectionStart, focused.selectionEnd] : null,
    });
  }

  #pickUp(select) {
    const { name } = this.inputs.title;
    const state = left.get(name);
    left.delete(name);
    if (!state || performance.now() - state.at > MOMENT) {
      return;
    }
    select([...this.querySelectorAll('[role="tab"]')].find(tab => tab.id === state.tab) ?? this.querySelector('[role="tab"]'));
    this.#setPreviewSize(state.size);
    this.querySelector('[data-typing]').value = state.keyword;
    if (state.isOpen) {
      this.querySelector('.qs-more')?.setAttribute('open', '');
    }
    const control = this.#controls()[state.control];
    control?.focus({ preventScroll: true });
    // Craft fills in what was typed since the draft was saved right after this.
    setTimeout(() => {
      this.chips.read();
      if (state.selection && document.activeElement === control) {
        control.setSelectionRange(...state.selection);
      }
      this.update();
    });
  }

  /** Next to the field's name, where there's one. */
  #placeScore() {
    const { pill } = this.checks;
    const field = this.parentElement?.closest('.field, craft-field');
    if (field?.localName === 'craft-field') {
      pill.slot = 'heading-suffix';
      field.append(pill);
      return;
    }
    const heading = field?.querySelector(':scope > .heading');
    const space = heading?.querySelector('.flex-grow');
    if (space) {
      space.after(pill);
    } else {
      heading?.append(pill);
    }
  }

  /**
   * The input with the title of the element this field belongs to: the one whose name has the same start. It's
   * `title` for the element of the page, and longer in slide-outs and nested entries.
   */
  #elementTitle() {
    const start = this.inputs.title.name.replace(/(^|\[)fields\]?\[[^\]]+\]\[title\]$/, '');
    const name = start === '' ? 'title' : `${start}[title]`;

    return (this.closest('form') ?? document).querySelector(`input[name="${CSS.escape(name)}"], textarea[name="${CSS.escape(name)}"]`);
  }

  #setUpPreviewSize(signal) {
    for (const button of this.querySelectorAll('[data-size]')) {
      button.disabled = false;
      button.addEventListener('click', () => this.#setPreviewSize(button.dataset.size), { signal });
    }
  }

  #setPreviewSize(size) {
    for (const button of this.querySelectorAll('[data-size]')) {
      button.setAttribute('aria-pressed', String(button.dataset.size === size));
    }
    this.querySelector('[data-serp]').dataset.view = size;
    this.update();
  }

  /** Craft saves a draft a moment after something changed. The text is read from there. */
  #followDrafts(signal) {
    const { Craft, Garnish } = window;
    if (!Craft?.ElementEditor || !Garnish) {
      return;
    }
    const refresh = event => this.#editor() === event.target && this.refresh();
    Garnish.on(Craft.ElementEditor, 'afterSaveDraft', refresh);
    signal.addEventListener('abort', () => Garnish.off(Craft.ElementEditor, 'afterSaveDraft', refresh));
  }

  #editor() {
    return window.jQuery?.(this.closest('form, [data-element-editor]')).data('elementEditor') ?? null;
  }

  /** Reads the page again as it's saved now. */
  async refresh() {
    const { element, site } = this.dataset;
    this.asking?.abort();
    this.asking = new AbortController();
    const { signal } = this.asking;
    try {
      const { data } = await window.Craft.sendActionRequest('GET', 'quick-seo/analysis/page', {
        params: { elementId: this.#editor()?.getDraftElementId(element) ?? element, siteId: site },
        signal,
      });
      if (!signal.aborted && this.isConnected) {
        this.config = data.config;
        this.analysis = data.analysis;
        this.update();
      }
    } catch (error) {
      // What's shown stays: it was right a moment ago, and Craft says itself when it can't be reached.
      if (!signal.aborted) {
        console.warn('Quick SEO could not check the page again.', error);
      }
    }
  }

  #openImage({ id }) {
    const editor = window.Craft.createElementEditor(this.checks.rules.imageType, { elementId: id, siteId: this.dataset.site });
    editor?.on?.('submit', () => this.refresh());
  }

  update() {
    const { limits, strings } = this.config;
    const typed = Object.fromEntries(Object.entries(this.inputs).map(([name, input]) => [name, input.value.trim()]));
    const texts = pageTexts(this.config, typed, this.titleInput?.value.trim());
    const isPhone = this.querySelector('[data-serp]').dataset.view === 'phone';
    // Phones wrap the title; how many lines they show is up to the styles.
    this.#show('title', isPhone ? texts.title : fit(texts.title, TITLE_SIZE, limits.title));
    this.#show('description', isPhone ? texts.description : fit(texts.description, DESCRIPTION_SIZE, limits.description));
    this.#show('social-title', texts.socialTitle);
    this.#show('social-description', texts.socialDescription);
    updateMeter(this.querySelector('[data-meter="title"]'), texts.title, TITLE_SIZE, limits.title, strings);
    updateMeter(this.querySelector('[data-meter="description"]'), texts.description, DESCRIPTION_SIZE, limits.description, strings);

    for (const [name, text] of Object.entries(texts.defaults)) {
      this.inputs[name].placeholder = text;
    }
    for (const tag of this.querySelectorAll('[data-default-for]')) {
      tag.hidden = this.inputs[tag.dataset.defaultFor].value.trim() !== '';
    }

    const noindex = this.inputs.noindex?.value ?? '';
    this.querySelector('[data-hidden-note]').hidden = !(noindex === '' ? this.dataset.noindex === '1' : noindex === '1');
    this.#showImage();
    const keywords = this.querySelector('[data-list]').value.split(',').map(keyword => keyword.trim()).filter(Boolean);
    this.checks.update({ ...texts, keywords }, this.analysis);
  }

  #show(name, text) {
    this.querySelector(`[data-show="${name}"]`).textContent = text;
  }

  #showImage() {
    const chosen = this.querySelector('[data-image] .element[data-id], [data-image] [data-id][data-type]');
    const url = chosen ? (chosen.dataset.url || chosen.querySelector('img')?.src) : this.config.image;
    const image = this.querySelector('[data-show="image"]');
    if (url && image.getAttribute('src') !== url) {
      image.src = url;
    }
    image.hidden = !url;
    this.querySelector('[data-no-image]').hidden = Boolean(url);
    this.querySelector('[data-default-image]').hidden = Boolean(chosen);
  }
}

customElements.get('quick-seo-field') ?? customElements.define('quick-seo-field', QuickSeoField);
