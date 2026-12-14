import { h, clear, icon, laneTag, timeAgo, formatDate } from '../core/dom.js';
import { api } from '../core/api.js';
import { store } from '../core/store.js';
import { field, laneSelect, onSubmit, toast, toastError, modal, confirmDialog, copyBox, roleBadge, loading } from '../core/ui.js';
import { avatar } from '../components/avatar.js';
import { championPicker } from '../components/champion-picker.js';

export async function membersView(root, ctx) {
  loading(root);
  const [{ players }, admin] = await Promise.all([
    api.get('/players'),
    store.isAdmin ? Promise.all([api.get('/admin/users'), api.get('/admin/invites')]) : null,
  ]);
  const accounts = players.filter((p) => !p.is_guest);
  const guests = players.filter((p) => p.is_guest);

  const page = h('div', { class: 'view-enter' });
  page.append(
    h('section', { class: 'panel' },
      h('div', { class: 'panel-head' }, h('h2', null, `Players (${accounts.length})`)),
      h('div', { class: 'grid grid-3' }, accounts.map((p) => playerCard(p)))),
    h('section', { class: 'panel' },
      h('div', { class: 'panel-head' },
        h('h2', null, `Guest players (${guests.length})`),
        store.isStrategist ? h('button', { class: 'btn btn-primary', onClick: () => guestForm(null, ctx.refresh) }, icon('plus'), 'Add guest') : null),
      h('p', { class: 'muted small' }, 'Guests have no account. Strategists create them to fill a LineUp position with any champion.'),
      guests.length
        ? h('div', { class: 'grid grid-3' }, guests.map((g) => playerCard(g, store.isStrategist ? [
          h('button', { class: 'btn btn-ghost btn-icon', title: 'Edit', 'aria-label': `Edit ${g.name}`, onClick: () => guestForm(g, ctx.refresh) }, icon('edit')),
          h('button', {
            class: 'btn btn-ghost btn-icon', title: 'Delete', 'aria-label': `Delete ${g.name}`, onClick: async () => {
              if (!await confirmDialog('Delete guest player', `Remove ${g.name}? They will be cleared from lineups.`, { confirmLabel: 'Delete', danger: true })) return;
              try { await api.del(`/players/${g.id}`); toast('Guest removed', 'success'); ctx.refresh(); } catch (e) { toastError(e); }
            },
          }, icon('trash')),
        ] : [])))
        : h('div', { class: 'empty' }, 'No guest players yet.')));

  if (admin) {
    const [{ users }, { invites }] = admin;
    page.append(usersPanel(users, ctx), invitesPanel(invites, ctx));
  }
  clear(root).append(page);
}

function playerCard(p, actions = []) {
  return h('div', { class: 'player-card', dataset: { entity: `player:${p.id}` } },
    avatar(p),
    h('div', { class: 'grow' },
      h('strong', null, p.name),
      h('div', { class: 'row small' }, laneTag(p.primary_lane), p.secondary_lane ? laneTag(p.secondary_lane) : null,
        p.is_guest ? h('span', { class: 'badge badge-guest' }, 'guest') : (p.role && p.role !== 'member' ? roleBadge(p.role) : null)),
      p.notes ? h('div', { class: 'small muted' }, p.notes) : null),
    ...actions);
}

const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const PHOTO_MAX_BYTES = 8 * 1024 * 1024;

