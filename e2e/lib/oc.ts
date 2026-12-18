import { expect, type APIRequestContext, type FrameLocator, type Page } from '@playwright/test';
import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { admin, customer, PHP, SHOP_DIR, shot, SITE_URL } from './env';

const RUNNER = path.join(__dirname, '..', 'bin', 'oc-run.php');

/** Runs PHP against the shop database ($db mysqli, $p table prefix) and parses what it echoes as JSON. */
export function ocJson<T = any>(code: string): T {
  const out = execFileSync(PHP, [RUNNER, SHOP_DIR], { input: code, encoding: 'utf8', timeout: 60_000 });
  return JSON.parse(out) as T;
}

/** A setting of the CoolPay extension, read from the database. */
export function setting(key: string): string {
  return ocJson<{ v: string | null }>(`echo json_encode(['v' => value($db, "SELECT value FROM {$p}setting WHERE store_id = 0 AND \`key\` = '" . $db->real_escape_string(${JSON.stringify(key)}) . "'")]);`).v ?? '';
}

export interface HistoryEntry {
  status: number;
  comment: string;
  notify: number;
}

export interface OrderInfo {
  id: number;
  state: number;
  stateName: string;
  total: number;
  currency: string;
  transactionId: string;
  paymentMethod: { name: string; code: string };
  history: HistoryEntry[];
  coolpay: Record<string, any> | null;
  sessions: { session_id: string; mode: string; amount: number; expires_at: number; attempt: number; status: string }[];
  events: Record<string, any>[];
  states: { awaiting: number; paid: number; cancelled: number; hold: number };
}

/** Everything the tests check about one order, read straight from the database. */
export function order(id: number): OrderInfo {
  return ocJson<OrderInfo>(`
    $id = ${Number(id)};
    $o = rows($db, "SELECT o.*, s.name AS status_name FROM {$p}order o LEFT JOIN {$p}order_status s ON s.order_status_id = o.order_status_id AND s.language_id = o.language_id WHERE o.order_id = $id")[0];
    $setting = function (string $key) use ($db, $p): int {
      return (int) value($db, "SELECT value FROM {$p}setting WHERE store_id = 0 AND \`key\` = '$key'");
    };
    $history = rows($db, "SELECT order_status_id AS status, comment, notify FROM {$p}order_history WHERE order_id = $id ORDER BY order_history_id");
    $row = rows($db, "SELECT * FROM {$p}coolpay_order WHERE order_id = $id");
    $events = rows($db, "SELECT reference, status, event, amount, method, action, reason, source FROM {$p}coolpay_event WHERE order_id = $id ORDER BY coolpay_event_id");
    $sessions = rows($db, "SELECT session_id, mode, amount, expires_at, attempt, status FROM {$p}coolpay_session WHERE order_id = $id ORDER BY coolpay_session_id");
    $method = json_decode((string) $o['payment_method'], true) ?: [];
    echo json_encode([
      'id' => (int) $o['order_id'],
      'state' => (int) $o['order_status_id'],
      'stateName' => (string) $o['status_name'],
      'total' => (int) round((float) $o['total'] * (float) $o['currency_value']),
      'currency' => (string) $o['currency_code'],
      'transactionId' => (string) $o['transaction_id'],
      'paymentMethod' => ['name' => (string) ($method['name'] ?? ''), 'code' => (string) ($method['code'] ?? '')],
      'history' => $history,
      'coolpay' => $row[0] ?? null,
      'sessions' => $sessions,
      'events' => $events,
      'states' => [
        'awaiting' => $setting('payment_coolpay_awaiting_status_id'),
        'paid' => $setting('payment_coolpay_paid_status_id'),
        'cancelled' => $setting('payment_coolpay_cancelled_status_id'),
        'hold' => $setting('payment_coolpay_hold_status_id'),
      ],
    ]);
  `);
}

/**
 * Moves the stored end time of sessions of the order into the past (all of them, or the given ones), as if their
 * payment time had run out. CoolPay itself still has them open; the status check then confirms there is no payment.
 */
