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

await step('no console errors', async () => { if (errors.length) throw new Error(errors.join(' | ')); });
await browser.close();
