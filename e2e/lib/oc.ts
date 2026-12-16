import { expect, type FrameLocator, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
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
  await page.locator('#button-payment-methods').click();
  const modal = page.locator('#modal-payment');
  await expect(modal).toBeVisible();
  await expect(modal.getByText('Bayar dengan CoolPay').first()).toBeVisible();
  await modal.locator('#input-payment-method-coolpay-coolpay').check();
  await page.locator('#button-payment-method').click();
  await expect(modal).toBeHidden();
  await expect(page.locator('#input-payment-method')).toHaveValue('Bayar dengan CoolPay');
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