export function ageSessions(id: number, sessionIds?: string[], secondsAgo = 7200): void {
  ocJson(`
    $id = ${Number(id)};
    $ids = json_decode(${JSON.stringify(JSON.stringify(sessionIds ?? null))}, true);
    $past = time() - ${Number(secondsAgo)};
    foreach (rows($db, "SELECT session_id FROM {$p}coolpay_session WHERE order_id = $id") as $s) {
      if ($ids === null || in_array($s['session_id'], $ids, true)) {
        $sid = $db->real_escape_string($s['session_id']);
        $db->query("UPDATE {$p}coolpay_session SET expires_at = $past WHERE order_id = $id AND session_id = '$sid'");
        $db->query("UPDATE {$p}coolpay_order SET session_expires_at = $past WHERE order_id = $id AND session_id = '$sid'");
      }
    }
    $db->query("UPDATE {$p}coolpay_order SET last_checked_at = NULL WHERE order_id = $id");
    echo json_encode(['ok' => true]);
  `);
}

/** Lets the next status check of the order run now (one check per order every 10 seconds). */
export function allowStatusCheck(id: number): void {
  ocJson(`$db->query("UPDATE {$p}coolpay_order SET last_checked_at = NULL WHERE order_id = ${Number(id)}"); echo json_encode(['ok' => true]);`);
}

/** Moves the day the order was placed (the order and its CoolPay row) into the past. */
export function placedAgo(id: number, secondsAgo: number): void {
  ocJson(`
    $when = date('Y-m-d H:i:s', time() - ${Number(secondsAgo)});
    $db->query("UPDATE {$p}order SET date_added = '$when' WHERE order_id = ${Number(id)}");
    $db->query("UPDATE {$p}coolpay_order SET date_added = '$when' WHERE order_id = ${Number(id)}");
    echo json_encode(['ok' => true]);
  `);
}

/**
 * Whether the cron's query selects the order now: the installed extension's repository on OpenCart's own database
 * driver, the cron's 48-hour window, the awaiting status, and test mode (the lab store's mode).
 */
export function cronSelects(id: number): boolean {
  return ocJson<{ ids: number[] }>(`
    ${EXTENSION_REPOSITORY}
    $awaiting = (int) value($db, "SELECT value FROM {$p}setting WHERE store_id = 0 AND \`key\` = 'payment_coolpay_awaiting_status_id'");
    $rows = $repository->awaitingForStatusCheck($awaiting, time() - 172800, 1000, 'sandbox');
    echo json_encode(['ids' => array_map('intval', array_column($rows, 'order_id'))]);
  `).ids.includes(Number(id));
}

/** The installed extension's repository as $repository, on OpenCart's own database driver (as the shop uses it). */
const EXTENSION_REPOSITORY = `
    require_once DIR_OPENCART . 'system/library/db/mysqli.php';
    require_once DIR_EXTENSION . 'coolpay/system/library/vendor/autoload.php';
    $driver = new \\Opencart\\System\\Library\\DB\\MySQLi(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    $repository = new \\CoolPay\\OpenCart\\Adapter\\Repository($driver, $p, DB_DATABASE);
`;

/** Whether the cron's step for orders whose payment never started selects the order now (48 hours, the extension's own query). */
export function neverStartedSelects(id: number): boolean {
  return ocJson<{ ids: number[] }>(`
    ${EXTENSION_REPOSITORY}
    $awaiting = (int) value($db, "SELECT value FROM {$p}setting WHERE store_id = 0 AND \`key\` = 'payment_coolpay_awaiting_status_id'");
    $rows = $repository->neverStartedForCancel($awaiting, time() - 172800, 1000);
    echo json_encode(['ids' => array_map('intval', array_column($rows, 'order_id'))]);
  `).ids.includes(Number(id));
}

