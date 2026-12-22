/** What was loaded, by address and page. The form can be rebuilt after a draft is saved, and shouldn't ask again. */
const known = new Map();

/**
 * A part of the SEO field that's loaded when somebody gets to it, so that opening an entry doesn't wait for it.
 * `data-load` is the action that has it. With a button, `data-ask` is the action that finds out more.
 */
class QuickSeoLater extends HTMLElement {
  #stop = null;
  #isBusy = false;

  connectedCallback() {
    this.#stop?.abort();
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.key = `${this.dataset.load}:${this.dataset.element}:${this.dataset.site}`;
    this.answer = this.querySelector('[data-answer]');
    this.status = this.querySelector('[role="status"]');
    this.button = this.querySelector('[data-ask-now]');
    this.button?.addEventListener('click', () => this.#load('POST', this.dataset.ask, signal), { signal });
    this.#isBusy = false;
    if (known.has(this.key)) {
      this.#show(known.get(this.key));

      return;
    }
    const seen = new IntersectionObserver(([entry]) => {
      if (entry.isIntersecting) {
        seen.disconnect();
        this.#load('GET', this.dataset.load, signal);
      }
    }, { rootMargin: '200px' });
    seen.observe(this);
    signal.addEventListener('abort', () => seen.disconnect());
  }

  disconnectedCallback() {
    this.#stop?.abort();
  }

  async #load(method, action, signal) {
    if (this.#isBusy) {
      return;
    }
    const isAsking = method === 'POST';
    this.#setBusy(true);
    this.status.textContent = isAsking ? this.dataset.asking : '';
    const values = { elementId: this.dataset.element, siteId: this.dataset.site };
    try {
      const { data } = await window.Craft.sendActionRequest(method, action, isAsking ? { data: values, signal } : { params: values, signal });
      known.set(this.key, data.html);
      this.#show(data.html);
      this.status.textContent = isAsking ? this.dataset.done : '';
    } catch (error) {
      if (!signal.aborted) {
        this.status.textContent = this.dataset.failed;
        this.answer.hidden = this.answer.querySelector('[data-loading]') !== null;
        this.#showButton();
      }
    } finally {
      this.#setBusy(false);
    }
  }

  /** The button stays focusable, so the focus isn't lost while waiting. */
  #setBusy(isBusy) {
    this.#isBusy = isBusy;
    if (this.button) {
      this.button.ariaDisabled = isBusy ? 'true' : null;
    }
  }

  #show(html) {
    this.answer.innerHTML = html;
    this.answer.hidden = false;
    this.#showButton();
  }

  #showButton() {
    if (this.button) {
      this.button.hidden = false;
    }
  }
}

customElements.get('quick-seo-later') ?? customElements.define('quick-seo-later', QuickSeoLater);
