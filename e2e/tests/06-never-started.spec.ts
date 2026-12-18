import { expect, test } from '@playwright/test';
import {
  addSessionRow,
  addToCart,
  allowStatusCheck,
  checkoutToPayment,
  chooseCoolPayAndLeave,
  customerLogin,
  logMark,
  neverStartedSelects,
  ocJson,
  order,
  orderLog,
  placedAgo,
  productId,
  refuseApiKey,
  removeSessionRows,
  resetCustomerCart,
  restoreApiKey,
  runCron,
  setPaidReference,
  storeSessionWhileCronWaits,
} from '../lib/oc';

const HOURS = 3600;
const NEVER_STARTED_NOTE =
  'CoolPay: pembayaran pesanan ini tidak pernah dimulai (tidak ada sesi pembayaran yang dibuat) dan batas waktunya sudah lewat. Pesanan dibatalkan.';

test('an order whose payment never started is cancelled by the cron once it is 48 hours old, without reading CoolPay', async ({ page, request }) => {
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, productId('KOPI-01'));
  await checkoutToPayment(page);
  // The customer leaves before the payment page loads: the order has its CoolPay row but no session at all.
  const { id, payUrl } = await chooseCoolPayAndLeave(page);
  const mark = logMark();
  const placed = order(id);
  expect(placed.state).toBe(placed.states.awaiting);
  expect(placed.coolpay).toEqual(expect.objectContaining({ session_id: null, session_mode: null, session_expires_at: null, paid_reference: null }));
  expect(placed.sessions).toEqual([]);

  // 47 hours old: left alone.
  placedAgo(id, 47 * HOURS);
  expect(neverStartedSelects(id)).toBe(false);
  await runCron(request);
  expect(order(id).state).toBe(placed.states.awaiting);
  expect(order(id).history).toHaveLength(1);

  // 49 hours old, but with a session of any mode (here a live one, which test mode cannot read) or a claimed payment:
  // never cancelled by this rule.
  placedAgo(id, 49 * HOURS);
  expect(neverStartedSelects(id)).toBe(true);
  addSessionRow(id, 'live');
  expect(neverStartedSelects(id)).toBe(false);
  allowStatusCheck(id);
  await runCron(request);
  expect(order(id).state).toBe(placed.states.awaiting);
  removeSessionRows(id);
  setPaidReference(id, 'TEST-E2E-CLAIM');
  expect(neverStartedSelects(id)).toBe(false);
  allowStatusCheck(id);
  await runCron(request);
  expect(order(id).state).toBe(placed.states.awaiting);
  expect(order(id).history).toHaveLength(1);
  expect(order(id).events).toEqual([]);
  setPaidReference(id, null);

  // CoolPay refuses every request of the store (as during an outage): the cron still cancels the order, because it
  // reads nothing from CoolPay for it.
  allowStatusCheck(id);
  expect(neverStartedSelects(id)).toBe(true);
  refuseApiKey();
  let summary: Record<string, number>;
  try {
    summary = await runCron(request);
  } finally {
    restoreApiKey();
  }
  expect(summary.changed).toBeGreaterThanOrEqual(1);
  const cancelled = order(id);
  expect(cancelled.state).toBe(cancelled.states.cancelled);
  expect(cancelled.history).toEqual([
    { status: cancelled.states.awaiting, comment: '', notify: 0 },
    { status: cancelled.states.cancelled, comment: NEVER_STARTED_NOTE, notify: 0 },
  ]);
  expect(cancelled.events).toEqual([
    expect.objectContaining({ reference: 'never_started', status: 'EXPIRED', event: 'payment.never_started', action: 'cancel', reason: 'never_started', source: 'status_check' }),
  ]);
  expect(cancelled.sessions).toEqual([]);
  expect(orderLog(id, mark).filter((line) => line.includes('Status check'))).toEqual([]);
  expect(neverStartedSelects(id)).toBe(false);

  // The payment page then shows the cancelled order, as for any other cancelled order, and makes no session.
  await page.goto(payUrl);
  await expect(page.locator('#coolpay-pay')).toHaveAttribute('data-state', 'cancelled');
  await expect(page.locator('#coolpay-pay [role=status]')).toHaveText('Pesanan ini dibatalkan karena pembayaran tidak selesai.');
  await expect(page.locator('#coolpay-pay-button')).toHaveCount(0);
  expect(order(id).sessions).toEqual([]);
  expect(order(id).coolpay!.session_id).toBeNull();
});

test('a session the payment page stores while the cron waits for the order lock wins: the order keeps waiting', async ({ page, request }) => {
  resetCustomerCart();
  await customerLogin(page);
  await addToCart(page, productId('KOPI-01'));
  await checkoutToPayment(page);
  const { id } = await chooseCoolPayAndLeave(page);
  const mark = logMark();
  placedAgo(id, 49 * HOURS);
  allowStatusCheck(id);
  expect(neverStartedSelects(id)).toBe(true);

  // The cron picks the order (no session yet); the payment page stores a session before the cron gets the lock.
  const { cron, sessionId } = await storeSessionWhileCronWaits(id, () => runCron(request));
  expect(cron.errors).toBe(0);
  const after = order(id);
  expect(after.state).toBe(after.states.awaiting);
  expect(after.history).toHaveLength(1);
  expect(after.events).toEqual([]);
  expect(after.coolpay!.session_id).toBe(sessionId);
  expect(after.sessions.map((s) => s.session_id)).toEqual([sessionId]);
  expect(orderLog(id, mark).some((line) => line.includes('payment.never_started never_started from a status check ignored: session_started'))).toBe(true);
  expect(neverStartedSelects(id)).toBe(false);

  // From now on the order belongs to the status check of its sessions: once that session has ended (marked here, as
  // the session exists only in this store), the cron cancels the order the usual way.
  ocJson(`
    $past = time() - 2 * 3600;
    $db->query("UPDATE {$p}coolpay_session SET expires_at = $past, status = 'expired' WHERE order_id = ${id}");
    $db->query("UPDATE {$p}coolpay_order SET session_expires_at = $past, last_checked_at = NULL WHERE order_id = ${id}");
    echo json_encode(['ok' => true]);
  `);
  await runCron(request);
  const ended = order(id);
  expect(ended.state).toBe(ended.states.cancelled);
  expect(ended.history.at(-1)).toEqual({ status: ended.states.cancelled, comment: 'CoolPay: semua sesi pembayaran pesanan ini berakhir tanpa pembayaran. Pesanan dibatalkan.', notify: 0 });
  expect(ended.events).toEqual([expect.objectContaining({ reference: `sessions:${sessionId}`, reason: 'sessions_ended' })]);
});
