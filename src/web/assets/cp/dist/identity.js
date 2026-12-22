/** The site identity screen: shows the parts that fit the kind of owner. */
class QuickSeoIdentity extends HTMLElement {
  #stop = null;

  connectedCallback() {
    this.#stop = new AbortController();
    this.addEventListener('change', event => {
      if (event.target.matches('[data-owner-type]')) {
        for (const part of this.querySelectorAll('[data-for]')) {
          part.hidden = !part.dataset.for.split(' ').includes(event.target.value);
        }
      }
    }, { signal: this.#stop.signal });
  }

  disconnectedCallback() {
    this.#stop?.abort();
  }
}

customElements.get('quick-seo-identity') ?? customElements.define('quick-seo-identity', QuickSeoIdentity);
