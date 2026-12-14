import { h, clear, icon, timeAgo, LANES } from '../core/dom.js';
import { api } from '../core/api.js';
import { store } from '../core/store.js';
import { navigate } from '../core/router.js';
import { field, toast, toastError, confirmDialog, loading, showErrors, clearErrors } from '../core/ui.js';
import { champions } from '../core/champions.js';
import { portrait } from '../components/champion-picker.js';
import { slotEditor, slotView, emptySlots, cloneSlots } from '../components/slots.js';
import { resolveConflict, threeWayMerge } from '../components/conflict.js';
import { canEdit } from './compositions.js';
import { icon as laneIcon } from '../core/dom.js';

// ---------------------------------------------------------------- list

export async function lineupsView(root, ctx) {
  loading(root);
  await champions.load();
  const [{ lineups }, { players }] = await Promise.all([api.get('/lineups'), api.get('/players?all=1')]);
  const byId = new Map(players.map((p) => [p.id, p]));

  clear(root).append(h('div', { class: 'view-enter' },
    h('section', { class: 'panel' },
      h('div', { class: 'toolbar' },
        h('p', { class: 'muted', style: { margin: 0, flex: 1 } }, 'Who plays what. Create several versions and keep the one you will use.'),
        h('a', { class: 'btn btn-primary', href: '#/lineups/new' }, icon('plus'), 'New lineup'))),
    lineups.length
      ? h('div', { class: 'grid grid-3' }, lineups.map((l) => lineupCard(l, byId)))
      : h('div', { class: 'panel empty' }, 'No lineups yet.')));
}

function lineupCard(l, byId) {
  return h('article', { class: 'panel comp-card', tabindex: '0', dataset: { entity: `lineup:${l.id}` },
    onClick: () => navigate(`/lineups/${l.id}`), onKeydown: (e) => { if (e.key === 'Enter') navigate(`/lineups/${l.id}`); } },
  h('h3', null, l.name),
  l.clash_event_name || l.composition_name ? h('div', { class: 'chips' },
    l.clash_event_name ? h('span', { class: 'chip' }, icon('bans'), l.clash_event_name) : null,
    l.composition_name ? h('span', { class: 'chip' }, icon('comps'), l.composition_name) : null) : null,
  h('div', { class: 'lineup-rows' }, LANES.map((lane) => {
    const s = l.slots[lane];
    const p = s.player_id ? byId.get(s.player_id) : null;
    const champ = s.champion_id ? champions.byId(s.champion_id) : null;
    return h('div', { class: 'lineup-row' }, h('span', { class: `lane lane-${lane}` }, laneIcon(lane)), portrait(s.champion_id),
      h('span', { class: 'who' }, p ? h('strong', null, p.name) : h('span', { class: 'muted' }, '—'),
        h('span', { class: 'small muted' }, champ ? champ.name : 'No champion')));
  })),
  h('div', { class: 'meta' }, `updated by ${l.updated_by_name || '—'} ${timeAgo(l.updated_at)}`));
}

// ---------------------------------------------------------------- detail

