<?php

/**
 * CoolPay for OpenCart.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\OpenCart\Adapter;

use CoolPay\OpenCart\CheckoutSession;
use CoolPay\OpenCart\OrderSnapshot;
use CoolPay\OpenCart\OrderStore;
use CoolPay\OpenCart\OrderUnavailableException;
use CoolPay\OpenCart\PaymentEvent;

/**
 * OrderStore on OpenCart orders. Status changes and notes go through the catalog checkout/order model
 * addHistory(), so stock, coupons, and order e-mails work as for any other payment method. CoolPay notes are
 * history comments that do not notify the customer (staff only), so a callback, status check, or cron run sends no
 * e-mail: OpenCart's order e-mails (mail/order, mail/order.alert) only go out for a new order (status 0 to another)
 * or with notify on.
 *
 * The OpenCart model calls run with database errors reported as exceptions (Repository::strict()), so a database
 * fault is never read as "order deleted" or "status unchanged".
 */
final class OpenCartOrderStore implements OrderStore
{
    /** @var Repository */
    private $repository;

    /** @var object catalog model checkout/order (getOrder, addHistory, editTransactionId) */
    private $orders;

    /** @var array{awaiting: int, paid: int, cancelled: int, hold: int} */
    private $statusIds;

    /**
     * @param object                                                   $orders    catalog model checkout/order
     * @param array{awaiting: int, paid: int, cancelled: int, hold: int} $statusIds order status ids from the settings
     */
    public function __construct(Repository $repository, object $orders, array $statusIds)
    {
        $this->repository = $repository;
        $this->orders = $orders;
        $this->statusIds = $statusIds;
    }

    public function findOrderId(string $merchantRef): ?int
    {
        return $this->repository->findOrderIdByMerchantRef($merchantRef);
    }

    public function lock(int $orderId): bool
    {
        return $this->repository->lock($orderId);
    }

    public function unlock(int $orderId): void
    {
        $this->repository->unlock($orderId);
    }

    public function snapshot(int $orderId): OrderSnapshot
    {
        $row = $this->repository->findByOrderId($orderId);
        if ($row === null) {
            throw new OrderUnavailableException('the CoolPay row of the order no longer exists.');
        }
        $order = $this->order($orderId);
        if (!$order) {
            // Deleted in the admin: a permanent condition, answered 200 so CoolPay stops retrying.
            throw new OrderUnavailableException('the order no longer exists in OpenCart.');
        }
        try {
            $amount = OrderMapper::total($order);
        } catch (\InvalidArgumentException $e) {
            // Not in rupiah (any more): a payment is held for review, never applied.
            $amount = null;
        }

        return new OrderSnapshot(
            $orderId,
            (string) $row['merchant_ref'],
            $this->stateOf((int) $order['order_status_id']),
            $amount,
            $row['paid_reference'] !== null && $row['paid_reference'] !== '' ? (string) $row['paid_reference'] : null,
            (string) ($order['currency_code'] ?? '')
        );
    }

    public function sessions(int $orderId): array
    {
        return $this->repository->sessions($orderId);
    }

    public function addSession(int $orderId, CheckoutSession $session): void
    {
        $this->repository->addSession($orderId, $session);
    }

    public function storeSession(int $orderId, CheckoutSession $session, string $token): void
    {
        $this->repository->storeSession($orderId, $session, $token);
    }

    public function currentSessionId(int $orderId): ?string
    {
        return $this->repository->currentSessionId($orderId);
    }

    public function hasEventStatus(int $orderId, string $status): bool
    {
        return $this->repository->hasEventStatus($orderId, $status);
    }

    public function setSessionStatus(int $orderId, string $sessionId, string $status): void
    {
        $this->repository->setSessionStatus($orderId, $sessionId, $status);
    }

    public function isProcessed(int $orderId, string $reference, string $status): bool
    {
        return $this->repository->isProcessed($orderId, $reference, $status);
    }

