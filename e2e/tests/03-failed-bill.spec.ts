import { expect, test } from '@playwright/test';
import { changeStatusInDashboard, dashboardContext, transactionByVa } from '../lib/coolpay';
import { shot } from '../lib/env';
import {
  addToCart,
  adminLogin,
  adminOpenOrder,
  ageSessions,
  allowStatusCheck,
  checkoutToPayment,
  chooseBcaVa,
  chooseCoolPayAndOrder,
  cronSelects,
  customerLogin,
  order,
  placedAgo,
  popupFrame,
  productId,
  resetCustomerCart,
  runCron,
  waitForMethods,
  waitForOrderState,
} from '../lib/oc';

test('a failed bill only adds a note; the cron follows the order by its sessions and cancels it once every session has ended', async ({ page, browser, request }) => {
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

  // The cron follows an order by its sessions, not by the day it was placed: this order was placed 49 hours ago (the
  // customer came back after a day and got a new session) and its session is still open, so the cron selects it,
  // reads it, and leaves it alone.
  placedAgo(id, 49 * 3600);
  allowStatusCheck(id);
  expect(cronSelects(id)).toBe(true);
  await runCron(request);
  const read = order(id);
  expect(read.state).toBe(afterBill.states.awaiting);
  expect(read.coolpay!.last_checked_at).not.toBeNull();

  // The session ended a minute ago: within the clock grace (2 minutes) the order is read again, not cancelled.
  ageSessions(id, undefined, 60);
  await runCron(request);
  const inGrace = order(id);
  expect(inGrace.state).toBe(afterBill.states.awaiting);
  expect(inGrace.coolpay!.last_checked_at).not.toBeNull();

  // An order whose last session ended more than 48 hours ago is no longer selected (the cron settled such orders
  // long before): not read, not changed.
  ageSessions(id, undefined, 49 * 3600);
  expect(cronSelects(id)).toBe(false);
  await runCron(request);
  const outside = order(id);
  expect(outside.state).toBe(afterBill.states.awaiting);
  expect(outside.coolpay!.last_checked_at).toBeNull();

  // The payment time ran out two hours ago, after the grace and inside the window: the cron confirms with CoolPay
  // that the session has no payment and cancels the order.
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
