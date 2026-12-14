// App bootstrap: session check, routing, auth screens vs. app shell.
import { h, clear } from './core/dom.js';
import { api } from './core/api.js';
import { store, on, emit } from './core/store.js';
import { route, resolve, setNotFound, navigate, runCleanup, setCurrentCleanup } from './core/router.js';
import { toast, toastError } from './core/ui.js';
import { startSync, stopSync } from './core/sync.js';
import { champions } from './core/champions.js';
import { createShell } from './views/shell.js';
import { loginView, registerView, resetView } from './views/auth.js';
import { dashboardView } from './views/dashboard.js';
import { membersView } from './views/members.js';
import { profileView } from './views/profile.js';
import { settingsView } from './views/settings.js';
import { poolView } from './views/pool.js';
import { compositionsView, compositionDetailView, compositionEditView } from './views/compositions.js';
import { lineupsView, lineupDetailView, lineupEditView } from './views/lineups.js';
import { draftView } from './views/draft.js';

const root = document.getElementById('root');
let shell = null;

// Public (signed-out) routes
const PUBLIC = { '/login': loginView, '/register': registerView, '/reset': resetView };

// App routes
route('/', dashboardView, { title: 'Dashboard', live: true });
route('/pool', poolView, { title: 'Champion Pool', live: true });
route('/compositions', compositionsView, { title: 'Compositions', live: true });
route('/compositions/new', compositionEditView, { title: 'New composition' });
route('/compositions/:id', compositionDetailView, { title: 'Composition', live: true });
route('/compositions/:id/edit', compositionEditView, { title: 'Edit composition', watch: 'composition' });
route('/lineups', lineupsView, { title: 'LineUp', live: true });
route('/lineups/new', lineupEditView, { title: 'New lineup' });
route('/lineups/:id', lineupDetailView, { title: 'LineUp', live: true });
route('/lineups/:id/edit', lineupEditView, { title: 'Edit lineup', watch: 'lineup' });
route('/draft', draftView, { title: 'Bans & Priorities', live: true });
route('/members', membersView, { title: 'Members', live: true });
route('/profile', profileView, { title: 'Your profile' });
route('/settings', settingsView, { title: 'Settings', admin: true });
setNotFound((el) => clear(el).append(h('div', { class: 'empty' }, 'Page not found.')));

const registered = new Set(['/', '/pool', '/lineups', '/compositions', '/draft', '/members', '/profile', '/settings']);
export function registerPath(p) { registered.add(p); }

async function onAuthed(session) {
  store.setSession(session);
  await champions.load();
  shell = null;
  stopSync();
  startSync();
  if (['/login', '/register', '/reset'].some((p) => location.hash.startsWith('#' + p))) navigate('/');
  else render();
}

let current = null;   // { route, ctx } of the page on screen
let renderSeq = 0;

async function render() {
  const seq = ++renderSeq;
  runCleanup();
  document.querySelectorAll('.modal-backdrop').forEach((m) => m.remove()); // modals never outlive their page
  const r = resolve();
  const publicView = PUBLIC[r.path];

  if (!store.user) {
    shell = null;
    (publicView || loginView)(root, { query: r.query, onAuthed });
    return;
  }
  if (publicView && r.path !== '/reset') { navigate('/'); return; }
  if (publicView) { publicView(root, { query: r.query, onAuthed }); return; }

  if (!shell) shell = createShell(root, { onLogout: logout, isRegistered: (p) => registered.has(p) });
  if (r.opts.admin && !store.isAdmin) { navigate('/'); return; }
  shell.setActive(r.path, r.opts.title || 'Clash Hub');
  const ctx = { params: r.params, query: r.query, refresh: () => softRefresh({ force: true }), onCleanup: setCurrentCleanup, shell };
  current = { route: r, ctx };
  // Each render gets its own host: a slow view that finishes after the user navigated away writes
  // into a detached node instead of replacing the page now on screen.
  const host = h('div', { class: 'view-host' });
  shell.content.replaceChildren(host);
  try {
    await r.view(host, ctx);
    if (seq !== renderSeq) return;
  } catch (e) {
    toastError(e);
    if (seq !== renderSeq) return;
    clear(host).append(h('div', { class: 'empty' }, e.message || 'Could not load this page.'));
  }
  shell.content.focus({ preventScroll: true });
}

