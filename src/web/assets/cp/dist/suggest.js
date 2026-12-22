/**
 * The “Suggest” buttons in the SEO field: some texts written by AI to choose from. The one that's chosen goes into
 * the input like something that was typed.
 */

/**
 * What was asked for, by input. Craft 6 replaces the field's markup when it saves a draft, which can happen while the
 * texts are being written. They're shown by whatever is there then.
 */
const asked = new Map();
const views = new Map();

/**
 * @param {HTMLElement} root The SEO field
 * @param {() => string|number} elementId The page as it's saved now, which can be a draft
 */
export function setUpSuggest(root, elementId, signal) {
  const strings = JSON.parse(root.dataset.writes);

  for (const button of root.querySelectorAll('[data-suggest]')) {
    const property = button.dataset.suggest;
    const input = root.querySelector(`[data-seo="${property}"]`);
    const box = root.querySelector(`[data-suggestions="${property}"]`);
    const status = box.querySelector('[role="status"]');
    const list = box.querySelector('ul');
    const after = box.querySelector('[data-after]');
    const key = input.name;

    const show = () => {
      const state = asked.get(key);
      const isBusy = state?.isBusy ?? false;
      const options = state?.options ?? [];
      box.toggleAttribute('data-open', state !== undefined);
      status.textContent = state?.message ?? '';
      status.toggleAttribute('data-busy', isBusy);
      list.hidden = options.length === 0;
      after.hidden = isBusy || (options.length === 0 && !state?.hasFailed);
      // They stay focusable while waiting, so the focus isn't lost.
      for (const waiting of [button, after.querySelector('[data-again]')]) {
        waiting.ariaDisabled = isBusy ? 'true' : null;
      }
      list.replaceChildren(...options.map((option, i) => {
        const item = document.createElement('li');
        const text = document.createElement('span');
        text.id = `${input.id}-option-${i}`;
        text.textContent = option.text;
        const use = document.createElement('button');
        use.type = 'button';
        use.className = 'qs-button';
        use.textContent = strings.use;
        use.setAttribute('aria-describedby', text.id);
        use.addEventListener('click', () => choose(option));
        item.append(text, use);
        return item;
      }));
    };

    const ask = async () => {
      if (asked.get(key)?.isBusy) {
        return;
      }
      asked.set(key, { isBusy: true, message: strings.busy });
      show();
      let state;
      try {
        const { data } = await window.Craft.sendActionRequest('POST', 'quick-seo/writer/options', {
          data: { elementId: elementId(), siteId: root.dataset.site, property },
        });
        state = { options: data.options, message: data.message };
      } catch (error) {
        state = { hasFailed: true, message: error.response?.data?.message ?? strings.failed };
      }
      asked.set(key, state);
      views.get(key)?.();
    };

    const choose = option => {
      input.value = option.value;
      asked.set(key, { message: strings.used });
      show();
      input.focus();
      // Craft saves its draft when it sees an input change.
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    };

    button.addEventListener('click', ask, { signal });
    after.querySelector('[data-again]').addEventListener('click', ask, { signal });
    after.querySelector('[data-close]').addEventListener('click', () => {
      asked.delete(key);
      show();
      button.focus();
    }, { signal });
    views.set(key, show);
    show();
  }
}
