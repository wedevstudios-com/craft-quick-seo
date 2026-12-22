/** What was loaded, by page. The form can be rebuilt after a draft is saved, and shouldn't ask again. */
const known = new Map();

/**
 * How a page does in Google, in the SEO field. It's loaded when somebody scrolls there, so that opening an entry
 * doesn't wait for it.
 */
class QuickSeoGoogle extends HTMLElement {
  #stop = null;

  connectedCallback() {
    this.#stop?.abort();
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.key = `${this.dataset.element}:${this.dataset.site}`;
    this.answer = this.querySelector('[data-answer]');
    this.status = this.querySelector('[role="status"]');
    this.button = this.querySelector('button');
    this.button.addEventListener('click', () => this.#load('POST', 'inspect', signal), { signal });
    if (known.has(this.key)) {
      this.#show(known.get(this.key));

      return;
    }
    const seen = new IntersectionObserver(([entry]) => {
      if (entry.isIntersecting) {
        seen.disconnect();
        this.#load('GET', 'page', signal);
      }
    }, { rootMargin: '200px' });
    seen.observe(this);
    signal.addEventListener('abort', () => seen.disconnect());
  }

  disconnectedCallback() {
    this.#stop?.abort();
  }

  async #load(method, action, signal) {
    // It stays focusable, so the focus isn't lost while waiting.
    if (this.button.ariaDisabled === 'true') {
      return;
    }
    this.button.ariaDisabled = 'true';
    this.status.textContent = action === 'inspect' ? this.dataset.asking : '';
    const values = { elementId: this.dataset.element, siteId: this.dataset.site };
    try {
      const { data } = await window.Craft.sendActionRequest(method, `quick-seo/search-console/${action}`, method === 'GET' ? { params: values, signal } : { data: values, signal });
      known.set(this.key, data.html);
      this.#show(data.html);
      this.status.textContent = action === 'inspect' ? this.dataset.done : '';
    } catch (error) {
      if (!signal.aborted) {
        this.status.textContent = this.dataset.failed;
        this.button.hidden = false;
      }
    } finally {
      this.button.ariaDisabled = null;
    }
  }

  #show(html) {
    this.answer.innerHTML = html;
    this.button.hidden = false;
  }
}

customElements.get('quick-seo-google') ?? customElements.define('quick-seo-google', QuickSeoGoogle);
