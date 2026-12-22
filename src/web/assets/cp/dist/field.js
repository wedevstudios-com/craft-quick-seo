/** The SEO field: tabs, and previews that follow what's typed. */
import { DESCRIPTION_FONT, TITLE_FONT, fit, render } from './text.js';
import { setUpChips, setUpTabs, updateMeter } from './ui.js';

class QuickSeoField extends HTMLElement {
  #stop = null;

  connectedCallback() {
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.config = JSON.parse(this.dataset.config);
    this.inputs = Object.fromEntries([...this.querySelectorAll('[data-seo]')].map(input => [input.dataset.seo, input]));
    this.titleInput = this.#elementTitle();

    setUpTabs(this, signal);
    setUpChips(this.querySelector('[data-chips]'), this.config.strings, signal);
    this.#setUpPreviewSize(signal);

    this.addEventListener('input', () => this.update(), { signal });
    this.addEventListener('change', () => this.update(), { signal });
    this.titleInput?.addEventListener('input', () => this.update(), { signal });
    // Craft adds and removes the chosen image itself, without an event that both versions share.
    const picked = new MutationObserver(() => this.update());
    picked.observe(this.querySelector('[data-image]'), { childList: true, subtree: true });
    signal.addEventListener('abort', () => picked.disconnect());

    this.update();
  }

  disconnectedCallback() {
    this.#stop?.abort();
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
    const buttons = [...this.querySelectorAll('[data-size]')];
    for (const button of buttons) {
      button.disabled = false;
      button.addEventListener('click', () => {
        for (const other of buttons) {
          other.setAttribute('aria-pressed', String(other === button));
        }
        this.querySelector('[data-serp]').dataset.view = button.dataset.size;
        this.update();
      }, { signal });
    }
  }

  /** What the page will say, from what's typed and what it inherits. */
  texts() {
    const { values, templates, contentDescription } = this.config;
    const typed = name => this.inputs[name]?.value.trim() ?? '';
    const known = { ...values, title: this.titleInput?.value.trim() ?? values.title };
    const text = template => render(template, known);

    const defaultTitle = text(templates.title) || known['site.name'];
    const defaultDescription = text(templates.description) || contentDescription;
    const title = text(typed('title')) || defaultTitle;
    const description = text(typed('description')) || defaultDescription;
    const defaultSocialTitle = text(templates.socialTitle) || (typed('title') !== '' ? title : known.title);
    const defaultSocialDescription = text(templates.socialDescription) || description;

    return {
      title,
      description,
      socialTitle: text(typed('socialTitle')) || defaultSocialTitle,
      socialDescription: text(typed('socialDescription')) || defaultSocialDescription,
      defaults: {
        title: defaultTitle,
        description: defaultDescription,
        socialTitle: defaultSocialTitle,
        socialDescription: defaultSocialDescription,
        breadcrumbTitle: known.title,
      },
    };
  }

  update() {
    const { limits, strings } = this.config;
    const texts = this.texts();
    const isPhone = this.querySelector('[data-serp]').dataset.view === 'phone';
    // Phones wrap the title; how many lines they show is up to the styles.
    this.#show('title', isPhone ? texts.title : fit(texts.title, TITLE_FONT, limits.title));
    this.#show('description', isPhone ? texts.description : fit(texts.description, DESCRIPTION_FONT, limits.description));
    this.#show('social-title', texts.socialTitle);
    this.#show('social-description', texts.socialDescription);
    updateMeter(this.querySelector('[data-meter="title"]'), texts.title, TITLE_FONT, limits.title, strings);
    updateMeter(this.querySelector('[data-meter="description"]'), texts.description, DESCRIPTION_FONT, limits.description, strings);

    for (const [name, text] of Object.entries(texts.defaults)) {
      this.inputs[name].placeholder = text;
    }
    for (const tag of this.querySelectorAll('[data-default-for]')) {
      tag.hidden = this.inputs[tag.dataset.defaultFor].value.trim() !== '';
    }

    const noindex = this.inputs.noindex?.value ?? '';
    this.querySelector('[data-hidden-note]').hidden = !(noindex === '' ? this.dataset.noindex === '1' : noindex === '1');
    this.#showImage();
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
