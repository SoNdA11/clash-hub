// Fetch wrapper: JSON in/out, CSRF header, consistent errors.
import { store, emit } from './store.js';

export class ApiError extends Error {
  constructor(status, data) {
    super(data?.error || `Request failed (${status})`);
    this.status = status;
    this.data = data || {};
  }
  get fieldErrors() { return this.data.errors || {}; }
  get isConflict() { return this.status === 409; }
}

async function request(method, path, body, retried = false) {
  const opts = { method, headers: { Accept: 'application/json' }, credentials: 'same-origin' };
  if (method !== 'GET') opts.headers['X-CSRF-Token'] = store.csrf;
  if (store.socketId) opts.headers['X-Socket-Id'] = store.socketId; // our own tab won't get an echo
  if (body instanceof FormData) {
    opts.body = body; // multipart: the browser sets Content-Type with the boundary
  } else if (body !== undefined) {
    opts.headers['Content-Type'] = 'application/json';
    opts.body = JSON.stringify(body);
  }
  let res;
  try {
    res = await fetch('/api' + path, opts);
  } catch {
    emit('network', false);
    throw new ApiError(0, { error: 'Network error. Check your connection.' });
  }
  emit('network', true);
  const data = await res.json().catch(() => ({}));
  if (res.ok) return data;

  // Stale CSRF token (e.g. session rotated in another tab): refresh once and retry.
  if (res.status === 403 && data.code === 'csrf' && !retried) {
    const s = await fetch('/api/auth/session', { credentials: 'same-origin' }).then((r) => r.json());
    store.csrf = s.csrf;
    return request(method, path, body, true);
  }
  if (res.status === 401 && store.user) {
    store.user = null;
    emit('unauthorized');
  }
  throw new ApiError(res.status, data);
}

export const api = {
  get: (p) => request('GET', p),
  post: (p, b = {}) => request('POST', p, b),
  patch: (p, b = {}) => request('PATCH', p, b),
  put: (p, b = {}) => request('PUT', p, b),
  del: (p) => request('DELETE', p),
  upload: (p, formData) => request('POST', p, formData),
};
