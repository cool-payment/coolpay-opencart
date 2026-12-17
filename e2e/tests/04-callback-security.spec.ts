import { expect, test, type APIRequestContext } from '@playwright/test';
import { createHmac } from 'node:crypto';
import { dashboardContext, resendCallback } from '../lib/coolpay';
import fs from 'node:fs';
import path from 'node:path';
import { merchant, SHOP_DIR } from '../lib/env';
import {
  addToCart,
  adminLogin,
  ageSessions,
  adminUrl,
  checkoutToPayment,
  chooseCoolPayAndOrder,
  CRON,
  cronToken,
  customerLogin,
  ocJson,
  order,
  productId,
  resetCustomerCart,
  runCron,
  setting,
  waitForMethods,
} from '../lib/oc';
import { loadState } from '../lib/state';

const CALLBACK = '/index.php?route=extension/coolpay/payment/coolpay.callback';

function body(fields: Record<string, unknown>): string {
  return JSON.stringify({
    event: 'payment.succeeded',
    reference: 'TEST-9001',
    merchant_code: merchant().COOLPAY_MERCHANT_CODE,
    merchant_ref: 'OC-0',
    amount: 60000,
    fee: 4000,
    total_paid: 60000,
    method: 'VA_BCA',
    status: 'PAID',
    paid_at: new Date().toISOString(),
    sandbox: true,
    ...fields,
  });
}

/** sha256=<hex HMAC of the raw body>, with the callback secret of the test merchant (never printed). */
function sign(raw: string, secret = merchant().COOLPAY_CALLBACK_SECRET): string {
  return 'sha256=' + createHmac('sha256', secret).update(raw).digest('hex');
}

/** Runs SQL on the shop database ({p} = table prefix): renames that simulate a database fault. */
function sql(statement: string): void {
  ocJson(`$db->query(str_replace('{p}', $p, ${JSON.stringify(statement)})); echo json_encode(['ok' => true]);`);
}

const LIVE_NOTE =
  'CoolPay: pembayaran live PAY-9001 sebesar Rp 60.000 masuk, tetapi toko sedang dalam mode uji, jadi status pesanan tidak diubah. Periksa pembayaran ini di Dashboard CoolPay dan ubah status pesanan secara manual bila perlu.';

function eventCount(): number {
  return ocJson<{ n: number }>(`echo json_encode(['n' => (int) value($db, "SELECT COUNT(*) FROM {$p}coolpay_event")]);`).n;
}

/** Posts a callback signed with the sandbox callback secret (or the given one). */
const FAULT_CONTROLLER = path.join(SHOP_DIR, 'catalog', 'controller', 'event', 'coolpaye2efault.php');

/** Registers an event that fails once in addHistory() of the given order (e2e fixture, never shipped). */
function installFaultEvent(orderId: number): void {
  fs.copyFileSync(path.join(__dirname, '..', 'fixtures', 'coolpaye2efault.php'), FAULT_CONTROLLER);
  ocJson(`
    $db->query("DELETE FROM {$p}event WHERE code = 'coolpay_e2e_fault'");
    $db->query("INSERT INTO {$p}event SET code = 'coolpay_e2e_fault', description = 'CoolPay e2e fault', \`trigger\` = 'catalog/model/checkout/order.addHistory/before', action = 'event/coolpaye2efault', status = 1, sort_order = 0");
    $db->query("DELETE FROM {$p}setting WHERE store_id = 0 AND \`key\` = 'coolpay_e2e_fail_order'");
    $db->query("INSERT INTO {$p}setting SET store_id = 0, code = 'coolpay_e2e', \`key\` = 'coolpay_e2e_fail_order', value = '${Number(orderId)}', serialized = 0");
    echo json_encode(['ok' => true]);
  `);
}

