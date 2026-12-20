import { expect, test, type Page } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { EXTENSION_ZIP, merchant, SHOP_DIR, shot } from '../lib/env';
import { adminLogin, adminUrl, ocJson, setting } from '../lib/oc';
import { saveState } from '../lib/state';

interface InstallState {
  installId: number;
  installed: number;
  payment: boolean;
}

function installState(): InstallState {
  return ocJson<InstallState>(`
    $i = rows($db, "SELECT extension_install_id, status FROM {$p}extension_install WHERE code = 'coolpay'");
    echo json_encode([
      'installId' => (int) ($i[0]['extension_install_id'] ?? 0),
      'installed' => (int) ($i[0]['status'] ?? 0),
      'payment' => (bool) value($db, "SELECT COUNT(*) FROM {$p}extension WHERE type = 'payment' AND code = 'coolpay'"),
    ]);
  `);
}

/** An admin JSON action (the same URLs the admin buttons call). */
async function adminAction(page: Page, url: string): Promise<Record<string, any>> {
  const response = await page.request.get(url);
  expect(response.ok(), `${url.split('&user_token')[0]}: HTTP ${response.status()}`).toBeTruthy();
  const json = await response.json();
  expect(json.error, `${url.split('&user_token')[0]}: ${JSON.stringify(json.error)}`).toBeUndefined();
  return json;
}

/** Removes an earlier install the way an admin does (payment uninstall, extension uninstall, delete), so the zip goes through the installer every run. */
async function removeEarlierInstall(page: Page, token: string): Promise<void> {
  let state = installState();
  if (state.payment) await adminAction(page, adminUrl('extension/payment.uninstall', token, 'extension=coolpay&code=coolpay'));
  if (state.installed) await adminAction(page, adminUrl('marketplace/installer.uninstall', token, `extension_install_id=${state.installId}`));
  if (state.installId) await adminAction(page, adminUrl('marketplace/installer.delete', token, `extension_install_id=${state.installId}`));
  state = installState();
  expect(state).toEqual({ installId: 0, installed: 0, payment: false });
  // Uninstalling the payment extension also removed its maintenance-mode startup.
  expect(ocJson<{ n: number }>(`echo json_encode(['n' => (int) value($db, "SELECT COUNT(*) FROM {$p}startup WHERE code = 'coolpay'")]);`).n).toBe(0);
  expect(fs.existsSync(path.join(SHOP_DIR, 'extension/coolpay'))).toBeFalsy();
}

