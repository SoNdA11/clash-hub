import { h } from '../core/dom.js';
import { modal } from '../core/ui.js';
import { timeAgo } from '../core/dom.js';

/**
 * Shown when the server answers 409: someone saved this item after we loaded it.
 * Resolves to 'theirs' (discard my edits, reload) or 'mine' (save my edits on top of theirs).
 * Nothing is ever overwritten without this explicit choice.
 */
export function resolveConflict(current, { what = 'item', changes = [] } = {}) {
  return new Promise((resolve) => {
    let choice = null;
    modal('Someone else changed this', (close) => [
      h('p', null,
        h('strong', null, current?.updated_by_name || 'Another member'),
        ` saved this ${what} ${current?.updated_at ? timeAgo(current.updated_at) : 'recently'}, after you started editing.`),
      changes.length ? h('div', { class: 'panel', style: { padding: '10px 14px' } },
        h('div', { class: 'small muted' }, 'Fields that differ between your version and theirs:'),
        h('ul', { class: 'small' }, changes.map((c) => h('li', null, c)))) : null,
      h('p', { class: 'muted small' }, 'Choose what to keep. "Keep mine" replaces their version with yours.'),
      h('div', { class: 'modal-foot' },
        h('button', { class: 'btn', onClick: () => { choice = 'theirs'; close(); } }, 'Load their version'),
        h('button', { class: 'btn btn-danger', onClick: () => { choice = 'mine'; close(); } }, 'Keep mine')),
    ], { onClose: () => resolve(choice || 'cancel') });
  });
}

/** Lists human-readable differences between two flat-ish objects for the given keys. */
export function diffFields(mine, theirs, labels) {
  const out = [];
  for (const [key, label] of Object.entries(labels)) {
    if (JSON.stringify(mine[key] ?? null) !== JSON.stringify(theirs[key] ?? null)) out.push(label);
  }
  return out;
}

const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);

/**
 * Three-way merge of flat objects. `base` = what I loaded, `mine` = my edits, `theirs` = server now.
 * Fields changed by only one side are taken from that side; fields changed by both
 * (differently) are conflicts and keep MY value in `merged` (used only if the user picks "Keep mine").
 */
export function threeWayMerge(base, mine, theirs, keys) {
  const merged = {};
  const conflicts = [];
  for (const k of keys) {
    const mineChanged = !same(base[k], mine[k]);
    const theirsChanged = !same(base[k], theirs[k]);
    if (mineChanged && theirsChanged && !same(mine[k], theirs[k])) conflicts.push(k);
    merged[k] = mineChanged ? mine[k] : theirs[k];
  }
  return { merged, conflicts };
}
