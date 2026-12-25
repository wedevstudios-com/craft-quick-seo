/** Checks an import, shows how far it is and what came of it, and starts it when somebody says so. */

const EVERY = 2000;

class QuickSeoImport extends HTMLElement {
  #stop = null;
  #timer = null;
  #seen = '';
  #isBusy = false;

  connectedCallback() {
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.config = JSON.parse(this.dataset.config);
    this.addEventListener('submit', event => {
      if (event.target.matches('[data-check]')) {
        event.preventDefault();
        this.#act('check', new FormData(event.target), event.target.querySelector('[type="submit"]'));
      }
    }, { signal });
    this.addEventListener('click', event => {
      const start = event.target.closest('[data-import-run]');
      const stop = event.target.closest('[data-import-stop]');
      if (start) {
        this.#act('import', this.#form({ id: start.dataset.importRun }), start);
      } else if (stop) {
        this.#act('stop', this.#form(), stop);
      }
    }, { signal });
    this.#wait();
  }

  disconnectedCallback() {
    this.#stop?.abort();
    clearTimeout(this.#timer);
  }

  #form(values = {}) {
    const form = new FormData();
    for (const [name, value] of Object.entries(values)) {
      form.set(name, value);
    }

    return form;
  }

  async #act(name, data, button) {
    if (this.#isBusy) {
      return;
    }
    // Buttons that wait stay focusable, so the focus isn't lost.
    this.#isBusy = true;
    button.ariaDisabled = 'true';
    data.set('kind', this.config.kind);
    try {
      const { data: state } = await Craft.sendActionRequest('POST', `${this.config.controller}/${name}`, { data });
      this.#show(state);
      // Craft only looks for waiting jobs when a page is opened.
      Craft.cp.runQueue?.();
    } catch (error) {
      if (!this.#stop.signal.aborted) {
        console.error(error);
        Craft.cp.displayError(error.response?.data?.message ?? this.config.strings.failed);
      }
    } finally {
      this.#isBusy = false;
      button.ariaDisabled = null;
      this.#wait();
    }
  }

  #wait() {
    clearTimeout(this.#timer);
    if (this.config.isRunning && this.isConnected) {
      this.#timer = setTimeout(() => this.#look(), EVERY);
    }
  }

  async #look() {
    if (!document.hidden && !this.#isBusy) {
      try {
        const { data } = await Craft.sendActionRequest('GET', `${this.config.controller}/progress`, { params: { kind: this.config.kind }, signal: this.#stop.signal });
        if (!this.#isBusy) {
          this.#show(data);
        }
        // Without a worker of its own, a site runs a job or two each time the browser asks for it.
        const state = `${data.done} ${data.text}`;
        if (data.isRunning && state === this.#seen) {
          Craft.cp.runQueue?.();
        }
        this.#seen = state;
      } catch (error) {
        // The next look may work.
        console.error(error);
      }
    }
    this.#wait();
  }

  #show({ isRunning, done, total, text, html }) {
    const running = this.querySelector('[data-running]');
    const result = this.querySelector('[data-result]');
    const wasRunning = this.config.isRunning;
    const used = this.contains(document.activeElement) ? document.activeElement : null;
    this.config.isRunning = isRunning;
    running.hidden = !isRunning;
    this.querySelector('[data-progress-text]').textContent = text;
    const bar = running.querySelector('progress');
    bar.max = total;
    if (done > 0) {
      bar.value = done;
    } else {
      bar.removeAttribute('value');
    }
    if (!isRunning) {
      result.innerHTML = html;
      this.querySelector('[data-check] [type="submit"]').classList.toggle('submit', !html);
    }
    result.hidden = isRunning || !html;
    // What had the focus can be gone or hidden now. Otherwise it stays where it is, and the end is only announced.
    if (used && (!used.isConnected || used.closest('[hidden]'))) {
      (isRunning ? running.querySelector('[data-import-stop]') : result).focus();
    }
    if (isRunning !== wasRunning) {
      this.querySelector('[data-status]').textContent = text;
    }
  }
}

customElements.get('quick-seo-import') ?? customElements.define('quick-seo-import', QuickSeoImport);