function removeFaultEvent(): void {
  ocJson(`
    $db->query("DELETE FROM {$p}event WHERE code = 'coolpay_e2e_fault'");
    $db->query("DELETE FROM {$p}setting WHERE store_id = 0 AND \`key\` = 'coolpay_e2e_fail_order'");
    echo json_encode(['ok' => true]);
  `);
  fs.rmSync(FAULT_CONTROLLER, { force: true });
}

async function post(request: APIRequestContext, raw: string, secret?: string) {
  return request.post(CALLBACK, { data: raw, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(raw, secret) } });
}

test('forged, other-mode, replayed, late, double, unknown, deleted, other-merchant, and wrong-amount callbacks are handled without wrong state changes', async ({ page, request, browser }) => {
  const state = loadState();
  expect(state.paidOrder, 'run 01-va-paid first').toBeTruthy();

  // A fresh order that awaits payment.
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, productId('KOPI-01'));
  await checkoutToPayment(page);
  const pendingId = await chooseCoolPayAndOrder(page);
  await waitForMethods(page);
  // Leave the payment page: its status polling must not run checks of its own during this test.
  await page.goto('about:blank');
  const pendingBefore = order(pendingId);
  expect(pendingBefore.state).toBe(pendingBefore.states.awaiting);

  // 1. Forged: wrong secret, zero signature, malformed or missing header, body changed after signing: 401.
  const forged = body({ merchant_ref: `OC-${pendingId}`, amount: 60000, total_paid: 60000 });
  for (const signature of [sign(forged, 'cp_test_whsec_not_the_real_secret'), 'sha256=' + '0'.repeat(64), 'sha256=abc', '']) {
    const res = await request.post(CALLBACK, { data: forged, headers: { 'content-type': 'application/json', 'x-coolpay-signature': signature } });
    expect(res.status()).toBe(401);
    expect(await res.json()).toEqual({ error: 'invalid_signature' });
  }
  const missing = await request.post(CALLBACK, { data: forged, headers: { 'content-type': 'application/json' } });
  expect(missing.status()).toBe(401);
  const tampered = await request.post(CALLBACK, {
    data: forged.replace('"amount":60000', '"amount":6000'),
    headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(forged) },
  });
  expect(tampered.status()).toBe(401);
  // A Buffer: Playwright would JSON-encode a string that is not valid JSON.
  const malformed = await request.post(CALLBACK, { data: Buffer.from('{"event":'), headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign('{"event":') } });
  expect(malformed.status()).toBe(400);
  expect((await request.get(CALLBACK)).status()).toBe(405);

  // Both modes share the callback URL: a callback signed with the live secret while the shop works in test mode,
  // or a sandbox-signed one that says it is live, is answered 200 "ignored" (so the queue keeps moving) and never
  // changes the order status. Real money came in with the live one, so staff see it in the order history: reference
  // and amount, once, also though the order never had a live session.
  expect(state.liveCallbackSecret, 'run 00-install first').toBeTruthy();
  const liveBody = body({ merchant_ref: `OC-${pendingId}`, reference: 'PAY-9001', sandbox: false });
  for (let i = 0; i < 2; i++) {
    const liveRes = await post(request, liveBody, state.liveCallbackSecret);
    expect(liveRes.status()).toBe(200);
    expect(await liveRes.json()).toEqual({ received: true, result: 'ignored' });
  }
  const flagBody = body({ merchant_ref: `OC-${pendingId}`, reference: 'TEST-9007', sandbox: false });
  const flagRes = await post(request, flagBody);
  expect(flagRes.status()).toBe(200);
  expect(await flagRes.json()).toEqual({ received: true, result: 'ignored' });

  const noted = order(pendingId);
  expect(noted.state).toBe(pendingBefore.states.awaiting);
  expect(noted.transactionId).toBe('');
  expect(noted.coolpay!.paid_reference).toBeNull();
  expect(noted.events).toEqual([expect.objectContaining({ reference: 'PAY-9001', status: 'LIVE_IGNORED', action: 'note', reason: 'live_payment_in_test_mode' })]);
  expect(noted.history).toEqual([...pendingBefore.history, { status: pendingBefore.states.awaiting, comment: LIVE_NOTE, notify: 0 }]);

  // Callbacks of a payment link or an open payment code of the same account are not payments of a checkout session
  // of this extension, whatever merchant_ref they carry: 200, logged, never applied.
  for (const extra of [{ payment_link_id: 'pl_e2e_1', payment_link_code: 'E2E1' }, { payment_type: 'open', parent_reference: 'TEST-OPEN-1' }]) {
    const res = await post(request, body({ merchant_ref: `OC-${pendingId}`, reference: 'TEST-9010', ...extra }));
    expect(res.status()).toBe(200);
    expect(await res.json()).toEqual({ received: true, result: 'not_checkout' });
  }
  // merchant_ref is matched exactly: the same order number in other letter case is another order.
  const lower = await post(request, body({ merchant_ref: `oc-${pendingId}`, reference: 'TEST-9011' }));
  expect(lower.status()).toBe(200);
  expect(await lower.json()).toEqual({ received: true, result: 'unknown_order' });
  const unchanged = order(pendingId);
  expect(unchanged.history).toEqual(noted.history);
  expect(unchanged.events).toEqual(noted.events);

  // A live session that test mode cannot read never ends by its clock (it may hold real money): the order is not
  // cancelled, and the cron adds no note on every run.
  ocJson(`
    $db->query("INSERT INTO {$p}coolpay_session SET order_id = ${pendingId}, session_id = 'cs_live_e2e_${pendingId}', mode = 'live', amount = 60000, expires_at = " . (time() + 3600) . ", attempt = 0, status = 'open', date_added = NOW(), date_modified = NOW()");
    echo json_encode(['ok' => true]);
  `);
  ageSessions(pendingId);
  await runCron(request);
  const waiting = order(pendingId);
  expect(waiting.state).toBe(pendingBefore.states.awaiting);
  expect(waiting.history).toEqual(noted.history);

  // Without that live session: an order with a noted live payment is never cancelled automatically either, even
  // when all its sessions have ended: staff decide. One history note says why.
  ocJson(`
    $db->query("DELETE FROM {$p}coolpay_session WHERE order_id = ${pendingId} AND mode = 'live'");
    echo json_encode(['ok' => true]);
  `);
  for (let i = 0; i < 2; i++) {
    ageSessions(pendingId);
    await runCron(request);
  }
  const kept = order(pendingId);
  expect(kept.state).toBe(pendingBefore.states.awaiting);
  expect(kept.history).toEqual([
    ...noted.history,
    {
      status: pendingBefore.states.awaiting,
      comment:
        'CoolPay: semua sesi pembayaran pesanan ini berakhir, tetapi pesanan tidak dibatalkan otomatis karena ada pembayaran live yang tercatat di catatan pesanan ini. Periksa pembayaran itu, lalu ubah status pesanan secara manual.',
      notify: 0,
    },
  ]);

  // A database fault while the order is looked up is answered 500 (CoolPay retries), never 200 "unknown_order".
  sql('RENAME TABLE `{p}coolpay_order` TO `{p}coolpay_order_e2e`');
  try {
    const fault = await post(request, body({ merchant_ref: `OC-${pendingId}`, reference: 'TEST-9012' }));
    expect(fault.status()).toBe(500);
    expect(await fault.json()).toEqual({ error: 'processing_failed' });
    // The same fault with mysqli errors not reported as exceptions (the PHP 8.0 default): OpenCart's driver then
    // returns true for the failed query; the extension still throws.
    const silent = ocJson<{ driver: unknown; extension: string }>(`
      require_once DIR_OPENCART . 'system/library/db/mysqli.php';
      require_once DIR_EXTENSION . 'coolpay/system/library/vendor/autoload.php';
      mysqli_report(MYSQLI_REPORT_OFF);
      $driver = new \\Opencart\\System\\Library\\DB\\MySQLi(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
      $raw = $driver->query("SELECT order_id FROM {$p}coolpay_order WHERE merchant_ref = 'OC-${pendingId}'");
      try {
        (new \\CoolPay\\OpenCart\\Adapter\\Repository($driver, $p, DB_DATABASE))->findOrderIdByMerchantRef('OC-${pendingId}');
        $extension = 'no exception';
      } catch (\\CoolPay\\OpenCart\\Adapter\\DatabaseException $e) {
        $extension = get_class($e);
      }
      echo json_encode(['driver' => $raw, 'extension' => $extension]);
    `);
    expect(silent).toEqual({ driver: true, extension: 'CoolPay\\OpenCart\\Adapter\\DatabaseException' });
  } finally {
    sql('RENAME TABLE `{p}coolpay_order_e2e` TO `{p}coolpay_order`');
  }

  // 2. Replayed: CoolPay sends the PAID callback of the paid order again (dashboard "Kirim ulang"): ignored.
  const paidBefore = order(state.paidOrder);
  expect(paidBefore.state).toBe(paidBefore.states.paid);
  const dashboard = await dashboardContext(browser);
  try {
    const resent = await resendCallback(dashboard, state.paidTransactionId);
    expect(resent.statusCode).toBe(200);
    expect(resent.responseBody).toEqual({ received: true, result: 'duplicate' });
  } finally {
    await dashboard.close();
  }
  // The same callback signed by us (a replay of a captured request) is ignored the same way.
  const replay = body({ reference: state.paidReference, merchant_ref: `OC-${state.paidOrder}` });
  const replayed = await request.post(CALLBACK, { data: replay, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(replay) } });
  expect(replayed.status()).toBe(200);
  expect(await replayed.json()).toEqual({ received: true, result: 'duplicate' });
  expect(order(state.paidOrder)).toEqual(paidBefore);

  // A late "expired" for the paid order is ignored; a second PAID reference is noted as a double payment.
  // References unique to this run: the paid order comes from 01-va-paid and may already have seen an earlier run of
  // this file.
  const run = Date.now().toString(36).toUpperCase();
  const late = body({ event: 'payment.expired', status: 'EXPIRED', reference: `TEST-9006-${run}`, merchant_ref: `OC-${state.paidOrder}`, paid_at: null });
  const lateRes = await request.post(CALLBACK, { data: late, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(late) } });
  expect(lateRes.status()).toBe(200);
  expect(await lateRes.json()).toEqual({ received: true, result: 'ignored' });
  expect(order(state.paidOrder).history).toEqual(paidBefore.history);
  const second = body({ reference: `TEST-9005-${run}`, method: 'QRIS', merchant_ref: `OC-${state.paidOrder}` });
  const secondRes = await request.post(CALLBACK, { data: second, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(second) } });
  expect(secondRes.status()).toBe(200);
  expect(await secondRes.json()).toEqual({ received: true, result: 'applied' });
  const paidAfter = order(state.paidOrder);
  expect(paidAfter.state).toBe(paidBefore.states.paid);
  expect(paidAfter.transactionId).toBe(state.paidReference);
  expect(paidAfter.coolpay!.paid_reference).toBe(state.paidReference);
  // One more history entry: a note on the paid status, not a status change.
  expect(paidAfter.history).toEqual([
    ...paidBefore.history,
    {
      status: paidBefore.states.paid,
      comment: `CoolPay: Pembayaran ganda. Referensi TEST-9005-${run} (Rp 60.000) dibayar setelah pesanan lunas dengan referensi ${state.paidReference}. Kembalikan dana ke pelanggan secara manual.`,
      notify: 0,
    },
  ]);

  // 3. Valid signature, unknown merchant_ref: 200 so CoolPay stops retrying, nothing recorded.
  const before = eventCount();
  const unknown = body({ merchant_ref: 'OC-999999', reference: 'TEST-9002' });
  const unknownRes = await request.post(CALLBACK, { data: unknown, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(unknown) } });
  expect(unknownRes.status()).toBe(200);
  expect(await unknownRes.json()).toEqual({ received: true, result: 'unknown_order' });
  expect(eventCount()).toBe(before);

  // 4. Valid signature, an order CoolPay knows but the shop no longer has (deleted in the admin): a permanent
  // condition, so 200 and a log line, never a 5xx that would hold the merchant's callback queue for an hour.
  const ghost = 999998;
  ocJson(`
    $db->query("DELETE FROM {$p}coolpay_order WHERE order_id = ${ghost}");
    $db->query("INSERT INTO {$p}coolpay_order SET order_id = ${ghost}, store_id = 0, merchant_ref = 'OC-${ghost}', access_key = 'e2e', amount = 60000, session_attempt = 0, date_added = NOW(), date_modified = NOW()");
    echo json_encode(['ok' => true]);
  `);
  const ghostRes = await post(request, body({ merchant_ref: `OC-${ghost}`, reference: 'TEST-9008' }));
  expect(ghostRes.status()).toBe(200);
  expect(await ghostRes.json()).toEqual({ received: true, result: 'unknown_order' });
  ocJson(`$db->query("DELETE FROM {$p}coolpay_order WHERE order_id = ${ghost}"); echo json_encode(['ok' => true]);`);
  expect(eventCount()).toBe(before);

  // 5. Valid signature, amount below the order total: the order is held for review, not paid.
  const short = body({ merchant_ref: `OC-${pendingId}`, reference: 'TEST-9004', amount: 59000, total_paid: 59000 });
  const shortRes = await request.post(CALLBACK, { data: short, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(short) } });
  expect(shortRes.status()).toBe(200);
  expect(await shortRes.json()).toEqual({ received: true, result: 'applied' });
  const held = order(pendingId);
  expect(held.state).toBe(held.states.hold);
  expect(held.coolpay!.paid_reference).toBeNull();
  expect(held.coolpay!.hold_reference).toBe('TEST-9004');
  expect(held.transactionId).toBe('');
  expect(held.history[held.history.length - 1]).toEqual({
    status: held.states.hold,
    comment: 'CoolPay: nominal pembayaran Rp 59.000 tidak sama dengan total pesanan Rp 60.000 (referensi TEST-9004). Pesanan ditahan untuk diperiksa.',
    notify: 0,
  });

  // 6. Valid signature, another merchant code than the one learnt: the signature already proves the callback is for
  // this shop, so the payment is applied; the shop records a notice for the settings page.
  expect(setting('payment_coolpay_merchant_code')).toBe(merchant().COOLPAY_MERCHANT_CODE);
  const otherMerchant = body({ merchant_ref: `OC-${pendingId}`, merchant_code: 'MRC-0000001', reference: 'TEST-9003' });
  // First a database fault while the payment is recorded: an error answered 500, not a lost race (no "Pembayaran
  // ganda" note, nothing recorded as processed). CoolPay's retry then applies it.
  sql('ALTER TABLE `{p}coolpay_order` RENAME COLUMN `paid_method` TO `paid_method_e2e`');
  try {
    const fault = await post(request, otherMerchant);
    expect(fault.status()).toBe(500);
  } finally {
    sql('ALTER TABLE `{p}coolpay_order` RENAME COLUMN `paid_method_e2e` TO `paid_method`');
  }
  const afterFault = order(pendingId);
  expect(afterFault.state).toBe(afterFault.states.hold);
  expect(afterFault.coolpay!.paid_reference).toBeNull();
  expect(afterFault.events).toEqual(held.events);
  expect(afterFault.history).toEqual(held.history);
  const otherRes = await post(request, otherMerchant);
  expect(otherRes.status()).toBe(200);
  expect(await otherRes.json()).toEqual({ received: true, result: 'applied' });
  const paidOther = order(pendingId);
  expect(paidOther.state).toBe(paidOther.states.paid);
  expect(paidOther.coolpay!.paid_reference).toBe('TEST-9003');
  expect(paidOther.transactionId).toBe('TEST-9003');
  expect(setting('payment_coolpay_merchant_code')).toBe(merchant().COOLPAY_MERCHANT_CODE);
  expect(JSON.parse(setting('payment_coolpay_merchant_code_notice'))).toEqual(expect.objectContaining({ code: 'MRC-0000001', reference: 'TEST-9003' }));
});

