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
use CoolPay\OpenCart\Logger;
use CoolPay\OpenCart\PaymentProcessor;
use CoolPay\OpenCart\SessionCreator;
use CoolPay\OpenCart\SessionRecorder;
use CoolPay\OpenCart\Settings;
use CoolPay\OpenCart\StatusChecker;

/**
 * Builds the CoolPay services from the OpenCart configuration (`payment_coolpay_*` settings) and database.
 * Used by the admin and the catalog controllers.
 */
final class Extension
{
    public const VERSION = '1.0.0';

    public const CODE = 'payment_coolpay';

    public const KEY_STATUS = 'payment_coolpay_status';
    public const KEY_MODE = 'payment_coolpay_mode';
    public const KEY_TEST_SECRET_KEY = 'payment_coolpay_test_secret_key';
    public const KEY_TEST_CALLBACK_SECRET = 'payment_coolpay_test_callback_secret';
    public const KEY_LIVE_SECRET_KEY = 'payment_coolpay_live_secret_key';
    public const KEY_LIVE_CALLBACK_SECRET = 'payment_coolpay_live_callback_secret';
    public const KEY_MERCHANT_CODE = 'payment_coolpay_merchant_code';
    public const KEY_METHODS = 'payment_coolpay_methods';
    public const KEY_METHODS_CACHE = 'payment_coolpay_methods_cache';
    public const KEY_SESSION_TTL = 'payment_coolpay_session_ttl';
    public const KEY_PREFIX = 'payment_coolpay_prefix';
    public const KEY_DEBUG = 'payment_coolpay_debug';
    public const KEY_AWAITING_STATUS = 'payment_coolpay_awaiting_status_id';
    public const KEY_PAID_STATUS = 'payment_coolpay_paid_status_id';
    public const KEY_CANCELLED_STATUS = 'payment_coolpay_cancelled_status_id';
    public const KEY_HOLD_STATUS = 'payment_coolpay_hold_status_id';
    public const KEY_SORT_ORDER = 'payment_coolpay_sort_order';
    public const KEY_CRON_TOKEN = 'payment_coolpay_cron_token';
    public const KEY_CRON_LAST_RUN = 'payment_coolpay_cron_last_run';
    public const KEY_MERCHANT_CODE_NOTICE = 'payment_coolpay_merchant_code_notice';
    /** The store address when its first checkout session was made: a copy of the store at another address is warned. */
    public const KEY_STORE_URL = 'payment_coolpay_store_url';

    /** The settings page warns when the status check cron has not run for longer than this. */
    public const CRON_STALE_SECONDS = 3600;

    /** Secret key field and callback secret field of each mode. */
    public const KEY_FIELDS = [
        Settings::MODE_SANDBOX => [self::KEY_TEST_SECRET_KEY, self::KEY_TEST_CALLBACK_SECRET],
        Settings::MODE_LIVE => [self::KEY_LIVE_SECRET_KEY, self::KEY_LIVE_CALLBACK_SECRET],
    ];

    /** OpenCart's default order statuses: Processing, Canceled, Failed. */
    public const DEFAULT_PAID_STATUS = 2;
    public const DEFAULT_CANCELLED_STATUS = 7;
    public const DEFAULT_HOLD_STATUS = 10;

    /** @var object \Opencart\System\Engine\Config */
    private $config;

    /** @var object \Opencart\System\Library\DB */
    private $db;

    /** @var Settings|null */
    private $settings;

    /**
     * @param object $config \Opencart\System\Engine\Config
     * @param object $db     \Opencart\System\Library\DB
     */
    public function __construct(object $config, object $db)
    {
        $this->config = $config;
        $this->db = $db;
    }

    public function settings(): Settings
    {
        if ($this->settings === null) {
            $methods = $this->config->get(self::KEY_METHODS);
            $prefix = $this->config->get(self::KEY_PREFIX);
            $this->settings = new Settings(
                [
                    Settings::MODE_SANDBOX => (string) $this->config->get(self::KEY_TEST_SECRET_KEY),
                    Settings::MODE_LIVE => (string) $this->config->get(self::KEY_LIVE_SECRET_KEY),
                ],
                [
                    Settings::MODE_SANDBOX => (string) $this->config->get(self::KEY_TEST_CALLBACK_SECRET),
                    Settings::MODE_LIVE => (string) $this->config->get(self::KEY_LIVE_CALLBACK_SECRET),
                ],
                (string) $this->config->get(self::KEY_MODE),
                (string) $this->config->get(self::KEY_MERCHANT_CODE),
                is_array($methods) ? $methods : [],
                (int) ($this->config->get(self::KEY_SESSION_TTL) ?: Settings::DEFAULT_SESSION_TTL),
                $prefix === null ? Settings::DEFAULT_PREFIX : (string) $prefix,
                (bool) $this->config->get(self::KEY_DEBUG)
            );
        }

        return $this->settings;
    }

