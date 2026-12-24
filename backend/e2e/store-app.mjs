// WAFFRLI (2026-12-26, phase 6) — Store Application, end to end: a real Chromium
// on the admin panel and real HTTP to the Store API. It activates the application
// for one store, creates an account, reads the credentials PDF that the browser
// downloads, signs in with it and takes one order through both sides.
//
// LOCAL development stack only: it writes records. Push goes to the fake driver.
//
//   E2E_STORE_ID=1 node e2e/store-app.mjs        (the store needs a `pending` order)
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { Api, Report, ROOT, assert, readEnv, uuid } from './lib.mjs';

const { chromium } = createRequire(import.meta.url)('playwright');
const cfg = { ...readEnv(path.join(ROOT, 'e2e/.env')), ...process.env };
const BASE = cfg.E2E_BASE_URL || 'http://localhost:8080';
assert(['localhost', '127.0.0.1'].includes(new URL(BASE).hostname), 'store-app.mjs runs against a local stack only');
assert(cfg.E2E_ADMIN_EMAIL && cfg.E2E_ADMIN_PASSWORD, 'Set E2E_ADMIN_EMAIL and E2E_ADMIN_PASSWORD in e2e/.env');
const STORE = cfg.E2E_STORE_ID || '1';
const OUT = path.join(ROOT, 'e2e/results/store-app');
fs.mkdirSync(OUT, { recursive: true });

const report = new Report();
const browser = await chromium.launch(cfg.E2E_CHROMIUM ? { executablePath: cfg.E2E_CHROMIUM } : {});
const page = await (await browser.newContext({ viewport: { width: 1440, height: 950 }, acceptDownloads: true })).newPage();
page.setDefaultTimeout(15000);
const problems = [];
page.on('pageerror', (e) => problems.push(e.message));
page.on('response', (r) => { if (r.status() >= 500) problems.push(`${r.status()} ${new URL(r.url()).pathname}`); });
const open = (url) => page.goto(BASE + url, { waitUntil: 'networkidle' });
const modal = () => page.locator('.fi-modal.fi-modal-open').last();
// Resolves when the server has answered the click, not when the dialog closes.
const submit = () => Promise.all([page.waitForResponse((r) => r.request().method() === 'POST' && /livewire.*update/.test(r.url())), modal().locator('button[type=submit]').last().click()]);
const row = () => page.locator('.wf-ops-table tr, .wf-ops-table .fi-ta-record').filter({ hasText: S.number }).first();
const until = async (what, probe) => { // a real wait for the outcome, at most 10 seconds
  for (let i = 0; i < 40; i++) { const value = await probe(); if (value) return value; await page.waitForTimeout(250); }
  throw new Error(what);
};
const S = {};