test('the settings page: learnt merchant code, its notice, the prefix rule, and the cron warnings', async ({ page, request }) => {
  const token = await adminLogin(page);
  const settingsUrl = adminUrl('extension/coolpay/payment/coolpay', token);

  await page.goto(settingsUrl);
  const code = page.locator('#input-payment-coolpay-merchant-code');
  await expect(code).toHaveValue(merchant().COOLPAY_MERCHANT_CODE);
  await expect(code).toHaveAttribute('readonly', /.*/);
  await expect(code).not.toHaveAttribute('name', /.*/);
  await expect(page.locator('.coolpay-warning').filter({ hasText: `membawa kode merchant MRC-0000001, padahal toko ini mencatat kode merchant ${merchant().COOLPAY_MERCHANT_CODE}` })).toBeVisible();

  // A prefix ending in a digit is refused: OC-1 + 23 would be the same merchant_ref as OC- + 123.
  await page.locator('#input-payment-coolpay-prefix').fill('OC-1');
  await page.locator('#button-coolpay-save').click();
  await expect(page.locator('#error-payment-coolpay-prefix')).toHaveText('Awalan nomor pesanan harus 1 sampai 20 karakter berupa huruf, angka, tanda - atau _, dan tidak boleh diakhiri angka (misalnya OC-).');
  expect(setting('payment_coolpay_prefix')).toBe('OC-');

  // The cron: never run, then run, then stale.
  const setLastRun = (value: string | null) =>
    ocJson(`
      $db->query("DELETE FROM {$p}setting WHERE store_id = 0 AND \`key\` = 'payment_coolpay_cron_last_run'");
      ${value === null ? '' : `$db->query("INSERT INTO {$p}setting SET store_id = 0, code = 'payment_coolpay', \`key\` = 'payment_coolpay_cron_last_run', value = '${value}', serialized = 0");`}
      echo json_encode(['ok' => true]);
    `);
  setLastRun(null);
  await page.goto(settingsUrl);
  await expect(page.locator('.coolpay-warning').filter({ hasText: 'Cron cek status belum pernah berjalan.' })).toBeVisible();
  await runCron(request);
  expect(Math.abs(Number(setting('payment_coolpay_cron_last_run')) - Date.now() / 1000)).toBeLessThan(120);
  await page.goto(settingsUrl);
  await expect(page.locator('.coolpay-warning').filter({ hasText: 'Cron cek status' })).toHaveCount(0);
  setLastRun(String(Math.floor(Date.now() / 1000) - 7200));
  await page.goto(settingsUrl);
  await expect(page.locator('.coolpay-warning').filter({ hasText: /Cron cek status terakhir berjalan pada .+, lebih dari satu jam lalu\./ })).toBeVisible();
  await runCron(request);

  // A copy of the store: the address recorded with the first checkout session differs from the current one.
  const recorded = setting('payment_coolpay_store_url');
  expect(recorded).toBe('http://localhost:8083/');
  await page.goto(settingsUrl);
  await expect(page.locator('.coolpay-warning').filter({ hasText: 'Toko ini sekarang berjalan di' })).toHaveCount(0);
  const setStoreUrl = (value: string) =>
    ocJson(`$db->query("UPDATE {$p}setting SET value = '" . $db->real_escape_string(${JSON.stringify(value)}) . "' WHERE store_id = 0 AND \`key\` = 'payment_coolpay_store_url'"); echo json_encode(['ok' => true]);`);
  setStoreUrl('https://toko-asli.example/');
  const copyWarning = page.locator('.coolpay-warning').filter({
    hasText:
      'Toko ini sekarang berjalan di http://localhost:8083/, tetapi sesi pembayaran CoolPay pertamanya dibuat di https://toko-asli.example/. Bila ini salinan toko (staging, uji coba, atau kloning), salinan ini memakai awalan nomor pesanan dan kunci yang sama dengan toko asli',
  });
  const markChecked = page.getByRole('button', { name: 'Tandai sudah diperiksa' });
  const checkedHelp = page.getByText('Tekan setelah salinan ini memakai awalan atau akun CoolPay sendiri, atau bila toko memang pindah ke alamat ini.');
  try {
    await page.goto(settingsUrl);
    await expect(copyWarning).toBeVisible();
    await expect(markChecked).toBeVisible();
    await expect(checkedHelp).toBeVisible();
    // Saving the settings (as a copy would, for any reason) keeps the recorded address and the warning.
    await page.locator('#button-coolpay-save').click();
    await expect(page.locator('#alert .alert-success')).toBeVisible();
    expect(setting('payment_coolpay_store_url')).toBe('https://toko-asli.example/');
    await page.goto(settingsUrl);
    await expect(copyWarning).toBeVisible();
    // Only the explicit confirmation records the current address.
    await markChecked.click();
    await expect(page.locator('#alert .alert-success')).toHaveText(/Alamat http:\/\/localhost:8083\/ dicatat sebagai alamat toko ini\./);
    await expect(copyWarning).toHaveCount(0);
    expect(setting('payment_coolpay_store_url')).toBe('http://localhost:8083/');
    await page.goto(settingsUrl);
    await expect(copyWarning).toHaveCount(0);
  } finally {
    setStoreUrl(recorded);
  }
});

