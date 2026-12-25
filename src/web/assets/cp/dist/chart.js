import { apart, points, steps, ticks } from './scale.js';

const HEIGHT = 150;
const TOP = 8;
const BOTTOM = 24;
const SVG = 'http://www.w3.org/2000/svg';

/**
 * Draws the numbers of a table as lines, one for each column, and folds the table away behind a button. The days
 * can be walked through with the pointer or the arrow keys. A second column is what the first one is compared with:
 * it's a dashed line, and both have their names at the end.
 */
class QuickSeoChart extends HTMLElement {
  #stop = null;
  #sizes = null;
  #at = null;

  connectedCallback() {
    this.#stop?.abort();
    this.#stop = new AbortController();
    const { signal } = this.#stop;
    this.plot = this.querySelector('[data-plot]');
    this.table = this.querySelector('[data-table]');
    this.names = [...this.table.querySelectorAll('thead th')].slice(1).map(cell => cell.textContent.trim());
    this.rows = [...this.table.querySelectorAll('tbody tr')].map(row => ({
      label: row.querySelector('th').textContent.trim(),
      values: [...row.querySelectorAll('td')].map(cell => Number(cell.dataset.value)),
      texts: [...row.querySelectorAll('td')].map(cell => cell.textContent.trim()),
    }));
    this.plot.hidden = this.rows.length < 2;
    if (this.plot.hidden) {
      return;
    }

    this.#addButton(signal);
    Object.assign(this.plot, { tabIndex: 0, role: 'slider', ariaLabel: this.dataset.label, ariaValueMin: '1', ariaValueMax: String(this.rows.length) });
    this.#describe(this.rows.length - 1);
    this.plot.addEventListener('pointermove', event => this.#show(this.#nearest(event)), { signal });
    this.plot.addEventListener('pointerdown', event => this.#show(this.#nearest(event)), { signal });
    this.plot.addEventListener('pointerleave', () => this.#show(null), { signal });
    this.plot.addEventListener('focus', () => this.plot.matches(':focus-visible') && this.#show(this.#at ?? this.rows.length - 1), { signal });
    this.plot.addEventListener('blur', () => this.#show(null), { signal });
    this.plot.addEventListener('keydown', event => this.#walk(event), { signal });
    this.#sizes = new ResizeObserver(([entry]) => this.#draw(entry.contentRect.width));
    this.#sizes.observe(this.plot);
  }

  disconnectedCallback() {
    this.#stop?.abort();
    this.#sizes?.disconnect();
  }

  #addButton(signal) {
    this.querySelector('[data-toggle]')?.remove();
    const button = document.createElement('button');
    Object.assign(button, { type: 'button', className: 'qs-link', textContent: this.dataset.show, ariaExpanded: 'false' });
    button.dataset.toggle = '';
    button.setAttribute('aria-controls', this.table.id);
    button.addEventListener('click', () => {
      this.table.hidden = !this.table.hidden;
      button.ariaExpanded = String(!this.table.hidden);
      button.textContent = this.table.hidden ? this.dataset.show : this.dataset.hide;
    }, { signal });
    this.table.hidden = true;
    this.table.before(button);
  }

  #draw(width) {
    if (width < 1) {
      return;
    }
    const numbers = new Intl.NumberFormat(document.documentElement.lang || undefined, { notation: 'compact' });
    const axis = steps(Math.max(...this.rows.flatMap(row => row.values)));
    const most = axis.at(-1);
    const left = Math.max(...axis.map(step => numbers.format(step).length)) * 7 + 10;
    const right = this.names.length > 1 ? Math.max(...this.names.map(name => name.length)) * 7 + 16 : 8;
    const inner = width - left - right;
    const svg = make('svg', { width, height: HEIGHT + TOP + BOTTOM, 'aria-hidden': 'true' });
    const area = make('g', { transform: `translate(${left} ${TOP})` });
    svg.append(area);
    for (const step of axis) {
      const y = HEIGHT - (step / most) * HEIGHT;
      area.append(
        make('line', { class: 'qs-chart-grid', x1: 0, x2: inner, y1: y, y2: y }),
        make('text', { x: -8, y: y + 4, 'text-anchor': 'end' }, numbers.format(step)),
      );
    }
    const last = this.rows.length - 1;
    const widest = Math.max(...this.rows.map(row => row.label.length)) * 7 + 24;
    for (const index of ticks(this.rows.length, Math.floor(inner / widest))) {
      const anchor = { 0: 'start', [last]: 'end' }[index] ?? 'middle';
      area.append(make('text', { x: (index / last) * inner, y: HEIGHT + 19, 'text-anchor': anchor }, this.rows[index].label));
    }
    this.lines = this.names.map((_, column) => points(this.rows.map(row => row.values[column]), most, inner, HEIGHT));
    // The first line is the main one, so it's drawn last and lies on top.
    for (const [column, line] of [...this.lines.entries()].reverse()) {
      area.append(make('polyline', { class: 'qs-chart-line', 'data-series': column, points: line.map(({ x, y }) => `${x},${y}`).join(' ') }));
    }
    if (this.lines.length > 1) {
      const heights = apart(this.lines.map(line => line[last].y), 15, HEIGHT);
      this.names.forEach((name, column) => area.append(make('text', { class: 'qs-chart-name', 'data-series': column, x: inner + 9, y: heights[column] + 4 }, name)));
      area.append(make('circle', { class: 'qs-chart-dot', 'data-series': 0, r: 4, cx: inner, cy: this.lines[0][last].y }));
    }
    this.cross = make('line', { class: 'qs-chart-cross', y1: 0, y2: HEIGHT });
    this.dots = this.lines.map((_, column) => make('circle', { class: 'qs-chart-dot', 'data-series': column, r: 4 }));
    area.append(this.cross, ...this.dots.toReversed());
    this.tip = document.createElement('div');
    this.tip.className = 'qs-chart-tip';
    this.left = left;
    this.inner = inner;
    this.right = right;
    this.plot.replaceChildren(svg, this.tip);
    this.#show(document.activeElement === this.plot ? this.#at : null);
  }

  #nearest(event) {
    const x = event.clientX - this.plot.getBoundingClientRect().left - this.left;
    const last = this.rows.length - 1;

    return Math.min(last, Math.max(0, Math.round((x / this.inner) * last)));
  }

  #walk(event) {
    const last = this.rows.length - 1;
    const at = this.#at ?? last;
    const to = {
      ArrowLeft: at - 1, ArrowDown: at - 1, ArrowRight: at + 1, ArrowUp: at + 1, PageDown: at - 7, PageUp: at + 7, Home: 0, End: last,
    }[event.key];
    if (to !== undefined) {
      event.preventDefault();
      this.#show(Math.min(last, Math.max(0, to)));
    } else if (event.key === 'Escape' && !this.tip.hidden) {
      event.stopPropagation();
      this.#show(null);
    }
  }

  #describe(index) {
    const { label, texts } = this.rows[index];
    this.plot.ariaValueNow = String(index + 1);
    this.plot.ariaValueText = `${label}: ${texts.map((text, i) => `${text} ${this.names[i]}`).join(', ')}`;
  }

  /** Points at a day, or at none. */
  #show(index) {
    if (!this.tip) {
      return;
    }
    for (const part of [this.cross, ...this.dots]) {
      part.toggleAttribute('hidden', index === null);
    }
    this.tip.hidden = index === null;
    if (index === null) {
      return;
    }
    this.#at = index;
    this.#describe(index);
    const { x } = this.lines[0][index];
    this.cross.setAttribute('x1', x);
    this.cross.setAttribute('x2', x);
    this.dots.forEach((dot, column) => {
      dot.setAttribute('cx', x);
      dot.setAttribute('cy', this.lines[column][index].y);
    });
    const { label, texts } = this.rows[index];
    this.tip.replaceChildren(line('span', label), ...texts.map((text, column) => {
      const row = line('span', '');
      row.append(line('strong', text), ` ${this.names[column]}`);
      row.dataset.series = column;

      return row;
    }));
    const isRight = x > this.inner / 2;
    // Time runs from left to right in every language here, so these are sides and not start and end.
    this.tip.style.left = isRight ? 'auto' : `${this.left + x + 10}px`;
    this.tip.style.right = isRight ? `${this.inner - x + this.right + 10}px` : 'auto';
  }
}

function make(name, attributes, text = null) {
  const element = document.createElementNS(SVG, name);
  for (const [key, value] of Object.entries(attributes)) {
    element.setAttribute(key, value);
  }
  if (text !== null) {
    element.textContent = text;
  }

  return element;
}

function line(name, text) {
  const element = document.createElement(name);
  element.textContent = text;

  return element;
}

customElements.define('quick-seo-chart', QuickSeoChart);
