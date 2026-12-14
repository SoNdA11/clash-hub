import { h, clear, append, icon, laneTag } from '../core/dom.js';
import { api } from '../core/api.js';
import { navigate } from '../core/router.js';
import { field, laneSelect, modal, onSubmit, toast, toastError, confirmDialog, loading } from '../core/ui.js';
import { champions } from '../core/champions.js';
import { championPicker, portrait } from '../components/champion-picker.js';
import { resolveConflict } from '../components/conflict.js';
import { scoutLinks, splitRiotId, parseRiotIds } from '../components/scout-links.js';
import { store } from '../core/store.js';

const KINDS = [
  { key: 'ban', label: 'Bans', single: 'ban', hint: 'Take these away from the enemy.' },
  { key: 'pick', label: 'Priority picks', single: 'priority pick', hint: 'Secure early if open.' },
  { key: 'situational', label: 'Situational', single: 'situational pick', hint: 'Pick depending on the draft.' },
  { key: 'avoid', label: 'Avoid', single: 'champion to avoid', hint: 'Bad for us — do not pick.' },
];
const TIERS = { 1: 'Must', 2: 'High', 3: 'Consider' };

export async function draftView(root, ctx) {
  loading(root);
  await champions.load();
  const matchId = ctx.query.match ? Number(ctx.query.match) : null;
  const [{ events }, { priorities, can_edit: canEdit }] = await Promise.all([
    api.get('/clash-events'),
    api.get('/draft' + (matchId ? `?match_id=${matchId}` : '')),
  ]);
  const match = matchId ? events.flatMap((e) => e.matches.map((m) => ({ ...m, event: e }))).find((m) => m.id === matchId) : null;
  if (matchId && !match) { navigate('/draft'); return; }

  // Scope selector: general list or one match of a Clash event
  const scope = h('select', { class: 'input', style: { width: 'auto', minWidth: '240px' }, 'aria-label': 'Scope' },
    h('option', { value: '' }, 'General priorities (all games)'),
    events.map((e) => h('optgroup', { label: e.name + (e.starts_on ? ` · ${e.starts_on}` : '') },
      e.matches.map((m) => h('option', { value: m.id, selected: m.id === matchId }, `${m.label}${m.opponent ? ' vs ' + m.opponent : ''}`)))));
  scope.addEventListener('change', () => navigate('/draft' + (scope.value ? `?match=${scope.value}` : '')));

  const board = h('div', { class: 'draft-board' }, KINDS.map((k) => column(k, priorities.filter((p) => p.kind === k.key), canEdit, matchId, ctx)));

  clear(root).append(h('div', { class: 'view-enter' },
    h('section', { class: 'panel' },
      h('div', { class: 'scope-bar' },
        h('strong', null, 'Showing:'), scope,
        h('div', { class: 'spacer' }),
        canEdit ? h('button', { class: 'btn', onClick: () => eventForm(null, ctx) }, icon('plus'), 'New Clash') : null),
      match ? h('div', { class: 'row', style: { marginTop: '12px' } },
        h('span', { class: 'muted' }, `${match.event.name} › ${match.label}`),
        match.opponent ? h('span', { class: 'badge badge-strategist' }, `vs ${match.opponent}`) : null,
        canEdit ? h('button', { class: 'btn btn-sm', onClick: () => matchForm(match.event, match, ctx) }, icon('edit'), 'Edit match') : null) : null,
      match?.notes ? h('p', { class: 'small', style: { whiteSpace: 'pre-wrap' } }, match.notes) : null,
      !canEdit ? h('p', { class: 'small muted' }, 'Read-only: an admin restricted editing to strategists.') : null),
    match ? scoutPanel(match, canEdit, ctx) : null,
    board,
    events.length ? eventsPanel(events, canEdit, ctx) : null));
}