test('in maintenance mode the storefront answers 503, but the callback and the cron still answer as usual', async ({ request }) => {
  const setMaintenance = (on: boolean) =>
    ocJson(`
      $db->query("UPDATE {$p}setting SET value = '${on ? 1 : 0}' WHERE store_id = 0 AND \`key\` = 'config_maintenance'");
      echo json_encode(['n' => $db->affected_rows]);
    `);
  setMaintenance(true);
  try {
    expect((await request.get('/index.php?route=common/home&language=id-id')).status()).toBe(503);
    expect((await request.get('/index.php?route=product/category&language=id-id&path=20')).status()).toBe(503);

    const unknown = body({ merchant_ref: 'OC-999999', reference: 'TEST-9010' });
    const ok = await post(request, unknown);
    expect(ok.status()).toBe(200);
    expect(await ok.json()).toEqual({ received: true, result: 'unknown_order' });
    const forged = await post(request, unknown, 'cp_test_whsec_not_the_real_secret');
    expect(forged.status()).toBe(401);
    expect((await request.get(CRON + cronToken())).status()).toBe(200);
    expect((await request.get(CRON + '0'.repeat(40))).status()).toBe(403);
    // Only those two routes: the other CoolPay pages stay closed like the rest of the shop.
    expect((await request.get('/index.php?route=extension/coolpay/payment/coolpay.status&order_id=1&key=x')).status()).toBe(503);
  } finally {
    setMaintenance(false);
  }
  expect((await request.get('/index.php?route=common/home&language=id-id')).status()).toBe(200);
});