test('the extension zip installs through the OpenCart installer and connects to the CoolPay sandbox', async ({ page }) => {
  expect(fs.existsSync(EXTENSION_ZIP), `build the zip first: ${EXTENSION_ZIP}`).toBeTruthy();
  const m = merchant();
  const token = await adminLogin(page);
  await removeEarlierInstall(page, token);

  // Extensions > Installer: upload the zip, then install it.
  await page.goto(adminUrl('marketplace/installer', token));
  const chooser = page.waitForEvent('filechooser');
  await page.locator('#button-upload').click();
  await (await chooser).setFiles(EXTENSION_ZIP);
  await expect(page.locator('#alert .alert-success')).toBeVisible({ timeout: 60_000 });
  const row = page.locator('#extension tr').filter({ hasText: 'CoolPay' });
  await expect(row).toContainText('1.0.1');
  await row.locator('a.btn-success').click();
  await expect(page.locator('#progress-text .text-success')).toBeVisible({ timeout: 120_000 });
  await expect(row.locator('a.btn-warning')).toBeVisible();
  expect(fs.existsSync(path.join(SHOP_DIR, 'extension/coolpay/system/library/vendor/cool-payment/coolpay-php/src/Internal/SecretStore.php'))).toBeTruthy();

  // Extensions > Extensions > Payments: install CoolPay, then open its settings.
  await page.goto(adminUrl('marketplace/extension', token, 'type=payment'));
  const install = page.locator('#extension a.btn-success[href*="code=coolpay"]');
  await expect(install).toBeVisible();
  await install.click();
  const edit = page.locator('#extension a.btn-primary[href*="extension/coolpay/payment/coolpay"]');
  await expect(edit).toBeVisible();

  const installed = ocJson<{ status: string; tables: number; cron: string; prefix: string; startup: Record<string, unknown>[] }>(`
    $id = (int) value($db, "SELECT value FROM {$p}setting WHERE \`key\` = 'payment_coolpay_awaiting_status_id'");
    echo json_encode([
      'status' => (string) value($db, "SELECT name FROM {$p}order_status WHERE order_status_id = $id"),
      'tables' => (int) value($db, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('{$p}coolpay_order', '{$p}coolpay_session', '{$p}coolpay_event')"),
      'startup' => rows($db, "SELECT action, status FROM {$p}startup WHERE code = 'coolpay'"),
      'cron' => (string) value($db, "SELECT value FROM {$p}setting WHERE \`key\` = 'payment_coolpay_cron_token'"),
      'prefix' => (string) value($db, "SELECT value FROM {$p}setting WHERE \`key\` = 'payment_coolpay_prefix'"),
    ]);
  `);
  expect(installed.status).toBe('Menunggu pembayaran CoolPay');
  expect(installed.tables).toBe(3);
  // The catalog startup that keeps the callback and cron routes open in maintenance mode.
  expect(installed.startup).toEqual([{ action: 'catalog/extension/coolpay/startup/coolpay', status: 1 }]);
  expect(installed.cron).toMatch(/^[a-f0-9]{40}$/);
  expect(installed.prefix).toBe('OC-');

  await edit.click();
  await expect(page.getByText('Pengaturan CoolPay')).toBeVisible();
  await expect(page.locator('#input-payment-coolpay-mode')).toHaveValue('sandbox');
  const save = page.locator('#button-coolpay-save');

  // Live cannot be chosen before its keys are there.
  await page.locator('#input-payment-coolpay-mode').selectOption('live');
  await save.click();
  await expect(page.locator('#error-payment-coolpay-mode')).toHaveText('Isi kunci rahasia dan rahasia callback untuk Live sebelum memilih mode itu.');
  // A key of the wrong mode is refused.
  await page.locator('#input-payment-coolpay-live-secret-key').fill(m.COOLPAY_SECRET_KEY);
  await save.click();
  await expect(page.locator('#error-payment-coolpay-live-secret-key')).toHaveText('Kunci rahasia live harus diawali cp_live_sk_.');

  // The sandbox pair of the test merchant, and a live pair made up for this test (live keys are not issued yet):
  // the live callback secret lets 04-callback-security sign a live callback.
  const live = { key: 'cp_live_sk_' + randomBytes(18).toString('hex'), secret: 'cp_live_whsec_' + randomBytes(18).toString('hex') };
  saveState({ liveCallbackSecret: live.secret });
  await page.locator('#input-payment-coolpay-status').check();
  await page.locator('#input-payment-coolpay-mode').selectOption('sandbox');
  await page.locator('#input-payment-coolpay-test-secret-key').fill(m.COOLPAY_SECRET_KEY);
  await page.locator('#input-payment-coolpay-test-callback-secret').fill(m.COOLPAY_CALLBACK_SECRET);
  await page.locator('#input-payment-coolpay-live-secret-key').fill(live.key);
  await page.locator('#input-payment-coolpay-live-callback-secret').fill(live.secret);
  await save.click();
  await expect(page.locator('#alert .alert-success')).toContainText('Pengaturan disimpan.');
  for (const field of ['test-secret-key', 'test-callback-secret', 'live-secret-key', 'live-callback-secret']) {
    await expect(page.locator(`#input-payment-coolpay-${field}`)).toHaveValue('');
  }
  for (const [field, prefix] of [
    ['test-secret-key', 'cp_test_sk_'],
    ['test-callback-secret', 'cp_test_whsec_'],
    ['live-secret-key', 'cp_live_sk_'],
    ['live-callback-secret', 'cp_live_whsec_'],
  ]) {
    await expect(page.locator(`#help-payment-coolpay-${field}`)).toHaveText(new RegExp(`^Tersimpan: ${prefix}•+`));
  }
  await expect(page.locator('#coolpay-mode-info')).toContainText('Mode aktif: Mode uji (sandbox).');
  expect(await page.locator('#input-coolpay-callback-url').inputValue()).toBe(m.COOLPAY_CALLBACK_URL);

  await page.locator('#button-coolpay-test').click();
  await expect(page.locator('#alert .alert-success')).toHaveText(/Terhubung ke CoolPay\. Mode: Mode uji \(sandbox\)\. Metode pembayaran aktif: \d+\./);
  await expect(page.locator('#coolpay-methods input[type=checkbox]').first()).toBeAttached();

  // Reloaded, the page shows the stored keys only masked.
  await page.reload();
  await expect(page.locator('#help-payment-coolpay-test-secret-key')).toHaveText(/^Tersimpan: cp_test_sk_•+/);
  await expect(page.locator('#coolpay-methods input[type=checkbox]').first()).toBeAttached();
  const html = await page.content();
  for (const secret of [m.COOLPAY_SECRET_KEY, m.COOLPAY_CALLBACK_SECRET, live.key, live.secret]) {
    expect(html).not.toContain(secret);
  }
  await page.screenshot({ path: shot('09-admin-settings.png') });

  expect(setting('payment_coolpay_status')).toBe('1');
  expect(setting('payment_coolpay_mode')).toBe('sandbox');
  expect(setting('payment_coolpay_test_secret_key').startsWith('cp_test_sk_')).toBeTruthy();
  expect(setting('payment_coolpay_live_callback_secret').startsWith('cp_live_whsec_')).toBeTruthy();
});