function column(kind, items, canEdit, matchId, ctx) {
  const byTier = [1, 2, 3].map((t) => [t, items.filter((p) => p.tier === t)]).filter(([, l]) => l.length);
  return h('section', { class: `draft-col k-${kind.key}` },
    h('h3', null, kind.label, h('span', { class: 'badge' }, items.length)),
    h('div', { class: 'hint' }, kind.hint),
    byTier.map(([t, list]) => [
      h('div', { class: 'tier-label' }, TIERS[t]),
      list.map((p) => prioItem(p, kind, canEdit, ctx)),
    ]),
    !items.length ? h('div', { class: 'empty small', style: { padding: '14px 0' } }, 'Empty') : null,
    canEdit ? h('button', {
      class: 'btn btn-sm', style: { width: '100%', marginTop: '10px' }, onClick: () => championPicker({
        title: `Add ${kind.single}`,
        exclude: items.map((p) => p.champion_id),
        onPick: (c) => c && prioForm({ kind: kind.key, champion: c, matchId, ctx }),
      }),
    }, icon('plus'), 'Add') : null);
}

function prioItem(p, kind, canEdit, ctx) {
  const c = champions.byId(p.champion_id);
  return h(canEdit ? 'button' : 'div', {
    class: `prio-item k-${kind.key}`, dataset: { entity: `draft:${p.id}` },
    onClick: canEdit ? () => prioForm({ kind: p.kind, champion: c, entry: p, ctx }) : null,
  },
  portrait(p.champion_id),
  h('div', { style: { minWidth: 0 } },
    h('div', { class: 'row', style: { gap: '6px' } }, h('strong', null, c?.name || p.champion_name), h('span', { class: `tier tier-${p.tier}` }, TIERS[p.tier]), p.lane ? laneTag(p.lane) : null),
    p.reason ? h('div', { class: 'reason' }, p.reason) : null,
    h('div', { class: 'meta' }, p.updated_by_name ? `by ${p.updated_by_name}` : '')));
}

function prioForm({ kind, champion, entry, matchId, ctx }) {
  modal(`${entry ? 'Edit' : 'Add'} ${champion?.name}`, (close) => {
    const form = h('form', { class: 'form', novalidate: true },
      h('div', { class: 'form-error', hidden: true }),
      h('div', { class: 'row' }, portrait(champion?.id, 'lg'), h('div', null, h('h3', null, champion?.name), h('div', { class: 'muted small' }, champion?.tags?.join(' · ')))),
      h('div', { class: 'form-row' },
        field('List', h('select', { name: 'kind' }, KINDS.map((k) => h('option', { value: k.key, selected: k.key === kind }, k.label)))),
        field('Priority', h('select', { name: 'tier' }, [1, 2, 3].map((t) => h('option', { value: t, selected: t === (entry?.tier ?? 2) }, TIERS[t]))))),
      field('Lane (optional)', laneSelect('lane', entry?.lane, { emptyLabel: '— Any lane —' })),
      field('Why?', h('textarea', { name: 'reason', rows: 3, placeholder: 'e.g. Their jungler one-trick; counters our comp…' }, entry?.reason || '')),
      h('div', { class: 'modal-foot' },
        entry ? h('button', {
          class: 'btn btn-danger', type: 'button', style: { marginRight: 'auto' }, onClick: async () => {
            try { await api.del(`/draft/${entry.id}`); close(); toast('Removed', 'success'); ctx.refresh(); } catch (e) { toastError(e); }
          },
        }, icon('trash'), 'Remove') : null,
        h('button', { class: 'btn', type: 'button', onClick: close }, 'Cancel'),
        h('button', { class: 'btn btn-primary', type: 'submit' }, entry ? 'Save' : 'Add')));
    onSubmit(form, async (data) => {
      const payload = { kind: data.kind, tier: Number(data.tier), lane: data.lane || null, reason: data.reason };
      if (!entry) {
        await api.post('/draft', { ...payload, champion_id: champion.id, clash_match_id: matchId });
      } else {
        try {
          await api.patch(`/draft/${entry.id}`, { ...payload, version: entry.version });
        } catch (err) {
          if (!err.isConflict) throw err;
          const choice = await resolveConflict(err.data.current, { what: 'priority' });
          if (choice === 'mine') await api.patch(`/draft/${entry.id}`, { ...payload, version: err.data.current.version });
          else { close(); ctx.refresh(); return; }
        }
      }
      close();
      toast('Saved', 'success');
      ctx.refresh();
    });
    return form;
  });
}

