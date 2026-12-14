import { h, clear, append, icon, timeAgo } from '../core/dom.js';
import { api } from '../core/api.js';
import { store } from '../core/store.js';
import { navigate } from '../core/router.js';
import { field, modal, onSubmit, toast, toastError, confirmDialog, loading, showErrors, clearErrors } from '../core/ui.js';
import { champions } from '../core/champions.js';
import { slotEditor, slotView, teamStrip, emptySlots, cloneSlots } from '../components/slots.js';
import { resolveConflict, threeWayMerge } from '../components/conflict.js';
import { LANES } from '../core/dom.js';

const TEXT_FIELDS = [
  ['description', 'Description', 'What is this comp about?'],
  ['game_plan', 'Main strategy', 'How do we win? Early game, objectives, teamfights…'],
  ['strengths', 'Strengths', ''],
  ['weaknesses', 'Weaknesses', ''],
  ['win_conditions', 'Conditions to work', 'What must happen for this comp to work?'],
  ['notes', 'Notes', ''],
];

export function strategyChip(s, opts = {}) {
  return h(opts.button ? 'button' : 'span', {
    class: 'chip strategy-chip' + (opts.active ? ' active' : ''), style: { '--c': s.color }, type: opts.button ? 'button' : null,
    onClick: opts.onClick,
  }, s.name);
}

export function canEdit(item) {
  return store.isStrategist || item.created_by === store.user.id || store.membersCanEditAll !== false;
}

// ---------------------------------------------------------------- list

export async function compositionsView(root, ctx) {
  loading(root);
  await champions.load();
  const [{ compositions }, { strategies }] = await Promise.all([api.get('/compositions'), api.get('/strategies')]);
  const state = { q: ctx.query.q || '', strategy: Number(ctx.query.strategy || 0), favs: ctx.query.favs === '1' };

  const grid = h('div', { class: 'grid grid-3' });
  const renderGrid = () => {
    const q = state.q.toLowerCase();
    const list = compositions.filter((c) =>
      (!q || c.name.toLowerCase().includes(q) || c.description.toLowerCase().includes(q))
      && (!state.strategy || c.strategies.some((s) => s.id === state.strategy))
      && (!state.favs || c.is_favorite));
    append(clear(grid), list.length ? list.map((c) => compCard(c, ctx)) : h('div', { class: 'empty', style: { gridColumn: '1/-1' } },
      compositions.length ? 'No composition matches the filters.' : 'No compositions yet. Create the first one!'));
  };
  const search = h('input', { class: 'input', type: 'search', placeholder: 'Search compositions…', value: state.q, 'aria-label': 'Search' });
  search.addEventListener('input', () => { state.q = search.value; renderGrid(); });
  const chips = h('div', { class: 'chips' });
  const renderChips = () => append(clear(chips), [
    h('button', { class: 'chip' + (state.favs ? ' active' : ''), onClick: () => { state.favs = !state.favs; renderChips(); renderGrid(); } }, icon('star'), 'Favorites'),
    strategies.filter((s) => s.usage_count > 0).map((s) => strategyChip(s, {
      button: true, active: state.strategy === s.id,
      onClick: () => { state.strategy = state.strategy === s.id ? 0 : s.id; renderChips(); renderGrid(); },
    }))]);
  renderChips();
  renderGrid();

  clear(root).append(h('div', { class: 'view-enter' },
    h('section', { class: 'panel' },
      h('div', { class: 'toolbar' }, search, h('div', { class: 'spacer' }),
        h('a', { class: 'btn btn-primary', href: '#/compositions/new' }, icon('plus'), 'New composition')),
      h('div', { class: 'toolbar', style: { marginTop: '12px' } }, chips)),
    grid));
}

