import { h, clear, icon, LANES, LANE_LABELS, laneTag } from '../core/dom.js';
import { api } from '../core/api.js';
import { store } from '../core/store.js';
import { navigate } from '../core/router.js';
import { field, laneSelect, modal, onSubmit, toast, toastError, confirmDialog, loading } from '../core/ui.js';
import { champions } from '../core/champions.js';
import { avatar } from '../components/avatar.js';
import { championPicker, portrait } from '../components/champion-picker.js';
import { resolveConflict } from '../components/conflict.js';

const MASTERY = { 1: 'Learning', 2: 'Playable', 3: 'Comfortable', 4: 'Strong', 5: 'One-trick' };

export function stars(n) {
  return h('span', { class: 'stars', title: `${MASTERY[n] || ''} (${n}/5)`, 'aria-label': `Mastery ${n} of 5` },
    [1, 2, 3, 4, 5].map((i) => h('span', { class: i <= n ? '' : 'off' }, '★')));
}

export async function poolView(root, ctx) {
  loading(root);
  await champions.load();
  const [{ players }, { entries }] = await Promise.all([api.get('/players'), api.get('/pool')]);
  const accounts = players.filter((p) => !p.is_guest);
  const selected = ctx.query.player === 'all' ? 'all' : Number(ctx.query.player || store.user.player_id);
  const lane = LANES.includes(ctx.query.lane) ? ctx.query.lane : '';
  const go = (q) => navigate('/pool?' + new URLSearchParams({ player: q.player ?? selected, ...(q.lane ?? lane ? { lane: q.lane ?? lane } : {}) }));

  const tabs = h('div', { class: 'chips', role: 'tablist', 'aria-label': 'Player' },
    h('button', { class: 'chip' + (selected === 'all' ? ' active' : ''), role: 'tab', onClick: () => go({ player: 'all' }) }, icon('members'), 'Everyone'),
    accounts.map((p) => h('button', {
      class: 'chip' + (selected === p.id ? ' active' : ''), role: 'tab', 'aria-selected': selected === p.id,
      onClick: () => go({ player: p.id }),
    }, avatar(p), p.id === store.user.player_id ? `${p.name} (you)` : p.name)));

  const laneChips = h('div', { class: 'chips', 'aria-label': 'Lane filter' },
    h('button', { class: 'chip' + (!lane ? ' active' : ''), onClick: () => go({ lane: '' }) }, 'All lanes'),
    LANES.map((l) => h('button', { class: 'chip' + (lane === l ? ' active' : ''), onClick: () => go({ lane: l }) }, icon(l), LANE_LABELS[l])));

  const body = selected === 'all'
    ? overview(accounts, entries, lane)
    : playerPool(accounts.find((p) => p.id === selected), entries.filter((e) => e.player_id === selected), lane, ctx);

  clear(root).append(h('div', { class: 'view-enter' },
    h('section', { class: 'panel' }, h('div', { class: 'toolbar' }, tabs), h('div', { class: 'toolbar', style: { marginTop: '12px' } }, laneChips)),
    body));
}

/** Every player's pool at a glance: players x lanes, portraits in priority order. */
function overview(accounts, entries, laneFilter) {
  const lanes = laneFilter ? [laneFilter] : LANES;
  return h('section', { class: 'panel' },
    h('div', { class: 'panel-head' }, h('h2', null, 'Team champion pools')),
    h('div', { class: 'table-wrap' }, h('table', { class: 'table matrix' },
      h('thead', null, h('tr', null, h('th', null, 'Player'), lanes.map((l) => h('th', null, laneTag(l))))),
      h('tbody', null, accounts.map((p) => h('tr', null,
        h('td', null, h('a', { href: `#/pool?player=${p.id}`, class: 'row' }, avatar(p, 'sm'), h('strong', null, p.name))),
        lanes.map((l) => {
          const list = entries.filter((e) => e.player_id === p.id && e.lane === l);
          return h('td', null, list.length
            ? h('div', { class: 'mini-portraits' }, list.map((e) => portrait(e.champion_id)))
            : h('span', { class: 'muted small' }, '—'));
        })))))));
}

function playerPool(player, entries, laneFilter, ctx) {
  if (!player) return h('div', { class: 'empty' }, 'Player not found.');
  // Mirrors Gate 'edit-pool': own pool, or strategist/admin. Guests (no account) have no pool.
  const editable = !!player.user_id && (player.user_id === store.user.id || store.isStrategist);
  const lanes = laneFilter ? [laneFilter] : orderedLanes(player);

  return h('section', { class: 'panel' },
    h('div', { class: 'panel-head' },
      avatar(player),
      h('h2', null, `${player.name}'s champion pool`),
      h('span', { class: 'muted small' }, `${entries.length} champions`)),
    !editable ? h('p', { class: 'muted small' }, 'Read-only: only the player or a strategist can edit this pool.') : null,
    lanes.map((l) => {
      const list = entries.filter((e) => e.lane === l).sort((a, b) => a.priority - b.priority);
      if (!list.length && !editable) return null;
      return h('div', { class: 'lane-block' },
        h('div', { class: 'lane-head' }, laneTag(l),
          l === player.primary_lane ? h('span', { class: 'badge badge-admin' }, 'main') : null,
          l === player.secondary_lane ? h('span', { class: 'badge' }, 'secondary') : null),
        h('div', { class: 'pool-grid' },
          list.map((e, i) => entryCard(e, i, list, player, editable, ctx)),
          editable ? h('button', { class: list.length ? 'add-card' : 'add-card compact', onClick: () => addEntry(player, l, list, ctx) }, icon('plus'), `Add ${LANE_LABELS[l]}`) : null));
    }),
    !entries.length && !editable ? h('div', { class: 'empty' }, 'No champions yet.') : null);
}

