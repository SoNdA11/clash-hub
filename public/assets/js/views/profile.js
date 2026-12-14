import { h, clear, laneTag } from '../core/dom.js';
import { api } from '../core/api.js';
import { store, emit } from '../core/store.js';
import { field, laneSelect, onSubmit, toast, roleBadge } from '../core/ui.js';
import { avatar } from '../components/avatar.js';
import { championPicker } from '../components/champion-picker.js';

export function profileView(root) {
  const u = store.user;
  let avatarId = u.avatar_champion_id;
  const preview = h('div');
  const renderPreview = () => clear(preview).append(avatar({ ...u, avatar_champion_id: avatarId }, 'lg'));
  renderPreview();

  const form = h('form', { class: 'form', novalidate: true },
    h('div', { class: 'form-error', hidden: true }),
    h('div', { class: 'row' }, preview,
      h('button', {
        class: 'btn', type: 'button', onClick: () => championPicker({
          title: 'Choose your avatar', onPick: (c) => { avatarId = c?.id ?? null; renderPreview(); }, allowClear: true,
        }),
      }, 'Change avatar')),
    field('Display name', h('input', { name: 'display_name', value: u.display_name })),
    h('div', { class: 'form-row' },
      field('Main role', laneSelect('primary_lane', u.primary_lane)),
      field('Secondary role', laneSelect('secondary_lane', u.secondary_lane))),
    h('div', { class: 'row' }, h('button', { class: 'btn btn-primary', type: 'submit' }, 'Save profile')));

  onSubmit(form, async (data) => {
    const res = await api.patch('/me', { ...data, avatar_champion_id: avatarId, version: store.user.version });
    store.user = res.user;
    emit('profile', res.user);
    toast('Profile saved', 'success');
    profileView(root);
  });

  const pw = h('form', { class: 'form', novalidate: true },
    h('div', { class: 'form-error', hidden: true }),
    field('Current password', h('input', { name: 'current_password', type: 'password', autocomplete: 'current-password' })),
    field('New password', h('input', { name: 'new_password', type: 'password', autocomplete: 'new-password' }), 'At least 8 characters. Other devices will be signed out.'),
    h('div', { class: 'row' }, h('button', { class: 'btn', type: 'submit' }, 'Change password')));
  onSubmit(pw, async (data) => {
    await api.post('/me/password', data);
    const s = await api.get('/auth/session');
    store.csrf = s.csrf;
    pw.reset();
    toast('Password changed', 'success');
  });

  clear(root).append(h('div', { class: 'grid grid-2 view-enter' },
    h('section', { class: 'panel' },
      h('div', { class: 'panel-head' }, h('h2', null, 'Profile'), roleBadge(u.role)),
      h('p', { class: 'muted small' }, `Signed in as ${u.username} · `, laneTag(u.primary_lane)),
      form),
    h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Password')), pw)));
}