test('the cron status check needs its token', async ({ request }) => {
  const token = cronToken();
  expect(token).toMatch(/^[a-f0-9]{40}$/);
  const route = '/index.php?route=extension/coolpay/payment/coolpay.cron';
  expect((await request.get(`${route}&token=${'0'.repeat(40)}`)).status()).toBe(403);
  expect((await request.get(route)).status()).toBe(403);
  const ok = await request.get(`${route}&token=${token}`);
  expect(ok.status()).toBe(200);
  expect(await ok.json()).toEqual(expect.objectContaining({ checked: expect.any(Number), changed: expect.any(Number), open: expect.any(Number), errors: 0 }));
});

test('a payment whose paid status change fails after the claim is finished by the retry, and is never cancelled meanwhile', async ({ page, request }) => {
  const run = Date.now().toString(36).toUpperCase();
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, productId('KOPI-01'));
  await checkoutToPayment(page);
  const id = await chooseCoolPayAndOrder(page);
  await waitForMethods(page);
  await page.goto('about:blank');
  const before = order(id);
  expect(before.state).toBe(before.states.awaiting);
  const reference = `TEST-9500-${run}`;
  const paidNote = `CoolPay: pembayaran diterima, referensi ${reference}`;
  const paid = body({ reference, merchant_ref: `OC-${id}`, amount: before.total, total_paid: before.total });

  installFaultEvent(id);
  try {
    // The reference is claimed, then another extension fails in addHistory(): an error, answered 5xx so CoolPay
    // sends the callback again.
    const failed = await post(request, paid);
    expect(failed.status()).toBe(500);
    let now = order(id);
    expect(now.state).toBe(before.states.awaiting);
    expect(now.coolpay?.paid_reference).toBe(reference);
    expect(now.history.filter((h) => h.status === before.states.paid)).toEqual([]);
    expect(now.events.filter((e) => e.reference === reference)).toEqual([]);

    // Meanwhile the cron still checks the order (claimed, but not paid) and, with every session over, never cancels it.
    ageSessions(id);
    await runCron(request);
    now = order(id);
    expect(now.coolpay?.last_checked_at, 'checked by the cron').toBeTruthy();
    expect(now.state).toBe(before.states.awaiting);

    // The retry finishes the payment: one paid history entry, with the paid note.
    const retried = await post(request, paid);
    expect(retried.status()).toBe(200);
    expect(await retried.json()).toEqual({ received: true, result: 'applied' });
    now = order(id);
    expect(now.state).toBe(before.states.paid);
    const paidEntries = now.history.filter((h) => h.status === before.states.paid);
    expect(paidEntries).toHaveLength(1);
    expect(paidEntries[0].comment).toContain(paidNote);
    expect(now.history.filter((h) => h.comment.includes(paidNote))).toHaveLength(1);
    expect(now.transactionId).toBe(reference);
    expect(now.events.filter((e) => e.reference === reference)).toEqual([expect.objectContaining({ status: 'PAID', reason: 'repair_paid' })]);

    // A plain replay of the fully applied payment is a duplicate and changes nothing.
    const replay = await post(request, paid);
    expect(replay.status()).toBe(200);
    expect(await replay.json()).toEqual({ received: true, result: 'duplicate' });
    expect(order(id)).toEqual(now);
  } finally {
    removeFaultEvent();
  }

  // The expired marker is written only over open, never over completed (the extension's own repository on
  // OpenCart's own database driver).
  const sessionId = before.sessions[0].session_id;
  const marker = ocJson<{ status: string }>(`
    require_once DIR_OPENCART . 'system/library/db/mysqli.php';
    require_once DIR_EXTENSION . 'coolpay/system/library/vendor/autoload.php';
    $driver = new \\Opencart\\System\\Library\\DB\\MySQLi(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    $repository = new \\CoolPay\\OpenCart\\Adapter\\Repository($driver, $p, DB_DATABASE);
    $repository->setSessionStatus(${id}, ${JSON.stringify(sessionId)}, 'completed');
    $repository->setSessionStatus(${id}, ${JSON.stringify(sessionId)}, 'expired');
    echo json_encode(['status' => value($db, "SELECT status FROM {$p}coolpay_session WHERE order_id = ${id} AND session_id = '" . $db->real_escape_string(${JSON.stringify(sessionId)}) . "'")]);
  `);
  expect(marker.status).toBe('completed');
});
