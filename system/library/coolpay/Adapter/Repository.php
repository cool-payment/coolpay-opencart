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

/**
 * The extension tables: one row per CoolPay order (its current session and payment), one row per checkout session
 * the order ever had, and one row per processed event.
 * Works on the OpenCart database object (`$this->db`: query(), escape(), countAffected()).
 */
final class Repository
{
    public const ORDER_TABLE = 'coolpay_order';
    public const SESSION_TABLE = 'coolpay_session';
    public const EVENT_TABLE = 'coolpay_event';

    /** Wait for the order lock at most this long: a callback must be answered within about 3 seconds. */
    public const LOCK_TIMEOUT_SECONDS = 3;

    /** @var object \Opencart\System\Library\DB */
    private $db;

    /** @var string */
    private $prefix;

    /** @var string */
    private $lockScope;

    /**
     * @param object $db        \Opencart\System\Library\DB
     * @param string $prefix    DB_PREFIX
     * @param string $lockScope something unique to this shop (the database name), so two shops on one MySQL
     *                          server never share an order lock
     */
    public function __construct(object $db, string $prefix, string $lockScope)
    {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->lockScope = $lockScope;
    }

    /**
     * @return list<string>
     */
    public static function installSql(string $prefix): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS `' . $prefix . self::ORDER_TABLE . '` (
                `coolpay_order_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `order_id` INT UNSIGNED NOT NULL,
                `store_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `merchant_ref` VARCHAR(64) NOT NULL,
                `access_key` VARCHAR(64) NOT NULL,
                `amount` BIGINT UNSIGNED NOT NULL,
                `session_id` VARCHAR(64) NULL,
                `session_token` VARCHAR(128) NULL,
                `session_amount` BIGINT UNSIGNED NULL,
                `session_expires_at` INT UNSIGNED NULL,
                `session_attempt` INT UNSIGNED NOT NULL DEFAULT 0,
                `session_mode` VARCHAR(10) NULL,
                `paid_reference` VARCHAR(64) NULL,
                `paid_method` VARCHAR(32) NULL,
                `paid_at` VARCHAR(40) NULL,
                `hold_reference` VARCHAR(64) NULL,
                `last_checked_at` INT UNSIGNED NULL,
                `date_added` DATETIME NOT NULL,
                `date_modified` DATETIME NOT NULL,
                PRIMARY KEY (`coolpay_order_id`),
                UNIQUE KEY `coolpay_order_merchant_ref` (`merchant_ref`),
                UNIQUE KEY `coolpay_order_order_id` (`order_id`),
                KEY `coolpay_order_date_added` (`date_added`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            'CREATE TABLE IF NOT EXISTS `' . $prefix . self::SESSION_TABLE . '` (
                `coolpay_session_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `order_id` INT UNSIGNED NOT NULL,
                `session_id` VARCHAR(64) NOT NULL,
                `mode` VARCHAR(10) NOT NULL,
                `amount` BIGINT UNSIGNED NOT NULL,
                `expires_at` INT UNSIGNED NOT NULL,
                `attempt` INT UNSIGNED NOT NULL DEFAULT 0,
                `status` VARCHAR(16) NOT NULL DEFAULT \'open\',
                `date_added` DATETIME NOT NULL,
                `date_modified` DATETIME NOT NULL,
                PRIMARY KEY (`coolpay_session_id`),
                UNIQUE KEY `coolpay_session_order_session` (`order_id`, `session_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            'CREATE TABLE IF NOT EXISTS `' . $prefix . self::EVENT_TABLE . '` (
                `coolpay_event_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `order_id` INT UNSIGNED NOT NULL,
                `reference` VARCHAR(80) NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `event` VARCHAR(40) NOT NULL,
                `amount` BIGINT NULL,
                `method` VARCHAR(32) NULL,
                `action` VARCHAR(32) NOT NULL,
                `reason` VARCHAR(64) NOT NULL,
                `source` VARCHAR(16) NOT NULL,
                `date_added` DATETIME NOT NULL,
                PRIMARY KEY (`coolpay_event_id`),
                UNIQUE KEY `coolpay_event_order_reference_status` (`order_id`, `reference`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByOrderId(int $orderId): ?array
    {
        $query = $this->db->query('SELECT * FROM `' . $this->table(self::ORDER_TABLE) . '` WHERE `order_id` = ' . $orderId);

        return $query->num_rows ? $query->row : null;
    }

    public function findOrderIdByMerchantRef(string $merchantRef): ?int
    {
        $query = $this->db->query('SELECT `order_id` FROM `' . $this->table(self::ORDER_TABLE) . "` WHERE `merchant_ref` = '" . $this->db->escape($merchantRef) . "'");

        return $query->num_rows ? (int) $query->row['order_id'] : null;
    }

    /**
     * Creates the CoolPay row of an order, or confirms the one already there. Idempotent.
     *
     * @return bool false when no row for the order exists afterwards: its merchant_ref is already taken by another
     *              order (for example after a prefix change), so CoolPay could never tell the two apart
     */
    public function create(int $orderId, int $storeId, string $merchantRef, string $accessKey, int $amount): bool
    {
        $this->db->query('INSERT IGNORE INTO `' . $this->table(self::ORDER_TABLE) . "` SET
            `order_id` = " . $orderId . ',
            `store_id` = ' . $storeId . ",
            `merchant_ref` = '" . $this->db->escape($merchantRef) . "',
            `access_key` = '" . $this->db->escape($accessKey) . "',
            `amount` = " . $amount . ',
            `session_attempt` = 0,
            `date_added` = NOW(),
            `date_modified` = NOW()');
        $row = $this->findByOrderId($orderId);

        return $row !== null && (string) $row['merchant_ref'] !== '';
    }

    public function updateAmount(int $orderId, int $amount): void
    {
        $this->db->query('UPDATE `' . $this->table(self::ORDER_TABLE) . '` SET `amount` = ' . $amount . ', `date_modified` = NOW() WHERE `order_id` = ' . $orderId);
    }

    /**
     * Stores a new session: it joins the order's session list, and becomes the current one (the one the payment page
     * reuses) unless a session of a later attempt is already current. Plain atomic statements, no lock needed.
     */
    public function saveSession(int $orderId, string $sessionId, string $token, int $amount, int $expiresAt, int $attempt, string $mode): void
    {
        $this->addSession($orderId, new CheckoutSession($sessionId, $mode, $amount, $expiresAt, $attempt));
        $this->db->query('UPDATE `' . $this->table(self::ORDER_TABLE) . "` SET
            `session_id` = '" . $this->db->escape($sessionId) . "',
            `session_token` = '" . $this->db->escape($token) . "',
            `session_amount` = " . $amount . ',
            `session_expires_at` = ' . $expiresAt . ',
            `session_attempt` = ' . $attempt . ",
            `session_mode` = '" . $this->db->escape($mode) . "',
            `date_modified` = NOW()
            WHERE `order_id` = " . $orderId . ' AND `session_attempt` <= ' . $attempt);
    }

    /** Remembers the highest attempt number used, also when its key gave no session. */
    public function bumpAttempt(int $orderId, int $attempt): void
    {
        $this->db->query('UPDATE `' . $this->table(self::ORDER_TABLE) . '` SET `session_attempt` = GREATEST(`session_attempt`, ' . $attempt . ')
            WHERE `order_id` = ' . $orderId);
    }

    public function addSession(int $orderId, CheckoutSession $session): void
    {
        $this->db->query('INSERT IGNORE INTO `' . $this->table(self::SESSION_TABLE) . '` SET
            `order_id` = ' . $orderId . ",
            `session_id` = '" . $this->db->escape($session->id) . "',
            `mode` = '" . $this->db->escape($session->mode) . "',
            `amount` = " . $session->amount . ',
            `expires_at` = ' . $session->expiresAt . ',
            `attempt` = ' . $session->attempt . ",
            `status` = '" . $this->db->escape($session->status) . "',
            `date_added` = NOW(),
            `date_modified` = NOW()");
    }

    /**
     * Every session of the order, oldest first. The current session of the order row is added to the list when it
     * is missing there (rows written before the session list existed).
     *
     * @return list<CheckoutSession>
     */
    public function sessions(int $orderId): array
    {
        $order = $this->findByOrderId($orderId);
        if ($order !== null && !empty($order['session_id']) && $order['session_expires_at'] !== null) {
            $this->addSession($orderId, new CheckoutSession(
                (string) $order['session_id'],
                (string) $order['session_mode'],
                (int) $order['session_amount'],
                (int) $order['session_expires_at'],
                (int) $order['session_attempt']
            ));
        }
        $query = $this->db->query('SELECT * FROM `' . $this->table(self::SESSION_TABLE) . '` WHERE `order_id` = ' . $orderId
            . ' ORDER BY `coolpay_session_id` ASC');
        $sessions = [];
        foreach ($query->rows as $row) {
            $sessions[] = new CheckoutSession(
                (string) $row['session_id'],
                (string) $row['mode'],
                (int) $row['amount'],
                (int) $row['expires_at'],
                (int) $row['attempt'],
                (string) $row['status']
            );
        }

        return $sessions;
    }

    public function setSessionStatus(int $orderId, string $sessionId, string $status): void
    {
        $this->db->query('UPDATE `' . $this->table(self::SESSION_TABLE) . "` SET `status` = '" . $this->db->escape($status) . "', `date_modified` = NOW()
            WHERE `order_id` = " . $orderId . " AND `session_id` = '" . $this->db->escape($sessionId) . "'");
    }

    /**
     * Atomically records the payment reference unless another one is already recorded.
     */
    public function claimPayment(int $orderId, string $reference, ?string $method, ?string $paidAt): bool
    {
        $ref = $this->db->escape($reference);
        $this->db->query('UPDATE `' . $this->table(self::ORDER_TABLE) . "`
            SET `paid_reference` = '" . $ref . "',
                `paid_method` = " . ($method === null ? 'NULL' : "'" . $this->db->escape($method) . "'") . ',
                `paid_at` = ' . ($paidAt === null ? 'NULL' : "'" . $this->db->escape($paidAt) . "'") . ',
                `date_modified` = NOW()
            WHERE `order_id` = ' . $orderId . " AND (`paid_reference` IS NULL OR `paid_reference` = '" . $ref . "')");
        $row = $this->findByOrderId($orderId);

        return $row !== null && $row['paid_reference'] === $reference;
    }

    public function setHoldReference(int $orderId, string $reference): void
    {
        $this->db->query('UPDATE `' . $this->table(self::ORDER_TABLE) . "` SET `hold_reference` = '" . $this->db->escape($reference) . "', `date_modified` = NOW() WHERE `order_id` = " . $orderId);
    }

    /**
     * Claims the right to run a status check now: true for at most one caller per interval.
     */
    public function claimStatusCheck(int $orderId, int $now, int $interval): bool
    {
        $this->db->query('UPDATE `' . $this->table(self::ORDER_TABLE) . '` SET `last_checked_at` = ' . $now . '
            WHERE `order_id` = ' . $orderId . ' AND (`last_checked_at` IS NULL OR `last_checked_at` <= ' . ($now - $interval) . ')');

        return (int) $this->db->countAffected() === 1;
    }

    public function isProcessed(int $orderId, string $reference, string $status): bool
    {
        $query = $this->db->query('SELECT 1 FROM `' . $this->table(self::EVENT_TABLE) . '`
            WHERE `order_id` = ' . $orderId . " AND `reference` = '" . $this->db->escape($reference) . "' AND `status` = '" . $this->db->escape($status) . "'");

        return (bool) $query->num_rows;
    }

    public function recordEvent(int $orderId, string $reference, string $status, string $event, ?int $amount, ?string $method, string $action, string $reason, string $source): void
    {
        $this->db->query('INSERT IGNORE INTO `' . $this->table(self::EVENT_TABLE) . '` SET
            `order_id` = ' . $orderId . ",
            `reference` = '" . $this->db->escape($reference) . "',
            `status` = '" . $this->db->escape($status) . "',
            `event` = '" . $this->db->escape($event) . "',
            `amount` = " . ($amount === null ? 'NULL' : (string) $amount) . ',
            `method` = ' . ($method === null ? 'NULL' : "'" . $this->db->escape($method) . "'") . ",
            `action` = '" . $this->db->escape($action) . "',
            `reason` = '" . $this->db->escape($reason) . "',
            `source` = '" . $this->db->escape($source) . "',
            `date_added` = NOW()");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(int $orderId, int $limit = 20): array
    {
        $query = $this->db->query('SELECT * FROM `' . $this->table(self::EVENT_TABLE) . '` WHERE `order_id` = ' . $orderId
            . ' ORDER BY `coolpay_event_id` DESC LIMIT ' . $limit);

        return $query->rows;
    }

    /**
     * Orders still awaiting payment, created after $since, with a session of the active mode (the only mode the
     * shop's key can read), least recently checked first. Filtering the mode here, not in the caller, keeps orders of
     * the other mode from filling every batch.
     *
     * @return list<array<string, mixed>>
     */
    public function awaitingForStatusCheck(int $awaitingStatusId, string $since, int $limit, string $mode): array
    {
        $mode = $this->db->escape($mode);
        $query = $this->db->query('SELECT c.* FROM `' . $this->table(self::ORDER_TABLE) . '` c
            INNER JOIN `' . $this->prefix . 'order` o ON o.`order_id` = c.`order_id`
            WHERE o.`order_status_id` = ' . $awaitingStatusId . "
              AND c.`paid_reference` IS NULL
              AND c.`date_added` >= '" . $this->db->escape($since) . "'
              AND (c.`session_mode` = '" . $mode . "' OR EXISTS (
                SELECT 1 FROM `" . $this->table(self::SESSION_TABLE) . "` s
                WHERE s.`order_id` = c.`order_id` AND s.`mode` = '" . $mode . "'))
            ORDER BY c.`last_checked_at` IS NULL DESC, c.`last_checked_at` ASC
            LIMIT " . $limit);

        return $query->rows;
    }

    public function lock(int $orderId, int $timeout = self::LOCK_TIMEOUT_SECONDS): bool
    {
        $query = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($this->lockName($orderId)) . "', " . $timeout . ') AS `locked`');

        return (string) ($query->row['locked'] ?? '') === '1';
    }

    public function unlock(int $orderId): void
    {
        $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($this->lockName($orderId)) . "') AS `released`");
    }

    private function lockName(int $orderId): string
    {
        return 'coolpay_' . substr(md5($this->lockScope . '|' . $this->prefix), 0, 12) . '_' . $orderId;
    }

    private function table(string $name): string
    {
        return $this->prefix . $name;
    }
}