function compCard(c, ctx) {
  return h('article', { class: 'panel comp-card', dataset: { entity: `composition:${c.id}` }, tabindex: '0',
    onClick: (e) => { if (!e.target.closest('button')) navigate(`/compositions/${c.id}`); },
    onKeydown: (e) => { if (e.key === 'Enter') navigate(`/compositions/${c.id}`); } },
  h('div', { class: 'row' }, h('h3', { class: 'grow', style: { flex: 1 } }, c.name), favButton(c, ctx)),
  teamStrip(c.slots),
  c.strategies.length ? h('div', { class: 'chips' }, c.strategies.map((s) => strategyChip(s))) : null,
  c.description ? h('p', { class: 'muted small', style: { margin: 0 } }, c.description.slice(0, 140)) : null,
  h('div', { class: 'meta' }, `by ${c.created_by_name || '—'} · updated ${timeAgo(c.updated_at)}`, c.parent_name ? ` · from "${c.parent_name}"` : ''));
}

function favButton(c, ctx) {
  return h('button', {
    class: 'fav' + (c.is_favorite ? ' on' : ''), title: c.is_favorite ? 'Remove from favorites' : 'Add to favorites',
    'aria-pressed': c.is_favorite,
    onClick: async () => {
      try {
        await (c.is_favorite ? api.del(`/compositions/${c.id}/favorite`) : api.post(`/compositions/${c.id}/favorite`));
        ctx.refresh();
      } catch (e) { toastError(e); }
    },
  }, icon('star'));
}

// ---------------------------------------------------------------- detail

export async function compositionDetailView(root, ctx) {
  loading(root);
  await champions.load();
  const [{ composition: c }, { players }] = await Promise.all([api.get(`/compositions/${ctx.params.id}`), api.get('/players?all=1')]);
  ctx.shell.setActive('/compositions', c.name);

  const actions = h('div', { class: 'row' },
    favButton(c, ctx),
    h('button', { class: 'btn', onClick: () => duplicate(c) }, icon('copy'), 'Duplicate'),
    h('a', { class: 'btn btn-blue', href: `#/lineups/new?composition=${c.id}` }, icon('lineup'), 'Make lineup'),
    canEdit(c) ? h('a', { class: 'btn btn-primary', href: `#/compositions/${c.id}/edit` }, icon('edit'), 'Edit') : null,
    store.isStrategist || c.created_by === store.user.id ? h('button', {
      class: 'btn btn-danger btn-icon', title: 'Delete', 'aria-label': 'Delete composition', onClick: async () => {
        if (!await confirmDialog('Delete composition', `Delete "${c.name}"? Lineups using it are kept.`, { confirmLabel: 'Delete', danger: true })) return;
        try { await api.del(`/compositions/${c.id}`); toast('Composition deleted', 'success'); navigate('/compositions'); } catch (e) { toastError(e); }
      },
    }, icon('trash')) : null);

  const texts = TEXT_FIELDS.filter(([k]) => c[k]).map(([k, label]) => h('div', { class: 'text-block' }, h('h3', null, label), h('p', null, c[k])));

  clear(root).append(h('div', { class: 'view-enter', dataset: { entity: `composition:${c.id}` } },
    h('section', { class: 'panel' },
      h('div', { class: 'panel-head' },
        h('div', { style: { flex: 1 } }, h('h2', null, c.name),
          h('div', { class: 'meta' }, `Created by ${c.created_by_name || '—'} · last edit by ${c.updated_by_name || '—'} ${timeAgo(c.updated_at)}`,
            c.parent_id ? [' · duplicated from ', h('a', { href: `#/compositions/${c.parent_id}` }, c.parent_name || 'original')] : '')),
        actions),
      c.strategies.length ? h('div', { class: 'chips' }, c.strategies.map((s) => strategyChip(s))) : null),
    h('div', { class: 'grid grid-2' },
      h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Team')), slotView(c.slots, players)),
      h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Strategy')),
        texts.length ? texts : h('div', { class: 'empty' }, 'No strategy notes yet.')))));
}

