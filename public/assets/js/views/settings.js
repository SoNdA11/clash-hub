import { h, clear, icon } from '../core/dom.js';
import { api } from '../core/api.js';
import { store, emit } from '../core/store.js';
import { field, onSubmit, toast, toastError, loading } from '../core/ui.js';
import { champions } from '../core/champions.js';
import { REGIONS } from '../components/scout-links.js';

export async function settingsView(root) {
  loading(root);
  const { settings } = await api.get('/admin/settings');
  await champions.load();

  const check = (name, label, hint) => h('label', { class: 'check' },
    h('input', { type: 'checkbox', name, class: 'check-input', checked: settings[name] === '1' }),
    h('span', null, label, h('div', { class: 'small muted' }, hint)));

  const form = h('form', { class: 'form', novalidate: true },
    h('div', { class: 'form-error', hidden: true }),
    field('Group name', h('input', { name: 'group_name', value: settings.group_name || '' })),
    field('Server for opponent links', h('select', { name: 'scout_region' },
      REGIONS.map((r) => h('option', { value: r, selected: (settings.scout_region || 'br') === r }, r.toUpperCase()))), 'Used for op.gg / u.gg links in Opponent scouting.'),
    check('members_can_edit_all_compositions', 'Members can edit any composition and lineup', 'Off: members edit only what they created. Strategists and admins can always edit.'),
    check('members_can_edit_priorities', 'Members can edit bans & priorities', 'Off: only strategists and admins can change the draft plan.'),
    h('div', { class: 'row' }, h('button', { class: 'btn btn-primary', type: 'submit' }, 'Save settings')));
  onSubmit(form, async (data) => {
    await api.patch('/admin/settings', data);
    store.groupName = data.group_name;
    store.scoutRegion = data.scout_region;
    emit('session', store);
    toast('Settings saved', 'success');
  });

  const status = h('p', { class: 'muted' }, `Patch ${champions.version || '—'} · ${champions.all().length} champions`);
  const syncBtn = h('button', {
    class: 'btn btn-blue', onClick: async () => {
      syncBtn.disabled = true;
      try {
        const res = await api.post('/admin/champions/sync', { force: false });
        await champions.load(true);
        emit('champions');
        status.textContent = `Patch ${res.version} · ${res.count} champions`;
        toast(res.changed ? `Updated to patch ${res.version}` : 'Already up to date', 'success');
      } catch (e) { toastError(e); } finally { syncBtn.disabled = false; }
    },
  }, icon('activity'), 'Check for new patch');

  clear(root).append(h('div', { class: 'grid grid-2 view-enter' },
    h('section', { class: 'panel' }, h('div', { class: 'panel-head' }, h('h2', null, 'Group')), form),
    h('section', { class: 'panel' },
      h('div', { class: 'panel-head' }, h('h2', null, 'Champion data')),
      h('p', { class: 'small muted' }, 'Names and portraits come from Riot Data Dragon. New champions appear after a sync (also runs daily via cron).'),
      status, syncBtn,
      h('div', { class: 'nav-sep' }),
      h('h3', null, 'Backup'),
      h('p', { class: 'small muted' }, 'Download everything the group created as a JSON file.'),
      h('a', { class: 'btn', href: '/api/admin/export', download: '' }, 'Export JSON'))));
}