/** Adds a session to the order's session list only (the extension's repository), as a session of another mode would be. */
export function addSessionRow(id: number, mode: 'sandbox' | 'live', expiresIn = 3600): string {
  return ocJson<{ id: string }>(`
    ${EXTENSION_REPOSITORY}
    $sessionId = 'cs_e2e_' . bin2hex(random_bytes(6));
    $row = $repository->findByOrderId(${Number(id)});
    $repository->addSession(${Number(id)}, new \\CoolPay\\OpenCart\\CheckoutSession($sessionId, ${JSON.stringify(mode)}, (int) $row['amount'], time() + ${Number(expiresIn)}, 1));
    echo json_encode(['id' => $sessionId]);
  `).id;
}

export function removeSessionRows(id: number): void {
  ocJson(`$db->query("DELETE FROM {$p}coolpay_session WHERE order_id = ${Number(id)}"); echo json_encode(['ok' => true]);`);
}

/** Sets (or clears, with null) the payment reference claimed for the order. */
export function setPaidReference(id: number, reference: string | null): void {
  ocJson(`
    $value = ${reference === null ? "'NULL'" : `"'" . $db->real_escape_string(${JSON.stringify(reference)}) . "'"`};
    $db->query("UPDATE {$p}coolpay_order SET paid_reference = $value WHERE order_id = ${Number(id)}");
    echo json_encode(['ok' => true]);
  `);
}

/** Where the extension's log ends now; orderLog() reads from there. */
export function logMark(): number {
  return ocJson<{ size: number }>(`$f = DIR_LOGS . 'coolpay.log'; clearstatcache(); echo json_encode(['size' => is_file($f) ? filesize($f) : 0]);`).size;
}

/** The extension's log lines for the order written after the mark (system/storage/logs/coolpay.log). */
export function orderLog(id: number, mark: number): string[] {
  return ocJson<{ lines: string[] }>(`
    $f = DIR_LOGS . 'coolpay.log';
    $text = is_file($f) ? (string) file_get_contents($f, false, null, ${Number(mark)}) : '';
    $lines = array_values(array_filter(explode("\n", $text), static function (string $line): bool {
      return strpos($line, ' order ${Number(id)} ') !== false;
    }));
    echo json_encode(['lines' => $lines]);
  `).lines;
}

/**
 * Makes CoolPay refuse every request of the store, as when the store cannot reach it: the sandbox secret key is
 * swapped for a random one. The real key is kept inside the store (never in the test output) and put back by
 * restoreApiKey().
 */
export function refuseApiKey(): void {
  ocJson(`
    $key = 'payment_coolpay_test_secret_key';
    if ((string) value($db, "SELECT value FROM {$p}setting WHERE store_id = 0 AND code = 'coolpay_e2e' AND \`key\` = 'coolpay_e2e_secret_key_backup'") === '') {
      $db->query("INSERT INTO {$p}setting (store_id, code, \`key\`, value, serialized) SELECT 0, 'coolpay_e2e', 'coolpay_e2e_secret_key_backup', value, 0 FROM {$p}setting WHERE store_id = 0 AND \`key\` = '$key'");
    }
    $fake = 'cp_test_sk_' . bin2hex(random_bytes(16));
    $db->query("UPDATE {$p}setting SET value = '$fake' WHERE store_id = 0 AND \`key\` = '$key'");
    echo json_encode(['ok' => true]);
  `);
}

export function restoreApiKey(): void {
  ocJson(`
    $key = 'payment_coolpay_test_secret_key';
    $backup = (string) value($db, "SELECT value FROM {$p}setting WHERE store_id = 0 AND code = 'coolpay_e2e' AND \`key\` = 'coolpay_e2e_secret_key_backup'");
    if ($backup !== '') {
      $db->query("UPDATE {$p}setting SET value = '" . $db->real_escape_string($backup) . "' WHERE store_id = 0 AND \`key\` = '$key'");
      $db->query("DELETE FROM {$p}setting WHERE store_id = 0 AND code = 'coolpay_e2e' AND \`key\` = 'coolpay_e2e_secret_key_backup'");
    }
    echo json_encode(['ok' => $backup !== '']);
  `);
}

