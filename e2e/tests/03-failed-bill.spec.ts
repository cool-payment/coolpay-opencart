import { expect, test } from '@playwright/test';
import { changeStatusInDashboard, dashboardContext, transactionByVa } from '../lib/coolpay';
import { shot } from '../lib/env';
import {
  addToCart,
  adminLogin,
  adminOpenOrder,
  ageSessions,
  checkoutToPayment,
  chooseBcaVa,
  chooseCoolPayAndOrder,
  customerLogin,
  order,
  popupFrame,
  productId,
  resetCustomerCart,
  runCron,
  waitForMethods,
  waitForOrderState,
} from '../lib/oc';

test('a failed bill only adds a note; the cron cancels the order once every session has ended', async ({ page, browser, request }) => {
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

  // payment.failed is about that one bill: the session goes on, so the order keeps waiting, with a staff note.
  await expect.poll(() => order(id).events.length, { timeout: 90_000, intervals: [1000, 2000, 3000] }).toBe(1);
  const afterBill = order(id);
  const billNotePattern = new RegExp(
    `^CoolPay: tagihan ${bill.ref}( \\([A-Z_]+\\))? gagal dibayar\\. Pelanggan masih bisa membayar dengan metode lain sampai waktu pembayaran habis\\. Status pesanan tidak diubah\\.$`,
  );
  expect(afterBill.state).toBe(afterBill.states.awaiting);
  expect(afterBill.events).toEqual([
    expect.objectContaining({ reference: bill.ref, status: 'FAILED', event: 'payment.failed', action: 'note', reason: 'bill_failed' }),
  ]);
  expect(afterBill.history).toEqual([
    { status: afterBill.states.awaiting, comment: '', notify: 0 },
    { status: afterBill.states.awaiting, comment: expect.stringMatching(billNotePattern), notify: 0 },
  ]);
  const billNote = afterBill.history[1].comment;

  // The customer can still pay: the payment page opens the same session again, which offers another method.
  await page.reload();
  const again = popupFrame(page);
  await expect(again.getByRole('button', { name: 'Coba metode lain' })).toBeVisible({ timeout: 90_000 });
  await again.getByRole('button', { name: 'Coba metode lain' }).click();
  await waitForMethods(page);
  await expect(page.locator('#coolpay-pay-button')).toBeAttached();
  expect(order(id).sessions).toHaveLength(1);
  const payUrl = page.url();
  await page.goto('about:blank');

  // While the session is open, the cron leaves the order alone.
  await runCron(request);
  expect(order(id).state).toBe(afterBill.states.awaiting);

  // The payment time runs out (the stored expires_at moves into the past): the cron confirms with CoolPay that the
  // session has no payment and cancels the order.
  ageSessions(id);
  await runCron(request);
  const info = await waitForOrderState(id, 'cancelled', 30_000);
  const endNote = 'CoolPay: semua sesi pembayaran pesanan ini berakhir tanpa pembayaran. Pesanan dibatalkan.';
  expect(info.coolpay!.paid_reference).toBeNull();
  expect(info.transactionId).toBe('');
  expect(info.history).toEqual([
    { status: info.states.awaiting, comment: '', notify: 0 },
    { status: info.states.awaiting, comment: billNote, notify: 0 },
    { status: info.states.cancelled, comment: endNote, notify: 0 },
  ]);
  const sessionId = info.sessions[0].session_id;
  expect(info.events).toEqual([
    expect.objectContaining({ reference: bill.ref, status: 'FAILED', action: 'note' }),
    expect.objectContaining({ reference: `sessions:${sessionId}`, status: 'EXPIRED', event: 'session.expired', action: 'cancel', reason: 'sessions_ended', source: 'status_check' }),
  ]);

  // Opening the payment page again shows the cancellation, without a payment button.
  await page.goto(payUrl);
  await expect(page.locator('#coolpay-pay .alert-danger')).toHaveText('Pesanan ini dibatalkan karena pembayaran tidak selesai.');
  await expect(page.locator('#coolpay-pay-button')).toHaveCount(0);

  const adminPage = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  const token = await adminLogin(adminPage);
  await adminOpenOrder(adminPage, token, id);
  await adminPage.locator('a[href="#tab-history"]').click();
  const history = adminPage.locator('#history');
  await expect(history).toContainText(endNote);
  await expect(history).toContainText(billNote);
  await expect(history).toContainText('Dibatalkan');
  await history.evaluate((el) => {
    el.closest('.card')!.scrollIntoView({ block: 'start', behavior: 'instant' });
  });
  await adminPage.screenshot({ path: shot('11-order-cancelled.png') });
  await adminPage.close();
});
