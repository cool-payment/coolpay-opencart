<?php

/**
 * CoolPay for OpenCart.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace Opencart\Catalog\Controller\Extension\Coolpay\Payment;

use CoolPay\Client;
use CoolPay\Exception\CoolPayException;
use CoolPay\OpenCart\Adapter\DatabaseException;
use CoolPay\OpenCart\Adapter\Extension;
use CoolPay\OpenCart\Adapter\OrderMapper;
use CoolPay\OpenCart\CallbackHandler;
use CoolPay\OpenCart\MerchantCode;
use CoolPay\OpenCart\OrderSnapshot;
use CoolPay\OpenCart\Settings;
use CoolPay\OpenCart\StatusChecker;

/**
 * Storefront side of CoolPay:
 * - index()/confirm(): the confirm step of the checkout; the order gets the "Awaiting CoolPay payment" status;
 * - pay(): the payment page that opens the CoolPay popup;
 * - result(): the confirmation page, which waits for the status the shop received from CoolPay;
 * - status(): payment status as JSON for those pages (key-protected);
 * - callback(): CoolPay callbacks (signature-verified raw body);
 * - cron(): token-protected status check of orders that still await payment (required: it also cancels orders
 *   whose sessions all ended unpaid, and orders whose payment never started).
 */
class Coolpay extends \Opencart\System\Engine\Controller
{
    private const ROUTE = 'extension/coolpay/payment/coolpay';
    /**
     * The cron follows an awaiting order until 48 hours after its newest session ended (claimed payments: always), and
     * cancels an order whose payment never started once its CoolPay row is 48 hours old.
     */
    private const CRON_WINDOW_SECONDS = 172800;
    private const CRON_BATCH = 50;
    /**
     * Orders whose payment never started, per run: a step of its own after the status checks, so they never take the
     * place of an order that needs a CoolPay read. Each one is a status change (stock, e-mail), not a read.
     */
    private const CRON_NEVER_STARTED_BATCH = 20;

    /** @var Extension|null */
    private $coolpay;

    /**
     * The confirm block of the checkout, shown after "Bayar dengan CoolPay" is chosen.
     */
    public function index(): string
    {
        $this->load->language(self::ROUTE);

        $data['text_description'] = $this->language->get('text_description');
        $data['text_instruction'] = $this->language->get('text_instruction');
        $data['button_confirm'] = $this->language->get('button_confirm');
        $data['logo'] = $this->assetUrl('catalog/view/image/coolpay.png');
        $data['confirm_url'] = $this->url->link(self::ROUTE . '.confirm', 'language=' . $this->config->get('config_language'), true);

        return $this->load->view(self::ROUTE, $data);
    }