/**
 * Plays the payment page in a race with the cron: takes the order lock, waits until the cron has picked the order
 * (its claim sets last_checked_at, right before it waits for the lock), stores a new session under the lock as the
 * payment page does, then lets the lock go. Returns what the cron answered and the id of the stored session.
 */
export async function storeSessionWhileCronWaits<T>(id: number, cron: () => Promise<T>): Promise<{ cron: T; sessionId: string }> {
  const child = spawn(PHP, [RUNNER, SHOP_DIR], { stdio: ['pipe', 'pipe', 'pipe'] });
  let out = '';
  let err = '';
  child.stdout.on('data', (chunk) => (out += chunk));
  child.stderr.on('data', (chunk) => (err += chunk));
  const exited = new Promise<number | null>((resolve) => child.on('close', resolve));
  child.stdin.end(`
    ${EXTENSION_REPOSITORY}
    $id = ${Number(id)};
    if (!$repository->lock($id, 10)) {
      throw new RuntimeException('The order lock could not be taken.');
    }
    echo json_encode(['locked' => true]), "\n";
    fflush(STDOUT);
    $claimed = false;
    $until = microtime(true) + 60;
    while (!$claimed && microtime(true) < $until) {
      $claimed = value($db, "SELECT last_checked_at FROM {$p}coolpay_order WHERE order_id = $id") !== null;
      if (!$claimed) {
        usleep(50000);
      }
    }
    $sessionId = 'cs_e2e_race_' . bin2hex(random_bytes(6));
    if ($claimed) {
      $row = $repository->findByOrderId($id);
      $repository->storeSession($id, new \\CoolPay\\OpenCart\\CheckoutSession($sessionId, 'sandbox', (int) $row['amount'], time() + 3600, 1), 'e2e_' . bin2hex(random_bytes(8)));
    }
    $repository->unlock($id);
    echo json_encode(['claimed' => $claimed, 'session' => $sessionId]), "\n";
  `);
  await expect.poll(() => out.includes('"locked"') || err !== '', { timeout: 30_000, intervals: [100] }).toBe(true);
  expect(err).toBe('');
  const answer = await cron();
  expect(await exited).toBe(0);
  const last = JSON.parse(out.trim().split('\n').pop()!) as { claimed: boolean; session: string };
  expect(last.claimed, 'the cron picked the order while the lock was held').toBe(true);
  return { cron: answer, sessionId: last.session };
}

const FAULT_CONTROLLER = path.join(SHOP_DIR, 'catalog', 'controller', 'event', 'coolpayfault.php');

/** Registers an event that fails once in addHistory() of the given order (e2e fixture, never shipped). */
export function installFaultEvent(orderId: number): void {
  fs.copyFileSync(path.join(__dirname, '..', 'fixtures', 'coolpayfault.php'), FAULT_CONTROLLER);
  ocJson(`
    $db->query("DELETE FROM {$p}event WHERE code = 'coolpay_e2e_fault'");
    $db->query("INSERT INTO {$p}event SET code = 'coolpay_e2e_fault', description = 'CoolPay e2e fault', \`trigger\` = 'catalog/model/checkout/order.addHistory/before', action = 'event/coolpayfault', status = 1, sort_order = 0");
    $db->query("DELETE FROM {$p}setting WHERE store_id = 0 AND \`key\` = 'coolpay_e2e_fail_order'");
    $db->query("INSERT INTO {$p}setting SET store_id = 0, code = 'coolpay_e2e', \`key\` = 'coolpay_e2e_fail_order', value = '${Number(orderId)}', serialized = 0");
    echo json_encode(['ok' => true]);
  `);
}

