// Live collaboration: Pusher Channels when configured, polling /api/changes otherwise.
// Every change notification carries the activity-log id, so nothing is applied twice and
// anything missed while disconnected is fetched from /api/changes on reconnect.
import { api } from './api.js';
import { store, emit } from './store.js';

const PUSHER_SRC = 'https://js.pusher.com/8.4.0/pusher.min.js';
let pusher = null;
let channel = null;
let pollTimer = null;
let running = false;
let status = 'connecting';
let lastSync = null;
const online = new Map();

export const sync = {
  get status() { return status; },
  get lastSync() { return lastSync; },
  get online() { return [...online.values()]; },
};

function setStatus(s) {
  if (s === status) return;
  status = s;
  emit('sync-status', s);
}

export async function startSync() {
  if (running) return;
  running = true;
  document.addEventListener('visibilitychange', onVisibility);
  window.addEventListener('online', catchUp);
  if (store.realtime) {
    try {
      await connectPusher();
      return;
    } catch (e) {
      console.warn('Realtime unavailable, falling back to polling', e);
    }
  }
  setStatus('polling');
  schedulePoll();
}

export function stopSync() {
  running = false;
  clearTimeout(pollTimer);
  document.removeEventListener('visibilitychange', onVisibility);
  window.removeEventListener('online', catchUp);
  if (pusher) { pusher.disconnect(); pusher = null; channel = null; }
  online.clear();
  store.socketId = null;
}

function loadScript(src) {
  return new Promise((resolve, reject) => {
    if (window.Pusher) return resolve();
    const s = document.createElement('script');
    s.src = src;
    s.onload = resolve;
    s.onerror = () => reject(new Error('Could not load realtime client'));
    document.head.append(s);
  });
}

async function connectPusher() {
  await loadScript(PUSHER_SRC);
  const { key, cluster, channel: name } = store.realtime;
  pusher = new window.Pusher(key, {
    cluster,
    forceTLS: true,
    channelAuthorization: {
      customHandler: ({ socketId, channelName }, cb) => {
        api.post('/realtime/auth', { socket_id: socketId, channel_name: channelName })
          .then((r) => cb(null, r))
          .catch((e) => cb(e, null));
      },
    },
  });

  let wasConnected = false;
  pusher.connection.bind('state_change', ({ current }) => {
    if (current === 'connected') {
      store.socketId = pusher.connection.socket_id;
      setStatus('live');
      clearTimeout(pollTimer);
      if (wasConnected) catchUp(); // fetch whatever we missed while disconnected
      wasConnected = true;
    } else if (current === 'connecting') {
      setStatus(wasConnected ? 'reconnecting' : 'connecting');
    } else if (current === 'unavailable' || current === 'failed' || current === 'disconnected') {
      store.socketId = null;
      // Pusher keeps retrying; meanwhile poll so nobody misses changes.
      setStatus(navigator.onLine ? 'polling' : 'offline');
      schedulePoll();
    }
  });

  channel = pusher.subscribe(name);
  channel.bind('pusher:subscription_succeeded', (members) => {
    online.clear();
    members.each((m) => online.set(m.id, { id: Number(m.id), ...m.info }));
    emit('presence');
  });
  channel.bind('pusher:subscription_error', () => { setStatus('polling'); schedulePoll(); });
  channel.bind('pusher:member_added', (m) => { online.set(m.id, { id: Number(m.id), ...m.info }); emit('presence'); });
  channel.bind('pusher:member_removed', (m) => { online.delete(m.id); emit('presence'); });
  channel.bind('change', (evt) => receive(evt));
}

function schedulePoll() {
  clearTimeout(pollTimer);
  if (!running || status === 'live') return;
  pollTimer = setTimeout(async () => {
    if (document.visibilityState === 'visible') await catchUp();
    schedulePoll();
  }, store.pollSeconds * 1000);
}

function onVisibility() {
  if (document.visibilityState === 'visible') catchUp();
}

/** Fetches everything after the last known activity id. One indexed query server-side. */
export async function catchUp() {
  if (!store.user) return;
  try {
    let page;
    let guard = 0;
    do {
      page = await api.get(`/changes?since=${store.lastActivityId}`);
      const { changes } = page;
      for (const c of changes) {
      receive({
        log_id: c.id, type: c.entity_type, id: c.entity_id, action: c.action,
        summary: c.summary, actor_id: c.actor_id, actor_name: c.actor_name,
        });
      }
      if (page.last_id > store.lastActivityId) store.lastActivityId = page.last_id;
    } while (page.has_more && ++guard < 10);
    lastSync = new Date();
    if (status === 'offline') setStatus(pusher?.connection.state === 'connected' ? 'live' : 'polling');
    emit('sync-tick');
  } catch (e) {
    if (e.status === 0) setStatus('offline');
  }
}

function receive(evt) {
  if (!evt || !evt.log_id || evt.log_id <= store.lastActivityId) return; // already applied
  store.lastActivityId = evt.log_id;
  lastSync = new Date();
  emit('change', evt);
}