    /**
     * The customer confirmed the order: give it the awaiting status and send the customer to the payment page.
     */
    public function confirm(): void
    {
        $this->load->language(self::ROUTE);
        $json = [];
        $order = [];

        if (!isset($this->session->data['order_id'])) {
            $json['error'] = $this->language->get('error_order');
        } elseif (!isset($this->session->data['payment_method']['code']) || $this->session->data['payment_method']['code'] !== 'coolpay.coolpay') {
            $json['error'] = $this->language->get('error_payment_method');
        } else {
            $this->load->model('checkout/order');
            $order = $this->model_checkout_order->getOrder((int) $this->session->data['order_id']);
            if (!$order) {
                unset($this->session->data['order_id']);
                $json['redirect'] = $this->url->link('checkout/failure', 'language=' . $this->config->get('config_language'), true);
            }
        }

        if (!$json) {
            $coolpay = $this->coolpay();
            $statusIds = $coolpay->statusIds();
            $currentStatus = (int) $order['order_status_id'];
            try {
                $amount = OrderMapper::total($order);
            } catch (\InvalidArgumentException $e) {
                $amount = 0;
            }
            if (!$coolpay->isReady() || $amount < Client::MIN_AMOUNT || $amount > Client::MAX_AMOUNT) {
                $json['error'] = $this->language->get('error_unavailable');
            } elseif ($currentStatus !== 0 && $currentStatus !== $statusIds['awaiting']) {
                $json['error'] = $this->language->get('error_status');
            }
        }

        if (!$json) {
            $orderId = (int) $order['order_id'];
            $repository = $coolpay->repository();
            $merchantRef = $coolpay->settings()->merchantRef($orderId);
            // Idempotent: a second confirm of the same order keeps its row. False when the merchant_ref is already
            // taken by another order (never silently dropped).
            try {
                $created = $repository->create($orderId, (int) $order['store_id'], $merchantRef, bin2hex(random_bytes(20)), $amount);
                $row = $created ? $repository->findByOrderId($orderId) : null;
                $problem = 'merchant_ref ' . $merchantRef . ' is already used by another order';
            } catch (DatabaseException $e) {
                $row = null;
                $problem = $e->getMessage();
            }
            if ($row === null) {
                $coolpay->logger()->error(sprintf('Order %d could not be registered for CoolPay: %s.', $orderId, $problem), $orderId);
                $json['error'] = $this->language->get('error_session');
            } else {
                if ($currentStatus === 0) {
                    $this->model_checkout_order->addHistory($orderId, $statusIds['awaiting']);
                }
                $coolpay->logger()->info(sprintf('Order %d placed, awaiting payment as %s (Rp %d).', $orderId, $row['merchant_ref'], $amount), $orderId);

                // The cart became an order, as on checkout/success.
                $this->cart->clear();
                foreach (['order_id', 'payment_method', 'payment_methods', 'shipping_method', 'shipping_methods', 'comment', 'agree', 'coupon', 'reward', 'voucher', 'vouchers'] as $key) {
                    unset($this->session->data[$key]);
                }

                $json['redirect'] = $this->pageUrl('pay', $orderId, (string) $row['access_key']);
            }
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /**
     * The payment page: opens the CoolPay popup while the order awaits payment.
     */
    public function pay(): void
    {
        $this->load->language(self::ROUTE);
        [$order, $row] = $this->orderFromRequest();
        if ($order === null) {
            $this->notFound();

            return;
        }
        $orderId = (int) $order['order_id'];
        $state = $this->customerState($order, $row);
        if ($state['state'] === OrderSnapshot::STATE_PAID || $state['state'] === OrderSnapshot::STATE_OTHER) {
            $this->response->redirect($this->pageUrl('result', $orderId, (string) $row['access_key']));

            return;
        }

        $data = $this->summary($order, $row, $state);
        $data['token'] = '';
        $data['error'] = '';
        if ($state['state'] === OrderSnapshot::STATE_AWAITING) {
            $coolpay = $this->coolpay();
            if (!$coolpay->settings()->isConfigured()) {
                $data['error'] = $this->language->get('error_not_configured');
            } else {
                try {
                    $this->load->model('checkout/order');
                    $orderData = OrderMapper::toOrderData(
                        $order,
                        $this->model_checkout_order->getProducts($orderId),
                        $this->model_checkout_order->getTotals($orderId)
                    );
                    $session = $coolpay->sessionService($this->model_checkout_order)->ensure($orderData);
                    if ($session === null) {
                        // The order no longer awaits payment: a stored session was paid (its callback had not
                        // arrived yet), or the order changed while the new session was made. Show its real state.
                        $this->response->redirect($this->pageUrl('result', $orderId, (string) $row['access_key']));

                        return;
                    }
                    $this->rememberStoreUrl();
                    $data['token'] = $session['token'];
                } catch (CoolPayException $e) {
                    $coolpay->logger()->error('Checkout session for order ' . $orderId . ' failed: ' . $e->getMessage(), $orderId);
                    $data['error'] = $this->language->get('error_session');
                } catch (\InvalidArgumentException $e) {
                    $coolpay->logger()->error('Checkout session for order ' . $orderId . ' refused: ' . $e->getMessage(), $orderId);
                    $data['error'] = $this->language->get('error_not_payable');
                } catch (\RuntimeException $e) {
                    $coolpay->logger()->error('Checkout session for order ' . $orderId . ' failed: ' . $e->getMessage(), $orderId);
                    $data['error'] = $this->language->get('error_session');
                }
            }
        }

        foreach (['text_hint', 'text_opening', 'text_closed', 'text_paid_redirect', 'text_popup_error', 'text_expired_reload', 'button_pay', 'button_try_again'] as $key) {
            $data[$key] = $this->language->get($key);
        }
        $data['retry_url'] = $this->pageUrl('pay', $orderId, (string) $row['access_key']);

        $this->document->setTitle($this->language->get('heading_title'));
        $this->document->addStyle($this->assetUrl('catalog/view/stylesheet/coolpay.css'));
        $this->document->addScript(Settings::jsBase() . '/v1/coolpay.js', 'footer');
        $this->document->addScript($this->assetUrl('catalog/view/javascript/coolpay-pay.js'), 'footer');
        $data['heading_title'] = $this->language->get('heading_title');
        $this->render('coolpay_pay', $data);
    }

    /**
     * The confirmation page. Shows the status the shop received from CoolPay (callback or status check) and keeps
     * it up to date; the popup's browser events are never taken as proof of payment.
     */
    public function result(): void
    {
        $this->load->language(self::ROUTE);
        [$order, $row] = $this->orderFromRequest();
        if ($order === null) {
            $this->notFound();

            return;
        }
        $state = $this->customerState($order, $row);
        $data = $this->summary($order, $row, $state);
        foreach (['text_reference', 'text_slow', 'button_pay', 'button_continue', 'button_orders'] as $key) {
            $data[$key] = $this->language->get($key);
        }
        $data['continue'] = $this->url->link('common/home', 'language=' . $this->config->get('config_language'));
        $data['orders'] = $this->customer->isLogged() && isset($this->session->data['customer_token'])
            ? $this->url->link('account/order', 'language=' . $this->config->get('config_language') . '&customer_token=' . $this->session->data['customer_token'])
            : '';

        $this->document->setTitle($this->language->get('heading_result'));
        $this->document->addStyle($this->assetUrl('catalog/view/stylesheet/coolpay.css'));
        $this->document->addScript($this->assetUrl('catalog/view/javascript/coolpay-result.js'), 'footer');
        $data['heading_title'] = $this->language->get('heading_result');
        $this->render('coolpay_result', $data);
    }

    /**
     * Payment status as JSON for the payment and confirmation pages. While the order awaits payment it also reads
     * the order's open checkout sessions of the active mode from CoolPay, at most every 10 seconds per order, with
     * no retries and a short timeout (an order is never marked paid by the other mode).
     */
    public function status(): void
    {
        $this->load->language(self::ROUTE);
        [$order, $row] = $this->orderFromRequest();
        if ($order === null) {
            $this->json(404, ['error' => 'not_found']);

            return;
        }
        $orderId = (int) $order['order_id'];
        $state = $this->customerState($order, $row);
        $coolpay = $this->coolpay();
        if (
            $state['state'] === OrderSnapshot::STATE_AWAITING && $coolpay->settings()->isConfigured()
            && $coolpay->repository()->claimStatusCheck($orderId, time(), StatusChecker::MIN_INTERVAL_SECONDS)
        ) {
            try {
                $this->load->model('checkout/order');
                $coolpay->statusChecker($this->model_checkout_order, true)->checkOrder($orderId, (string) $row['merchant_ref'], $coolpay->settings()->mode(), time());
                [$order, $row] = $this->orderById($orderId);
                $state = $this->customerState($order, $row);
            } catch (CoolPayException $e) {
                $coolpay->logger()->warning('Status check for order ' . $orderId . ' failed: ' . $e->getMessage(), $orderId);
            } catch (\Throwable $e) {
                // Lock busy, a database fault, or another extension failing in the paid status change: read again later.
                $coolpay->logger()->warning('Status check for order ' . $orderId . ' skipped: ' . $e->getMessage(), $orderId);
            }
        }

        $this->json(200, $state);
    }

    /**
     * CoolPay callbacks. Both modes arrive here (one URL and one ordered queue per merchant), so only real faults
     * are refused: 401 bad signature, 400 malformed body, 5xx transient errors. See CallbackHandler.
     */
    public function callback(): void
    {
        $coolpay = $this->coolpay();
        $settings = $coolpay->settings();
        $this->load->model('checkout/order');
        $orderModel = $this->model_checkout_order;

        $handler = new CallbackHandler(static function () use ($coolpay, $orderModel) {
            return $coolpay->processor($orderModel);
        }, $settings->callbackSecrets(), $settings->mode(), $coolpay->logger());

        $raw = (string) file_get_contents('php://input');
        $signature = isset($this->request->server['HTTP_X_COOLPAY_SIGNATURE']) ? (string) $this->request->server['HTTP_X_COOLPAY_SIGNATURE'] : null;
        [$status, $body] = $handler->handle((string) ($this->request->server['REQUEST_METHOD'] ?? 'GET'), $raw, $signature);

        // The merchant code is learnt from the first verified callback of the active mode. Another code later is a
        // configuration warning for the settings page; the event itself was applied (the signature proves it).
        $event = $handler->lastEvent();
        if ($event !== null) {
            $check = MerchantCode::compare($settings->merchantCode(), $event->merchantCode);
            if ($check === MerchantCode::LEARN) {
                $this->saveSettingValue(Extension::KEY_MERCHANT_CODE, (string) $event->merchantCode);
            } elseif ($check === MerchantCode::MISMATCH) {
                $coolpay->logger()->warning(sprintf(
                    'Callback %s carried merchant code %s, but this shop learnt %s. Applied anyway (valid signature); check the keys.',
                    $event->reference,
                    (string) $event->merchantCode,
                    $settings->merchantCode()
                ));
                $this->saveSettingValue(Extension::KEY_MERCHANT_CODE_NOTICE, (string) json_encode([
                    'code' => $event->merchantCode,
                    'reference' => $event->reference,
                    'at' => time(),
                ]));
            }
        }

        $this->json($status, $body);
    }

    /**
     * Re-checks the orders that still await payment, until 48 hours after their newest session ended (orders with a
     * claimed payment: always): applies payments whose callback did not arrive (a firewall), and cancels orders whose
     * sessions all ended unpaid. Then it cancels, without reading CoolPay, orders older than 48 hours whose payment
     * never started (no checkout session at all). Required; protected by the token shown
     * in the admin settings, which also shows when it last ran.
     */
    public function cron(): void
    {
        $coolpay = $this->coolpay();
        $expected = (string) $this->config->get(Extension::KEY_CRON_TOKEN);
        $token = isset($this->request->get['token']) ? (string) $this->request->get['token'] : '';
        if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
            $this->json(403, ['error' => 'forbidden']);

            return;
        }
        $this->saveSettingValue(Extension::KEY_CRON_LAST_RUN, (string) time());
        if (!$coolpay->settings()->isConfigured()) {
            $this->json(503, ['error' => 'not_configured']);

            return;
        }

        $this->load->model('checkout/order');
        $repository = $coolpay->repository();
        $checker = $coolpay->statusChecker($this->model_checkout_order);
        $mode = $coolpay->settings()->mode();
        $sessionsEndAfter = time() - self::CRON_WINDOW_SECONDS;
        $placedBefore = $sessionsEndAfter;
        $summary = ['checked' => 0, 'changed' => 0, 'open' => 0, 'errors' => 0];
        foreach ($repository->awaitingForStatusCheck($coolpay->statusIds()['awaiting'], $sessionsEndAfter, self::CRON_BATCH, $mode) as $row) {
            $orderId = (int) $row['order_id'];
            if (!$repository->claimStatusCheck($orderId, time(), StatusChecker::MIN_INTERVAL_SECONDS)) {
                continue;
            }
            ++$summary['checked'];
            try {
                $result = $checker->checkOrder($orderId, (string) $row['merchant_ref'], $mode, time());
                if ($result === null) {
                    ++$summary['open'];
                } elseif ($result['result'] === 'applied') {
                    ++$summary['changed'];
                }
            } catch (\Throwable $e) {
                ++$summary['errors'];
                $coolpay->logger()->warning('Cron status check for order ' . $orderId . ' failed: ' . $e->getMessage(), $orderId);
            }
        }
        foreach ($repository->neverStartedForCancel($coolpay->statusIds()['awaiting'], $placedBefore, self::CRON_NEVER_STARTED_BATCH) as $row) {
            $orderId = (int) $row['order_id'];
            if (!$repository->claimStatusCheck($orderId, time(), StatusChecker::MIN_INTERVAL_SECONDS)) {
                continue;
            }
            ++$summary['checked'];
            try {
                $result = $checker->cancelNeverStarted((string) $row['merchant_ref'], $mode);
                ++$summary[$result['result'] === 'applied' ? 'changed' : 'open'];
            } catch (\Throwable $e) {
                ++$summary['errors'];
                $coolpay->logger()->warning('Cron cancel of order ' . $orderId . ' (payment never started) failed: ' . $e->getMessage(), $orderId);
            }
        }

        $this->json(200, $summary);
    }

    private function coolpay(): Extension
    {
        if ($this->coolpay === null) {
            require_once DIR_EXTENSION . 'coolpay/system/library/vendor/autoload.php';
            $this->coolpay = new Extension($this->config, $this->db);
        }

        return $this->coolpay;
    }

    /**
     * The order named by order_id and key (the random access key stored with the CoolPay row) in the request.
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    private function orderFromRequest(): array
    {
        $orderId = isset($this->request->get['order_id']) ? (int) $this->request->get['order_id'] : 0;
        $key = isset($this->request->get['key']) ? (string) $this->request->get['key'] : '';
        if ($orderId <= 0 || $key === '') {
            return [null, null];
        }
        [$order, $row] = $this->orderById($orderId);
        if ($order === null || $row === null || !hash_equals((string) $row['access_key'], $key)) {
            return [null, null];
        }

        return [$order, $row];
    }

    /**
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    private function orderById(int $orderId): array
    {
        $row = $this->coolpay()->repository()->findByOrderId($orderId);
        $this->load->model('checkout/order');
        $order = $this->model_checkout_order->getOrder($orderId);

        return [$order ?: null, $row];
    }

    /**
     * State shown to the customer: paid, awaiting, cancelled, hold, or other.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $row
     *
     * @return array{state: string, reference: string|null, message: string}
     */
    private function customerState(array $order, array $row): array
    {
        $this->load->model('checkout/order');
        $state = $this->coolpay()->orderStore($this->model_checkout_order)->stateOf((int) $order['order_status_id']);
        $reference = !empty($row['paid_reference']) ? (string) $row['paid_reference'] : null;
        if ($reference !== null && $state !== OrderSnapshot::STATE_CANCELLED && $state !== OrderSnapshot::STATE_HOLD) {
            $state = OrderSnapshot::STATE_PAID;
        }

        return ['state' => $state, 'reference' => $reference, 'message' => $this->language->get('text_state_' . $state)];
    }

    /**
     * @param array<string, mixed>                                      $order
     * @param array<string, mixed>                                      $row
     * @param array{state: string, reference: string|null, message: string} $state
     *
     * @return array<string, mixed>
     */
    private function summary(array $order, array $row, array $state): array
    {
        $orderId = (int) $order['order_id'];
        try {
            $total = Extension::rupiah(OrderMapper::total($order));
        } catch (\InvalidArgumentException $e) {
            $total = $this->currency->format((float) $order['total'], (string) $order['currency_code'], (float) $order['currency_value']);
        }

        return [
            'order_id' => $orderId,
            'total' => $total,
            'state' => $state,
            'text_order' => $this->language->get('text_order'),
            'text_total' => $this->language->get('text_total'),
            'text_secured' => $this->language->get('text_secured'),
            'status_url' => $this->pageUrl('status', $orderId, (string) $row['access_key']),
            'result_url' => $this->pageUrl('result', $orderId, (string) $row['access_key']),
            'pay_url' => $this->pageUrl('pay', $orderId, (string) $row['access_key']),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $template, array $data): void
    {
        $data['breadcrumbs'] = [
            ['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/home', 'language=' . $this->config->get('config_language'))],
            ['text' => $data['heading_title'], 'href' => ''],
        ];
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['column_right'] = $this->load->controller('common/column_right');
        $data['content_top'] = $this->load->controller('common/content_top');
        $data['content_bottom'] = $this->load->controller('common/content_bottom');
        $data['footer'] = $this->load->controller('common/footer');
        $data['header'] = $this->load->controller('common/header');

        $this->response->addHeader('Cache-Control: no-store');
        $this->response->setOutput($this->load->view('extension/coolpay/payment/' . $template, $data));
    }

    private function notFound(): void
    {
        $this->document->setTitle($this->language->get('heading_title'));
        $data['heading_title'] = $this->language->get('heading_title');
        $data['text_error'] = $this->language->get('error_not_found');
        $data['button_continue'] = $this->language->get('button_continue');
        $data['continue'] = $this->url->link('common/home', 'language=' . $this->config->get('config_language'));
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['column_right'] = $this->load->controller('common/column_right');
        $data['content_top'] = $this->load->controller('common/content_top');
        $data['content_bottom'] = $this->load->controller('common/content_bottom');
        $data['footer'] = $this->load->controller('common/footer');
        $data['header'] = $this->load->controller('common/header');
        $data['breadcrumbs'] = [];
        $this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' 404 Not Found');
        $this->response->setOutput($this->load->view('error/not_found', $data));
    }