function guestForm(guest, refresh) {
  modal(guest ? 'Edit guest player' : 'New guest player', (close) => {
    // Photo and champion avatar are applied when the form is saved (a new guest needs an id first).
    let avatarId = guest?.avatar_champion_id ?? null;
    let photo = null;          // File chosen in this dialog
    let removePhoto = false;   // existing photo marked for removal
    let previewUrl = null;
    const nameInput = h('input', { name: 'name', value: guest?.name || '', autofocus: true });
    const preview = h('div');
    const actions = h('div', { class: 'row' });
    const photoError = h('div', { class: 'field-error' });
    const fileInput = h('input', { type: 'file', accept: PHOTO_TYPES.join(','), hidden: true });
    const hasPhoto = () => !!photo || (!!guest?.avatar_url && !removePhoto);

    const render = () => {
      const person = { name: nameInput.value || '?', avatar_champion_id: avatarId, avatar_url: photo ? previewUrl : (removePhoto ? null : guest?.avatar_url) };
      clear(preview).append(avatar(person, 'lg'));
      clear(actions).append(
        h('button', { class: 'btn', type: 'button', onClick: () => fileInput.click() }, icon('upload'), hasPhoto() ? 'Change photo' : 'Upload photo'),
        hasPhoto() ? h('button', { class: 'btn btn-ghost', type: 'button', onClick: () => {
          if (photo) { URL.revokeObjectURL(previewUrl); photo = null; previewUrl = null; } else removePhoto = true;
          render();
        } }, 'Remove photo') : null,
        h('button', { class: 'btn btn-ghost', type: 'button', onClick: () => championPicker({
          title: 'Champion avatar', allowClear: true, onPick: (c) => { avatarId = c?.id ?? null; render(); },
        }) }, 'Champion avatar'));
    };
    fileInput.addEventListener('change', () => {
      const file = fileInput.files[0];
      fileInput.value = '';
      photoError.textContent = '';
      if (!file) return;
      if (!PHOTO_TYPES.includes(file.type)) { photoError.textContent = 'Use a JPEG, PNG or WebP image.'; return; }
      if (file.size > PHOTO_MAX_BYTES) { photoError.textContent = 'The photo is too large (max 8 MB).'; return; }
      if (previewUrl) URL.revokeObjectURL(previewUrl);
      photo = file; previewUrl = URL.createObjectURL(file); removePhoto = false;
      render();
    });
    nameInput.addEventListener('input', () => { if (!hasPhoto() && !avatarId) render(); });
    render();

    const form = h('form', { class: 'form', novalidate: true },
      h('div', { class: 'form-error', hidden: true }),
      h('div', { class: 'avatar-editor' }, preview,
        h('div', { class: 'avatar-actions' }, actions,
          h('div', { class: 'small muted' }, 'Photo (JPEG, PNG or WebP, up to 8 MB) or a champion portrait. Saved with the form.'),
          photoError, fileInput)),
      field('Name', nameInput),
      h('div', { class: 'form-row' },
        field('Main role', laneSelect('primary_lane', guest?.primary_lane)),
        field('Secondary role', laneSelect('secondary_lane', guest?.secondary_lane))),
      field('Notes', h('textarea', { name: 'notes', rows: 2 }, guest?.notes || '')),
      h('div', { class: 'modal-foot' },
        h('button', { class: 'btn', type: 'button', onClick: close }, 'Cancel'),
        h('button', { class: 'btn btn-primary', type: 'submit' }, guest ? 'Save' : 'Create')));
    onSubmit(form, async (data) => {
      const body = { ...data, avatar_champion_id: avatarId };
      const saved = guest
        ? (await api.patch(`/players/${guest.id}`, { ...body, version: guest.version })).player
        : (await api.post('/players', body)).player;
      let photoFailed = null;
      try {
        if (photo) {
          const fd = new FormData();
          fd.append('photo', photo);
          await api.upload(`/players/${saved.id}/avatar`, fd);
        } else if (removePhoto) {
          await api.del(`/players/${saved.id}/avatar`);
        }
      } catch (err) { photoFailed = err; }
      if (previewUrl) URL.revokeObjectURL(previewUrl);
      close();
      refresh();
      if (photoFailed) toastError(new Error(`${saved.name} was saved, but the photo was not: ${photoFailed.fieldErrors?.photo || photoFailed.message}`));
      else toast(guest ? 'Guest updated' : 'Guest created', 'success');
    });
    return form;
  });
}

