import { expect, test } from '@playwright/test';
import { dashboardContext, payInSimulator, transactionByVa } from '../lib/coolpay';
import { shot } from '../lib/env';
import {
  addToCart,
  adminLogin,
  adminOpenOrder,
  checkoutToPayment,
  chooseBcaVa,
  chooseCoolPayAndOrder,
  customerLogin,
  order,
  popupShot,
  productId,
  resetCustomerCart,
  waitForMethods,
  waitForOrderState,
} from '../lib/oc';
import { saveState } from '../lib/state';

test('an order paid with BCA Virtual Account turns paid from the callback, with the CoolPay reference', async ({ page, browser }) => {
  resetCustomerCart();
  await customerLogin(page);

  await page.goto('/index.php?route=product/category&language=id-id&path=20');
  await expect(page.getByText('Kopi Susu Gula Aren').first()).toBeVisible();
  await page.screenshot({ path: shot('01-shop.png') });

  await addToCart(page, productId('KOPI-01'));
  await checkoutToPayment(page);
  const id = await chooseCoolPayAndOrder(page, '02-checkout-payment-option.png');

  // The order exists before any payment, in "Menunggu pembayaran CoolPay", with its checkout session stored.
  let info = order(id);
  expect(info.state).toBe(info.states.awaiting);
  expect(info.stateName).toBe('Menunggu pembayaran CoolPay');
  expect(info.total).toBe(60000);
  expect(info.currency).toBe('IDR');
  expect(info.paymentMethod).toEqual({ name: 'Bayar dengan CoolPay', code: 'coolpay.coolpay' });
  expect(info.coolpay).toMatchObject({ merchant_ref: `OC-${id}`, amount: 60000, session_amount: 60000, session_mode: 'sandbox', session_attempt: 1 });
  expect(info.coolpay!.session_id).toBeTruthy();
  expect(info.history).toEqual([{ status: info.states.awaiting, comment: '', notify: 0 }]);

  const popup = await waitForMethods(page);
  await popupShot(page, '03-popup-methods.png');
  const va = await chooseBcaVa(popup);
  await popupShot(page, '04-popup-va.png');

  // Nothing in the browser can mark the order paid: it is still awaiting while the bill is open.
  expect(order(id).state).toBe(info.states.awaiting);

  const dashboard = await dashboardContext(browser);
  const dash = await dashboard.newPage();
  const reference = await payInSimulator(dash, va, '05-dashboard-simulator.png');
  expect(reference).toMatch(/^[A-Z]+-\d+$/);

  await expect(popup.getByText('Terima kasih, pembayaran Anda berhasil.')).toBeVisible({ timeout: 90_000 });
  await popupShot(page, '06-popup-paid.png');

  // The payment page goes to the confirmation page once the popup closes; the page shows the server state.
  await page.waitForURL(/coolpay\.result/, { timeout: 60_000 });
  const block = page.locator('#coolpay-return');
  await expect(block.locator('.coolpay-return__message')).toHaveText('Pembayaran diterima. Terima kasih!', { timeout: 60_000 });
  await expect(block.locator('.coolpay-return__reference-value')).toHaveText(reference);
  await page.screenshot({ path: shot('07-confirmation-paid.png') });

  info = await waitForOrderState(id, 'paid');
  expect(info.coolpay!.paid_reference).toBe(reference);
  expect(info.coolpay!.paid_method).toBe('VA_BCA');
  expect(info.transactionId).toBe(reference);
  expect(info.history).toEqual([
    { status: info.states.awaiting, comment: '', notify: 0 },
    { status: info.states.paid, comment: `CoolPay: pembayaran diterima, referensi ${reference}, metode VA_BCA, Rp 60.000.`, notify: 0 },
  ]);
  expect(info.events).toEqual([
    expect.objectContaining({ reference, status: 'PAID', event: 'payment.succeeded', amount: 60000, action: 'mark_paid', source: 'callback' }),
  ]);

  // Admin: the paid status with the CoolPay note in the history, and the CoolPay tab with the reference.
  const adminPage = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  const token = await adminLogin(adminPage);
  await adminOpenOrder(adminPage, token, id);
  await expect(adminPage.locator('#coolpay-paid-reference')).toHaveText(`${reference} (VA_BCA)`);
  await expect(adminPage.locator('#coolpay-admin-order')).toContainText(`OC-${id}`);
  await adminPage.locator('#coolpay-admin-order').evaluate((el) => {
    el.closest('.card')!.scrollIntoView({ block: 'start', behavior: 'instant' });
  });
  await adminPage.screenshot({ path: shot('08-admin-order-paid.png') });
  await adminPage.locator('a[href="#tab-history"]').click();
  await expect(adminPage.locator('#history')).toContainText(`CoolPay: pembayaran diterima, referensi ${reference}`);

  const bill = await transactionByVa(dashboard, va);
  saveState({ paidOrder: id, paidReference: reference, paidTransactionId: bill.id });
  await adminPage.close();
  await dashboard.close();
});
