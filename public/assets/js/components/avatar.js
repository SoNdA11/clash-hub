import { h } from '../core/dom.js';
import { champions } from '../core/champions.js';

/** Player/user avatar: uploaded photo, else chosen champion portrait, else initials. */
export function avatar(person, size = '') {
  const name = person?.display_name || person?.name || '?';
  const champ = person?.avatar_champion_id ? champions.byId(person.avatar_champion_id) : null;
  const cls = 'avatar' + (size ? ` avatar-${size}` : '');
  if (person?.avatar_url) return h('span', { class: cls }, h('img', { class: 'photo', src: person.avatar_url, alt: '', loading: 'lazy' }));
  if (champ) return h('span', { class: cls }, h('img', { src: champions.portrait(champ), alt: '', loading: 'lazy' }));
  const words = name.match(/[\p{L}\p{N}]+/gu) || ['?'];
  const initials = words.map((w) => w[0]).join('').slice(0, 2).toUpperCase();
  return h('span', { class: cls, 'aria-hidden': 'true' }, initials);
}
