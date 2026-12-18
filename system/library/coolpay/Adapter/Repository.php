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
 *
 * Every query fails loudly: OpenCart's mysqli driver only throws when mysqli reports errors as exceptions (the PHP 8.1
 * default); on PHP 8.0 a failed query returns true, which would read as "no row" or "lost race". strict() turns that
 * reporting on around the extension's own database work, so a database fault answers a callback 5xx (retried), never
 * 200.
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
        $query = $this->select('SELECT * FROM `' . $this->table(self::ORDER_TABLE) . '` WHERE `order_id` = ' . $orderId);

        return $query->num_rows ? $query->row : null;
    }

    /** Exact match: the merchant_ref column ignores letter case, CoolPay does not. */
    public function findOrderIdByMerchantRef(string $merchantRef): ?int
    {
        $ref = $this->db->escape($merchantRef);
        $query = $this->select('SELECT `order_id` FROM `' . $this->table(self::ORDER_TABLE) . "` WHERE `merchant_ref` = '" . $ref . "' AND BINARY `merchant_ref` = '" . $ref . "'");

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
        $this->write('INSERT IGNORE INTO `' . $this->table(self::ORDER_TABLE) . "` SET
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
        $this->write('UPDATE `' . $this->table(self::ORDER_TABLE) . '` SET `amount` = ' . $amount . ', `date_modified` = NOW() WHERE `order_id` = ' . $orderId);
    }

    /**
     * Stores a new session: it joins the order's session list, and becomes the current one (the one the payment page
     * reuses) unless a session of a later attempt is already current. Called under the order lock.
     */
    public function storeSession(int $orderId, CheckoutSession $session, string $token): void
    {
        $this->addSession($orderId, $session);
        $this->write('UPDATE `' . $this->table(self::ORDER_TABLE) . "` SET
            `session_id` = '" . $this->db->escape($session->id) . "',
            `session_token` = '" . $this->db->escape($token) . "',
            `session_amount` = " . $session->amount . ',
            `session_expires_at` = ' . $session->expiresAt . ',
            `session_attempt` = ' . $session->attempt . ",
            `session_mode` = '" . $this->db->escape($session->mode) . "',
            `date_modified` = NOW()
            WHERE `order_id` = " . $orderId . ' AND `session_attempt` <= ' . $session->attempt);
    }

    public function currentSessionId(int $orderId): ?string
    {
        $query = $this->select('SELECT `session_id` FROM `' . $this->table(self::ORDER_TABLE) . '` WHERE `order_id` = ' . $orderId);
        $id = $query->num_rows ? $query->row['session_id'] : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Remembers the highest attempt number used, also when its key gave no session. */
    public function bumpAttempt(int $orderId, int $attempt): void
    {
        $this->write('UPDATE `' . $this->table(self::ORDER_TABLE) . '` SET `session_attempt` = GREATEST(`session_attempt`, ' . $attempt . ')
            WHERE `order_id` = ' . $orderId);
    }

    public function addSession(int $orderId, CheckoutSession $session): void
    {
        $this->write('INSERT IGNORE INTO `' . $this->table(self::SESSION_TABLE) . '` SET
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
        $query = $this->select('SELECT * FROM `' . $this->table(self::SESSION_TABLE) . '` WHERE `order_id` = ' . $orderId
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
        // Expired never over completed: a late payment turns an expired session into completed, not the other way round.
        $onlyOpen = $status === CheckoutSession::EXPIRED ? " AND `status` = '" . $this->db->escape(CheckoutSession::OPEN) . "'" : '';
        $this->write('UPDATE `' . $this->table(self::SESSION_TABLE) . "` SET `status` = '" . $this->db->escape($status) . "', `date_modified` = NOW()
            WHERE `order_id` = " . $orderId . " AND `session_id` = '" . $this->db->escape($sessionId) . "'" . $onlyOpen);
    }

    /**
     * Atomically records the payment reference unless another one is already recorded. False only when another
     * reference is recorded; a database fault throws (it is not a lost race).
     */
    public function claimPayment(int $orderId, string $reference, ?string $method, ?string $paidAt): bool
    {
        $ref = $this->db->escape($reference);
        $this->write('UPDATE `' . $this->table(self::ORDER_TABLE) . "`
            SET `paid_reference` = '" . $ref . "',
                `paid_method` = " . ($method === null ? 'NULL' : "'" . $this->db->escape($method) . "'") . ',
                `paid_at` = ' . ($paidAt === null ? 'NULL' : "'" . $this->db->escape($paidAt) . "'") . ',
                `date_modified` = NOW()
            WHERE `order_id` = ' . $orderId . " AND (`paid_reference` IS NULL OR `paid_reference` = '" . $ref . "')");
        $row = $this->findByOrderId($orderId);
        if ($row === null || $row['paid_reference'] === null || $row['paid_reference'] === '') {
            throw new DatabaseException(sprintf('The payment of order %d was not recorded.', $orderId));
        }

        return $row['paid_reference'] === $reference;
    }

    public function setHoldReference(int $orderId, string $reference): void
    {
        $this->write('UPDATE `' . $this->table(self::ORDER_TABLE) . "` SET `hold_reference` = '" . $this->db->escape($reference) . "', `date_modified` = NOW() WHERE `order_id` = " . $orderId);
    }

    /**
     * Claims the right to run a status check now: true for at most one caller per interval.
     */
    public function claimStatusCheck(int $orderId, int $now, int $interval): bool
    {
        $this->write('UPDATE `' . $this->table(self::ORDER_TABLE) . '` SET `last_checked_at` = ' . $now . '
            WHERE `order_id` = ' . $orderId . ' AND (`last_checked_at` IS NULL OR `last_checked_at` <= ' . ($now - $interval) . ')');

        return (int) $this->db->countAffected() === 1;
    }

    public function isProcessed(int $orderId, string $reference, string $status): bool
    {
        $query = $this->select('SELECT 1 FROM `' . $this->table(self::EVENT_TABLE) . '`
            WHERE `order_id` = ' . $orderId . " AND `reference` = '" . $this->db->escape($reference) . "' AND `status` = '" . $this->db->escape($status) . "'");

        return (bool) $query->num_rows;
    }

    public function hasEventStatus(int $orderId, string $status): bool
    {
        $query = $this->select('SELECT 1 FROM `' . $this->table(self::EVENT_TABLE) . '`
            WHERE `order_id` = ' . $orderId . " AND `status` = '" . $this->db->escape($status) . "'");

        return (bool) $query->num_rows;
    }

    public function recordEvent(int $orderId, string $reference, string $status, string $event, ?int $amount, ?string $method, string $action, string $reason, string $source): void
    {
        $this->write('INSERT IGNORE INTO `' . $this->table(self::EVENT_TABLE) . '` SET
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
        $query = $this->select('SELECT * FROM `' . $this->table(self::EVENT_TABLE) . '` WHERE `order_id` = ' . $orderId
            . ' ORDER BY `coolpay_event_id` DESC LIMIT ' . $limit);

        return $query->rows;
    }

    /**
     * Orders that the status check still follows, least recently checked first: the order awaits payment, it has a
     * session of the active mode (the only mode the store's key can read; filtering the mode here, not in the caller,
     * keeps orders of the other mode from filling every batch), and either
     * - one of its sessions (the newest on the order row, or any in the session table, of any mode) ends after
     *   $sessionsEndAfter (a unix time): the window follows the order's newest session, not the day it was placed,
     *   because the payment page gives an awaiting order of any age a new session; or
     * - its payment reference is claimed: finishing a recorded payment never times out.
     *
     * The session conditions are correlated scalar subqueries, not EXISTS: MariaDB evaluates them per order through
     * the (order, session) key, after the awaiting orders are found by their status index, where an EXISTS may be
     * turned into a scan of the whole session table.
     *
     * @return list<array<string, mixed>>
     */
    public function awaitingForStatusCheck(int $awaitingStatusId, int $sessionsEndAfter, int $limit, string $mode): array
    {
        $mode = $this->db->escape($mode);
        $query = $this->select('SELECT c.* FROM `' . $this->table(self::ORDER_TABLE) . '` c
            INNER JOIN `' . $this->prefix . 'order` o ON o.`order_id` = c.`order_id`
            WHERE o.`order_status_id` = ' . $awaitingStatusId . "
              AND (c.`session_mode` = '" . $mode . "' OR (
                SELECT COUNT(*) FROM `" . $this->table(self::SESSION_TABLE) . "` s
                WHERE s.`order_id` = c.`order_id` AND s.`mode` = '" . $mode . "') > 0)
              AND (c.`paid_reference` IS NOT NULL OR GREATEST(COALESCE(c.`session_expires_at`, 0), COALESCE((
                SELECT MAX(e.`expires_at`) FROM `" . $this->table(self::SESSION_TABLE) . '` e
                WHERE e.`order_id` = c.`order_id`), 0)) > ' . $sessionsEndAfter . ')
            ORDER BY c.`last_checked_at` IS NULL DESC, c.`last_checked_at` ASC
            LIMIT ' . $limit);

        return $query->rows;
    }

    /**
     * Orders whose payment never started, least recently checked first: the order awaits payment, its CoolPay row
     * was made before $placedBefore (a unix time), and it never had a checkout session in any mode (nothing on the
     * row, no row in the session table) nor a claimed payment. Nothing is read from CoolPay for them.
     *
     * @return list<array<string, mixed>>
     */
    public function neverStartedForCancel(int $awaitingStatusId, int $placedBefore, int $limit): array
    {
        $query = $this->select('SELECT c.* FROM `' . $this->table(self::ORDER_TABLE) . '` c
            INNER JOIN `' . $this->prefix . 'order` o ON o.`order_id` = c.`order_id`
            WHERE o.`order_status_id` = ' . $awaitingStatusId . "
              AND c.`date_added` < '" . $this->db->escape(date('Y-m-d H:i:s', $placedBefore)) . "'
              AND c.`session_id` IS NULL AND c.`session_expires_at` IS NULL AND c.`session_mode` IS NULL
              AND c.`paid_reference` IS NULL
              AND (SELECT COUNT(*) FROM `" . $this->table(self::SESSION_TABLE) . '` s WHERE s.`order_id` = c.`order_id`) = 0
            ORDER BY c.`last_checked_at` IS NULL DESC, c.`last_checked_at` ASC
            LIMIT ' . $limit);

        return $query->rows;
    }

    public function lock(int $orderId, int $timeout = self::LOCK_TIMEOUT_SECONDS): bool
    {
        $query = $this->select("SELECT GET_LOCK('" . $this->db->escape($this->lockName($orderId)) . "', " . $timeout . ') AS `locked`');

        return (string) ($query->row['locked'] ?? '') === '1';
    }

    /** Never throws: it runs in finally blocks, and the server releases the lock with the connection anyway. */
    public function unlock(int $orderId): void
    {
        try {
            $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($this->lockName($orderId)) . "') AS `released`");
        } catch (\Throwable $e) {
            // Released with the connection.
        }
    }

    /**
     * Runs $work (OpenCart model calls included) with mysqli errors reported as exceptions, as PHP 8.1+ does by
     * default, and puts the previous mode back afterwards.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function strict(callable $work)
    {
        if (!class_exists(\mysqli_driver::class)) {
            return $work();
        }
        $driver = new \mysqli_driver();
        $mode = (int) $driver->report_mode;
        $wanted = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;
        if (($mode & $wanted) === $wanted) {
            return $work();
        }
        mysqli_report($mode | $wanted);
        try {
            return $work();
        } finally {
            mysqli_report($mode);
        }
    }

    /**
     * A query whose result rows are read.
     */
    private function select(string $sql): object
    {
        $result = $this->run($sql);
        if (!is_object($result)) {
            throw new DatabaseException('A CoolPay query returned no result.');
        }

        return $result;
    }

    private function write(string $sql): void
    {
        $this->run($sql);
    }

    /**
     * @return mixed
     */
    private function run(string $sql)
    {
        try {
            return $this->strict(function () use ($sql) {
                return $this->db->query($sql);
            });
        } catch (\Exception $e) {
            // OpenCart's message ends with the SQL text (order data, session tokens): keep only the error itself.
            $message = (string) preg_replace('/<br\s*\/?>.*$/s', '', $e->getMessage());
            throw new DatabaseException('Database error: ' . $message, 0, $e);
        }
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
