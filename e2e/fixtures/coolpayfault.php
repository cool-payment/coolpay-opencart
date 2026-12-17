<?php

/**
 * e2e test helper, never shipped: another extension whose event fails in OpenCart's addHistory() of one order, once
 * (the order id is in the setting coolpay_e2e_fail_order). Copied into catalog/controller/event/ and registered on
 * catalog/model/checkout/order.addHistory/before by the test, and removed afterwards. No digits in the name: OpenCart's
 * autoloader turns a letter-digit boundary into an underscore when it maps the class to its file.
 */

namespace Opencart\Catalog\Controller\Event;

class Coolpayfault extends \Opencart\System\Engine\Controller
{
    public function index(string &$route, array &$args): void
    {
        $orderId = (int) ($args[0] ?? 0);
        $query = $this->db->query("SELECT `value` FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `key` = 'coolpay_e2e_fail_order'");
        if ($orderId > 0 && isset($query->row['value']) && (int) $query->row['value'] === $orderId) {
            $this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `key` = 'coolpay_e2e_fail_order'");
            throw new \RuntimeException('e2e: another extension failed in addHistory() of order ' . $orderId);
        }
    }
}