export function removeFaultEvent(): void {
  ocJson(`
    $db->query("DELETE FROM {$p}event WHERE code = 'coolpay_e2e_fault'");
    $db->query("DELETE FROM {$p}setting WHERE store_id = 0 AND \`key\` = 'coolpay_e2e_fail_order'");
    echo json_encode(['ok' => true]);
  `);
  fs.rmSync(FAULT_CONTROLLER, { force: true });
}

/**
 * Makes the shop refuse every callback (401), as a firewall that blocks CoolPay would: the sandbox callback secret
 * is swapped for a random one. The real secret is kept in the shop database (never in the test output) and put
 * back by unblockCallbacks(). CoolPay retries the refused callbacks with its backoff.
 */
export function blockCallbacks(): void {
  ocJson(`
    $key = 'payment_coolpay_test_callback_secret';
    if ((string) value($db, "SELECT value FROM {$p}setting WHERE store_id = 0 AND code = 'coolpay_e2e' AND \`key\` = 'coolpay_e2e_secret_backup'") === '') {
      $db->query("INSERT INTO {$p}setting (store_id, code, \`key\`, value, serialized) SELECT 0, 'coolpay_e2e', 'coolpay_e2e_secret_backup', value, 0 FROM {$p}setting WHERE store_id = 0 AND \`key\` = '$key'");
    }
    $fake = 'cp_test_whsec_' . bin2hex(random_bytes(18));
    $db->query("UPDATE {$p}setting SET value = '$fake' WHERE store_id = 0 AND \`key\` = '$key'");
    echo json_encode(['ok' => true]);
  `);
}

export function unblockCallbacks(): void {
  ocJson(`
    $backup = (string) value($db, "SELECT value FROM {$p}setting WHERE store_id = 0 AND code = 'coolpay_e2e' AND \`key\` = 'coolpay_e2e_secret_backup'");
    if ($backup !== '') {
      $db->query("UPDATE {$p}setting SET value = '" . $db->real_escape_string($backup) . "' WHERE store_id = 0 AND \`key\` = 'payment_coolpay_test_callback_secret'");
      $db->query("DELETE FROM {$p}setting WHERE code = 'coolpay_e2e'");
    }
    echo json_encode(['ok' => $backup !== '']);
  `);
}

export function cronToken(): string {
  return setting('payment_coolpay_cron_token');
}

export const CRON = '/index.php?route=extension/coolpay/payment/coolpay.cron&token=';

/** Calls the status check cron URL, as the shop's cron job does. */
export async function runCron(request: APIRequestContext): Promise<Record<string, number>> {
  const res = await request.get(CRON + cronToken());
  expect(res.status()).toBe(200);
  return res.json();
}

/** Polls the database until the order is in the expected status. */
export async function waitForOrderState(id: number, key: 'awaiting' | 'paid' | 'cancelled' | 'hold', timeout = 90_000): Promise<OrderInfo> {
  let last: OrderInfo = order(id);
  await expect
    .poll(
      () => {
        last = order(id);
        return last.state === last.states[key] ? key : `${last.stateName} (${last.state})`;
      },
      { timeout, intervals: [1000, 2000, 3000] },
    )
    .toBe(key);
  return last;
}

/** Empties the customer's stored cart, so every test starts with an empty cart. */
export function resetCustomerCart(): void {
  ocJson(`
    $email = $db->real_escape_string(${JSON.stringify(customer().OC_CUSTOMER_EMAIL)});
    $id = (int) value($db, "SELECT customer_id FROM {$p}customer WHERE email = '$email'");
    $db->query("DELETE FROM {$p}cart WHERE customer_id = $id");
    echo json_encode(['deleted' => $db->affected_rows]);
  `);
}

/** Product IDs of the lab shop, by model. */
export function productId(model: 'KOPI-01' | 'KUE-01'): number {
  return ocJson<{ id: number }>(`echo json_encode(['id' => (int) value($db, "SELECT product_id FROM {$p}product WHERE model = '${model}'")]);`).id;
}

// ---------------------------------------------------------------- storefront

