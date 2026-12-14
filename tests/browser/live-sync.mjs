import { browser, base, out, ADMIN_USER, ADMIN_PASS, apiCall } from './lib.mjs';
const errors = [];
async function newUser() {
  const ctx = await browser.newContext({ viewport: { width: 1360, height: 900 } });
  const page = await ctx.newPage();
  page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
  return page;
}
const step = async (name, fn) => { const t = Date.now(); try { const extra = await fn(); console.log('ok  ', name, extra || '', `(${Date.now() - t}ms)`); } catch (e) { console.log('FAIL', name, e.message.split('\n')[0]); await A.screenshot({ path: out + '/s4-fail.png' }); } };

const A = await newUser();
await A.goto(base + '/#/login');
await A.fill('input[name=username]', ADMIN_USER); await A.fill('input[name=password]', ADMIN_PASS);
await A.click('button[type=submit]'); await A.waitForSelector('.sidebar');

const inv = await apiCall(A, 'POST', '/admin/invites', { role: 'strategist', note: 'e2e' });
const B = await newUser();
const uname = 'larissa_' + Math.random().toString(36).slice(2, 7);
await step('B registers via invite link (UI)', async () => {
  await B.goto(inv.data.url.replace(/^https?:\/\/[^/]+/, base));
  await B.waitForSelector('input[name=username]');
  await B.fill('input[name=username]', uname); await B.fill('input[name=display_name]', 'Larissa ' + uname.slice(-5));
  await B.fill('input[name=password]', 'larissapass1'); await B.selectOption('select[name=primary_lane]', 'support');
  await B.click('button[type=submit]'); await B.waitForSelector('.sidebar');
});

const comps = (await apiCall(A, 'GET', '/compositions')).data.compositions;
const comp = comps.find((c) => c.name.startsWith('Wombo')) || comps[0];

await step('status indicator shows polling mode', async () => (await A.textContent('.sync')).trim());

await step('A sees B\'s composition edit without reload', async () => {
  await A.goto(`${base}/#/compositions/${comp.id}`); await A.waitForSelector('.panel-head h2');
  const fresh = (await apiCall(B, 'GET', `/compositions/${comp.id}`)).data.composition;
  const newName = 'Wombo live ' + Date.now() % 10000;
  const r = await apiCall(B, 'PUT', `/compositions/${comp.id}`, { ...fresh, name: newName, strategy_ids: fresh.strategies.map((s) => s.id), version: fresh.version });
  if (r.status !== 200) throw new Error('B save failed ' + r.status);
  const t0 = Date.now();
  await A.waitForSelector(`h2:has-text("${newName}")`, { timeout: 45000 });
  await A.waitForSelector('.toast:has-text("Larissa")', { timeout: 3000 });
  await A.screenshot({ path: out + '/s4-live.png' });
  return `latency ${Date.now() - t0}ms`;
});

await step('different fields: banner, then automatic merge (no dialog)', async () => {
  await A.goto(`${base}/#/compositions/${comp.id}/edit`); await A.waitForSelector('input[name=name]');
  const mark = 'A notes ' + Date.now() % 10000;
  await A.fill('textarea[name=notes]', mark);
  const fresh = (await apiCall(B, 'GET', `/compositions/${comp.id}`)).data.composition;
  const bMark = 'B weak ' + Date.now() % 10000;
  await apiCall(B, 'PUT', `/compositions/${comp.id}`, { ...fresh, weaknesses: bMark, strategy_ids: fresh.strategies.map((s) => s.id), version: fresh.version });
  await A.waitForSelector('.live-banner', { timeout: 45000 });
  if (await A.inputValue('textarea[name=notes]') !== mark) throw new Error('editor was reset!');
  await A.click('button:has-text("Save changes")');
  await A.waitForSelector(`.text-block:has-text("${mark}")`);
  if (await A.$('.modal')) throw new Error('unexpected dialog');
  await A.waitForSelector(`.text-block:has-text("${bMark}")`);
});

await step('same field: conflict dialog names the field; Keep mine', async () => {
  await A.goto(`${base}/#/compositions/${comp.id}/edit`); await A.waitForSelector('input[name=name]');
  const n = Date.now() % 100000;
  await A.fill('textarea[name=game_plan]', 'A plan ' + n);
  const fresh = (await apiCall(B, 'GET', `/compositions/${comp.id}`)).data.composition;
  const r = await apiCall(B, 'PUT', `/compositions/${comp.id}`, { ...fresh, game_plan: 'B plan ' + n, strengths: 'B strengths ' + n, strategy_ids: fresh.strategies.map((s) => s.id), version: fresh.version });
  if (r.status !== 200) throw new Error('B save failed: ' + r.status + JSON.stringify(r.data).slice(0, 200));
  await A.click('button:has-text("Save changes")');
  await A.waitForSelector('.modal:has-text("Main strategy")');
  const txt = await A.textContent('.modal ul');
  if (txt.includes('Strengths')) throw new Error('non-conflicting field listed as conflict');
  await A.screenshot({ path: out + '/s4-conflict.png' });
  await A.click('.modal button:has-text("Keep mine")');
  await A.waitForSelector(`.text-block:has-text("A plan ${n}")`);
  await A.waitForSelector(`.text-block:has-text("B strengths ${n}")`);
});

await step('A sees B\'s pool change in overview', async () => {
  await A.goto(`${base}/#/pool?player=all`); await A.waitForSelector('.matrix');
  const me = (await apiCall(B, 'GET', '/auth/session')).data.user;
  const r = await apiCall(B, 'POST', `/players/${me.player_id}/pool`, { champion_id: 412, lane: 'support', mastery: 5 });
  if (r.status !== 200) throw new Error('pool add failed ' + JSON.stringify(r.data));
  const t0 = Date.now();
  await A.waitForSelector(`tr:has-text("Larissa ${uname.slice(-5)}") img[alt="Thresh"]`, { timeout: 45000 });
  return `latency ${Date.now() - t0}ms`;
});

await step('A sees new ban on draft board', async () => {
  await A.goto(`${base}/#/draft`); await A.waitForSelector('.draft-col');
  const bans = (await apiCall(B, 'GET', '/draft')).data.priorities.map((p) => p.champion_id);
  const champs = (await apiCall(B, 'GET', '/champions')).data.champions.filter((c) => !bans.includes(c.id));
  const pick = champs[Math.floor(Math.random() * champs.length)];
  const r = await apiCall(B, 'POST', '/draft', { champion_id: pick.id, kind: 'ban', tier: 1, reason: 'live test' });
  if (r.status !== 200) throw new Error('ban failed');
  const t0 = Date.now();
  await A.waitForSelector(`.k-ban .prio-item:has-text("${pick.name}")`, { timeout: 45000 });
  return `${pick.name}, latency ${Date.now() - t0}ms`;
});

await step('offline indicator when network drops', async () => {
  await A.context().setOffline(true);
  await A.evaluate(() => window.dispatchEvent(new Event('offline')));
  await A.waitForSelector('.sync-off', { timeout: 45000 });
  await A.context().setOffline(false);
  await A.waitForSelector('.sync-poll', { timeout: 45000 });
});

if (errors.length) console.log('FAIL', 'JavaScript errors:\n' + errors.join('\n')); else console.log('ok  ', 'no JavaScript errors');
await browser.close();
