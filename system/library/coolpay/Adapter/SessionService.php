<?php

/**
 * CoolPay for OpenCart.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\OpenCart\Adapter;

use CoolPay\Client;
use CoolPay\Exception\ConflictException;
use CoolPay\Exception\ValidationException;
use CoolPay\OpenCart\Logger;
use CoolPay\OpenCart\OrderData;
use CoolPay\OpenCart\SessionRequest;
use CoolPay\OpenCart\Settings;

/**
 * Creates the checkout session of an order, or reuses the stored one while it is still open.
 */
final class SessionService
{
    /** @var Client */
    private $client;

    /** @var Repository */
    private $repository;

    /** @var Settings */
    private $settings;

    /** @var Logger */
    private $logger;

    /** @var callable(float): void */
    private $sleep;

    public function __construct(Client $client, Repository $repository, Settings $settings, Logger $logger, ?callable $sleep = null)
    {
        $this->client = $client;
        $this->repository = $repository;
        $this->settings = $settings;
        $this->logger = $logger;
        $this->sleep = $sleep ?: static function (float $seconds): void {
            usleep((int) ($seconds * 1000000));
        };
    }

    /**
     * @return array{session_id: string, token: string, expires_at: int, amount: int}
     *
     * @throws \CoolPay\Exception\CoolPayException when CoolPay refuses or cannot be reached
     * @throws \InvalidArgumentException           when the order cannot be paid with CoolPay (not IDR, ...)
     */
    public function ensure(OrderData $data): array
    {
        $orderId = $data->orderId;
        $locked = $this->repository->lock($orderId, 15);
        try {
            $row = $this->repository->findByOrderId($orderId);
            if ($row === null) {
                throw new \RuntimeException('Order ' . $orderId . ' is not a CoolPay order.');
            }
            if ($data->total !== (int) $row['amount']) {
                $this->repository->updateAmount($orderId, $data->total);
            }

            $storedAmount = $row['session_amount'] !== null ? (int) $row['session_amount'] : null;
            $storedExpiry = $row['session_expires_at'] !== null ? (int) $row['session_expires_at'] : null;
            $storedMode = $row['session_mode'] !== null ? (string) $row['session_mode'] : null;
            $storedId = $row['session_id'] !== null ? (string) $row['session_id'] : null;
            $storedToken = $row['session_token'] !== null ? (string) $row['session_token'] : null;
            if (SessionRequest::canReuse($storedId, $storedToken, $storedAmount, $storedExpiry, $data->total, time(), $storedMode, $this->settings->mode())) {
                return [
                    'session_id' => (string) $storedId,
                    'token' => (string) $storedToken,
                    'expires_at' => (int) $storedExpiry,
                    'amount' => $data->total,
                ];
            }

            // No stored session, or one that ended, is about to, or has another amount or mode: the next attempt,
            // with a new Idempotency-Key (an old key would only replay the old session).
            $attempt = SessionRequest::nextAttempt($storedId, (int) $row['session_attempt']);
            $merchantRef = (string) $row['merchant_ref'];
            $params = SessionRequest::params($data, $this->settings, $merchantRef);
            $session = $this->create($params, $merchantRef, $data->total, $attempt);
            $expiresAt = self::expiry($session);
            if ($expiresAt !== null && !SessionRequest::isFresh($expiresAt, time())) {
                // CoolPay replayed the stored answer of an earlier request with this key (an attempt whose answer
                // never reached the shop): that session is too old, so ask once more with the next key.
                $this->logger->info(sprintf('Idempotent replay of an old session for %s (attempt %d): next attempt.', $merchantRef, $attempt), $orderId);
                $attempt++;
                $session = $this->create($params, $merchantRef, $data->total, $attempt);
                $expiresAt = self::expiry($session);
            }
            if (!isset($session['id'], $session['token']) || $expiresAt === null) {
                throw new \CoolPay\Exception\UnexpectedValueException('CoolPay answered a checkout session without id, token, or expires_at.');
            }
            $this->repository->saveSession($orderId, (string) $session['id'], (string) $session['token'], $data->total, $expiresAt, $attempt, (string) ($session['mode'] ?? $this->settings->mode()));
            $this->logger->info(sprintf('Checkout session %s created for %s (Rp %d, attempt %d).', $session['id'], $merchantRef, $data->total, $attempt), $orderId);

            return ['session_id' => (string) $session['id'], 'token' => (string) $session['token'], 'expires_at' => $expiresAt, 'amount' => $data->total];
        } finally {
            if ($locked) {
                $this->repository->unlock($orderId);
            }
        }
    }

    /**
     * @param array<mixed> $session
     */
    private static function expiry(array $session): ?int
    {
        if (!isset($session['expires_at']) || !is_string($session['expires_at'])) {
            return null;
        }
        $time = strtotime($session['expires_at']);

        return $time === false ? null : $time;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function create(array $params, string $merchantRef, int $amount, int &$attempt): array
    {
        $retriedKey = false;
        for ($try = 1;; $try++) {
            $key = SessionRequest::idempotencyKey($merchantRef, $amount, $attempt);
            try {
                return $this->client->checkoutSessions->create($params, ['idempotency_key' => $key]);
            } catch (ConflictException $e) {
                // The same key is still being processed by another request: wait for its answer.
                if ($try >= 4) {
                    throw $e;
                }
                ($this->sleep)(1.0);
            } catch (ValidationException $e) {
                // The key was already used with another body (settings changed since): use a new attempt once.
                if ($retriedKey || stripos($e->getMessage(), 'idempotency') === false) {
                    throw $e;
                }
                $retriedKey = true;
                $attempt++;
            }
        }
    }
}