export async function customerLogin(page: Page): Promise<void> {
  const c = customer();
  await page.goto('/index.php?route=account/login&language=id-id');
  await page.locator('#form-login #input-email').fill(c.OC_CUSTOMER_EMAIL);
  await page.locator('#form-login #input-password').fill(c.OC_CUSTOMER_PASSWORD);
  await page.locator('#form-login button[type=submit]').click();
  await page.waitForURL(/route=account\/account/);
}

export async function addToCart(page: Page, productId: number, quantity = 1): Promise<void> {
  await page.goto(`/index.php?route=product/product&language=id-id&product_id=${productId}`);
  await page.locator('#input-quantity').fill(String(quantity));
  await page.locator('#button-cart').click();
  await expect(page.locator('#alert .alert-success')).toBeVisible();
}

/** Applies a coupon on the cart page. */
export async function applyCoupon(page: Page, code: string): Promise<void> {
  await page.goto('/index.php?route=checkout/cart&language=id-id');
  await page.locator('button[data-bs-target="#collapse-coupon"]').click();
  await page.locator('#input-coupon').fill(code);
  await page.locator('#collapse-coupon button.btn-primary').click();
  await expect(page.locator('#alert .alert-success')).toBeVisible();
}

/** Walks the one-page checkout: saved address, flat shipping. Payment is chosen next. */
export async function checkoutToPayment(page: Page): Promise<void> {
  await page.goto('/index.php?route=checkout/checkout&language=id-id');
  const address = page.locator('#input-shipping-address');
  await expect(address).toBeVisible();
  const value = await address.locator('option').nth(1).getAttribute('value');
  await address.selectOption(value!);
  await expect(page.locator('#alert .alert-success').first()).toBeVisible();
  await page.locator('#button-shipping-methods').click();
  await expect(page.locator('#modal-shipping')).toBeVisible();
  await page.locator('#input-shipping-method-flat-flat').check();
  await page.locator('#button-shipping-method').click();
  await expect(page.locator('#modal-shipping')).toBeHidden();
  await expect(page.locator('#input-shipping-method')).not.toHaveValue('');
}

/** Chooses "Bayar dengan CoolPay" and confirms the order. Returns the new order ID. */
export async function chooseCoolPayAndOrder(page: Page, screenshot?: string): Promise<number> {
  await chooseCoolPay(page);
  const confirm = page.locator('#coolpay-confirm');
  await expect(confirm).toContainText('QRIS dan Virtual Account');
  if (screenshot) {
    // The success toasts of the checkout steps would cover the payment section.
    await page.locator('#alert .alert').evaluateAll((alerts) => alerts.forEach((el) => el.remove()));
    // The chosen method, the order totals, and the CoolPay confirm block in one view.
    await confirm.evaluate((el) => {
      el.scrollIntoView({ block: 'end', behavior: 'instant' });
      window.scrollBy({ top: 40, behavior: 'instant' });
    });
    await page.screenshot({ path: shot(screenshot) });
  }
  await confirm.locator('#button-confirm').click();
  await page.waitForURL(/coolpay\.pay/);
  const id = Number(new URL(page.url()).searchParams.get('order_id'));
  expect(id).toBeGreaterThan(0);
  return id;
}

async function chooseCoolPay(page: Page): Promise<void> {
  await page.locator('#button-payment-methods').click();
  const modal = page.locator('#modal-payment');
  await expect(modal).toBeVisible();
  await expect(modal.getByText('Bayar dengan CoolPay').first()).toBeVisible();
  await modal.locator('#input-payment-method-coolpay-coolpay').check();
  await page.locator('#button-payment-method').click();
  await expect(modal).toBeHidden();
  await expect(page.locator('#input-payment-method')).toHaveValue('Bayar dengan CoolPay');
}

/**
 * Places the order like chooseCoolPayAndOrder(), but the customer leaves before the payment page loads: the
 * payment page is never requested from the shop, so the order gets no checkout session. Returns the order ID and the
 * payment page URL the customer did not open.
 */
