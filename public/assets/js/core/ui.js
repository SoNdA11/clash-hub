// Toasts, modals and form helpers.
import { h, icon, clear } from './dom.js';
import { LANES, LANE_LABELS } from './dom.js';

export function toast(message, type = 'info', ms = 3500) {
  const box = document.getElementById('toasts');
  const el = h('div', { class: `toast toast-${type}`, role: 'status' }, message);
  box.append(el);
  setTimeout(() => { el.classList.add('leaving'); setTimeout(() => el.remove(), 300); }, ms);
}

export function toastError(err) {
  toast(err?.message || 'Something went wrong.', 'error', 5000);
}

/** Opens a modal. `build(close)` returns the body nodes. Returns { close }. */
export function modal(title, build, { wide = false, onClose } = {}) {
  const prevFocus = document.activeElement;
  const close = () => {
    backdrop.remove();
    document.removeEventListener('keydown', onKey);
    prevFocus?.focus?.();
    onClose?.();
  };
  // Escape closes only the topmost dialog (e.g. a champion picker opened from a form).
  const onKey = (e) => {
    if (e.key !== 'Escape') return;
    const open = document.querySelectorAll('.modal-backdrop');
    if (open[open.length - 1] === backdrop) close();
  };
  const box = h('div', { class: 'modal' + (wide ? ' modal-wide' : ''), role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
    h('div', { class: 'modal-head' },
      h('h2', null, title),
      h('button', { class: 'btn btn-ghost btn-icon', 'aria-label': 'Close', onClick: close }, icon('close'))),
    build(close));
  const backdrop = h('div', { class: 'modal-backdrop', onMousedown: (e) => { if (e.target === backdrop) close(); } }, box);
  document.body.append(backdrop);
  document.addEventListener('keydown', onKey);
  (box.querySelector('[autofocus]') ?? box.querySelector('input:not([hidden]), select, textarea, button:not(.btn-ghost)'))?.focus();
  return { close, box };
}

export function confirmDialog(title, message, { confirmLabel = 'Confirm', danger = false } = {}) {
  return new Promise((resolve) => {
    let done = false;
    const m = modal(title, (close) => [
      h('p', { class: 'muted' }, message),
      h('div', { class: 'modal-foot' },
        h('button', { class: 'btn', onClick: () => close() }, 'Cancel'),
        h('button', { class: 'btn ' + (danger ? 'btn-danger' : 'btn-primary'), onClick: () => { done = true; resolve(true); close(); } }, confirmLabel)),
    ], { onClose: () => { if (!done) resolve(false); } });
    return m;
  });
}

/** A labelled field. `control` is an input/select/textarea element with a name. */
export function field(label, control, hint) {
  const id = control.id || 'f_' + control.name + '_' + Math.random().toString(36).slice(2, 7);
  control.id = id;
  if (!control.classList.contains('check-input')) control.classList.add('input');
  return h('div', { class: 'field', dataset: { field: control.name } },
    h('label', { for: id }, label), control.type === 'password' ? passwordToggle(control) : control,
    hint ? h('div', { class: 'small muted' }, hint) : null,
    h('div', { class: 'field-error' }));
}

/** Wraps a password input with a show/hide button. */
function passwordToggle(input) {
  const btn = h('button', {
    type: 'button', class: 'password-toggle', 'aria-label': 'Show password', 'aria-pressed': 'false', title: 'Show password',
    onClick: () => {
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      const label = show ? 'Hide password' : 'Show password';
      btn.setAttribute('aria-pressed', String(show));
      btn.setAttribute('aria-label', label);
      btn.title = label;
      btn.replaceChildren(icon(show ? 'eye-off' : 'eye'));
      input.focus();
    },
  }, icon('eye'));
  return h('div', { class: 'password-wrap' }, input, btn);
}

export function laneSelect(name, value, { allowEmpty = true, emptyLabel = '— None —' } = {}) {
  return h('select', { name },
    allowEmpty ? h('option', { value: '' }, emptyLabel) : null,
    LANES.map((l) => h('option', { value: l, selected: l === value }, LANE_LABELS[l])));
}

/** Reads named controls of a form into an object. */
export function formData(form) {
  const out = {};
  for (const el of form.elements) {
    if (!el.name) continue;
    if (el.type === 'checkbox') out[el.name] = el.checked;
    else out[el.name] = el.value;
  }
  return out;
}

/** Shows server-side 422 errors next to fields, or a general message. */
export function showErrors(form, err) {
  clearErrors(form);
  const errors = err?.fieldErrors || {};
  let placed = false;
  for (const [name, msg] of Object.entries(errors)) {
    const f = form.querySelector(`[data-field="${CSS.escape(name)}"]`);
    if (f) {
      f.classList.add('has-error');
      f.querySelector('.field-error').textContent = msg;
      placed = true;
    }
  }
  if (!placed) {
    const box = form.querySelector('.form-error') || form.prepend(h('div', { class: 'form-error' })) || form.querySelector('.form-error');
    box.textContent = err?.message || 'Something went wrong.';
    box.hidden = false;
  }
}

export function clearErrors(form) {
  form.querySelectorAll('.has-error').forEach((f) => f.classList.remove('has-error'));
  form.querySelectorAll('.field-error').forEach((e) => { e.textContent = ''; });
  form.querySelectorAll('.form-error').forEach((e) => { e.hidden = true; });
}

/** Wraps an async submit: disables the button, shows errors. */
export function onSubmit(form, handler) {
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = form.querySelector('[type=submit]');
    clearErrors(form);
    if (btn) btn.disabled = true;
    try {
      await handler(formData(form));
    } catch (err) {
      showErrors(form, err);
    } finally {
      if (btn) btn.disabled = false;
    }
  });
  return form;
}

export function copyBox(value) {
  const input = h('input', { class: 'input', value, readonly: true, onFocus: (e) => e.target.select() });
  return h('div', { class: 'copy-box' }, input,
    h('button', {
      class: 'btn', type: 'button', onClick: async () => {
        try { await navigator.clipboard.writeText(value); toast('Copied to clipboard', 'success'); }
        catch { input.select(); toast('Press Ctrl+C to copy', 'info'); }
      },
    }, icon('copy'), 'Copy'));
}

export function loading(container) {
  clear(container).append(h('div', { class: 'loading' }, h('div', { class: 'spinner' })));
}

export function roleBadge(role) {
  return h('span', { class: `badge badge-${role}` }, role);
}