async function logout() {
  stopSync();
  try { await api.post('/auth/logout'); } catch { /* ignore */ }
  const s = await api.get('/auth/session');
  store.setSession(s);
  shell = null;
  navigate('/login');
}

on('unauthorized', () => { stopSync(); shell = null; navigate('/login'); });

// ------------------------------------------------------------ live updates
// Read-only pages re-render in place (no spinner, scroll kept) and flash what changed.
// Editors are never re-rendered under the user's hands: they get a banner instead, and
// saving goes through the 409 conflict dialog.
const pendingFlash = new Set();
let refreshTimer = null;

const TOAST_TYPES = new Set(['composition', 'lineup', 'draft', 'pool', 'clash_event', 'clash_match', 'player', 'user']);

on('change', async (evt) => {
  const mine = evt.actor_id === store.user?.id;
  if (!mine && TOAST_TYPES.has(evt.type)) toast(`${evt.actor_name || 'Someone'}: ${evt.summary}`, 'info', 4000);

  if (evt.type === 'champions') { await champions.load(true); emit('champions'); }
  if (evt.type === 'settings' || (evt.type === 'user' && evt.id === store.user?.id)) {
    try { const s = await api.get('/auth/session'); store.setSession(s); } catch { /* handled by api */ }
  }
  if (!current || !store.user) return;
  const { route: r } = current;

  if (r.opts.watch && evt.type === r.opts.watch && String(evt.id) === r.params.id && !mine) {
    showEditBanner(evt);
    return;
  }
  if (!r.opts.live) return;
  pendingFlash.add(`${evt.type}:${evt.id}`);
  if (evt.type === 'composition' && evt.action === 'deleted' && r.path === `/compositions/${evt.id}`) { navigate('/compositions'); return; }
  if (evt.type === 'lineup' && evt.action === 'deleted' && r.path === `/lineups/${evt.id}`) { navigate('/lineups'); return; }
  clearTimeout(refreshTimer);
  refreshTimer = setTimeout(softRefresh, 250); // coalesce bursts of events
});

/**
 * Re-renders the current view in place: keeps the scroll position and skips entrance animations.
 * force: the user's own action asked for it (ctx.refresh), so it runs on any route and even mid-edit.
 */
async function softRefresh({ force = false } = {}) {
  if (!shell || !current || (!force && !current.route.opts.live)) return;
  // Someone is typing in an inline form on this page: don't wipe it. It refreshes after saving.
  if (!force && shell.content.querySelector('[data-editing]')) {
    if (!shell.content.querySelector('.live-banner')) {
      shell.content.prepend(h('div', { class: 'live-banner', role: 'status' }, 'The group changed something on this page. It will update after you save.'));
    }
    return;
  }
  const { route: r, ctx } = current;
  const seq = renderSeq;
  const scroll = window.scrollY;
  const tmp = h('div', { class: 'view-host' });
  try {
    await r.view(tmp, { ...ctx, shell: { ...shell, content: tmp, setActive: shell.setActive } });
  } catch (e) {
    if (force) render(); // show the view's own error state
    return;
  }
  if (seq !== renderSeq || current?.ctx !== ctx) return; // user navigated meanwhile
  shell.content.replaceChildren(tmp); // tmp becomes the host, so the view's own re-renders land on screen
  shell.content.querySelectorAll('.view-enter').forEach((el) => el.classList.remove('view-enter'));
  window.scrollTo(0, scroll);
  for (const key of pendingFlash) {
    shell.content.querySelectorAll(`[data-entity="${CSS.escape(key)}"]`).forEach((el) => {
      el.classList.remove('flash'); void el.offsetWidth; el.classList.add('flash');
    });
  }
  pendingFlash.clear();
}

function showEditBanner(evt) {
  shell.content.querySelector('.live-banner')?.remove();
  shell.content.prepend(h('div', { class: 'live-banner', role: 'status' },
    h('strong', null, evt.actor_name || 'Someone'), ' just saved this. Keep editing — when you save you will choose which version to keep.'));
}
window.addEventListener('hashchange', render);

(async function boot() {
  try {
    const s = await api.get('/auth/session');
    store.setSession(s);
    if (s.user) { await champions.load(); startSync(); }
  } catch (e) {
    clear(root).append(h('div', { class: 'auth-wrap' }, h('div', { class: 'empty' }, 'Cannot reach the server. Please retry later.')));
    return;
  }
  render();
})();