export async function chooseCoolPayAndLeave(page: Page): Promise<{ id: number; payUrl: string }> {
  let payUrl = '';
  const pay = (url: URL) => url.searchParams.get('route') === 'extension/coolpay/payment/coolpay.pay';
  await page.route(pay, async (route) => {
    payUrl = route.request().url();
    await route.fulfill({ status: 200, contentType: 'text/html', body: '<p id="coolpay-e2e-left">left</p>' });
  });
  await chooseCoolPay(page);
  await page.locator('#coolpay-confirm #button-confirm').click();
  await expect(page.locator('#coolpay-e2e-left')).toBeAttached();
  await page.unroute(pay);
  const target = new URL(payUrl);
  const id = Number(target.searchParams.get('order_id'));
  expect(id).toBeGreaterThan(0);
  return { id, payUrl: target.pathname + target.search };
}

// ---------------------------------------------------------------- CoolPay popup

/** Screenshot with the popup open; the popup animates between screens, so let the transition end first. */
export async function popupShot(page: Page, name: string): Promise<void> {
  await page.waitForTimeout(1000);
  await page.screenshot({ path: shot(name), animations: 'disabled' });
}

export function popupFrame(page: Page): FrameLocator {
  return page.frameLocator('iframe[title="Pembayaran CoolPay"]');
}

export async function waitForMethods(page: Page): Promise<FrameLocator> {
  const popup = popupFrame(page);
  await expect(popup.getByText('Bayar pakai apa?')).toBeVisible({ timeout: 90_000 });
  return popup;
}

/** Chooses BCA Virtual Account in the popup and returns the VA number (digits only). */
export async function chooseBcaVa(popup: FrameLocator): Promise<string> {
  await popup.getByRole('button', { name: /BCA Virtual Account/ }).click();
  await expect(popup.getByText('Nomor virtual account BCA')).toBeVisible();
  const text = (await popup.getByText(/^\d{4}( \d{1,4})+$/).first().textContent())!.trim();
  const va = text.replace(/\s+/g, '');
  expect(va).toMatch(/^\d{10,20}$/);
  return va;
}

/** Chooses QRIS in the popup and returns the QR content, copied with "Salin isi QR" (test payments only). */
export async function chooseQris(page: Page, popup: FrameLocator): Promise<string> {
  await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: SITE_URL });
  await popup.getByRole('button', { name: /QRIS/ }).first().click();
  const copy = popup.getByRole('button', { name: 'Salin isi QR' });
  await expect(copy).toBeVisible();
  await page.evaluate(() => navigator.clipboard.writeText(''));
  await copy.click();
  let content = '';
  await expect
    .poll(async () => {
      content = (await page.evaluate(() => navigator.clipboard.readText())).trim();
      return content.length;
    })
    .toBeGreaterThan(20);
  return content;
}

// ---------------------------------------------------------------- admin

/** Signs in to the admin and returns the user_token of the session (every admin URL needs it). */
export async function adminLogin(page: Page): Promise<string> {
  const a = admin();
  await page.goto('/admin/index.php?route=common/login');
  await page.locator('#input-username').fill(a.OC_ADMIN_USER);
  await page.locator('#input-password').fill(a.OC_ADMIN_PASSWORD);
  await page.locator('#form-login button[type=submit]').click();
  await page.waitForURL(/user_token=/);
  return new URL(page.url()).searchParams.get('user_token') || '';
}

export function adminUrl(route: string, token: string, args = ''): string {
  return `/admin/index.php?route=${route}&user_token=${encodeURIComponent(token)}${args ? '&' + args : ''}`;
}

/** Opens an order in the admin with the CoolPay tab shown. */
export async function adminOpenOrder(page: Page, token: string, id: number): Promise<void> {
  await page.goto(adminUrl('sale/order.info', token, `order_id=${id}`));
  await expect(page.locator('#history')).toBeAttached();
  await page.locator('a[href="#tab-coolpay"]').click();
  await expect(page.locator('#coolpay-admin-order')).toBeVisible();
}