    private function pageUrl(string $method, int $orderId, string $key): string
    {
        return $this->url->link(self::ROUTE . '.' . $method, 'language=' . $this->config->get('config_language') . '&order_id=' . $orderId . '&key=' . rawurlencode($key), true);
    }

    /**
     * Path of a file of this extension, relative to the store URL (the pages set <base href>).
     */
    private function assetUrl(string $path): string
    {
        // Loads the library (index() is called by the checkout before anything else of this controller).
        $this->coolpay();

        return 'extension/coolpay/' . $path . '?v=' . Extension::VERSION;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(int $status, array $body): void
    {
        http_response_code($status);
        $this->response->addHeader('Content-Type: application/json; charset=utf-8');
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->setOutput((string) json_encode($body));
    }

    /**
     * Records the store address with its first checkout session; the settings page warns when the store later runs
     * at another address (a staging copy or clone that shares the prefix and keys).
     */
    private function rememberStoreUrl(): void
    {
        if ((string) $this->config->get(Extension::KEY_STORE_URL) === '' && defined('HTTP_SERVER')) {
            $this->saveSettingValue(Extension::KEY_STORE_URL, (string) constant('HTTP_SERVER'));
            $this->config->set(Extension::KEY_STORE_URL, (string) constant('HTTP_SERVER'));
        }
    }

    private function saveSettingValue(string $key, string $value): void
    {
        $this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = '" . $this->db->escape(Extension::CODE) . "' AND `key` = '" . $this->db->escape($key) . "'");
        $this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = '" . $this->db->escape(Extension::CODE) . "', `key` = '" . $this->db->escape($key) . "', `value` = '" . $this->db->escape($value) . "', `serialized` = '0'");
    }
}
