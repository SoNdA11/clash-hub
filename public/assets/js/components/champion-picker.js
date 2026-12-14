import { h, clear, icon } from '../core/dom.js';
import { champions } from '../core/champions.js';
import { modal } from '../core/ui.js';

const ROLES_TAGS = ['Assassin', 'Fighter', 'Mage', 'Marksman', 'Support', 'Tank'];

/** Modal grid of champion portraits with search + class filter. Calls onPick(champion|null). */
/**
 * @param featured  optional [{ champion_id, label }] shown first (e.g. the player's pool for this lane)
 */
export function championPicker({ title = 'Choose a champion', onPick, allowClear = false, exclude = [], featured = [], featuredTitle = 'Suggested' }) {
  let tag = '';
  const grid = h('div', { class: 'champ-grid', role: 'listbox' });
  const search = h('input', { class: 'input', type: 'search', placeholder: 'Search champions…', 'aria-label': 'Search champions' });
  const tagSel = h('select', { class: 'input', style: { maxWidth: '160px' }, 'aria-label': 'Class',
    onChange: (e) => { tag = e.target.value; render(); } },
  h('option', { value: '' }, 'All classes'), ROLES_TAGS.map((t) => h('option', { value: t }, t)));
  const excluded = new Set(exclude.map(Number));

  let close;
  function render() {
    const list = champions.search(search.value).filter((c) => (!tag || c.tags.includes(tag)) && !excluded.has(c.id));
    clear(grid);
    if (!champions.all().length) {
      grid.append(h('div', { class: 'empty', style: { gridColumn: '1/-1' } }, 'Champion list not loaded yet. An admin must sync champions in Settings.'));
      return;
    }
    const feat = !search.value && !tag ? featured.map((f) => ({ c: champions.byId(f.champion_id), label: f.label })).filter((f) => f.c && !excluded.has(f.c.id)) : [];
    if (feat.length) {
      grid.append(h('div', { class: 'tier-label', style: { gridColumn: '1/-1', margin: 0 } }, featuredTitle));
      for (const { c, label } of feat) grid.append(tile(c, label));
      grid.append(h('div', { class: 'tier-label', style: { gridColumn: '1/-1', margin: '6px 0 0' } }, 'All champions'));
    }
    if (!list.length) grid.append(h('div', { class: 'empty', style: { gridColumn: '1/-1' } }, 'No champion found.'));
    for (const c of list) grid.append(tile(c));
  }
  function tile(c, label) {
    return h('button', { class: 'champ-tile', type: 'button', title: c.name, role: 'option', onClick: () => { close(); onPick(c); } },
      h('img', { src: champions.portrait(c), alt: '', loading: 'lazy', width: 56, height: 56 }), h('span', null, c.name),
      label ? h('span', { class: 'stars' }, label) : null);
  }
  search.addEventListener('input', render);
  search.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); grid.querySelector('.champ-tile')?.click(); }
  });

  const m = modal(title, (c) => {
    close = c;
    return [
      h('div', { class: 'champ-search' }, search, tagSel,
        allowClear ? h('button', { class: 'btn', type: 'button', onClick: () => { close(); onPick(null); } }, icon('close'), 'None') : null),
      grid,
    ];
  }, { wide: true });
  champions.load().then(render);
  search.focus();
  return m;
}

/** Champion portrait <img> (or a dashed placeholder). */
export function portrait(championId, size = '') {
  const c = championId ? champions.byId(championId) : null;
  const cls = 'portrait' + (size ? ` portrait-${size}` : '');
  if (!c) return h('span', { class: cls + ' portrait-empty', 'aria-hidden': 'true' }, '?');
  return h('img', { class: cls, src: champions.portrait(c), alt: c.name, title: c.name, loading: 'lazy' });
}
