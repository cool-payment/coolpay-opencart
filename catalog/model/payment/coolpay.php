<?php

/**
 * CoolPay for OpenCart.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace Opencart\Catalog\Model\Extension\Coolpay\Payment;

use CoolPay\Client;
use CoolPay\OpenCart\Adapter\Extension;
use CoolPay\Util\Money;

/**
 * Offers "Bayar dengan CoolPay" at checkout: IDR carts from Rp 10.000 to Rp 100.000.000, when the extension is
 * enabled and the keys of the active mode are set.
 */
class Coolpay extends \Opencart\System\Engine\Model
{
    /**
     * @param array<string, mixed> $address
     *
     * @return array<string, mixed>
     */
    public function getMethods(array $address = []): array
    {
        require_once DIR_EXTENSION . 'coolpay/system/library/vendor/autoload.php';

        $this->load->language('extension/coolpay/payment/coolpay');

        if (!$this->isAvailable()) {
            return [];
        }

        $option_data['coolpay'] = [
            'code' => 'coolpay.coolpay',
            'name' => $this->language->get('text_title'),
        ];

        return [
            'code' => 'coolpay',
            'name' => $this->language->get('heading_title'),
            'option' => $option_data,
            'sort_order' => $this->config->get(Extension::KEY_SORT_ORDER),
        ];
    }

    private function isAvailable(): bool
    {
        $extension = new Extension($this->config, $this->db);
        if (!$extension->isReady() || $this->cart->hasSubscription()) {
            return false;
        }

        $currency = isset($this->session->data['currency']) ? (string) $this->session->data['currency'] : (string) $this->config->get('config_currency');
        if (strtoupper($currency) !== 'IDR') {
            return false;
        }

        // The order total as the confirm step will store it (products, shipping, coupons, taxes, ...).
        $totals = [];
        $taxes = $this->cart->getTaxes();
        $total = 0.0;
        $this->load->model('checkout/cart');
        ($this->model_checkout_cart->getTotals)($totals, $taxes, $total);

        try {
            $rupiah = Money::toRupiah(round($total * (float) $this->currency->getValue($currency), 2));
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        return $rupiah >= Client::MIN_AMOUNT && $rupiah <= Client::MAX_AMOUNT;
    }
}
