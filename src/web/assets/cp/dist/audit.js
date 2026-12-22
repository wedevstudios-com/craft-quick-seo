/** The audit's screens: starts an audit, shows how far it is, and loads findings when somebody opens their kind. */

const EVERY = 3000;

/** Buttons that wait for an answer stay focusable, so the focus isn't lost. */
const isWaiting = button => button.ariaDisabled === 'true';
const setWaiting = (button, waits) => {
  button.ariaDisabled = waits ? 'true' : null;
};

// “Check now” is in the page's header, outside the element.
document.addEventListener('click', event => {
  const button = event.target.closest?.('[data-audit-act]');
  if (button && !isWaiting(button)) {
    document.querySelector('quick-seo-audit')?.act(button);
  }
});

class QuickSeoAudit extends HTMLElement {
  #stop = null;
  #timer = null;
  #seen = '';

  connectedCallback() {
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.config = JSON.parse(this.dataset.config);
    this.addEventListener('click', event => {
      const ignore = event.target.closest('[data-ignore]');
      const more = event.target.closest('[data-more]');
      if ((ignore ?? more) && isWaiting(ignore ?? more)) {
        return;
      }
      if (ignore) {
        this.#ignore(ignore);
      } else if (more) {
        this.#showMore(more);
      }
    }, { signal });
    this.addEventListener('change', event => {
      if (event.target.closest('[data-filter]')) {
        this.#filter(event.target.value);
      }
    }, { signal });
    // It doesn't bubble.
    this.addEventListener('toggle', event => {
      const kind = event.target.closest('[data-kind]');
      if (kind?.open && !kind.querySelector('[data-row]')) {
        this.#load(kind);
      }
    }, { signal, capture: true });
    if (this.config.isRunning || this.config.isMeasuring) {
      this.#wait();
    }
  }

  disconnectedCallback() {
    this.#stop?.abort();
    clearTimeout(this.#timer);
  }

  /** What a button in the header is for. */
  async act(button) {
    const action = button.dataset.auditAct;
    setWaiting(button, true);
    try {
      const { data } = await Craft.sendActionRequest('POST', action, { data: { site: button.dataset.site } });
      this.#say(data.message);
      if (action.endsWith('/measure')) {
        this.config.isMeasuring = true;
        this.#wait();
      } else {
        this.config.isRunning = action.endsWith('/run');
        this.#showRunning({ isRunning: this.config.isRunning });
        this.#wait();
      }
      // Craft only looks for waiting jobs when a page is opened.
      Craft.cp.runQueue?.();
    } catch (error) {
      this.#fail(error);
    } finally {
      setWaiting(button, action.endsWith('/measure') && this.config.isMeasuring);
    }
  }

  #wait() {
    clearTimeout(this.#timer);
    if (this.config.isRunning || this.config.isMeasuring) {
      this.#timer = setTimeout(() => this.#look(), EVERY);
    }
  }

  async #look() {
    if (!document.hidden) {
      try {
        const { data } = await Craft.sendActionRequest('GET', 'quick-seo/audit/progress', { params: { site: this.config.site }, signal: this.#stop.signal });
        const isDone = this.config.isRunning && !data.isRunning;
        const isMeasured = this.config.isMeasuring && !data.isMeasuring;
        this.config.isRunning &&= data.isRunning;
        if (isMeasured) {
          this.config.isMeasuring = false;
          document.querySelectorAll('[data-audit-act$="/measure"]').forEach(button => setWaiting(button, false));
        }
        this.#showRunning(data);
        // Without a worker of its own, a site runs a job or two each time the browser asks for it.
        const state = `${data.done} ${data.text}`;
        if ((data.isRunning || data.isMeasuring) && state === this.#seen) {
          Craft.cp.runQueue?.();
        }
        this.#seen = state;
        if (isDone || isMeasured) {
          await this.#showResults(isDone);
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

  #showRunning({ isRunning, done, total, text }) {
    const box = this.querySelector('[data-running]');
    if (!box) {
      return;
    }
    const bar = box.querySelector('progress');
    box.hidden = !isRunning;
    box.querySelector('[data-progress-text]').textContent = text ?? '';
    if (total > 0) {
      bar.max = total;
      bar.value = done;
    } else {
      bar.removeAttribute('value');
    }
    const focused = document.activeElement;
    for (const button of document.querySelectorAll('[data-audit-act$="/run"], [data-audit-act$="/stop"]')) {
      button.hidden = button.dataset.auditAct.endsWith('/run') === Boolean(isRunning);
    }
    // One button takes the other's place, so it takes the focus too.
    if (focused?.matches('[data-audit-act][hidden]')) {
      document.querySelector('[data-audit-act]:not([hidden])')?.focus();
    }
  }

  /** The list of findings is replaced. Other tabs say that there's something new, as somebody may be reading. */
  async #showResults(isAudit) {
    const findings = this.querySelector('[data-findings]');
    if (findings && !this.config.hasAudit) {
      // The first results come with a filter and a button to export them.
      location.reload();

      return;
    }
    if (findings) {
      await this.#refresh();
    } else {
      this.querySelector('[data-done]').hidden = false;
    }
    this.querySelector('[data-status]').textContent = isAudit ? this.config.strings.done : this.config.strings.measured;
  }

  async #ignore(button) {
    const row = button.closest('[data-row]');
    setWaiting(button, true);
    try {
      const { data } = await Craft.sendActionRequest('POST', 'quick-seo/audit/ignore', { data: { id: row.dataset.row, ignored: Number(button.dataset.ignore), site: this.config.site } });
      await this.#refresh(button);
      this.#say(data.message);
    } catch (error) {
      setWaiting(button, false);
      this.#fail(error);
    }
  }

  #filter(source) {
    const url = new URL(location);
    if (source) {
      url.searchParams.set('source', source);
    } else {
      url.searchParams.delete('source');
    }
    history.replaceState(history.state, '', url);
    this.#refresh().catch(error => this.#fail(error));
  }

  async #showMore(button) {
    const kind = button.closest('[data-kind]');
    const number = kind.querySelectorAll('[data-row]').length;
    setWaiting(button, true);
    try {
      await this.#load(kind, Number(button.dataset.more));
      kind.querySelectorAll('[data-row]')[number]?.querySelector('a, button')?.focus();
    } catch (error) {
      setWaiting(button, false);
      this.#fail(error);
    }
  }

  /** Gets the rows of one kind. */
  async #load(kind, limit = null) {
    const name = kind.dataset.kind;
    try {
      const found = await this.#ask([name], limit ? { [name]: limit } : {});
      const rows = found.querySelector(`[data-kind="${name}"] [data-kind-rows]`);
      if (rows) {
        kind.querySelector('[data-kind-rows]').replaceChildren(...rows.childNodes);
      } else {
        await this.#refresh();
      }
    } catch (error) {
      if (limit) {
        throw error;
      }
      kind.open = false;
      this.#fail(error);
    }
  }

