// Shared setup for the browser tests (Playwright, headless Chromium).
//   cd tests/browser && npm install && npx playwright install chromium
//   node flows.mjs            (or: npm test, which runs every file)
// Env: ADMIN_USER / ADMIN_PASS (required), BASE_URL (default http://localhost:8080), CHROME_PATH (optional browser binary).
// The tests create users and data: use a local/disposable database.
import { chromium } from 'playwright-core';
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

export const base = process.env.BASE_URL || 'http://localhost:8080';
export const ADMIN_USER = process.env.ADMIN_USER;
export const ADMIN_PASS = process.env.ADMIN_PASS;
if (!ADMIN_USER || !ADMIN_PASS) { console.error('Set ADMIN_USER and ADMIN_PASS (a local test admin).'); process.exit(2); }
export const out = fileURLToPath(new URL('./screenshots', import.meta.url)); // gitignored
mkdirSync(out, { recursive: true });

export const browser = await chromium.launch(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : {});

// Every script reports steps as "ok …" / "FAIL …"; any FAIL makes the process exit non-zero.
let failures = 0;
const log = console.log;
console.log = (...args) => { if (args[0] === 'FAIL') failures++; log(...args); };
process.on('beforeExit', () => { process.exitCode = failures ? 1 : 0; });

/** Calls the API from inside the page, with its session cookie and CSRF token. */
export const apiCall = (page, method, path, body) => page.evaluate(async ([method, path, body]) => {
  const s = await (await fetch('/api/auth/session')).json();
  const r = await fetch('/api' + path, { method, headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': s.csrf }, body: body ? JSON.stringify(body) : undefined });
  return { status: r.status, data: await r.json() };
}, [method, path, body]);
