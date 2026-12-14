import { h, clear, icon, laneTag } from '../core/dom.js';
import { api } from '../core/api.js';
import { store, emit } from '../core/store.js';
import { field, laneSelect, onSubmit, toast, toastError, roleBadge, confirmDialog } from '../core/ui.js';
import { avatar } from '../components/avatar.js';
import { championPicker } from '../components/champion-picker.js';

export function profileView(root) {
  const u = store.user;
  let avatarId = u.avatar_champion_id;
  const preview = h('div');
  const renderPreview = () => clear(preview).append(avatar({ ...u, avatar_champion_id: avatarId }, 'lg'));
  renderPreview();

  // Uploaded photo: sent right away (separate from "Save profile"), shown instead of the champion.
  const MAX_BYTES = 8 * 1024 * 1024;
  const fileInput = h('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp', hidden: true });
  const photoError = h('div', { class: 'field-error' });
  const afterPhotoChange = (user, message) => {
    store.user = user;
    emit('profile', user);
    toast(message, 'success');
    profileView(root);
  };
  fileInput.addEventListener('change', async () => {
    const file = fileInput.files[0];
    fileInput.value = '';
    photoError.textContent = '';
    if (!file) return;
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) { photoError.textContent = 'Use a JPEG, PNG or WebP image.'; return; }
    if (file.size > MAX_BYTES) { photoError.textContent = 'The photo is too large (max 8 MB).'; return; }
    const local = URL.createObjectURL(file);
    clear(preview).append(h('span', { class: 'avatar avatar-lg uploading' }, h('img', { src: local, alt: '' })));
    const fd = new FormData();
    fd.append('photo', file);
    try {
      const res = await api.upload('/me/avatar', fd);
      afterPhotoChange(res.user, 'Photo updated');
    } catch (err) {
      renderPreview();
      photoError.textContent = err.fieldErrors?.photo || err.message;
    } finally {
      URL.revokeObjectURL(local);
    }
  });
  const removePhoto = async () => {
    if (!await confirmDialog('Remove photo', 'Your champion avatar (or initials) will be shown instead.', { confirmLabel: 'Remove' })) return;
    try { afterPhotoChange((await api.del('/me/avatar')).user, 'Photo removed'); } catch (err) { toastError(err); }
  };

  const form = h('form', { class: 'form', novalidate: true },
    h('div', { class: 'form-error', hidden: true }),
    h('div', { class: 'avatar-editor' }, preview,
      h('div', { class: 'avatar-actions' },
        h('div', { class: 'row' },
          h('button', { class: 'btn', type: 'button', onClick: () => fileInput.click() }, icon('upload'), u.avatar_url ? 'Change photo' : 'Upload photo'),
          u.avatar_url ? h('button', { class: 'btn btn-ghost', type: 'button', onClick: removePhoto }, 'Remove photo') : null,
          h('button', {
            class: 'btn btn-ghost', type: 'button', onClick: () => championPicker({
              title: 'Choose your champion avatar', onPick: (c) => { avatarId = c?.id ?? null; renderPreview(); }, allowClear: true,
            }),
          }, 'Champion avatar')),
        h('div', { class: 'small muted' }, u.avatar_url
          ? 'Your photo is shown to the group. The champion avatar is used if you remove it.'
          : 'JPEG, PNG or WebP, up to 8 MB. It is cropped to a square and only visible to the group.'),
        photoError, fileInput)),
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
