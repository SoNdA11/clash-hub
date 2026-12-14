// Champion catalog (from Riot Data Dragon, cached by our backend). Loaded once per session.
import { api } from './api.js';

const CDN = 'https://ddragon.leagueoflegends.com/cdn';
let list = [];
let byId = new Map();
let version = '';
let loadingPromise = null;

export const champions = {
  async load(force = false) {
    if (list.length && !force) return list;
    loadingPromise ??= api.get('/champions').then((d) => {
      list = d.champions || [];
      version = d.version || '';
      byId = new Map(list.map((c) => [c.id, c]));
      return list;
    }).catch(() => list).finally(() => { loadingPromise = null; });
    return loadingPromise;
  },
  all: () => list,
  byId: (id) => byId.get(Number(id)) || null,
  get version() { return version; },
  portrait: (c) => `${CDN}/${version || c.ddragon_version}/img/champion/${encodeURIComponent(c.image)}`,
  splash: (c) => `${CDN}/img/champion/splash/${encodeURIComponent(c.ddragon_id)}_0.jpg`,
  search(q) {
    const s = q.trim().toLowerCase();
    if (!s) return list;
    return list.filter((c) => c.name.toLowerCase().includes(s) || c.ddragon_id.toLowerCase().includes(s));
  },
};
