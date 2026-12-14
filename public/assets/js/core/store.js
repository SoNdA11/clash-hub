// Global session state and a tiny event bus.

const listeners = new Map();

export const store = {
  user: null,
  csrf: '',
  groupName: 'Clash Hub',
  realtime: null,
  pollSeconds: 30,
  lastActivityId: 0,

  setSession(s) {
    this.user = s.user;
    this.csrf = s.csrf;
    this.groupName = s.group_name || 'Clash Hub';
    this.scoutRegion = s.scout_region || 'br';
    this.realtime = s.realtime || null;
    this.pollSeconds = s.poll_seconds || 30;
    this.lastActivityId = s.last_activity_id || 0;
    this.membersCanEditAll = s.permissions?.members_can_edit_all ?? true;
    this.canEditPriorities = s.permissions?.edit_priorities ?? false;
    emit('session', this);
  },

  get role() { return this.user?.role || 'member'; },
  get isAdmin() { return this.role === 'admin'; },
  get isStrategist() { return this.role === 'admin' || this.role === 'strategist'; },
};

export function on(event, fn) {
  if (!listeners.has(event)) listeners.set(event, new Set());
  listeners.get(event).add(fn);
  return () => listeners.get(event).delete(fn);
}

export function emit(event, payload) {
  for (const fn of listeners.get(event) || []) {
    try { fn(payload); } catch (e) { console.error(e); }
  }
}
