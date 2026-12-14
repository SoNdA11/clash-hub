import { h, clear, icon, laneTag, timeAgo } from '../core/dom.js';
import { api } from '../core/api.js';
import { store } from '../core/store.js';
import { navigate } from '../core/router.js';
import { loading } from '../core/ui.js';
import { champions } from '../core/champions.js';
import { avatar } from '../components/avatar.js';
import { portrait } from '../components/champion-picker.js';
import { teamStrip } from '../components/slots.js';
import { strategyChip } from './compositions.js';

export async function dashboardView(root) {
  loading(root);
  await champions.load();
  const [{ players }, { activity }, { entries }, { compositions }, { lineups }] = await Promise.all([
    api.get('/players'), api.get('/activity?limit=12'), api.get('/pool'), api.get('/compositions'), api.get('/lineups'),
  ]);
  const accounts = players.filter((p) => !p.is_guest);
  const favorites = compositions.filter((c) => c.favorite_count > 0).sort((a, b) => b.favorite_count - a.favorite_count).slice(0, 4);
  const myPool = entries.filter((e) => e.player_id === store.user.player_id).length;

  clear(root).append(h('div', { class: 'view-enter' },
    h('section', { class: 'panel' },
      h('div', { class: 'panel-head' },
        h('div', { style: { flex: 1 } }, h('h2', null, `Welcome, ${store.user.display_name}`),
          h('p', { class: 'muted', style: { margin: '4px 0 0' } }, myPool ? 'Changes from the group show up here as they happen.' : 'Start by adding your champions to your pool.'))),
      h('div', { class: 'stats' },
        stat(accounts.length, 'Members', '#/members'),
        stat(entries.length, 'Pool champions', '#/pool?player=all'),
        stat(compositions.length, 'Compositions', '#/compositions'),
        stat(lineups.length, 'Lineups', '#/lineups')),
      h('div', { class: 'quick', style: { marginTop: '14px' } },
        h('a', { class: 'btn', href: `#/pool?player=${store.user.player_id}` }, icon('pool'), 'My pool'),
        h('a', { class: 'btn', href: '#/compositions/new' }, icon('comps'), 'New composition'),
        h('a', { class: 'btn', href: '#/lineups/new' }, icon('lineup'), 'New lineup'),
        h('a', { class: 'btn', href: '#/draft' }, icon('bans'), 'Bans & priorities'))),
    h('div', { class: 'grid grid-2' },
      h('section', { class: 'panel' },
        h('div', { class: 'panel-head' }, h('h2', null, 'Team pools'), h('a', { href: '#/pool?player=all', class: 'small' }, 'Overview →')),
        h('div', { class: 'list' }, accounts.map((p) => {
          const mine = entries.filter((e) => e.player_id === p.id);
          // Main-lane champions first, then the rest (sort is stable, so pool priority order is kept).
          const shown = [...mine].sort((a, b) => (b.lane === p.primary_lane) - (a.lane === p.primary_lane)).slice(0, 5);
          return h('a', { class: 'list-item', href: `#/pool?player=${p.id}`, style: { color: 'inherit' } },
            avatar(p, 'sm'),
            h('div', { class: 'grow' }, h('strong', null, p.name), h('div', { class: 'small meta-line' }, laneTag(p.primary_lane), h('span', { class: 'muted' }, `· ${mine.length} ${mine.length === 1 ? 'champ' : 'champs'}`))),
            h('div', { class: 'mini-portraits' }, shown.map((e) => portrait(e.champion_id))));
        }))),
      // Height follows the Team pools panel; the feed scrolls inside instead of stretching the row.
      h('section', { class: 'panel panel-fit' },
        h('div', { class: 'panel-head' }, h('h2', null, 'Latest changes'), icon('activity')),
        h('div', { id: 'activity-feed', class: 'panel-scroll' }, activityList(activity)))),
    h('div', { class: 'grid grid-2' },
      h('section', { class: 'panel' },
        h('div', { class: 'panel-head' }, h('h2', null, 'Favorite strategies'), h('a', { href: '#/compositions?favs=1', class: 'small' }, 'All →')),
        favorites.length ? h('div', { class: 'list' }, favorites.map((c) => compRow(c, h('span', { class: 'fav-count', title: `${c.favorite_count} favorite(s)` }, icon('star'), c.favorite_count))))
          : h('div', { class: 'empty' }, 'Star a composition to see it here.')),
      h('section', { class: 'panel' },
        h('div', { class: 'panel-head' }, h('h2', null, 'Recent compositions'), h('a', { href: '#/compositions', class: 'small' }, 'All →')),
        compositions.length ? h('div', { class: 'list' }, compositions.slice(0, 4).map((c) => compRow(c, timeAgo(c.updated_at))))
          : h('div', { class: 'empty' }, 'No compositions yet.')))));
}

function stat(n, label, href) {
  return h('a', { class: 'stat', href, style: { color: 'inherit' } }, h('b', null, n), h('span', null, label));
}

function compRow(c, right) {
  return h('div', { class: 'list-item comp-row', role: 'link', tabindex: 0, onClick: () => navigate(`/compositions/${c.id}`), onKeydown: (e) => { if (e.key === 'Enter') navigate(`/compositions/${c.id}`); } },
    h('div', { class: 'grow' }, h('strong', null, c.name),
      h('div', { class: 'chips', style: { marginTop: '4px' } }, c.strategies.slice(0, 3).map((s) => strategyChip(s)))),
    teamStrip(c.slots),
    h('span', { class: 'small muted' }, right));
}

export function activityList(activity) {
  if (!activity.length) return h('div', { class: 'empty' }, 'Nothing yet.');
  return h('div', { class: 'list' }, activity.map((a) => h('div', { class: 'list-item' },
    h('div', { class: 'grow' }, h('div', null, a.summary), h('div', { class: 'small muted' }, `${a.actor_name || 'System'} · ${timeAgo(a.created_at)}`)))));
}
