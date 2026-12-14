// Hash router: '#/path?x=1' -> registered view. Views receive (container, ctx).

const routes = [];
let current = null;
let notFound = null;

export function route(pattern, view, opts = {}) {
  const keys = [];
  const re = new RegExp('^' + pattern.replace(/:(\w+)/g, (_, k) => { keys.push(k); return '([^/]+)'; }) + '$');
  routes.push({ re, keys, view, opts });
}

export function setNotFound(view) { notFound = view; }

export function parseHash() {
  const raw = location.hash.replace(/^#/, '') || '/';
  const [path, qs] = raw.split('?');
  return { path, query: Object.fromEntries(new URLSearchParams(qs || '')) };
}

export function navigate(path) {
  if (location.hash === '#' + path) window.dispatchEvent(new HashChangeEvent('hashchange'));
  else location.hash = path;
}

export function resolve() {
  const { path, query } = parseHash();
  for (const r of routes) {
    const m = path.match(r.re);
    if (m) {
      const params = Object.fromEntries(r.keys.map((k, i) => [k, decodeURIComponent(m[i + 1])]));
      return { ...r, params, query, path };
    }
  }
  return { view: notFound, params: {}, query, path, opts: {} };
}

/** Lets the active view clean up (timers, subscriptions) before the next one renders. */
export function setCurrentCleanup(fn) { current = fn; }
export function runCleanup() {
  if (typeof current === 'function') current();
  current = null;
}
