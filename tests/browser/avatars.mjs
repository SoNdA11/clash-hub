// Profile photo: upload from the profile page, shown in the sidebar and the members list, then removed.
import { fileURLToPath } from 'node:url';
import { browser, base, out, ADMIN_USER, ADMIN_PASS, apiCall } from './lib.mjs';
const errors = [];
const page = await browser.newPage({ viewport: { width: 1360, height: 900 } });
page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text()); });
const shot = (n) => page.screenshot({ path: `${out}/avatar-${n}.png` });
const step = async (name, fn) => { try { await fn(); console.log('ok  ', name); } catch (e) { console.log('FAIL', name, e.message.split('\n')[0]); await shot('fail-' + name.replace(/\W+/g, '_')); } };
const fixture = (f) => fileURLToPath(new URL(`../fixtures/${f}`, import.meta.url));

await page.goto(base + '/#/login');
await page.fill('input[name=username]', ADMIN_USER); await page.fill('input[name=password]', ADMIN_PASS);
await page.click('button[type=submit]'); await page.waitForSelector('.sidebar');
await apiCall(page, 'DELETE', '/me/avatar'); // re-runnable: start without a photo
await page.reload(); await page.waitForSelector('.sidebar');

await step('upload a photo from the profile page', async () => {
  await page.goto(base + '/#/profile'); await page.waitForSelector('.avatar-editor');
  await page.setInputFiles('.avatar-editor input[type=file]', fixture('portrait.jpg'));
  await page.waitForSelector('.avatar-editor button:has-text("Remove photo")');
  await page.waitForSelector('.avatar-editor .avatar img.photo');
  await shot('profile');
});

await step('photo replaces the avatar in the sidebar', async () => {
  const src = await page.getAttribute('.sidebar a[href="#/profile"] img.photo', 'src');
  if (!src?.startsWith('/api/avatars/')) throw new Error('sidebar src ' + src);
  const loaded = await page.$eval('.sidebar a[href="#/profile"] img.photo', (i) => i.complete && i.naturalWidth === 256);
  if (!loaded) throw new Error('sidebar image did not load as 256px');
});

await step('photo shows in the members list', async () => {
  await page.goto(base + '/#/members'); await page.waitForSelector('table, .table-stack');
  await page.waitForSelector('img.photo'); await shot('members');
});

await step('wrong file type is refused in the browser', async () => {
  await page.goto(base + '/#/profile'); await page.waitForSelector('.avatar-editor');
  await page.setInputFiles('.avatar-editor input[type=file]', { name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('hi') });
  await page.waitForSelector('.field-error:has-text("JPEG, PNG or WebP")');
});

await step('remove the photo', async () => {
  await page.click('.avatar-editor button:has-text("Remove photo")');
  await page.click('.modal button:has-text("Remove")');
  await page.waitForSelector('.avatar-editor button:has-text("Upload photo")');
  if (await page.$('.sidebar img.photo')) throw new Error('sidebar still shows the photo');
});

// Guest players: photo and champion avatar set by an admin/strategist from the guest form.
const guestName = `Pic Guest ${Date.now() % 100000}`;
const card = () => page.locator('.player-card', { hasText: guestName });
await step('create a guest with a photo', async () => {
  await page.goto(base + '/#/members'); await page.waitForSelector('button:has-text("Add guest")');
  await page.click('button:has-text("Add guest")');
  if (!await page.$eval('.modal input[name=name]', (el) => el === document.activeElement)) throw new Error('name field not focused');
  await page.fill('.modal input[name=name]', guestName);
  await page.setInputFiles('.modal .avatar-editor input[type=file]', fixture('portrait.jpg'));
  await page.waitForSelector('.modal .avatar-editor img.photo[src^="blob:"]');
  await shot('guest-form');
  await page.click('.modal button[type=submit]');
  await card().locator('img.photo').waitFor();
  const src = await card().locator('img.photo').getAttribute('src');
  if (!/^\/api\/players\/\d+\/avatar\?v=/.test(src)) throw new Error('card src ' + src);
  await shot('guest-card');
});

await step('change champion avatar; Escape closes only the picker', async () => {
  await card().locator(`button[aria-label="Edit ${guestName}"]`).click();
  await page.click('.modal button:has-text("Champion avatar")');
  await page.waitForSelector('.champ-grid');
  await page.keyboard.press('Escape');
  await page.waitForTimeout(150);
  if (await page.locator('.modal-backdrop').count() !== 1) throw new Error('Escape closed the guest form too');
  await page.click('.modal button:has-text("Champion avatar")');
  await page.fill('.modal input[type=search]', 'Ahri'); await page.keyboard.press('Enter');
  await page.waitForTimeout(150);
  await page.click('.modal button:has-text("Remove photo")');
  await page.waitForSelector('.modal .avatar-editor img:not(.photo)'); // champion portrait now
  await page.click('.modal button[type=submit]');
  await page.waitForSelector('.modal-backdrop', { state: 'detached' });
  await card().locator('.avatar img:not(.photo)').waitFor(); // champion portrait, photo gone
  if (await card().locator('img.photo').count()) throw new Error('photo still shown');
});

await step('delete the guest', async () => {
  await card().locator(`button[aria-label="Delete ${guestName}"]`).click();
  await page.click('.modal button:has-text("Delete")');
  await card().waitFor({ state: 'detached' });
});

await step('no console errors', async () => { if (errors.length) throw new Error(errors.join(' | ')); });
await browser.close();
