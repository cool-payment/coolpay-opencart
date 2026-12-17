<?php

/**
 * CoolPay for OpenCart.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace Opencart\Admin\Controller\Extension\Coolpay\Payment;

use CoolPay\Exception\ApiErrorException;
use CoolPay\Exception\AuthenticationException;
use CoolPay\Exception\CoolPayException;
use CoolPay\Exception\NetworkException;
use CoolPay\Exception\PermissionException;
use CoolPay\Exception\RateLimitException;
use CoolPay\OpenCart\Adapter\Extension;
use CoolPay\OpenCart\Settings;

/**
 * CoolPay settings, the connection test, the CoolPay tab on the order page, install and uninstall.
 */
class Coolpay extends \Opencart\System\Engine\Controller
{
    private const ROUTE = 'extension/coolpay/payment/coolpay';

    /** The catalog startup that keeps the callback and cron routes open in maintenance mode. */
    private const STARTUP_CODE = 'coolpay';
    private const STARTUP_ACTION = 'catalog/extension/coolpay/startup/coolpay';

    /** @var Extension|null */
    private $coolpay;

    public function index(): void
    {
        $this->load->language(self::ROUTE);
        $this->document->setTitle($this->language->get('heading_title'));
        $token = 'user_token=' . $this->session->data['user_token'];

        $data['breadcrumbs'] = [
            ['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
            ['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment')],
            ['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token)],
        ];
        $data['save'] = $this->url->link(self::ROUTE . '.save', $token, true);
        $data['test'] = $this->url->link(self::ROUTE . '.test', $token, true);
        $data['store_checked'] = $this->url->link(self::ROUTE . '.storeChecked', $token, true);
        $data['back'] = $this->url->link('marketplace/extension', $token . '&type=payment');

        if (!is_file(DIR_EXTENSION . 'coolpay/system/library/vendor/autoload.php')) {
            $data['library_error'] = $this->language->get('error_library');
            $this->output($data);

            return;
        }
        $data['library_error'] = '';

        $coolpay = $this->coolpay();
        $settings = $coolpay->settings();

        $data['mode'] = $settings->mode();
        $data['modes'] = [
            ['id' => Settings::MODE_SANDBOX, 'name' => $this->language->get('text_mode_sandbox')],
            ['id' => Settings::MODE_LIVE, 'name' => $this->language->get('text_mode_live')],
        ];
        $data['mode_info'] = $this->modeInfo($settings);
        $data['warnings'] = array_values(array_filter([$this->cronWarning(), $this->merchantCodeWarning($settings)]));
        $data['store_copy_warning'] = $this->storeCopyWarning();
        $data['store_url'] = $this->storeUrl();
        $data['button_store_checked'] = $this->language->get('button_store_checked');
        $data['help_store_checked'] = $this->language->get('help_store_checked');
        $data['key_fields'] = $this->keyFields($settings);
        $data['payment_coolpay_status'] = (int) $this->config->get(Extension::KEY_STATUS);
        $data['payment_coolpay_merchant_code'] = $settings->merchantCode();
        $data['payment_coolpay_session_ttl'] = $settings->sessionTtl();
        $data['payment_coolpay_prefix'] = $settings->prefix();
        $data['payment_coolpay_debug'] = (int) $settings->debug();
        $data['payment_coolpay_sort_order'] = (string) $this->config->get(Extension::KEY_SORT_ORDER);
        $data['methods'] = $this->methodList($coolpay->cachedMethods(), $settings->methods());
        $data['help_methods'] = $data['methods'] === [] ? $this->language->get('help_methods_empty') : $this->language->get('help_methods');
        $data['help_session_ttl'] = sprintf($this->language->get('help_session_ttl'), Settings::DEFAULT_SESSION_TTL, Settings::MIN_SESSION_TTL);

        $statusIds = $coolpay->statusIds();
        $data['status_fields'] = [
            ['key' => Extension::KEY_AWAITING_STATUS, 'id' => 'awaiting', 'label' => $this->language->get('entry_awaiting_status'), 'value' => $statusIds['awaiting']],
            ['key' => Extension::KEY_PAID_STATUS, 'id' => 'paid', 'label' => $this->language->get('entry_paid_status'), 'value' => $statusIds['paid']],
            ['key' => Extension::KEY_CANCELLED_STATUS, 'id' => 'cancelled', 'label' => $this->language->get('entry_cancelled_status'), 'value' => $statusIds['cancelled']],
            ['key' => Extension::KEY_HOLD_STATUS, 'id' => 'hold', 'label' => $this->language->get('entry_hold_status'), 'value' => $statusIds['hold']],
        ];
        $this->load->model('localisation/order_status');
        $data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

        $data['callback_url'] = HTTP_CATALOG . 'index.php?route=extension/coolpay/payment/coolpay.callback';
        $data['cron_url'] = HTTP_CATALOG . 'index.php?route=extension/coolpay/payment/coolpay.cron&token=' . rawurlencode((string) $this->config->get(Extension::KEY_CRON_TOKEN));

        $this->output($data);
    }

    public function save(): void
    {
        $this->load->language(self::ROUTE);
        $json = [];
        if (!$this->user->hasPermission('modify', self::ROUTE)) {
            $json['error']['warning'] = $this->language->get('error_permission');
            $this->json($json);

            return;
        }
        $coolpay = $this->coolpay();
        $post = $this->request->post;

        $keys = [];
        $changedKey = false;
        foreach (Extension::KEY_FIELDS as $mode => $fields) {
            foreach ($fields as $index => $field) {
                $stored = (string) $this->config->get($field);
                $typed = $this->typed($field);
                $error = $this->keyFieldError($typed, $mode, $index === 1);
                if ($error !== null) {
                    $json['error'][$field] = $error;
                }
                $keys[$field] = $typed !== '' ? $typed : $stored;
                $changedKey = $changedKey || ($typed !== '' && $typed !== $stored);
            }
        }

        $mode = isset($post[Extension::KEY_MODE]) && $post[Extension::KEY_MODE] === Settings::MODE_LIVE ? Settings::MODE_LIVE : Settings::MODE_SANDBOX;
        [$keyField, $secretField] = Extension::KEY_FIELDS[$mode];
        if (empty($json['error']) && ($keys[$keyField] === '' || $keys[$secretField] === '') && $mode !== $coolpay->settings()->mode()) {
            $json['error'][Extension::KEY_MODE] = sprintf($this->language->get('error_mode_keys'), $this->modeLabel($mode));
        }

        $ttl = trim((string) ($post[Extension::KEY_SESSION_TTL] ?? ''), " \t\n\r\0\x0B");
        if (preg_match('/^\d{1,6}$/', $ttl) !== 1 || (int) $ttl < Settings::MIN_SESSION_TTL || (int) $ttl > Settings::MAX_SESSION_TTL) {
            $json['error'][Extension::KEY_SESSION_TTL] = sprintf($this->language->get('error_session_ttl'), Settings::MIN_SESSION_TTL, Settings::MAX_SESSION_TTL);
        }
        $prefix = trim((string) ($post[Extension::KEY_PREFIX] ?? ''), " \t\n\r\0\x0B");
        if (preg_match(Settings::PREFIX_PATTERN, $prefix) !== 1) {
            $json['error'][Extension::KEY_PREFIX] = $this->language->get('error_prefix');
        }
        $this->load->model('localisation/order_status');
        $statusIds = [];
        foreach ($this->model_localisation_order_status->getOrderStatuses() as $status) {
            $statusIds[] = (int) $status['order_status_id'];
        }
        foreach ([Extension::KEY_AWAITING_STATUS, Extension::KEY_PAID_STATUS, Extension::KEY_CANCELLED_STATUS, Extension::KEY_HOLD_STATUS] as $field) {
            if (!in_array((int) ($post[$field] ?? 0), $statusIds, true)) {
                $json['error'][$field] = $this->language->get('error_status_id');
            }
        }

        if (!empty($json['error'])) {
            $json['error']['warning'] = $this->language->get('error_warning');
            $this->json($json);

            return;
        }

        $methods = [];
        $posted = isset($post['payment_coolpay_method']) && is_array($post['payment_coolpay_method']) ? $post['payment_coolpay_method'] : [];
        foreach ($coolpay->cachedMethods() as $method) {
            if (in_array($method['id'], $posted, true)) {
                $methods[] = $method['id'];
            }
        }
        // The merchant code is never typed: it is learnt from the first valid callback. New keys may belong to another
        // account, so it is learnt again (and an old mismatch notice no longer applies).
        $merchantCode = $changedKey ? '' : (string) $this->config->get(Extension::KEY_MERCHANT_CODE);

        $this->load->model('setting/setting');
        $values = $this->model_setting_setting->getSetting(Extension::CODE);
        if ($changedKey) {
            $values[Extension::KEY_MERCHANT_CODE_NOTICE] = '';
        }
        $values = array_merge($values, $keys, [
            Extension::KEY_STATUS => !empty($post[Extension::KEY_STATUS]) ? 1 : 0,
            Extension::KEY_MODE => $mode,
            Extension::KEY_MERCHANT_CODE => $merchantCode,
            Extension::KEY_METHODS => $methods,
            Extension::KEY_SESSION_TTL => (int) $ttl,
            Extension::KEY_PREFIX => $prefix,
            Extension::KEY_DEBUG => !empty($post[Extension::KEY_DEBUG]) ? 1 : 0,
            Extension::KEY_AWAITING_STATUS => (int) $post[Extension::KEY_AWAITING_STATUS],
            Extension::KEY_PAID_STATUS => (int) $post[Extension::KEY_PAID_STATUS],
            Extension::KEY_CANCELLED_STATUS => (int) $post[Extension::KEY_CANCELLED_STATUS],
            Extension::KEY_HOLD_STATUS => (int) $post[Extension::KEY_HOLD_STATUS],
            Extension::KEY_SORT_ORDER => (string) (int) ($post[Extension::KEY_SORT_ORDER] ?? 0),
        ]);
        $this->model_setting_setting->editSetting(Extension::CODE, $values);

        // The page shows the new state without a reload: masked keys, empty key fields, the mode banner.
        $settings = new Settings(
            [Settings::MODE_SANDBOX => $keys[Extension::KEY_TEST_SECRET_KEY], Settings::MODE_LIVE => $keys[Extension::KEY_LIVE_SECRET_KEY]],
            [Settings::MODE_SANDBOX => $keys[Extension::KEY_TEST_CALLBACK_SECRET], Settings::MODE_LIVE => $keys[Extension::KEY_LIVE_CALLBACK_SECRET]],
            $mode,
            $merchantCode
        );
        $json['success'] = $this->language->get('text_success');
        $json['hints'] = [];
        foreach ($this->keyFields($settings) as $field) {
            $json['hints'][$field['key']] = $field['help'];
        }
        $json['mode_info'] = $this->modeInfo($settings);
        $json['merchant_code'] = $merchantCode;
        $this->json($json);
    }

    /**
     * The admin marks the store copy warning as checked (this copy now has its own prefix or CoolPay account, or the
     * store really moved): the address shown in the warning becomes the recorded one. Saving the settings never does
     * this (a copy that saves any setting would silence the warning).
     */
    public function storeChecked(): void
    {
        $this->load->language(self::ROUTE);
        if (!$this->user->hasPermission('modify', self::ROUTE)) {
            $this->json(['error' => $this->language->get('error_permission')]);

            return;
        }
        $this->coolpay();
        $current = $this->storeUrl();
        $shown = isset($this->request->post['store_url']) && is_string($this->request->post['store_url']) ? html_entity_decode($this->request->post['store_url'], ENT_QUOTES, 'UTF-8') : '';
        if ($current === '' || !hash_equals($current, $shown)) {
            $this->json(['error' => $this->language->get('error_store_checked')]);

            return;
        }
        $this->saveSettingValue(Extension::KEY_STORE_URL, $current);
        $this->json(['success' => sprintf($this->language->get('text_store_checked'), $current)]);
    }

    /**
     * Tests the secret key of the chosen mode (the one typed in the form, else the stored one) and loads the
     * payment methods of the account.
     */
    public function test(): void
    {
        $this->load->language(self::ROUTE);
        if (!$this->user->hasPermission('modify', self::ROUTE)) {
            $this->json(['error' => $this->language->get('error_permission')]);

            return;
        }
        $coolpay = $this->coolpay();
        $mode = isset($this->request->post[Extension::KEY_MODE]) && $this->request->post[Extension::KEY_MODE] === Settings::MODE_LIVE ? Settings::MODE_LIVE : Settings::MODE_SANDBOX;
        $typed = $this->typed(Extension::KEY_FIELDS[$mode][0]);
        $key = $typed !== '' ? $typed : $coolpay->settings()->secretKeyFor($mode);
        if (Settings::keyMode($key) !== $mode) {
            $this->json(['error' => sprintf($this->language->get('error_test_key'), $this->modeLabel($mode))]);

            return;
        }

        try {
            $answer = $coolpay->client($key)->paymentMethods->all(['include_unavailable' => true]);
        } catch (CoolPayException $e) {
            $coolpay->logger()->warning('Connection test failed: ' . $e->getMessage());
            $this->json(['error' => $this->apiErrorMessage($e)]);

            return;
        }

        $cache = [];
        $available = 0;
        foreach (isset($answer['items']) && is_array($answer['items']) ? $answer['items'] : [] as $item) {
            if (!is_array($item) || !isset($item['code'], $item['name']) || preg_match('/^[a-z0-9_]{1,32}$/', (string) $item['code']) !== 1) {
                continue;
            }
            $cache[] = ['id' => (string) $item['code'], 'name' => (string) $item['name'], 'available' => !empty($item['available'])];
            if (!empty($item['available'])) {
                ++$available;
            }
        }
        $this->saveSettingValue(Extension::KEY_METHODS_CACHE, $cache);

        $this->json([
            'success' => sprintf($this->language->get('text_connected'), $this->modeLabel($mode), $available),
            'methods' => $this->methodList($cache, $coolpay->settings()->methods()),
            'help_methods' => $cache === [] ? $this->language->get('help_methods_empty') : $this->language->get('help_methods'),
        ]);
    }

    /**
     * The CoolPay tab on the admin order page.
     */
    public function order(): string
    {
        if (!isset($this->request->get['order_id']) || !is_file(DIR_EXTENSION . 'coolpay/system/library/vendor/autoload.php')) {
            return '';
        }
        $this->coolpay();
        $this->load->language(self::ROUTE);
        $this->load->model(self::ROUTE);
        $orderId = (int) $this->request->get['order_id'];
        $row = $this->model_extension_coolpay_payment_coolpay->getOrderRow($orderId);
        if ($row === null) {
            return '';
        }

        $data['row'] = $row;
        $data['amount'] = Extension::rupiah((int) $row['amount']);
        $data['session_expires'] = $row['session_expires_at'] ? date('Y-m-d H:i:s', (int) $row['session_expires_at']) : '';
        $data['events'] = $this->model_extension_coolpay_payment_coolpay->getEvents($orderId);

        return $this->load->view(self::ROUTE . '_order', $data);
    }

    public function install(): void
    {
        if (!$this->user->hasPermission('modify', 'extension/payment')) {
            return;
        }
        $this->coolpay();
        $this->load->model(self::ROUTE);
        $this->model_extension_coolpay_payment_coolpay->install();

        // Defaults; the keys are entered on the settings page. OpenCart deletes payment_coolpay_* on uninstall.
        $this->load->model('setting/setting');
        $values = $this->model_setting_setting->getSetting(Extension::CODE);
        $defaults = [
            Extension::KEY_STATUS => 0,
            Extension::KEY_MODE => Settings::MODE_SANDBOX,
            Extension::KEY_METHODS => [],
            Extension::KEY_SESSION_TTL => Settings::DEFAULT_SESSION_TTL,
            Extension::KEY_PREFIX => 'OC-',
            Extension::KEY_DEBUG => 0,
            Extension::KEY_AWAITING_STATUS => $this->model_extension_coolpay_payment_coolpay->awaitingStatusId(),
            Extension::KEY_PAID_STATUS => Extension::DEFAULT_PAID_STATUS,
            Extension::KEY_CANCELLED_STATUS => Extension::DEFAULT_CANCELLED_STATUS,
            Extension::KEY_HOLD_STATUS => Extension::DEFAULT_HOLD_STATUS,
            Extension::KEY_SORT_ORDER => '1',
            Extension::KEY_CRON_TOKEN => bin2hex(random_bytes(20)),
        ];
        $this->model_setting_setting->editSetting(Extension::CODE, $values + $defaults);

        // CoolPay must reach the callback (and the shop's cron the cron URL) also in maintenance mode.
        $this->load->model('setting/startup');
        $this->model_setting_startup->deleteStartupByCode(self::STARTUP_CODE);
        $this->model_setting_startup->addStartup([
            'code' => self::STARTUP_CODE,
            'description' => 'CoolPay: callback and status check stay reachable in maintenance mode',
            'action' => self::STARTUP_ACTION,
            'status' => 1,
            'sort_order' => 0,
        ]);
    }

    public function uninstall(): void
    {
        // The tables and the awaiting status stay: existing orders refer to them. OpenCart removes the settings.
        if (!$this->user->hasPermission('modify', 'extension/payment')) {
            return;
        }
        $this->load->model('setting/startup');
        $this->model_setting_startup->deleteStartupByCode(self::STARTUP_CODE);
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
     * @param array<string, mixed> $data
     */
    private function output(array $data): void
    {
        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');
        $this->response->setOutput($this->load->view(self::ROUTE, $data));
    }

    /**
     * @param array<string, mixed> $json
     */
    private function json(array $json): void
    {
        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput((string) json_encode($json));
    }

    /**
     * Stores one setting of the extension. Unlike ModelSettingSetting::editValue(), which only updates an existing
     * row, this also creates it.
     *
     * @param string|array<mixed> $value
     */
    private function saveSettingValue(string $key, $value): void
    {
        $serialized = is_array($value);
        $stored = $serialized ? (string) json_encode($value) : (string) $value;
        $this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = '" . $this->db->escape(Extension::CODE) . "' AND `key` = '" . $this->db->escape($key) . "'");
        $this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = '" . $this->db->escape(Extension::CODE) . "', `key` = '" . $this->db->escape($key) . "', `value` = '" . $this->db->escape($stored) . "', `serialized` = '" . ($serialized ? 1 : 0) . "'");
    }

    private function typed(string $field): string
    {
        $value = $this->request->post[$field] ?? '';

        return is_string($value) ? trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'), " \t\n\r\0\x0B") : '';
    }

    private function modeLabel(string $mode): string
    {
        return $mode === Settings::MODE_LIVE ? $this->language->get('text_mode_live') : $this->language->get('text_mode_sandbox');
    }

    /**
     * @return array{type: string, text: string}
     */
    private function modeInfo(Settings $settings): array
    {
        if ($settings->isConfigured()) {
            return ['type' => 'info', 'text' => sprintf($this->language->get('text_active_mode'), $this->modeLabel($settings->mode()))];
        }

        return ['type' => 'warning', 'text' => sprintf($this->language->get('text_not_configured'), $this->modeLabel($settings->mode()))];
    }

    /** A warning while the required status check cron has never run, or not for more than an hour. */
    private function cronWarning(): string
    {
        $lastRun = (int) $this->config->get(Extension::KEY_CRON_LAST_RUN);
        if ($lastRun <= 0) {
            return $this->language->get('text_cron_never');
        }
        if (time() - $lastRun > Extension::CRON_STALE_SECONDS) {
            return sprintf($this->language->get('text_cron_stale'), date('Y-m-d H:i:s', $lastRun));
        }

        return '';
    }

    /** The catalog address of this store, as the admin knows it. */
    private function storeUrl(): string
    {
        return defined('HTTP_CATALOG') ? (string) constant('HTTP_CATALOG') : '';
    }

    /**
     * A warning when this store runs at another address than where its first checkout session was made: a staging
     * copy or clone shares the order number prefix and keys of the original, so its order numbers can collide in the
     * same CoolPay account. Only the confirmation button under the warning (storeChecked) records the current address;
     * saving the settings does not.
     */
    private function storeCopyWarning(): string
    {
        $recorded = (string) $this->config->get(Extension::KEY_STORE_URL);
        $current = $this->storeUrl();
        if ($recorded === '' || $current === '' || Extension::sameStoreUrl($recorded, $current)) {
            return '';
        }

        return sprintf($this->language->get('text_store_copy'), $current, $recorded);
    }

    /** The notice left by a verified callback whose merchant code differs from the learnt one. */
    private function merchantCodeWarning(Settings $settings): string
    {
        $notice = json_decode((string) $this->config->get(Extension::KEY_MERCHANT_CODE_NOTICE), true);
        if (!is_array($notice) || !isset($notice['code'], $notice['reference'], $notice['at']) || $settings->merchantCode() === '') {
            return '';
        }

        return sprintf(
            $this->language->get('text_merchant_code_notice'),
            (string) $notice['reference'],
            date('Y-m-d H:i:s', (int) $notice['at']),
            (string) $notice['code'],
            $settings->merchantCode()
        );
    }

    /**
     * The four key fields: always empty in the form, a stored value only shown masked.
     *
     * @return list<array{key: string, id: string, label: string, placeholder: string, help: string}>
     */
    private function keyFields(Settings $settings): array
    {
        $fields = [
            [Extension::KEY_TEST_SECRET_KEY, 'entry_test_secret_key', 'cp_test_sk_...', $settings->secretKeyFor(Settings::MODE_SANDBOX), 'help_test_secret_key'],
            [Extension::KEY_TEST_CALLBACK_SECRET, 'entry_test_callback_secret', 'cp_test_whsec_...', $settings->callbackSecretFor(Settings::MODE_SANDBOX), 'help_callback_secret'],
            [Extension::KEY_LIVE_SECRET_KEY, 'entry_live_secret_key', 'cp_live_sk_...', $settings->secretKeyFor(Settings::MODE_LIVE), 'help_live_secret_key'],
            [Extension::KEY_LIVE_CALLBACK_SECRET, 'entry_live_callback_secret', 'cp_live_whsec_...', $settings->callbackSecretFor(Settings::MODE_LIVE), 'help_callback_secret'],
        ];
        $result = [];
        foreach ($fields as [$key, $label, $placeholder, $stored, $help]) {
            $result[] = [
                'key' => $key,
                'id' => str_replace('_', '-', $key),
                'label' => $this->language->get($label),
                'placeholder' => $placeholder,
                'help' => $stored !== '' ? sprintf($this->language->get('text_saved_key'), Settings::mask($stored)) : $this->language->get($help),
            ];
        }

        return $result;
    }

    /**
     * @param list<array{id: string, name: string, available: bool}> $cache
     * @param list<string>                                            $selected
     *
     * @return list<array{id: string, name: string, checked: bool}>
     */
    private function methodList(array $cache, array $selected): array
    {
        $list = [];
        foreach ($cache as $method) {
            $list[] = [
                'id' => $method['id'],
                'name' => $method['name'] . (empty($method['available']) ? ' (' . $this->language->get('text_not_active') . ')' : ''),
                'checked' => in_array($method['id'], $selected, true),
            ];
        }

        return $list;
    }

    /**
     * A key typed in the field of one mode: null when it fits, else the error to show.
     */
    private function keyFieldError(string $value, string $mode, bool $isCallbackSecret): ?string
    {
        if ($value === '') {
            return null;
        }
        $found = $isCallbackSecret ? Settings::callbackSecretMode($value) : Settings::keyMode($value);
        if ($found === $mode) {
            return null;
        }
        if (!$isCallbackSecret && Settings::callbackSecretMode($value) !== null) {
            return $this->language->get('error_secret_in_key_field');
        }
        if ($isCallbackSecret && Settings::keyMode($value) !== null) {
            return $this->language->get('error_key_in_secret_field');
        }
        $prefix = $mode === Settings::MODE_SANDBOX ? 'error_test_' : 'error_live_';

        return $this->language->get($prefix . ($isCallbackSecret ? 'callback_secret' : 'secret_key'));
    }

    /** Indonesian-first message for a failed API call (never the key, never the raw body). */
    private function apiErrorMessage(CoolPayException $e): string
    {
        if ($e instanceof AuthenticationException) {
            return $this->language->get('error_authentication');
        }
        if ($e instanceof PermissionException) {
            return $e->getErrorCode() === 'live_mode_unavailable' ? $this->language->get('error_live_unavailable') : $this->language->get('error_permission_api');
        }
        if ($e instanceof RateLimitException) {
            return $this->language->get('error_rate_limit');
        }
        if ($e instanceof NetworkException) {
            return $this->language->get('error_network');
        }
        if ($e instanceof ApiErrorException) {
            return sprintf($this->language->get('error_api'), (string) $e->getErrorCode(), (string) $e->getRequestId());
        }

        return $this->language->get('error_unexpected');
    }
}