  /** Asks for everything again, with the same kinds open. The focus stays where it was, or goes to the row in its place. */
  async #refresh(used = null) {
    const box = this.querySelector('[data-findings]');
    const open = [...box.querySelectorAll('[data-kind][open]')];
    const limits = Object.fromEntries(open.map(kind => [kind.dataset.kind, kind.querySelectorAll('[data-row]').length]));
    const focused = box.contains(document.activeElement) ? document.activeElement : used;
    const id = focused?.id;
    const kind = focused?.closest('[data-kind]')?.dataset.kind;
    const place = [...(focused?.closest('[data-kind]')?.querySelectorAll('[data-row]') ?? [])].indexOf(focused?.closest('[data-row]'));
    const found = await this.#ask(open.map(item => item.dataset.kind), limits);
    for (const part of box.querySelectorAll('[data-part]')) {
      part.replaceChildren(...found.querySelector(`[data-part="${part.dataset.part}"]`).childNodes);
    }
    if (!focused || focused.isConnected) {
      return;
    }
    const same = id ? document.getElementById(id) : null;
    const group = kind ? box.querySelector(`[data-kind="${kind}"]`) : null;
    const rows = [...(group?.querySelectorAll('[data-row]') ?? [])];
    const row = rows[Math.min(Math.max(place, 0), rows.length - 1)];
    const next = row?.querySelector('[data-ignore]') ?? row?.querySelector('a');
    (same ?? next ?? group?.querySelector('summary') ?? box.querySelector('summary') ?? box.querySelector('a'))?.focus();
  }

  async #ask(open, limits) {
    const search = new URLSearchParams(location.search);
    const params = { site: this.config.site, source: search.get('source') ?? '', ignored: search.get('ignored') ?? '', open, limits };
    // As a form's data, so PHP reads the lists.
    const { data } = await Craft.sendActionRequest('POST', 'quick-seo/audit/findings', { data: params, signal: this.#stop.signal });
    const found = document.createElement('template');
    found.innerHTML = data.html;

    return found.content;
  }

  #say(text) {
    this.querySelector('[data-status]').textContent = text;
    Craft.cp.displayNotice(text);
  }

  #fail(error) {
    if (this.#stop.signal.aborted) {
      return;
    }
    console.error(error);
    Craft.cp.displayError(error.response?.data?.message ?? this.config.strings.failed);
  }
}

customElements.get('quick-seo-audit') ?? customElements.define('quick-seo-audit', QuickSeoAudit);
