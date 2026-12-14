import { h, icon, clear, brandMark } from '../core/dom.js';
import { store, on } from '../core/store.js';
import { avatar } from '../components/avatar.js';
import { sync } from '../core/sync.js';

// Sidebar sections. `show` hides items the current user cannot use.
export const NAV = [
  { path: '/', label: 'Dashboard', icon: 'dashboard' },
  { path: '/pool', label: 'Champion Pool', icon: 'pool' },
  { path: '/lineups', label: 'LineUp', icon: 'lineup' },
  { path: '/compositions', label: 'Compositions', icon: 'comps' },
  { path: '/draft', label: 'Bans & Priorities', icon: 'bans' },
  { sep: true },
  { path: '/members', label: 'Members', icon: 'members' },
  { path: '/settings', label: 'Settings', icon: 'settings', show: () => store.isAdmin },
];

/** Builds the app layout once; returns refs used by the router to render views. */
export function createShell(root, { onLogout, isRegistered }) {
  const nav = h('nav', { class: 'nav', 'aria-label': 'Main' });
  const title = h('h1', null, '');
  const status = h('div', { class: 'topbar-status' });
  const content = h('main', { class: 'content', id: 'content', tabindex: '-1' });
  const who = h('div', { class: 'sidebar-foot' });
  const app = h('div', { class: 'app' },
    h('aside', { class: 'sidebar' },
      h('div', { class: 'brand' },
        brandMark(),
        h('div', null, h('div', { class: 'brand-name', id: 'group-name' }, store.groupName), h('div', { class: 'brand-sub' }, 'Team planner'))),
      nav, who),
    h('div', { class: 'main' },
      h('header', { class: 'topbar' },
        h('button', { class: 'btn btn-ghost btn-icon menu-btn', 'aria-label': 'Open menu', onClick: () => app.classList.toggle('nav-open') }, icon('menu')),
        title, status),
      content));

  app.addEventListener('click', (e) => {
    if (app.classList.contains('nav-open') && (e.target === app || e.target.closest('.nav a'))) app.classList.remove('nav-open');
  });

  function renderNav(activePath) {
    clear(nav);
    for (const item of NAV) {
      if (item.sep) { nav.append(h('div', { class: 'nav-sep' })); continue; }
      if (item.show && !item.show()) continue;
      if (!isRegistered(item.path)) continue;
      const active = item.path === '/' ? activePath === '/' : activePath.startsWith(item.path);
      nav.append(h('a', { href: '#' + item.path, class: active ? 'active' : '', 'aria-current': active ? 'page' : null }, icon(item.icon), item.label));
    }
  }

  function renderWho() {
    clear(who).append(
      h('a', { href: '#/profile', title: 'Your profile' }, avatar(store.user, 'sm')),
      h('div', { class: 'who' }, h('strong', null, store.user?.display_name || ''), h('span', { class: 'small muted' }, store.user?.role || '')),
      h('button', { class: 'btn btn-ghost btn-icon', title: 'Sign out', 'aria-label': 'Sign out', onClick: onLogout }, icon('logout')));
  }

  const STATUS = {
    live: ['live', 'Live', 'Changes from the group appear instantly.'],
    connecting: ['wait', 'Connecting…', 'Connecting to live updates.'],
    reconnecting: ['wait', 'Reconnecting…', 'Connection lost — reconnecting. Missed changes will be fetched.'],
    polling: ['poll', 'Auto-sync', `Live updates unavailable — checking for changes every ${store.pollSeconds}s.`],
    offline: ['off', 'Offline', 'No connection. Your changes are not being saved — they will sync when you are back online.'],
  };
  function renderStatus() {
    const [cls, label, tip] = STATUS[sync.status] || STATUS.connecting;
    const last = sync.lastSync ? ` Last sync: ${sync.lastSync.toLocaleTimeString()}.` : '';
    const people = sync.online.filter((p) => p.id !== store.user?.id);
    clear(status).append(
      people.length ? h('div', { class: 'online', title: 'Online now: ' + people.map((p) => p.name).join(', ') },
        people.slice(0, 5).map((p) => avatar({ name: p.name, avatar_champion_id: p.avatar_champion_id, avatar_url: p.avatar_url }, 'sm'))) : '',
      h('span', { class: `sync sync-${cls}`, title: tip + last, role: 'status', 'aria-live': 'polite' }, h('i'), label));
  }
  on('sync-status', renderStatus);
  on('presence', renderStatus);
  on('sync-tick', renderStatus);
  renderStatus();

  on('session', () => { renderWho(); document.getElementById('group-name').textContent = store.groupName; });
  on('profile', renderWho);
  on('champions', renderWho);
  renderWho();
  clear(root).append(app);

  return {
    content,
    status,
    setActive(path, label) {
      renderNav(path);
      title.textContent = label;
      document.title = `${label} · ${store.groupName}`;
    },
  };
}