    /**
     * @return array{awaiting: int, paid: int, cancelled: int, hold: int}
     */
    public function statusIds(): array
    {
        return [
            'awaiting' => (int) $this->config->get(self::KEY_AWAITING_STATUS),
            'paid' => (int) ($this->config->get(self::KEY_PAID_STATUS) ?: self::DEFAULT_PAID_STATUS),
            'cancelled' => (int) ($this->config->get(self::KEY_CANCELLED_STATUS) ?: self::DEFAULT_CANCELLED_STATUS),
            'hold' => (int) ($this->config->get(self::KEY_HOLD_STATUS) ?: self::DEFAULT_HOLD_STATUS),
        ];
    }

    /** Enabled, with both keys of the active mode, and an awaiting status. */
    public function isReady(): bool
    {
        return (bool) $this->config->get(self::KEY_STATUS) && $this->settings()->isConfigured() && $this->statusIds()['awaiting'] > 0;
    }

    /**
     * @param bool $quickReads for reads inside a customer's page request (status polling, the payment page check
     *                         before a session is replaced): no retries and a short timeout, so the page never hangs
     */
    public function client(?string $secretKey = null, bool $quickReads = false): Client
    {
        return new Client($secretKey ?? $this->settings()->secretKey(), [
            'base_url' => Settings::apiBase(),
            'timeout' => $quickReads ? 5 : 20,
            'connect_timeout' => $quickReads ? 3 : 8,
            'max_retries' => $quickReads ? 0 : 2,
            'app_info' => [
                'name' => 'CoolPay-OpenCart',
                'version' => self::VERSION,
                'platform' => 'OpenCart ' . (defined('VERSION') ? (string) constant('VERSION') : '4'),
            ],
        ]);
    }

    public function logger(): Logger
    {
        return new Logger(static function (string $level, string $message, ?int $orderId): void {
            $log = new \Opencart\System\Library\Log('coolpay.log');
            $log->write(strtoupper($level) . ($orderId ? ' order ' . $orderId : '') . ' ' . $message);
        }, $this->settings()->debug());
    }

    public function repository(): Repository
    {
        return new Repository($this->db, defined('DB_PREFIX') ? (string) constant('DB_PREFIX') : 'oc_', defined('DB_DATABASE') ? (string) constant('DB_DATABASE') : '');
    }

    /**
     * @param object $orderModel catalog model checkout/order
     */
    public function orderStore(object $orderModel): OpenCartOrderStore
    {
        return new OpenCartOrderStore($this->repository(), $orderModel, $this->statusIds());
    }

    /**
     * @param object $orderModel catalog model checkout/order
     */
    public function processor(object $orderModel): PaymentProcessor
    {
        return new PaymentProcessor($this->orderStore($orderModel), $this->settings(), $this->logger());
    }

    /**
     * @param object $orderModel catalog model checkout/order
     * @param bool   $quickReads see client()
     */
    public function statusChecker(object $orderModel, bool $quickReads = false): StatusChecker
    {
        $client = $this->client(null, $quickReads);

        return new StatusChecker(static function (string $sessionId) use ($client): array {
            return $client->checkoutSessions->retrieve($sessionId);
        }, $this->processor($orderModel), $this->orderStore($orderModel), $this->logger());
    }

    /**
     * @param object $orderModel catalog model checkout/order
     */
    public function sessionService(object $orderModel): SessionService
    {
        $client = $this->client();
        $creator = new SessionCreator(static function (array $params, string $key) use ($client): array {
            return $client->checkoutSessions->create($params, ['idempotency_key' => $key]);
        }, $this->logger());

        return new SessionService(
            $creator,
            $this->repository(),
            $this->settings(),
            $this->logger(),
            $this->statusChecker($orderModel, true),
            new SessionRecorder($this->orderStore($orderModel), $this->logger())
        );
    }

    /** Scheme, letter case and a trailing slash do not make another store. */
    public static function sameStoreUrl(string $a, string $b): bool
    {
        $plain = static function (string $url): string {
            return rtrim(strtolower((string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim($url, " \t\n\r\0\x0B"))), '/');
        };

        return $plain($a) === $plain($b);
    }

    /**
     * Cached payment methods of the account (from the last connection test).
     *
     * @return list<array{id: string, name: string, available: bool}>
     */
    public function cachedMethods(): array
    {
        $cache = $this->config->get(self::KEY_METHODS_CACHE);
        if (!is_array($cache)) {
            return [];
        }
        $methods = [];
        foreach ($cache as $item) {
            if (is_array($item) && isset($item['id'], $item['name']) && preg_match('/^[a-z0-9_]{1,32}$/', (string) $item['id']) === 1) {
                $methods[] = ['id' => (string) $item['id'], 'name' => (string) $item['name'], 'available' => !empty($item['available'])];
            }
        }

        return $methods;
    }

    public static function rupiah(int $amount): string
    {
        return 'Rp ' . number_format($amount, 0, ',', '.');
    }
}