async function duplicate(c) {
  try {
    const { composition } = await api.post(`/compositions/${c.id}/duplicate`);
    toast('Duplicated — you are editing the copy', 'success');
    navigate(`/compositions/${composition.id}/edit`);
  } catch (e) { toastError(e); }
}

// ---------------------------------------------------------------- editor

export async function compositionEditView(root, ctx) {
  loading(root);
  await champions.load();
  const isNew = !ctx.params.id;
  const [compRes, { players }, { strategies }, { entries: pool }] = await Promise.all([
    isNew ? Promise.resolve({ composition: null }) : api.get(`/compositions/${ctx.params.id}`),
    api.get('/players'), api.get('/strategies'), api.get('/pool'),
  ]);
  let base = compRes.composition;
  ctx.shell.setActive('/compositions', isNew ? 'New composition' : `Edit · ${base.name}`);

  const draft = {
    name: base?.name || '',
    ...Object.fromEntries(TEXT_FIELDS.map(([k]) => [k, base?.[k] || ''])),
    strategy_ids: base ? base.strategies.map((s) => s.id) : [],
    slots: base ? cloneSlots(base.slots) : emptySlots(),
  };
  let dirty = false;
  const markDirty = () => { dirty = true; };
  const snapshot = (c) => ({
    name: c.name, ...Object.fromEntries(TEXT_FIELDS.map(([k]) => [k, c[k] || ''])),
    strategy_ids: [...(c.strategy_ids || c.strategies.map((x) => x.id))].sort((a, b) => a - b),
    ...Object.fromEntries(LANES.map((l) => [`slot_${l}`, { champion_id: c.slots[l]?.champion_id ?? null, player_id: c.slots[l]?.player_id ?? null, notes: c.slots[l]?.notes || '' }])),
  });
  const LABELS = { name: 'Name', strategy_ids: 'Strategies', ...Object.fromEntries(TEXT_FIELDS.map(([k, l]) => [k, l])), ...Object.fromEntries(LANES.map((l) => [`slot_${l}`, `${l.toUpperCase()} slot`])) };
  let original = base ? snapshot(base) : null;
  const fromSnapshot = (snap) => ({
    name: snap.name, ...Object.fromEntries(TEXT_FIELDS.map(([k]) => [k, snap[k]])), strategy_ids: snap.strategy_ids,
    slots: Object.fromEntries(LANES.map((l) => [l, snap[`slot_${l}`]])),
  });

  const stratBox = h('div', { class: 'chips' });
  const renderStrats = () => {
    append(clear(stratBox), [
      strategies.map((s) => strategyChip(s, {
        button: true, active: draft.strategy_ids.includes(s.id),
        onClick: () => {
          draft.strategy_ids = draft.strategy_ids.includes(s.id) ? draft.strategy_ids.filter((x) => x !== s.id) : [...draft.strategy_ids, s.id];
          markDirty(); renderStrats();
        },
      })),
      h('button', { class: 'chip', type: 'button', onClick: () => newStrategy(strategies, (s) => { draft.strategy_ids.push(s.id); markDirty(); renderStrats(); }) }, icon('plus'), 'New')]);
  };
  renderStrats();

  const editor = slotEditor({ slots: draft.slots, players, pool, mode: 'composition', onChange: markDirty });
  const form = h('form', { class: 'form', novalidate: true },
    h('div', { class: 'form-error', hidden: true }),
    field('Name', h('input', { name: 'name', value: draft.name, placeholder: 'e.g. Best of Worlds', maxlength: 80 })),
    h('div', { class: 'field', dataset: { field: 'strategy_ids' } }, h('label', null, 'Strategies'), stratBox, h('div', { class: 'field-error' })));
  const textForm = h('div', { class: 'form' }, TEXT_FIELDS.map(([k, label, ph]) =>
    field(label, h('textarea', { name: k, rows: k === 'game_plan' ? 4 : 3, placeholder: ph }, draft[k]))));
  form.addEventListener('input', markDirty);
  textForm.addEventListener('input', markDirty);

  const save = h('button', { class: 'btn btn-primary', type: 'button' }, icon('check'), isNew ? 'Create composition' : 'Save changes');
  const collect = () => {
    for (const el of [...form.elements, ...textForm.querySelectorAll('textarea')]) if (el.name && el.name in draft) draft[el.name] = el.value;
    return { ...draft, slots: draft.slots };
  };

  async function submit(version) {
    const payload = collect();
    clearErrors(form);
    save.disabled = true;
    try {
      const res = isNew
        ? await api.post('/compositions', payload)
        : await api.put(`/compositions/${base.id}`, { ...payload, version });
      dirty = false;
      toast(isNew ? 'Composition created' : 'Saved', 'success');
      navigate(`/compositions/${res.composition.id}`);
    } catch (err) {
      if (err.isConflict) {
        const current = err.data.current;
        const { merged, conflicts } = threeWayMerge(original, snapshot(payload), snapshot(current), Object.keys(LABELS));
        if (!conflicts.length) {
          // Different fields were edited: combine both and save, nobody loses anything.
          original = snapshot(current);
          await saveMerged(merged, current);
          return;
        }
        const choice = await resolveConflict(current, { what: 'composition', changes: conflicts.map((k) => LABELS[k]) });
        if (choice === 'mine') { original = snapshot(current); await saveMerged(merged, current); return; }
        if (choice === 'theirs') { dirty = false; ctx.refresh(); }
        return;
      }
      showErrors(form, err);
      const slotErr = Object.entries(err.fieldErrors).find(([k]) => k.startsWith('slots.'));
      if (slotErr) toast(`${slotErr[0].slice(6).toUpperCase()}: ${slotErr[1]}`, 'error', 5000);
    } finally {
      save.disabled = false;
    }
  }
  async function saveMerged(merged, current) {
    try {
      const res = await api.put(`/compositions/${base.id}`, { ...fromSnapshot(merged), version: current.version });
      dirty = false;
      toast(`Saved — merged with ${current.updated_by_name || 'the other'}'s changes`, 'success', 4500);
      navigate(`/compositions/${res.composition.id}`);
    } catch (err) {
      if (err.isConflict) return submit(err.data.current.version);
      toastError(err);
    }
  }
  save.addEventListener('click', () => submit(base?.version));
  form.addEventListener('submit', (e) => { e.preventDefault(); submit(base?.version); });

  // Warn before leaving with unsaved edits.
  const beforeUnload = (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } };
  window.addEventListener('beforeunload', beforeUnload);
  ctx.onCleanup(() => window.removeEventListener('beforeunload', beforeUnload));

  clear(root).append(h('div', { class: 'view-enter' },
    h('section', { class: 'panel' }, form),
    h('div', { class: 'grid grid-2' },
      h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Team'),
        h('span', { class: 'small muted' }, 'Click a portrait to choose the champion')), editor.el),
      h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Strategy')), textForm)),
    h('div', { class: 'row', style: { justifyContent: 'flex-end' } },
      h('a', { class: 'btn', href: isNew ? '#/compositions' : `#/compositions/${base.id}` }, 'Cancel'), save)));
}

function newStrategy(strategies, onCreated) {
  modal('New strategy', (close) => {
    const form = h('form', { class: 'form', novalidate: true },
      h('div', { class: 'form-error', hidden: true }),
      field('Name', h('input', { name: 'name', placeholder: 'e.g. Siege', maxlength: 40 })),
      field('Color', h('input', { name: 'color', type: 'color', value: '#c8aa6e' })),
      h('div', { class: 'modal-foot' },
        h('button', { class: 'btn', type: 'button', onClick: close }, 'Cancel'),
        h('button', { class: 'btn btn-primary', type: 'submit' }, 'Create')));
    onSubmit(form, async (data) => {
      const { strategy } = await api.post('/strategies', data);
      if (!strategies.some((s) => s.id === strategy.id)) strategies.push(strategy);
      close();
      onCreated(strategy);
    });
    return form;
  });
}
