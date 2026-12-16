import { expect, test } from '@playwright/test';
import { dashboardContext, payInSimulator } from '../lib/coolpay';
import {
  addToCart,
  applyCoupon,
  checkoutToPayment,
  chooseCoolPayAndOrder,
  chooseQris,
  customerLogin,
  order,
  popupShot,
  productId,
  resetCustomerCart,
  waitForMethods,
  waitForOrderState,
} from '../lib/oc';

test('an order with a coupon and shipping goes to CoolPay as one line and is paid with QRIS', async ({ page, browser }) => {
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, productId('KUE-01'));
  await applyCoupon(page, 'HEMAT10');
  await checkoutToPayment(page);
  const id = await chooseCoolPayAndOrder(page);

  // Rp 125.000 - 10% + Rp 10.000 shipping.
  let info = order(id);
  expect(info.total).toBe(122500);
  expect(info.coolpay).toMatchObject({ merchant_ref: `OC-${id}`, amount: 122500, session_amount: 122500 });

  const popup = await waitForMethods(page);

  // The discount does not fit the product lines, so the session carries one line for the order plus the shipping fee.
  await popup.getByRole('button', { name: /Rincian/ }).click();
  await expect(popup.getByText(`Pesanan #${id}`)).toBeVisible();
  await expect(popup.getByText(/Rp\s?112\.500/).first()).toBeVisible();
  await expect(popup.getByText(/Rp\s?10\.000/).first()).toBeVisible();
  await popupShot(page, '10-qris-coupon.png');

  const qr = await chooseQris(page, popup);

  const dashboard = await dashboardContext(browser);
  const reference = await payInSimulator(await dashboard.newPage(), qr);
  await dashboard.close();

  info = await waitForOrderState(id, 'paid');
  expect(info.coolpay!.paid_reference).toBe(reference);
  expect(info.coolpay!.paid_method).toBe('QRIS');
  expect(info.transactionId).toBe(reference);
  expect(info.events).toEqual([expect.objectContaining({ reference, status: 'PAID', amount: 122500, action: 'mark_paid' })]);

  await page.waitForURL(/coolpay\.result/, { timeout: 60_000 });
  await expect(page.locator('#coolpay-return .coolpay-return__message')).toHaveText('Pembayaran diterima. Terima kasih!');
});