function usersPanel(users, ctx) {
  const rows = users.map((u) => {
    const roleSel = h('select', { class: 'input', style: { width: 'auto' }, 'aria-label': `Role of ${u.display_name}`, disabled: !u.is_active },
      ['member', 'strategist', 'admin'].map((r) => h('option', { value: r, selected: r === u.role }, r)));
    const save = async (patch) => {
      try {
        await api.patch(`/admin/users/${u.id}`, { role: u.role, is_active: !!u.is_active, version: u.version, ...patch });
        toast('User updated', 'success');
      } catch (e) { toastError(e); }
      ctx.refresh();
    };
    roleSel.addEventListener('change', () => save({ role: roleSel.value }));
    return h('tr', null,
      h('td', null, h('div', { class: 'row' }, avatar(u, 'sm'), h('div', null, h('strong', null, u.display_name), h('div', { class: 'small muted' }, u.username)))),
      h('td', null, u.is_active ? roleSel : h('span', { class: 'badge badge-off' }, 'removed')),
      h('td', { class: 'small muted', dataset: { label: 'Last sign-in' } }, u.last_login_at ? timeAgo(u.last_login_at) : 'never'),
      h('td', null, h('div', { class: 'row' },
        u.is_active ? h('button', {
          class: 'btn btn-sm', title: 'Generate password reset link', onClick: async () => {
            try {
              const res = await api.post(`/admin/users/${u.id}/reset-link`);
              modal('Password reset link', () => [
                h('p', { class: 'muted' }, `Send this link to ${u.display_name}. It works once and expires in ${res.expires_in_minutes} minutes.`),
                copyBox(res.url)]);
            } catch (e) { toastError(e); }
          },
        }, icon('key'), 'Reset link') : null,
        u.avatar_url && u.id !== store.user.id ? h('button', {
          class: 'btn btn-sm', title: 'Remove this member\'s photo', onClick: async () => {
            if (!await confirmDialog('Remove photo', `Remove ${u.display_name}'s photo? They can upload a new one.`, { confirmLabel: 'Remove', danger: true })) return;
            try { await api.del(`/admin/users/${u.id}/avatar`); toast('Photo removed', 'success'); } catch (e) { toastError(e); }
            ctx.refresh();
          },
        }, 'Remove photo') : null,
        u.id !== store.user.id ? h('button', {
          class: 'btn btn-sm ' + (u.is_active ? 'btn-danger' : ''), onClick: async () => {
            if (u.is_active && !await confirmDialog('Remove member', `${u.display_name} will be signed out and can no longer sign in. Their history is kept.`, { confirmLabel: 'Remove', danger: true })) return;
            save({ is_active: !u.is_active });
          },
        }, u.is_active ? 'Remove' : 'Restore') : null)));
  });
  return h('section', { class: 'panel' },
    h('div', { class: 'panel-head' }, h('h2', null, 'Accounts'), h('span', { class: 'badge badge-admin' }, 'admin')),
    h('div', { class: 'table-wrap' }, h('table', { class: 'table table-stack' },
      h('thead', null, h('tr', null, h('th', null, 'User'), h('th', null, 'Role'), h('th', null, 'Last sign-in'), h('th', null, ''))),
      h('tbody', null, rows))));
}

function invitesPanel(invites, ctx) {
  const create = () => modal('Invite a member', (close) => {
    const form = h('form', { class: 'form', novalidate: true },
      h('div', { class: 'form-error', hidden: true }),
      field('Role', h('select', { name: 'role' }, ['member', 'strategist', 'admin'].map((r) => h('option', { value: r }, r)))),
      field('Note (optional)', h('input', { name: 'note', placeholder: 'e.g. "for Larissa"' })),
      h('div', { class: 'modal-foot' },
        h('button', { class: 'btn', type: 'button', onClick: close }, 'Cancel'),
        h('button', { class: 'btn btn-primary', type: 'submit' }, 'Create invite link')));
    onSubmit(form, async (data) => {
      const res = await api.post('/admin/invites', data);
      clear(form).append(
        h('p', { class: 'muted' }, `Send this link privately. It can be used once and expires in ${res.expires_in_hours} hours. It will not be shown again.`),
        copyBox(res.url),
        h('div', { class: 'modal-foot' }, h('button', { class: 'btn btn-primary', type: 'button', onClick: close }, 'Done')));
      ctx.refresh();
    });
    return form;
  });

  return h('section', { class: 'panel' },
    h('div', { class: 'panel-head' }, h('h2', null, 'Invites'),
      h('button', { class: 'btn btn-primary', onClick: create }, icon('link'), 'New invite')),
    invites.length ? h('div', { class: 'list' }, invites.map((i) => h('div', { class: 'list-item' },
      h('div', { class: 'grow' },
        h('div', null, roleBadge(i.role), ' ', i.note || h('span', { class: 'muted' }, 'no note')),
        h('div', { class: 'small muted' }, `by ${i.created_by_name} · ${formatDate(i.created_at)}`, i.used_by_name ? ` · used by ${i.used_by_name}` : '')),
      h('span', { class: 'badge' + (i.status === 'pending' ? ' badge-strategist' : ' badge-off') }, i.status),
      i.status === 'pending' ? h('button', {
        class: 'btn btn-sm btn-danger', onClick: async () => {
          try { await api.del(`/admin/invites/${i.id}`); toast('Invite revoked', 'success'); ctx.refresh(); } catch (e) { toastError(e); }
        },
      }, 'Revoke') : null)))
      : h('div', { class: 'empty' }, 'No invites yet.'));
}
