import { h, clear, LANES, LANE_LABELS, laneTag } from '../core/dom.js';
import { champions } from '../core/champions.js';
import { championPicker, portrait } from './champion-picker.js';
import { stars } from '../views/pool.js';

/**
 * Five-position editor shared by compositions and lineups.
 * `slots` is mutated in place: { top: { champion_id, player_id, notes }, ... }.
 * In lineup mode the player is the main choice and the champion picker suggests that player's pool.
 */
export function slotEditor({ slots, players, pool = [], mode = 'composition', onChange = () => {} }) {
  const wrap = h('div', { class: 'slots' });

  function render() {
    clear(wrap);
    for (const lane of LANES) {
      const s = slots[lane] ||= { champion_id: null, player_id: null, notes: '' };
      const c = s.champion_id ? champions.byId(s.champion_id) : null;
      const usedChamps = LANES.filter((l) => l !== lane).map((l) => slots[l]?.champion_id).filter(Boolean);
      const usedPlayers = LANES.filter((l) => l !== lane).map((l) => slots[l]?.player_id).filter(Boolean);

      const playerSel = h('select', { class: 'input', 'aria-label': `${LANE_LABELS[lane]} player` },
        h('option', { value: '' }, mode === 'lineup' ? '— Choose player —' : '— Any player —'),
        players.map((p) => h('option', { value: p.id, selected: p.id === s.player_id, disabled: usedPlayers.includes(p.id) },
          p.name + (p.is_guest ? ' (guest)' : '') + (p.primary_lane === lane ? ' ★' : ''))));
      playerSel.addEventListener('change', () => { s.player_id = playerSel.value ? Number(playerSel.value) : null; onChange(); render(); });

      const notes = h('input', { class: 'input', value: s.notes || '', placeholder: 'Note (optional)', maxlength: 255, 'aria-label': `${LANE_LABELS[lane]} note` });
      notes.addEventListener('input', () => { s.notes = notes.value; onChange(); });

      const pick = () => {
        const playerPool = s.player_id ? pool.filter((e) => e.player_id === s.player_id) : [];
        const featured = [...playerPool.filter((e) => e.lane === lane), ...playerPool.filter((e) => e.lane !== lane)]
          .filter((e, i, arr) => arr.findIndex((x) => x.champion_id === e.champion_id) === i)
          .map((e) => ({ champion_id: e.champion_id, label: '★'.repeat(e.mastery) }));
        const pl = players.find((p) => p.id === s.player_id);
        championPicker({
          title: `${LANE_LABELS[lane]} champion`,
          allowClear: true,
          exclude: usedChamps,
          featured,
          featuredTitle: pl ? `${pl.name}'s pool` : 'Suggested',
          onPick: (champ) => { s.champion_id = champ?.id ?? null; onChange(); render(); },
        });
      };

      const poolHint = s.player_id && s.champion_id ? pool.find((e) => e.player_id === s.player_id && e.champion_id === s.champion_id) : null;

      wrap.append(h('div', { class: `slot slot-${lane}` },
        laneTag(lane),
        h('button', { class: 'pick', type: 'button', onClick: pick, 'aria-label': `Choose ${LANE_LABELS[lane]} champion` }, portrait(s.champion_id)),
        h('div', { class: 'slot-body' },
          h('div', { class: 'row' }, h('strong', null, c ? c.name : 'No champion'),
            poolHint ? stars(poolHint.mastery) : (s.player_id && s.champion_id && mode === 'lineup' ? h('span', { class: 'small muted' }, 'not in their pool') : null)),
          h('div', { class: 'slot-fields' }, playerSel, notes))));
    }
  }
  render();
  return { el: wrap, render };
}

/** Read-only five rows. */
export function slotView(slots, players) {
  const byId = new Map(players.map((p) => [p.id, p]));
  return h('div', { class: 'slots' }, LANES.map((lane) => {
    const s = slots[lane] || {};
    const c = s.champion_id ? champions.byId(s.champion_id) : null;
    const p = s.player_id ? byId.get(s.player_id) : null;
    return h('div', { class: `slot slot-${lane}` },
      laneTag(lane),
      portrait(s.champion_id),
      h('div', { class: 'slot-body' },
        h('strong', null, c ? c.name : '—'),
        h('div', { class: 'small muted' }, p ? p.name + (p.is_guest ? ' (guest)' : '') : (s.player_id ? 'Removed player' : 'No player set'), s.notes ? ` · ${s.notes}` : '')));
  }));
}

/** Compact 5 portraits row. */
export function teamStrip(slots) {
  return h('div', { class: 'team-strip' }, LANES.map((l) => portrait(slots?.[l]?.champion_id)));
}

export function emptySlots() {
  return Object.fromEntries(LANES.map((l) => [l, { champion_id: null, player_id: null, notes: '' }]));
}

export function cloneSlots(slots) {
  return Object.fromEntries(LANES.map((l) => [l, { champion_id: slots?.[l]?.champion_id ?? null, player_id: slots?.[l]?.player_id ?? null, notes: slots?.[l]?.notes ?? '' }]));
}