    public function recordEvent(int $orderId, PaymentEvent $event, string $action, string $reason): void
    {
        $this->repository->recordEvent($orderId, $event->reference, $event->status, $event->type, $event->amount, $event->method, $action, $reason, $event->source);
    }

    public function markPaid(int $orderId, PaymentEvent $event, ?string $note): bool
    {
        if (!$this->repository->claimPayment($orderId, $event->reference, $event->method, $event->paidAt)) {
            return false;
        }
        $this->setTransactionId($orderId, $event->reference);
        if ($this->currentStatusId($orderId) !== $this->statusIds['paid']) {
            $this->addHistory($orderId, $this->statusIds['paid'], (string) $note);
            // The payment counts as recorded only when the order is really paid: addHistory() reports nothing, and
            // another extension can stop or change the status change. Answered 5xx, so it is finished later.
            if ($this->currentStatusId($orderId) !== $this->statusIds['paid']) {
                throw new DatabaseException(sprintf('Order %d is not in the paid status after the payment %s was recorded.', $orderId, $event->reference));
            }
        } elseif ($note !== null) {
            $this->addNote($orderId, $note);
        }

        return true;
    }

    public function recordPayment(int $orderId, PaymentEvent $event): bool
    {
        if (!$this->repository->claimPayment($orderId, $event->reference, $event->method, $event->paidAt)) {
            return false;
        }
        $this->setTransactionId($orderId, $event->reference);

        return true;
    }

    public function hold(int $orderId, PaymentEvent $event, bool $changeState, ?string $note): void
    {
        $this->repository->setHoldReference($orderId, $event->reference);
        if ($changeState && $this->currentStatusId($orderId) !== $this->statusIds['hold']) {
            $this->addHistory($orderId, $this->statusIds['hold'], (string) $note);
        } elseif ($note !== null) {
            $this->addNote($orderId, $note);
        }
    }

    public function cancel(int $orderId, ?string $note): void
    {
        if ($this->currentStatusId($orderId) === $this->statusIds['awaiting']) {
            $this->addHistory($orderId, $this->statusIds['cancelled'], (string) $note);
        } elseif ($note !== null) {
            $this->addNote($orderId, $note);
        }
    }

    public function addNote(int $orderId, string $note): void
    {
        // An order history entry that keeps the current status; notify = false keeps it off the customer's page.
        $this->addHistory($orderId, $this->currentStatusId($orderId), $note);
    }

    public function stateOf(int $statusId): string
    {
        if ($statusId === $this->statusIds['awaiting']) {
            return OrderSnapshot::STATE_AWAITING;
        }
        if ($statusId === $this->statusIds['paid']) {
            return OrderSnapshot::STATE_PAID;
        }
        if ($statusId === $this->statusIds['cancelled']) {
            return OrderSnapshot::STATE_CANCELLED;
        }
        if ($statusId === $this->statusIds['hold']) {
            return OrderSnapshot::STATE_HOLD;
        }

        return OrderSnapshot::STATE_OTHER;
    }

    private function currentStatusId(int $orderId): int
    {
        $order = $this->order($orderId);

        return $order ? (int) $order['order_status_id'] : 0;
    }

    /**
     * @return array<string, mixed> empty when the order does not exist
     */
    private function order(int $orderId): array
    {
        return (array) $this->repository->strict(function () use ($orderId) {
            return $this->orders->getOrder($orderId);
        });
    }

    /** notify = false: a staff-visible history entry, no customer e-mail. */
    private function addHistory(int $orderId, int $statusId, string $comment): void
    {
        $this->repository->strict(function () use ($orderId, $statusId, $comment): void {
            $this->orders->addHistory($orderId, $statusId, $comment, false);
        });
    }

    /**
     * The CoolPay reference becomes the order's transaction id (shown in the admin order page), unless the order
     * already has another one.
     */
    private function setTransactionId(int $orderId, string $reference): void
    {
        $order = $this->order($orderId);
        if ($order && (string) ($order['transaction_id'] ?? '') === '') {
            $this->repository->strict(function () use ($orderId, $reference): void {
                $this->orders->editTransactionId($orderId, $reference);
            });
        }
    }
}
