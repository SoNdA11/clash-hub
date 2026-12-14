import { browser, base, out, ADMIN_USER, ADMIN_PASS, apiCall } from './lib.mjs';
const errors = [];
const page = await browser.newPage({ viewport: { width: 1360, height: 900 } });
page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text()); });
const shot = (n, full = false) => page.screenshot({ path: `${out}/s3-${n}.png`, fullPage: full });
const step = async (name, fn) => { try { await fn(); console.log('ok  ', name); } catch (e) { console.log('FAIL', name, e.message.split('\n')[0]); await shot('fail-' + name.replace(/\W+/g, '_')); } };

await page.goto(base + '/#/login');
await page.fill('input[name=username]', ADMIN_USER); await page.fill('input[name=password]', ADMIN_PASS);
await page.click('button[type=submit]'); await page.waitForSelector('.sidebar');

// Re-runnable: remove what a previous run added (Lux in the pool, Akali in the global bans).
{
  const me = (await apiCall(page, 'GET', '/auth/session')).data.user;
  for (const e of (await apiCall(page, 'GET', `/pool?player_id=${me.player_id}`)).data.entries) {
    if (e.champion_name === 'Lux') await apiCall(page, 'DELETE', `/pool/${e.id}`);
  }
  for (const p of (await apiCall(page, 'GET', '/draft')).data.priorities) {
    if (p.champion_name === 'Akali' && p.clash_match_id === null) await apiCall(page, 'DELETE', `/draft/${p.id}`);
  }
}

await step('pool add champion', async () => {
  await page.goto(base + '/#/pool'); await page.waitForSelector('.add-card');
  await page.click('.add-card >> nth=0'); await page.fill('.modal input[type=search]', 'Lux'); await page.keyboard.press('Enter');
  await page.waitForSelector('.modal textarea[name=notes]'); await page.fill('.modal textarea[name=notes]', 'Shockwave engage');
  await page.click('.modal button[type=submit]'); await page.waitForSelector('.champ-card:has-text("Lux")');
  await shot('pool', true);
});
await step('pool everyone overview', async () => { await page.goto(base + '/#/pool?player=all'); await page.waitForSelector('.matrix'); await shot('pool-all'); });

await step('composition create', async () => {
  await page.goto(base + '/#/compositions/new'); await page.waitForSelector('.slot');
  await page.fill('input[name=name]', 'Wombo UI test');
  const champs = ['Malphite', 'Jarvan IV', 'Orianna', 'Miss Fortune', 'Rell'];
  for (let i = 0; i < 5; i++) {
    await page.click(`.slot >> nth=${i} >> .pick`); await page.fill('.modal input[type=search]', champs[i]); await page.keyboard.press('Enter'); await page.waitForTimeout(100);
  }
  await page.click('.chip:has-text("Wombo Combo")');
  await page.fill('textarea[name=game_plan]', 'Group mid, Malph + Ori ult.');
  await page.click('button:has-text("Create composition")');
  await page.waitForSelector('h2:has-text("Wombo UI test")'); await shot('comp-detail', true);
});
await step('lineup from composition', async () => {
  await page.click('a:has-text("Make lineup")'); await page.waitForSelector('.slot select');
  const sel = page.locator('.slot select').nth(2);
  await sel.selectOption({ index: 1 });
  await page.click('button:has-text("Create lineup")'); await page.waitForSelector('.panel-head h2');
  await shot('lineup-detail', true);
});
await step('lineups list', async () => { await page.goto(base + '/#/lineups'); await page.waitForSelector('.comp-card'); await shot('lineups'); });
await step('draft add ban', async () => {
  await page.goto(base + '/#/draft'); await page.waitForSelector('.draft-col');
  await page.click('.k-ban button:has-text("Add")'); await page.fill('.modal input[type=search]', 'Akali'); await page.keyboard.press('Enter');
  await page.selectOption('.modal select[name=tier]', '1'); await page.fill('.modal textarea[name=reason]', 'Pick-ban classic');
  await page.click('.modal button[type=submit]'); await page.waitForSelector('.prio-item:has-text("Akali")'); await shot('draft', true);
});
await step('dashboard', async () => { await page.goto(base + '/#/'); await page.waitForSelector('.stats'); await page.waitForTimeout(400); await shot('dash', true); });
await page.setViewportSize({ width: 390, height: 844 });
await step('mobile comp edit', async () => { await page.goto(base + '/#/compositions/new'); await page.waitForSelector('.slot'); await shot('mobile-comp', true); });
await step('mobile draft', async () => { await page.goto(base + '/#/draft'); await page.waitForSelector('.draft-col'); await shot('mobile-draft'); });
if (errors.length) console.log('FAIL', 'JavaScript errors:\n' + errors.join('\n')); else console.log('ok  ', 'no JavaScript errors');
await browser.close();