function orderedLanes(player) {
  const first = [player.primary_lane, player.secondary_lane].filter(Boolean);
  return [...first, ...LANES.filter((l) => !first.includes(l))];
}

function entryCard(e, i, list, player, editable, ctx) {
  const c = champions.byId(e.champion_id);
  const move = async (dir) => {
    const ids = list.map((x) => x.id);
    const j = i + dir;
    [ids[i], ids[j]] = [ids[j], ids[i]];
    try { await api.put(`/players/${player.id}/pool/order`, { lane: e.lane, ids }); ctx.refresh(); } catch (err) { toastError(err); }
  };
  const card = h(editable ? 'button' : 'div', {
    class: 'champ-card', dataset: { entity: `pool:${e.id}` },
    onClick: editable ? () => editEntry(e, player, ctx) : null,
    'aria-label': editable ? `Edit ${c?.name}` : null,
  },
  h('span', { class: 'prio', title: 'Pick priority' }, i + 1),
  portrait(e.champion_id),
  h('strong', null, c?.name || e.champion_name),
  stars(e.mastery),
  e.notes ? h('span', { class: 'note', title: e.notes }, e.notes) : null);

  if (!editable || list.length < 2) return card;
  return h('div', { class: 'pool-item' }, card,
    h('div', { class: 'card-moves' },
      i > 0 ? h('button', { type: 'button', title: 'Higher priority', 'aria-label': 'Move earlier', onClick: () => move(-1) }, icon('chevron-left')) : null,
      i < list.length - 1 ? h('button', { type: 'button', title: 'Lower priority', 'aria-label': 'Move later', onClick: () => move(1) }, icon('chevron-right')) : null));
}

function addEntry(player, lane, list, ctx) {
  championPicker({
    title: `Add a ${LANE_LABELS[lane]} champion`,
    exclude: list.map((e) => e.champion_id),
    onPick: (c) => c && entryForm({ player, lane, champion: c, ctx }),
  });
}

function editEntry(e, player, ctx) {
  entryForm({ player, lane: e.lane, champion: champions.byId(e.champion_id), entry: e, ctx });
}

function entryForm({ player, lane, champion, entry, ctx }) {
  modal(entry ? `Edit ${champion?.name}` : `Add ${champion?.name}`, (close) => {
    const form = h('form', { class: 'form', novalidate: true },
      h('div', { class: 'form-error', hidden: true }),
      h('div', { class: 'row' }, portrait(champion?.id, 'lg'), h('div', null, h('h3', null, champion?.name), h('div', { class: 'muted small' }, champion?.title))),
      h('div', { class: 'form-row' },
        field('Lane', laneSelect('lane', lane, { allowEmpty: false })),
        field('Mastery', h('select', { name: 'mastery' }, [5, 4, 3, 2, 1].map((n) => h('option', { value: n, selected: n === (entry?.mastery ?? 3) }, `${n} · ${MASTERY[n]}`))))),
      field('Notes', h('textarea', { name: 'notes', rows: 3, placeholder: 'Matchups, build, when to pick…' }, entry?.notes || '')),
      h('div', { class: 'modal-foot' },
        entry ? h('button', {
          class: 'btn btn-danger', type: 'button', style: { marginRight: 'auto' }, onClick: async () => {
            if (!await confirmDialog('Remove champion', `Remove ${champion?.name} from ${LANE_LABELS[entry.lane]}?`, { confirmLabel: 'Remove', danger: true })) return;
            try { await api.del(`/pool/${entry.id}`); close(); toast('Removed', 'success'); ctx.refresh(); } catch (err) { toastError(err); }
          },
        }, icon('trash'), 'Remove') : null,
        h('button', { class: 'btn', type: 'button', onClick: close }, 'Cancel'),
        h('button', { class: 'btn btn-primary', type: 'submit' }, entry ? 'Save' : 'Add to pool')));

    onSubmit(form, async (data) => {
      const payload = { champion_id: champion.id, lane: data.lane, mastery: Number(data.mastery), notes: data.notes };
      if (!entry) {
        await api.post(`/players/${player.id}/pool`, payload);
      } else {
        try {
          await api.patch(`/pool/${entry.id}`, { ...payload, version: entry.version });
        } catch (err) {
          if (!err.isConflict) throw err;
          const choice = await resolveConflict(err.data.current, { what: 'pool entry' });
          if (choice === 'mine') await api.patch(`/pool/${entry.id}`, { ...payload, version: err.data.current.version });
          else { close(); ctx.refresh(); return; }
        }
      }
      close();
      toast(entry ? 'Saved' : `${champion.name} added`, 'success');
      ctx.refresh();
    });
    return form;
  });
}
