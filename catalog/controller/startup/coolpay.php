<?php

/**
 * CoolPay for OpenCart.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace Opencart\Catalog\Controller\Extension\Coolpay\Startup;

/**
 * Lets CoolPay reach the shop while it is in maintenance mode.
 *
 * Registered as a catalog startup (table `startup`, code "coolpay") when the extension is installed. OpenCart runs the
 * registered startups (startup/startup) before its own maintenance check (startup/maintenance), so this turns
 * maintenance off for the current request only, and only for the callback and cron routes of this extension:
 * a callback is accepted only with a valid signature and the cron only with its token, so nothing else of the shop
 * opens. Without this, OpenCart answers those routes with 503 during maintenance, and CoolPay keeps retrying a
 * callback for up to an hour while the merchant's other callbacks wait behind it.
 */
class Coolpay extends \Opencart\System\Engine\Controller
{
    /** The routes CoolPay (callback) and the shop's cron job call; both separators OpenCart 4 accepts. */
    private const OPEN_ROUTES = [
        'extension/coolpay/payment/coolpay.callback',
        'extension/coolpay/payment/coolpay|callback',
        'extension/coolpay/payment/coolpay.cron',
        'extension/coolpay/payment/coolpay|cron',
    ];

    public function index(): void
    {
        $route = isset($this->request->get['route']) ? (string) $this->request->get['route'] : '';
        if ($this->config->get('config_maintenance') && in_array($route, self::OPEN_ROUTES, true)) {
            $this->config->set('config_maintenance', 0);
        }
    }
}