function eventsPanel(events, canEdit, ctx) {
  return h('section', { class: 'panel' },
    h('div', { class: 'panel-head' }, h('h2', null, 'Clash events')),
    h('div', { class: 'list' }, events.map((e) => h('div', { class: 'list-item', style: { alignItems: 'flex-start' } },
      h('div', { class: 'grow' },
        h('strong', null, e.name), e.starts_on ? h('span', { class: 'muted small' }, ` · ${e.starts_on}`) : null,
        e.notes ? h('div', { class: 'small muted', style: { whiteSpace: 'pre-wrap' } }, e.notes) : null,
        h('div', { class: 'chips', style: { marginTop: '8px' } },
          e.matches.map((m) => h('a', { class: 'chip', href: `#/draft?match=${m.id}` }, `${m.label}${m.opponent ? ' vs ' + m.opponent : ''}`, h('span', { class: 'badge' }, m.priority_count))),
          canEdit ? h('button', { class: 'chip', onClick: () => matchForm(e, null, ctx) }, icon('plus'), 'Match') : null)),
      canEdit ? h('button', { class: 'btn btn-ghost btn-icon', title: 'Edit event', 'aria-label': `Edit ${e.name}`, onClick: () => eventForm(e, ctx) }, icon('edit')) : null))));
}

function eventForm(ev, ctx) {
  modal(ev ? 'Edit Clash' : 'New Clash', (close) => {
    const form = h('form', { class: 'form', novalidate: true },
      h('div', { class: 'form-error', hidden: true }),
      field('Name', h('input', { name: 'name', value: ev?.name || '', placeholder: 'e.g. Clash — Ionia Cup', maxlength: 80 })),
      field('Date', h('input', { name: 'starts_on', type: 'date', value: ev?.starts_on || '' })),
      field('Notes', h('textarea', { name: 'notes', rows: 3 }, ev?.notes || '')),
      h('div', { class: 'modal-foot' },
        ev ? h('button', {
          class: 'btn btn-danger', type: 'button', style: { marginRight: 'auto' }, onClick: async () => {
            if (!await confirmDialog('Delete Clash', `Delete "${ev.name}", its matches and match-specific bans?`, { confirmLabel: 'Delete', danger: true })) return;
            try { await api.del(`/clash-events/${ev.id}`); close(); toast('Deleted', 'success'); navigate('/draft'); } catch (e) { toastError(e); }
          },
        }, icon('trash'), 'Delete') : null,
        h('button', { class: 'btn', type: 'button', onClick: close }, 'Cancel'),
        h('button', { class: 'btn btn-primary', type: 'submit' }, 'Save')));
    onSubmit(form, async (data) => {
      if (ev) await api.patch(`/clash-events/${ev.id}`, { ...data, version: ev.version });
      else {
        const { event } = await api.post('/clash-events', data);
        close();
        matchForm(event, null, ctx);
        return;
      }
      close();
      ctx.refresh();
    });
    return form;
  });
}

function matchForm(ev, m, ctx) {
  modal(m ? 'Edit match' : `Add match to ${ev.name}`, (close) => {
    const form = h('form', { class: 'form', novalidate: true },
      h('div', { class: 'form-error', hidden: true }),
      h('div', { class: 'form-row' },
        field('Label', h('input', { name: 'label', value: m?.label || `Round ${(ev.matches?.length || 0) + 1}`, maxlength: 80 })),
        field('Opponent', h('input', { name: 'opponent', value: m?.opponent || '', maxlength: 80 }))),
      field('Scouting notes', h('textarea', { name: 'notes', rows: 3, placeholder: 'Their mains, one-tricks, playstyle…' }, m?.notes || '')),
      h('div', { class: 'modal-foot' },
        m ? h('button', {
          class: 'btn btn-danger', type: 'button', style: { marginRight: 'auto' }, onClick: async () => {
            if (!await confirmDialog('Delete match', `Delete "${m.label}" and its bans?`, { confirmLabel: 'Delete', danger: true })) return;
            try { await api.del(`/clash-matches/${m.id}`); close(); navigate('/draft'); } catch (e) { toastError(e); }
          },
        }, icon('trash'), 'Delete') : null,
        h('button', { class: 'btn', type: 'button', onClick: close }, 'Cancel'),
        h('button', { class: 'btn btn-primary', type: 'submit' }, 'Save')));
    onSubmit(form, async (data) => {
      if (m) {
        await api.patch(`/clash-matches/${m.id}`, { ...data, version: m.version });
        close();
        ctx.refresh();
      } else {
        const { match } = await api.post(`/clash-events/${ev.id}/matches`, data);
        close();
        navigate(`/draft?match=${match.id}`);
      }
    });
    return form;
  });
}