try {
  await report.step('1', 'Admin signs in', 'browser', async () => {
    await open('/admin/login');
    await page.fill('input[type=email]', cfg.E2E_ADMIN_EMAIL);
    await page.fill('input[type=password]', cfg.E2E_ADMIN_PASSWORD);
    await page.press('input[type=password]', 'Enter');
    await page.waitForURL((u) => !u.pathname.endsWith('/login'));
  });

  await report.step('2', 'The Store Application is switched on for the store and its branches', 'browser', async () => {
    await open(`/admin/stores/${STORE}/edit`);
    S.names = await Promise.all(['ar', 'en'].map((l) => page.locator(`input[id$="name.${l}"]`).first().inputValue()));
    const toggle = page.locator('button[role=switch][id$="store_app_enabled"]');
    if (await toggle.getAttribute('aria-checked') !== 'true') await toggle.click();
    await page.waitForTimeout(800);
    for (const box of await page.locator('input[type=checkbox][wire\\:model*="store_app_branches"]').all()) await box.check();
    await page.locator('form button[type=submit]').last().click();
    await page.waitForLoadState('networkidle');
    await open(`/admin/stores/${STORE}/edit`);
    assert(await toggle.getAttribute('aria-checked') === 'true', 'the switch was not saved');
    return S.names.join(' / ');
  });

  await report.step('3', 'A new account downloads its PDF once', 'browser', async () => {
    await open(`/admin/stores/${STORE}/edit?relation=store_app`);
    await page.locator('.fi-ta button').filter({ has: page.locator('svg') }).first().click();
    await modal().locator('input[wire\\:model*="name"]').first().fill('E2E Manager');
    const [download] = await Promise.all([page.waitForEvent('download'), modal().locator('button[type=submit]').last().click()]);
    const file = path.join(OUT, 'credentials.pdf');
    await download.saveAs(file);
    const text = execFileSync('pdftotext', ['-layout', file, '-']).toString().replace(/[\u200e\u200f\u202a-\u202e\u2066-\u2069]/g, ''); // direction marks of the Arabic sheet
    fs.unlinkSync(file); // a password is never left on disk
    S.username = download.suggestedFilename().replace(/^waffrli-store-|\.pdf$/g, '');
    const words = text.split(/\s+/);
    assert(words.includes(S.username), 'the username is not printed in the PDF');
    S.password = words.find((w) => w.length === 14 && /[a-z]/.test(w) && /[A-Z]/.test(w) && /\d/.test(w));
    assert(S.password, 'the temporary password was not found in the PDF');
    assert(!(await page.content()).includes(S.password), 'the password must not be in the page');
    return S.username;
  });

  await report.step('4', 'The temporary password only allows choosing a new one', 'http', async () => {
    const api = new Api(BASE);
    const first = await api.ok('POST', '/api/v1/store/login', { username: S.username, password: S.password, device_name: 'E2E', device_id: 'e2e-1' });
    const refused = await api.with({ token: first.token }).get('/api/v1/store/orders');
    assert(refused.status === 403 && refused.body.error_code === 'password_change_required', `expected password_change_required, got ${refused.status}`);
    S.newPassword = `E2e-${Date.now()}-Own`;
    await api.with({ token: first.token }).ok('POST', '/api/v1/store/password', { current_password: S.password, password: S.newPassword, password_confirmation: S.newPassword });
    assert((await api.post('/api/v1/store/login', { username: S.username, password: S.password })).status === 401, 'the temporary password still works');
    S.api = api.with({ token: (await api.ok('POST', '/api/v1/store/login', { username: S.username, password: S.newPassword, device_name: 'E2E', device_id: 'e2e-1' })).token });
  });

  await report.step('5', 'The administrator approves an order from the operations center', 'browser+http', async () => {
    await open('/admin/order-operations?group=review');
    const rows = page.locator('.wf-ops-table tbody tr');
    for (const r of await rows.all()) { // the store's name in either language
      const number = await r.locator('a.wf-ops-cell__name').first().innerText().catch(() => null);
      if (!number) continue;
      const branchText = await r.innerText();
      if (S.names.some((n) => branchText.includes(n))) { S.number = number.trim(); break; }
    }
    if (!S.number) return { skip: `no pending order for ${S.names.join(' / ')}` };
    await row().locator('[wire\\:click*="accept"]').first().click();
    await submit();
    await page.waitForLoadState('networkidle');
    S.order = await until('the store does not see the approved order', async () =>
      (await S.api.ok('GET', '/api/v1/store/orders?status=new')).orders.find((o) => o.order_number === S.number));
    return S.number;
  });

  if (S.order) {
    const group = async (name) => { await open(`/admin/order-operations?group=${name}`); assert(await row().count() === 1, `${S.number} is not in "${name}"`); await page.screenshot({ path: path.join(OUT, `${name}.png`) }); };
    await report.step('6', 'It waits for the store, then the store confirms 25 minutes', 'browser+http', async () => {
      await group('awaiting_store');
      const body = { preparation_minutes: 25, operation_id: uuid() };
      const o = (await S.api.ok('POST', `/api/v1/store/orders/${S.order.id}/confirm`, body)).order;
      const again = await S.api.post(`/api/v1/store/orders/${S.order.id}/confirm`, body);
      assert(again.status === 200 && again.body.data.order.fulfilment.expected_ready_at === o.fulfilment.expected_ready_at, 'a retry changed the order');
      await group('preparing');
    });
    await report.step('7', 'Ready without a driver becomes urgent for the administrators', 'browser+http', async () => {
      await S.api.ok('POST', `/api/v1/store/orders/${S.order.id}/ready`, {});
      await group('ready_no_driver');
    });
  }

  await report.step('8', 'Suspending the account ends its session', 'browser+http', async () => {
    await open(`/admin/stores/${STORE}/edit?relation=store_app`);
    const account = page.locator('tr').filter({ hasText: S.username }).first();
    await account.locator('.fi-dropdown-trigger').last().click();
    await page.locator('.fi-dropdown-panel:visible [wire\\:click*="suspend"]').first().click();
    await modal().locator('textarea').fill('E2E finished');
    await submit();
    await page.waitForLoadState('networkidle');
    await until('the session still works', async () => (await S.api.get('/api/v1/store/me')).status === 401);
  });

  await report.step('9', 'No page error on the way', 'browser', async () => { assert(problems.length === 0, problems.join('; ')); });
} finally {
  if (report.counts().FAIL) await page.screenshot({ path: path.join(OUT, 'failure.png'), fullPage: true }).catch(() => {});
  await browser.close();
}
const c = report.counts();
fs.writeFileSync(path.join(OUT, 'latest.json'), JSON.stringify({ base: BASE, at: new Date().toISOString(), counts: c, steps: report.steps }, null, 1));
console.log(`\n${c.PASS} passed, ${c.FAIL} failed, ${c.SKIP} skipped`);
process.exit(c.FAIL ? 1 : 0);
