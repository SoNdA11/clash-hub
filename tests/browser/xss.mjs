// Stored XSS: HTML/script payloads saved by one user must show up as plain text for everyone,
// on every screen that displays them (lists, details, dashboard activity, toasts), and never run.
import { browser, base, ADMIN_USER, ADMIN_PASS, apiCall } from './lib.mjs';

const tag = Math.random().toString(36).slice(2, 7);
const payload = (where) => `<img src=x onerror="window.__xss='${where}'"><script>window.__xss='${where}'</script>${tag}`;
const errors = [];
const page = await browser.newPage({ viewport: { width: 1360, height: 900 } });
page.on('pageerror', (e) => errors.push(e.message));
let dialogs = 0;
page.on('dialog', async (d) => { dialogs++; await d.dismiss(); });

await page.goto(base + '/#/login');
await page.fill('input[name=username]', ADMIN_USER); await page.fill('input[name=password]', ADMIN_PASS);
await page.click('button[type=submit]'); await page.waitForSelector('.sidebar');

const created = [];
const comp = (await apiCall(page, 'POST', '/compositions', { name: payload('comp-name').slice(0, 80), game_plan: payload('game-plan'), strengths: payload('strengths'), slots: { mid: { champion_id: 103, notes: payload('slot-note').slice(0, 200) } } })).data.composition;
created.push(['compositions', comp.id]);
const strat = (await apiCall(page, 'POST', '/strategies', { name: `<b onmouseover=x>${tag}` })).data.strategy;
const guest = (await apiCall(page, 'POST', '/players', { name: `<svg onload=x>${tag}`.slice(0, 40) })).data.player;
const lineup = (await apiCall(page, 'POST', '/lineups', { name: payload('lineup').slice(0, 80), notes: payload('lineup-notes'), slots: { support: { player_id: guest.id, champion_id: 412 } } })).data.lineup;
const ev = (await apiCall(page, 'POST', '/clash-events', { name: payload('event').slice(0, 80) })).data.event;
await apiCall(page, 'POST', '/draft', { champion_id: 7, kind: 'avoid', reason: payload('reason') });

const screens = ['/', '/compositions', `/compositions/${comp.id}`, `/compositions/${comp.id}/edit`, '/lineups', `/lineups/${lineup.id}`, '/draft', '/members', '/pool?player=all'];
for (const s of screens) {
  try {
    await page.goto(base + '/#' + s);
    await page.waitForSelector('.view-enter, .panel', { timeout: 15000 });
    await page.waitForTimeout(500);
    const ran = await page.evaluate(() => window.__xss);
    const injected = await page.evaluate(() => document.querySelectorAll('#root img[src="x"], #root script, #root svg[onload], #root b[onmouseover]').length);
    if (ran || injected) console.log('FAIL', `XSS on ${s}`, { ran, injected });
    else console.log('ok  ', `payloads render as inert text on ${s}`);
  } catch (e) { console.log('FAIL', s, e.message.split('\n')[0]); }
}
const visible = await (async () => { await page.goto(base + `/#/compositions/${comp.id}`); await page.waitForSelector('.panel'); return page.locator(`text=<img src=x onerror=`).count(); })();
if (visible > 0) console.log('ok  ', 'the payload is shown literally (escaped), not stripped'); else console.log('FAIL', 'payload text not visible');
if (dialogs) console.log('FAIL', `${dialogs} dialog(s) opened`); else console.log('ok  ', 'no dialogs opened');
if (errors.length) console.log('FAIL', 'JavaScript errors:\n' + errors.join('\n')); else console.log('ok  ', 'no JavaScript errors');

await apiCall(page, 'DELETE', `/lineups/${lineup.id}`);
await apiCall(page, 'DELETE', `/compositions/${comp.id}`);
await apiCall(page, 'DELETE', `/players/${guest.id}`);
await apiCall(page, 'DELETE', `/clash-events/${ev.id}`);
if (strat) await apiCall(page, 'DELETE', `/strategies/${strat.id}`);
for (const p of (await apiCall(page, 'GET', '/draft')).data.priorities) {
  if (p.reason.includes(tag)) await apiCall(page, 'DELETE', `/draft/${p.id}`);
}
await browser.close();