// ---------------------------------------------------------------- opponent scouting

function scoutPanel(match, canEdit, ctx) {
  const region = store.scoutRegion || 'br';
  const ids = [...match.opponent_players];
  const inputs = [0, 1, 2, 3, 4].map((i) => h('input', {
    class: 'input', value: ids[i] || '', placeholder: `Player ${i + 1} — Name#TAG`, maxlength: 30,
    'aria-label': `Opponent ${i + 1} Riot ID`, disabled: !canEdit,
  }));
  const form = h('form', { class: 'scout-form', novalidate: true });
  const markEditing = () => form.setAttribute('data-editing', '1'); // pauses live refresh while typing
  inputs.forEach((inp, i) => {
    inp.addEventListener('input', markEditing);
    inp.addEventListener('paste', (e) => {
      const found = parseRiotIds(e.clipboardData.getData('text'));
      if (found.length > 1) { // a whole lobby/list was pasted: spread it over the fields
        e.preventDefault();
        found.forEach((id, j) => { if (inputs[i + j]) inputs[i + j].value = id; });
        markEditing();
      }
    });
  });

  const save = async (version) => {
    const opponent_players = inputs.map((x) => x.value.trim());
    try {
      await api.patch(`/clash-matches/${match.id}`, { label: match.label, opponent: match.opponent, notes: match.notes, opponent_players, version });
      toast('Opponents saved', 'success');
      ctx.refresh();
    } catch (err) {
      if (err.isConflict) {
        const choice = await resolveConflict(err.data.current, { what: 'match' });
        if (choice === 'mine') return save(err.data.current.version);
        if (choice === 'theirs') ctx.refresh();
        return;
      }
      const bad = Object.keys(err.fieldErrors).map((k) => Number(k.split('.')[1]));
      inputs.forEach((x, i) => x.closest('.scout-row').classList.toggle('has-error', bad.includes(i)));
      toastError(err);
    }
  };
  form.addEventListener('submit', (e) => { e.preventDefault(); save(match.version); });

  const saved = match.opponent_players;
  const rows = inputs.map((inp, i) => {
    const id = splitRiotId(saved[i] || '');
    const showLinks = id && inp.value.trim() === saved[i];
    return h('div', { class: 'scout-row field' },
      h('span', { class: 'scout-n' }, i + 1), inp,
      h('div', { class: 'scout-links' }, showLinks ? [
        ext(scoutLinks.opgg(id, region), 'op.gg'),
        ext(scoutLinks.ugg(id, region), 'u.gg'),
        ext(scoutLinks.dpm(id), 'dpm.lol'),
      ] : null));
  });
  append(form, rows);
  if (canEdit) form.append(h('div', { class: 'row' }, h('button', { class: 'btn btn-primary', type: 'submit' }, icon('check'), 'Save opponents'),
    h('span', { class: 'small muted' }, 'Tip: paste the whole lobby chat or a list into the first field.')));

  return h('section', { class: 'panel' },
    h('div', { class: 'panel-head' },
      h('h2', null, 'Opponent scouting'),
      saved.length ? [
        h('a', { class: 'btn btn-blue', href: scoutLinks.opggMulti(saved, region), target: '_blank', rel: 'noopener noreferrer' }, icon('search'), `op.gg multi-search (${saved.length})`),
        h('a', { class: 'btn', href: scoutLinks.uggMulti(saved, region), target: '_blank', rel: 'noopener noreferrer' }, 'u.gg multi-search'),
        h('button', {
          class: 'btn btn-ghost', type: 'button', title: 'Copy the names (paste into any multi-search)',
          onClick: async () => { try { await navigator.clipboard.writeText(saved.join(', ')); toast('Names copied', 'success'); } catch { toast(saved.join(', '), 'info', 8000); } },
        }, icon('copy'), 'Copy') ] : null),
    h('p', { class: 'small muted' }, `Riot IDs of the enemy team (server: ${region.toUpperCase()}). The links open the stats sites in your browser — most played champions, win rates and rank. Add what you find to the bans below.`),
    form);
}

function ext(href, label) {
  return h('a', { class: 'chip', href, target: '_blank', rel: 'noopener noreferrer' }, label, ' ↗');
}
