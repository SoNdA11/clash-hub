import { h, clear, brandMark } from '../core/dom.js';
import { api } from '../core/api.js';
import { store } from '../core/store.js';
import { field, laneSelect, onSubmit } from '../core/ui.js';
import { navigate } from '../core/router.js';

function card(title, lead, ...body) {
  return h('div', { class: 'auth-wrap' },
    h('div', { class: 'auth-card view-enter' },
      h('div', { class: 'brand' },
        brandMark(),
        h('div', null, h('div', { class: 'brand-name' }, store.groupName), h('div', { class: 'brand-sub' }, 'Team planner'))),
      h('h1', null, title),
      lead ? h('p', { class: 'lead' }, lead) : null,
      ...body));
}

export function loginView(root, { onAuthed }) {
  const form = h('form', { class: 'form', novalidate: true },
    h('div', { class: 'form-error', hidden: true }),
    field('Username', h('input', { name: 'username', autocomplete: 'username', required: true })),
    field('Password', h('input', { name: 'password', type: 'password', autocomplete: 'current-password', required: true })),
    h('button', { class: 'btn btn-primary', type: 'submit' }, 'Sign in'));
  onSubmit(form, async (data) => {
    const s = await api.post('/auth/login', data);
    onAuthed(s);
  });
  clear(root).append(card('Welcome back', 'Sign in to plan your next Clash.', form,
    h('p', { class: 'small muted', style: { textAlign: 'center', marginTop: '18px' } },
      'No account? Ask an admin for an invite link. Forgot your password? Ask an admin for a reset link.')));
}

export async function registerView(root, { query, onAuthed }) {
  const token = query.token || '';
  let invite;
  try {
    invite = await api.get('/auth/invite?token=' + encodeURIComponent(token));
  } catch (err) {
    clear(root).append(card('Invite not valid', err.message,
      h('button', { class: 'btn', onClick: () => navigate('/login') }, 'Go to sign in')));
    return;
  }
  const form = h('form', { class: 'form', novalidate: true },
    h('div', { class: 'form-error', hidden: true }),
    field('Username', h('input', { name: 'username', autocomplete: 'username' }), 'Used to sign in. Letters, numbers, _ . -'),
    field('Display name', h('input', { name: 'display_name', autocomplete: 'nickname' }), 'How the group sees you (e.g. your summoner name).'),
    field('Password', h('input', { name: 'password', type: 'password', autocomplete: 'new-password' }), 'At least 8 characters.'),
    h('div', { class: 'form-row' },
      field('Main role', laneSelect('primary_lane', '')),
      field('Secondary role', laneSelect('secondary_lane', ''))),
    h('button', { class: 'btn btn-primary', type: 'submit' }, 'Create account'));
  onSubmit(form, async (data) => {
    const s = await api.post('/auth/register', { ...data, token });
    history.replaceState(null, '', '#/');
    onAuthed(s);
  });
  clear(root).append(card('Join the group', `You were invited as ${invite.role}.`, form));
}

export async function resetView(root, { query, onAuthed }) {
  const token = query.token || '';
  let info;
  try {
    info = await api.get('/auth/reset?token=' + encodeURIComponent(token));
  } catch (err) {
    clear(root).append(card('Link not valid', err.message,
      h('button', { class: 'btn', onClick: () => navigate('/login') }, 'Go to sign in')));
    return;
  }
  const form = h('form', { class: 'form', novalidate: true },
    h('div', { class: 'form-error', hidden: true }),
    field('New password', h('input', { name: 'password', type: 'password', autocomplete: 'new-password' }), 'At least 8 characters.'),
    h('button', { class: 'btn btn-primary', type: 'submit' }, 'Set password & sign in'));
  onSubmit(form, async (data) => {
    const s = await api.post('/auth/reset', { ...data, token });
    history.replaceState(null, '', '#/');
    onAuthed(s);
  });
  clear(root).append(card('Choose a new password', `Account: ${info.display_name} (${info.username})`, form));
}

