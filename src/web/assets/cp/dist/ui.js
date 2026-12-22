/** Pieces the plugin's screens share: tabs, length meters and keyword chips. */
import { measure, message } from './text.js';

/**
 * Tabs whose panels are all in the page. Arrow keys move between them, as in any set of tabs.
 */
export function setUpTabs(root, signal) {
  const list = root.querySelector('[role="tablist"]');
  const tabs = [...list.querySelectorAll('[role="tab"]')];
  const panels = [...root.querySelectorAll('[role="tabpanel"]')];

  const select = (tab, focus = false) => {
    for (const [i, other] of tabs.entries()) {
      const isSelected = other === tab;
      // Craft disables every button in forms that can't be edited, but reading them takes the tabs.
      other.disabled = false;
      other.setAttribute('aria-selected', String(isSelected));
      other.tabIndex = isSelected ? 0 : -1;
      if (isSelected) {
        panels[i].removeAttribute('hidden');
      } else {
        panels[i].setAttribute('hidden', 'until-found');
      }
    }
    if (focus) {
      tab.focus();
    }
    // Scrolls the row of tabs, not the page.
    if (list.scrollWidth > list.clientWidth) {
      list.scrollTo({ left: tab.offsetLeft - (list.clientWidth - tab.offsetWidth) / 2 });
    }
  };

  list.addEventListener('click', event => {
    const tab = event.target.closest('[role="tab"]');
    if (tab) {
      select(tab);
    }
  }, { signal });
  list.addEventListener('keydown', event => {
    const isRtl = getComputedStyle(list).direction === 'rtl';
    const at = tabs.indexOf(event.target.closest('[role="tab"]'));
    const to = {
      ArrowRight: at + (isRtl ? -1 : 1),
      ArrowLeft: at + (isRtl ? 1 : -1),
      Home: 0,
      End: tabs.length - 1,
    }[event.key];
    if (at !== -1 && to !== undefined && !event.altKey && !event.ctrlKey && !event.metaKey) {
      event.preventDefault();
      select(tabs[(to + tabs.length) % tabs.length], true);
    }
  }, { signal });
  for (const [i, panel] of panels.entries()) {
    // The browser's “find in page” found something in a hidden panel.
    panel.addEventListener('beforematch', () => select(tabs[i]), { signal });
    // A required or invalid input in a hidden panel couldn't be focused otherwise.
    panel.addEventListener('invalid', () => select(tabs[i]), { signal, capture: true });
  }
  select(tabs.find(tab => tab.getAttribute('aria-selected') === 'true') ?? tabs[0]);

  return select;
}

/**
 * Shows how much of the room in search results a text takes.
 *
 * @param {Element} meter What the `meter` macro printed
 */
export function updateMeter(meter, text, size, limit, strings) {
  const width = measure(text, size);
  const state = text === '' ? 'none' : (width > limit ? 'warn' : 'good');
  meter.dataset.state = state;
  meter.style.setProperty('--qs-used', `${Math.min(100, width / limit * 100)}%`);
  meter.querySelector('[data-text]').textContent = state === 'none'
    ? strings.empty
    : `${message(strings.width, { width, limit })} ${state === 'warn' ? strings.long : strings.fits}`;
}

/**
 * Turns an input with a list, separated by commas, into removable chips. The input stays what's submitted.
 */
export function setUpChips(root, strings, signal) {
  const input = root.querySelector('[data-list]');
  const typing = root.querySelector('[data-typing]');
  const list = root.querySelector('ul');
  const max = Number(root.dataset.max);
  const isDisabled = input.disabled;
  const parse = () => input.value.split(',').map(item => item.trim()).filter(Boolean);
  let items = parse();

  const draw = () => {
    list.replaceChildren(...items.map((item, i) => {
      const chip = document.createElement('li');
      chip.append(item);
      if (!isDisabled) {
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.setAttribute('aria-label', message(strings.removeKeyword, { keyword: item }));
        remove.append(root.querySelector('template').content.cloneNode(true));
        remove.addEventListener('click', () => {
          save(items.filter((_, other) => other !== i));
          (list.querySelectorAll('button')[Math.min(i, items.length - 1)] ?? typing).focus();
        });
        chip.append(remove);
      }
      return chip;
    }));
    list.hidden = items.length === 0;
    typing.hidden = isDisabled || items.length >= max;
  };
  const save = next => {
    items = next;
    input.value = items.join(', ');
    // Craft saves its draft when it sees an input change.
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
    draw();
  };
  const add = () => {
    const known = new Set(items.map(item => item.toLowerCase()));
    const added = typing.value.split(',').map(item => item.trim()).filter(item => item && !known.has(item.toLowerCase()));
    typing.value = '';
    if (added.length > 0) {
      save([...items, ...added].slice(0, max));
      if (typing.hidden) {
        list.querySelector('li:last-child button').focus();
      }
    }
  };

  typing.addEventListener('keydown', event => {
    if ((event.key === 'Enter' || event.key === ',') && !event.isComposing) {
      // Enter would submit the whole form.
      event.preventDefault();
      add();
    } else if (event.key === 'Backspace' && typing.value === '' && items.length > 0) {
      save(items.slice(0, -1));
    }
  }, { signal });
  // Only when someone goes elsewhere, not when Craft takes the input off the page to put a new one there.
  typing.addEventListener('blur', () => setTimeout(() => typing.isConnected && add()), { signal });
  root.addEventListener('click', event => event.target === root && typing.focus(), { signal });
  draw();

  return {
    /** Shows what the input has now, after something else than this changed it. */
    read() {
      if (parse().join() !== items.join()) {
        items = parse();
        draw();
      }
    },
  };
}
