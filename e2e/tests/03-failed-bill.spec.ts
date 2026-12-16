import { expect, test } from '@playwright/test';
import { changeStatusInDashboard, dashboardContext, transactionByVa } from '../lib/coolpay';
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
  productId,
  resetCustomerCart,
  waitForMethods,
  waitForOrderState,
} from '../lib/oc';

test('a bill set to failed in the sandbox cancels the order that still awaits payment', async ({ page, browser }) => {
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, productId('KOPI-01'));
  await checkoutToPayment(page);
  const id = await chooseCoolPayAndOrder(page);
  const va = await chooseBcaVa(await waitForMethods(page));

  const dashboard = await dashboardContext(browser);
  const bill = await transactionByVa(dashboard, va);
  await changeStatusInDashboard(await dashboard.newPage(), bill.ref, 'Gagal');
  await dashboard.close();

  const info = await waitForOrderState(id, 'cancelled');
  expect(info.coolpay!.paid_reference).toBeNull();
  expect(info.transactionId).toBe('');
  expect(info.history).toEqual([
    { status: info.states.awaiting, comment: '', notify: 0 },
    { status: info.states.cancelled, comment: `CoolPay: tagihan ${bill.ref} gagal dibayar. Pesanan dibatalkan.`, notify: 0 },
  ]);
  expect(info.events).toEqual([expect.objectContaining({ reference: bill.ref, status: 'FAILED', event: 'payment.failed', action: 'cancel' })]);

  // Opening the payment page again shows the cancellation, without a payment button.
  await page.reload();
  await expect(page.locator('#coolpay-pay .alert-danger')).toHaveText('Pesanan ini dibatalkan karena pembayaran tidak selesai.');
  await expect(page.locator('#coolpay-pay-button')).toHaveCount(0);

  const adminPage = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  const token = await adminLogin(adminPage);
  await adminOpenOrder(adminPage, token, id);
  await adminPage.locator('a[href="#tab-history"]').click();
  const history = adminPage.locator('#history');
  await expect(history).toContainText(`CoolPay: tagihan ${bill.ref} gagal dibayar. Pesanan dibatalkan.`);
  await expect(history).toContainText('Dibatalkan');
  await history.evaluate((el) => {
    el.closest('.card')!.scrollIntoView({ block: 'start', behavior: 'instant' });
  });
  await adminPage.screenshot({ path: shot('11-order-cancelled.png') });
  await adminPage.close();
});
