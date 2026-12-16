<?php

/**
 * CoolPay for OpenCart.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace Opencart\Admin\Model\Extension\Coolpay\Payment;

use CoolPay\OpenCart\Adapter\Repository;

/**
 * Tables and the "Awaiting CoolPay payment" order status.
 */
class Coolpay extends \Opencart\System\Engine\Model
{
    /** Status names this extension creates, by language code prefix; also used to find the status again. */
    private const AWAITING_NAMES = [
        'id' => 'Menunggu pembayaran CoolPay',
        'en' => 'Awaiting CoolPay payment',
    ];

    /**
     * Creates the tables (kept on uninstall: they link orders to their CoolPay payments).
     */
    public function install(): void
    {
        foreach (Repository::installSql(DB_PREFIX) as $sql) {
            $this->db->query($sql);
        }
    }

    /**
     * The "Awaiting CoolPay payment" status: the one created by an earlier install, or a new one with a name in
     * every store language.
     */
    public function awaitingStatusId(): int
    {
        $names = [];
        foreach (self::AWAITING_NAMES as $name) {
            $names[] = "'" . $this->db->escape($name) . "'";
        }
        $query = $this->db->query('SELECT `order_status_id` FROM `' . DB_PREFIX . 'order_status` WHERE `name` IN (' . implode(', ', $names) . ') ORDER BY `order_status_id` LIMIT 1');
        if ($query->num_rows) {
            return (int) $query->row['order_status_id'];
        }

        $this->load->model('localisation/language');
        $data = ['order_status' => []];
        foreach ($this->model_localisation_language->getLanguages() as $language) {
            $prefix = strtolower(substr((string) $language['code'], 0, 2));
            $data['order_status'][(int) $language['language_id']] = ['name' => self::AWAITING_NAMES[$prefix] ?? self::AWAITING_NAMES['en']];
        }
        $this->load->model('localisation/order_status');

        return (int) $this->model_localisation_order_status->addOrderStatus($data);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOrderRow(int $orderId): ?array
    {
        return $this->repository()->findByOrderId($orderId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getEvents(int $orderId): array
    {
        return $this->repository()->events($orderId);
    }

    private function repository(): Repository
    {
        return new Repository($this->db, DB_PREFIX, DB_DATABASE);
    }
}
