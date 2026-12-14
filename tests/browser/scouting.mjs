import { browser, base, out, ADMIN_USER, ADMIN_PASS, apiCall } from './lib.mjs';
const errors = [];
const mk = async () => { const c = await browser.newContext({ viewport: { width: 1360, height: 900 }, permissions: ['clipboard-read', 'clipboard-write'] }); const p = await c.newPage(); p.on('pageerror', (e) => errors.push(e.message)); return p; };
const login = async (p, u, pw) => { await p.goto(base + '/#/login'); await p.fill('input[name=username]', u); await p.fill('input[name=password]', pw); await p.click('button[type=submit]'); await p.waitForSelector('.sidebar'); };
const step = async (name, fn) => { try { const r = await fn(); console.log('ok  ', name, r || ''); } catch (e) { console.log('FAIL', name, e.message.split('\n')[0]); await A.screenshot({ path: out + '/s5-fail.png' }); } };

const A = await mk(); await login(A, ADMIN_USER, ADMIN_PASS);
const ev = (await apiCall(A, 'POST', '/clash-events', { name: 'Scout test' })).data.event;
const match = (await apiCall(A, 'POST', `/clash-events/${ev.id}/matches`, { label: 'Round 1', opponent: 'Team Y' })).data.match;
const inv = await apiCall(A, 'POST', '/admin/invites', { role: 'member' });
const B = await mk();
const un = 'scout_' + Math.random().toString(36).slice(2, 7);
await B.goto(inv.data.url.replace(/^https?:\/\/[^/]+/, base)); await B.waitForSelector('input[name=username]');
await B.fill('input[name=username]', un); await B.fill('input[name=display_name]', 'Bia'); await B.fill('input[name=password]', 'biapass1234');
await B.click('button[type=submit]'); await B.waitForSelector('.sidebar');
await B.goto(`${base}/#/draft?match=${match.id}`); await B.waitForSelector('.scout-form');

await step('paste lobby chat fills 5 fields', async () => {
  await A.goto(`${base}/#/draft?match=${match.id}`); await A.waitForSelector('.scout-form');
  const lobby = 'Fulano #BR1 joined the lobby\nCiclano Zé #1234 joined the lobby\nBeltrano#BR1 joined the lobby\nxXx Ninja xXx #ABC joined the lobby\nÚltimo Ádc #br1 joined the lobby';
  await A.evaluate((t) => {
    const inp = document.querySelector('.scout-form input');
    const dt = new DataTransfer(); dt.setData('text', t);
    inp.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
  }, lobby);
  const vals = await A.$$eval('.scout-form input', (els) => els.map((e) => e.value));
  if (vals[4] !== 'Último Ádc#br1') throw new Error(JSON.stringify(vals));
});
await step('save shows op.gg multi-search + per-player links', async () => {
  await A.click('button:has-text("Save opponents")');
  await A.waitForSelector('a:has-text("op.gg multi-search (5)")');
  const href = await A.getAttribute('a:has-text("op.gg multi-search (5)")', 'href');
  const chips = await A.$$eval('.scout-links a', (els) => els.length);
  await A.screenshot({ path: out + '/s5-scout.png' });
  return `${chips} profile links; ${href.slice(0, 70)}…`;
});
await step('B sees the opponents live', async () => {
  const t0 = Date.now();
  await B.waitForSelector('a:has-text("op.gg multi-search (5)")', { timeout: 45000 });
  return `latency ${Date.now() - t0}ms`;
});
await step('B typing is not wiped by a live update', async () => {
  await B.fill('.scout-form input >> nth=1', 'Typing Now#BR1');
  await apiCall(A, 'POST', '/draft', { champion_id: 266, kind: 'ban', clash_match_id: match.id, reason: 'live' });
  await B.waitForSelector('.live-banner', { timeout: 45000 });
  const v = await B.inputValue('.scout-form input >> nth=1');
  if (v !== 'Typing Now#BR1') throw new Error('wiped: ' + v);
});
await step('invalid ID highlighted', async () => {
  await A.fill('.scout-form input >> nth=2', 'no tag here');
  await A.click('button:has-text("Save opponents")');
  await A.waitForSelector('.scout-row.has-error');
});
await step('mobile layout', async () => { await A.setViewportSize({ width: 390, height: 844 }); await A.goto(`${base}/#/draft?match=${match.id}`); await A.waitForSelector('.scout-form'); await A.waitForTimeout(400); await A.screenshot({ path: out + '/s5-mobile.png' }); });
if (errors.length) console.log('FAIL', 'JavaScript errors:\n' + errors.join('\n')); else console.log('ok  ', 'no JavaScript errors');
await browser.close();