export async function lineupDetailView(root, ctx) {
  loading(root);
  await champions.load();
  const [{ lineup: l }, { players }] = await Promise.all([api.get(`/lineups/${ctx.params.id}`), api.get('/players?all=1')]);
  ctx.shell.setActive('/lineups', l.name);

  clear(root).append(h('div', { class: 'view-enter', dataset: { entity: `lineup:${l.id}` } },
    h('section', { class: 'panel' },
      h('div', { class: 'panel-head' },
        h('div', { style: { flex: 1 } }, h('h2', null, l.name),
          h('div', { class: 'meta' }, `Created by ${l.created_by_name || '—'} · last edit by ${l.updated_by_name || '—'} ${timeAgo(l.updated_at)}`)),
        h('button', {
          class: 'btn', onClick: async () => {
            try { const { lineup } = await api.post(`/lineups/${l.id}/duplicate`); toast('New version created', 'success'); navigate(`/lineups/${lineup.id}/edit`); } catch (e) { toastError(e); }
          },
        }, icon('copy'), 'New version'),
        canEdit(l) ? h('a', { class: 'btn btn-primary', href: `#/lineups/${l.id}/edit` }, icon('edit'), 'Edit') : null,
        store.isStrategist || l.created_by === store.user.id ? h('button', {
          class: 'btn btn-danger btn-icon', title: 'Delete', 'aria-label': 'Delete lineup', onClick: async () => {
            if (!await confirmDialog('Delete lineup', `Delete "${l.name}"?`, { confirmLabel: 'Delete', danger: true })) return;
            try { await api.del(`/lineups/${l.id}`); toast('Lineup deleted', 'success'); navigate('/lineups'); } catch (e) { toastError(e); }
          },
        }, icon('trash')) : null),
      h('div', { class: 'chips' },
        l.clash_event_name ? h('span', { class: 'chip' }, icon('bans'), l.clash_event_name) : null,
        l.composition_id ? h('a', { class: 'chip', href: `#/compositions/${l.composition_id}` }, icon('comps'), l.composition_name) : null)),
    h('div', { class: 'grid grid-2' },
      h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Positions')), slotView(l.slots, players)),
      h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Notes')),
        l.notes ? h('div', { class: 'text-block' }, h('p', null, l.notes)) : h('div', { class: 'empty' }, 'No notes.')))));
}

// ---------------------------------------------------------------- editor

