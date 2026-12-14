// Links to public stats sites for opponent Riot IDs. The user's own browser opens them
// (no scraping, no API key): op.gg multi-search shows all 5 players side by side.

const UGG = { br: 'br1', na: 'na1', euw: 'euw1', eune: 'eun1', lan: 'la1', las: 'la2', oce: 'oc1', kr: 'kr', jp: 'jp1', tr: 'tr1', me: 'me1' };
export const REGIONS = Object.keys(UGG);

/** "Name#TAG" -> { name, tag } (null if malformed). */
export function splitRiotId(id) {
  const m = /^(.+?)\s*#\s*([\p{L}\p{N}]{2,5})$/u.exec((id || '').trim());
  return m ? { name: m[1].trim(), tag: m[2] } : null;
}

const enc = encodeURIComponent;

export const scoutLinks = {
  opggMulti: (ids, region) => `https://op.gg/lol/multisearch/${region}?summoners=${enc(ids.join(','))}`,
  uggMulti: (ids, region) => `https://u.gg/lol/multisearch?summoners=${enc(ids.map((i) => i.replace('#', '-')).join(','))}&region=${UGG[region] || region}`,
  opgg: ({ name, tag }, region) => `https://op.gg/lol/summoners/${region}/${enc(name)}-${enc(tag)}`,
  ugg: ({ name, tag }, region) => `https://u.gg/lol/profile/${UGG[region] || region}/${enc(name.toLowerCase())}-${enc(tag.toLowerCase())}/overview`,
  dpm: ({ name, tag }) => `https://dpm.lol/${enc(name)}-${enc(tag)}`,
};

/** Extracts Riot IDs from pasted text (lobby chat, a list, commas…). */
export function parseRiotIds(text) {
  const out = [];
  const re = /([^\n\r,;#]{3,16}?)\s*#\s*([\p{L}\p{N}]{2,5})(?![\p{L}\p{N}])/gu;
  for (const m of text.matchAll(re)) {
    const name = m[1].replace(/^.*?(joined the lobby|entrou no lobby|:)\s*/i, '').trim();
    const id = `${name}#${m[2]}`;
    if (name.length >= 3 && !out.includes(id)) out.push(id);
  }
  return out.slice(0, 5);
}