export async function lineupEditView(root, ctx) {
  loading(root);
  await champions.load();
  const isNew = !ctx.params.id;
  const fromComp = Number(ctx.query.composition || 0);
  const [res, { players }, { entries: pool }, { compositions }, { events }] = await Promise.all([
    isNew ? Promise.resolve({ lineup: null }) : api.get(`/lineups/${ctx.params.id}`),
    api.get('/players'), api.get('/pool'), api.get('/compositions'), api.get('/clash-events'),
  ]);
  const base = res.lineup;
  ctx.shell.setActive('/lineups', isNew ? 'New lineup' : `Edit · ${base.name}`);

  const comp = fromComp ? compositions.find((c) => c.id === fromComp) : null;
  const draft = {
    name: base?.name || (comp ? `${comp.name} lineup` : ''),
    notes: base?.notes || '',
    composition_id: base?.composition_id ?? comp?.id ?? null,
    clash_event_id: base?.clash_event_id ?? null,
    slots: base ? cloneSlots(base.slots) : (comp ? cloneSlots(comp.slots) : emptySlots()),
  };
  let dirty = false;
  const markDirty = () => { dirty = true; };
  const snapshot = (l) => ({
    name: l.name, notes: l.notes || '', composition_id: l.composition_id ?? null, clash_event_id: l.clash_event_id ?? null,
    ...Object.fromEntries(LANES.map((ln) => [`slot_${ln}`, { champion_id: l.slots[ln]?.champion_id ?? null, player_id: l.slots[ln]?.player_id ?? null, notes: l.slots[ln]?.notes || '' }])),
  });
  const LABELS = { name: 'Name', notes: 'Notes', composition_id: 'Composition', clash_event_id: 'Clash event', ...Object.fromEntries(LANES.map((l) => [`slot_${l}`, `${l.toUpperCase()} position`])) };
  const fromSnapshot = (snap) => ({
    name: snap.name, notes: snap.notes, composition_id: snap.composition_id, clash_event_id: snap.clash_event_id,
    slots: Object.fromEntries(LANES.map((l) => [l, snap[`slot_${l}`]])),
  });
  let original = base ? snapshot(base) : null;
  const editor = slotEditor({ slots: draft.slots, players, pool, mode: 'lineup', onChange: markDirty });

  const compSel = h('select', { name: 'composition_id' }, h('option', { value: '' }, '— None —'),
    compositions.map((c) => h('option', { value: c.id, selected: c.id === draft.composition_id }, c.name)));
  const applyComp = h('button', {
    class: 'btn btn-sm', type: 'button', onClick: () => {
      const c = compositions.find((x) => x.id === Number(compSel.value));
      if (!c) return toast('Choose a composition first', 'info');
      for (const lane of LANES) {
        draft.slots[lane].champion_id = c.slots[lane].champion_id;
        if (!draft.slots[lane].player_id && c.slots[lane].player_id) draft.slots[lane].player_id = c.slots[lane].player_id;
      }
      markDirty();
      editor.render();
      toast(`Champions copied from "${c.name}"`, 'success');
    },
  }, 'Use its champions');

  const form = h('form', { class: 'form', novalidate: true },
    h('div', { class: 'form-error', hidden: true }),
    field('Name', h('input', { name: 'name', value: draft.name, placeholder: 'e.g. Clash Saturday — main', maxlength: 80 })),
    h('div', { class: 'form-row' },
      h('div', null, field('Composition', compSel), applyComp),
      field('Clash event', h('select', { name: 'clash_event_id' }, h('option', { value: '' }, '— None —'),
        events.map((e) => h('option', { value: e.id, selected: e.id === draft.clash_event_id }, e.name + (e.starts_on ? ` (${e.starts_on})` : '')))))),
    field('Notes', h('textarea', { name: 'notes', rows: 3, placeholder: 'Swaps, backup plans, who brings what…' }, draft.notes)));
  form.addEventListener('input', markDirty);
  form.addEventListener('change', markDirty);

  const save = h('button', { class: 'btn btn-primary', type: 'button' }, icon('check'), isNew ? 'Create lineup' : 'Save changes');
  const collect = () => {
    const fd = Object.fromEntries([...form.elements].filter((e) => e.name).map((e) => [e.name, e.value]));
    return {
      name: fd.name, notes: fd.notes,
      composition_id: fd.composition_id ? Number(fd.composition_id) : null,
      clash_event_id: fd.clash_event_id ? Number(fd.clash_event_id) : null,
      slots: draft.slots,
    };
  };

  async function submit(version) {
    const payload = collect();
    clearErrors(form);
    save.disabled = true;
    try {
      const r = isNew ? await api.post('/lineups', payload) : await api.put(`/lineups/${base.id}`, { ...payload, version });
      dirty = false;
      toast(isNew ? 'Lineup created' : 'Saved', 'success');
      navigate(`/lineups/${r.lineup.id}`);
    } catch (err) {
      if (err.isConflict) {
        const current = err.data.current;
        const { merged, conflicts } = threeWayMerge(original, snapshot(payload), snapshot(current), Object.keys(LABELS));
        if (!conflicts.length) { original = snapshot(current); await saveMerged(merged, current); return; }
        const choice = await resolveConflict(current, { what: 'lineup', changes: conflicts.map((k) => LABELS[k]) });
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
      const r = await api.put(`/lineups/${base.id}`, { ...fromSnapshot(merged), version: current.version });
      dirty = false;
      toast(`Saved — merged with ${current.updated_by_name || 'the other'}'s changes`, 'success', 4500);
      navigate(`/lineups/${r.lineup.id}`);
    } catch (err) {
      if (err.isConflict) return submit(err.data.current.version);
      toastError(err);
    }
  }
  save.addEventListener('click', () => submit(base?.version));
  form.addEventListener('submit', (e) => { e.preventDefault(); submit(base?.version); });

  const beforeUnload = (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } };
  window.addEventListener('beforeunload', beforeUnload);
  ctx.onCleanup(() => window.removeEventListener('beforeunload', beforeUnload));

  clear(root).append(h('div', { class: 'view-enter' },
    h('div', { class: 'grid grid-2' },
      h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Positions'),
        h('span', { class: 'small muted' }, 'Pick the player first: their pool is suggested')), editor.el),
      h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Details')), form,
        store.isStrategist ? h('p', { class: 'small muted' }, 'Need someone without an account? ', h('a', { href: '#/members' }, 'Add a guest player'), '.') : null)),
    h('div', { class: 'row', style: { justifyContent: 'flex-end' } },
      h('a', { class: 'btn', href: isNew ? '#/lineups' : `#/lineups/${base.id}` }, 'Cancel'), save)));
}

