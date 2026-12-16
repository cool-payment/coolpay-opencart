<?php
// CoolPay for OpenCart: admin strings (English).
// Heading
$_['heading_title']                 = 'CoolPay';

// Text
$_['text_extension']                = 'Extensions';
$_['text_edit']                     = 'CoolPay settings';
$_['text_coolpay']                  = '<a href="https://coolpay.id" target="_blank" rel="noopener"><img src="../extension/coolpay/catalog/view/image/coolpay.png" alt="CoolPay" title="CoolPay" style="height: 25px;"/></a>';
$_['text_success']                  = 'Settings saved.';
$_['text_mode_sandbox']             = 'Test mode (sandbox)';
$_['text_mode_live']                = 'Live';
$_['text_active_mode']              = 'Active mode: %s. Callbacks of the other mode are answered but never change an order.';
$_['text_not_configured']           = 'Enter the secret key and the callback secret of the active mode (%s) from the CoolPay Dashboard, Integration menu, to show CoolPay at checkout.';
$_['text_saved_key']                = 'Saved: %s. Leave empty to keep it.';
$_['text_connected']                = 'Connected to CoolPay. Mode: %s. Active payment methods: %d.';
$_['text_not_active']               = 'not active in your account';
$_['text_awaiting_status']          = 'Awaiting CoolPay payment';
$_['text_keys']                     = 'Keys';
$_['text_payment']                  = 'Payment';
$_['text_order_statuses']           = 'Order statuses';
$_['text_urls']                     = 'Addresses for the CoolPay Dashboard';
$_['text_order_panel']              = 'CoolPay payment';
$_['text_merchant_ref']             = 'Merchant ref';
$_['text_amount']                   = 'Amount';
$_['text_paid_reference']           = 'Payment reference';
$_['text_held_payment']             = 'Held payment';
$_['text_session']                  = 'Checkout session';
$_['text_until']                    = 'until';
$_['text_events']                   = 'Payment events';
$_['text_none']                     = '-';

// Entry
$_['entry_status']                  = 'Status';
$_['entry_mode']                    = 'Mode';
$_['entry_test_secret_key']         = 'Sandbox secret key';
$_['entry_test_callback_secret']    = 'Sandbox callback secret';
$_['entry_live_secret_key']         = 'Live secret key';
$_['entry_live_callback_secret']    = 'Live callback secret';
$_['entry_merchant_code']           = 'Merchant code';
$_['entry_methods']                 = 'Payment methods';
$_['entry_session_ttl']             = 'Payment time limit (seconds)';
$_['entry_prefix']                  = 'Order number prefix';
$_['entry_awaiting_status']         = 'Awaiting payment';
$_['entry_paid_status']             = 'Paid';
$_['entry_cancelled_status']        = 'Cancelled (failed or expired payment)';
$_['entry_hold_status']             = 'Held for review (amount does not match)';
$_['entry_debug']                   = 'Debug log';
$_['entry_sort_order']              = 'Sort order';
$_['entry_callback_url']            = 'Callback URL';
$_['entry_cron_url']                = 'Status check URL (cron)';
$_['entry_time']                    = 'Time';
$_['entry_reference']               = 'Reference';
$_['entry_event_status']            = 'Status';
$_['entry_source']                  = 'Source';
$_['entry_result']                  = 'Result';

// Help
$_['help_mode']                     = 'The shop takes payments in this mode only. Both modes use the same callback URL; callbacks of the other mode are answered and ignored.';
$_['help_test_secret_key']          = 'From the CoolPay Dashboard, Integration menu, Sandbox. Keep it secret.';
$_['help_live_secret_key']          = 'From the CoolPay Dashboard, Integration menu, Live. Can stay empty until your account is live.';
$_['help_callback_secret']          = 'Used to check that payment callbacks really come from CoolPay.';
$_['help_merchant_code']            = 'Optional, for example MRC-1234567. Callbacks for another merchant code are ignored. Filled in automatically by the first valid callback.';
$_['help_methods_empty']            = 'Press "Test connection" to load the methods of your account. Without a choice, every active method is offered.';
$_['help_methods']                  = 'Leave all unticked to offer every method that is active in your account.';
$_['help_session_ttl']              = 'How long the customer can pay. Default %d (24 hours), minimum %d (1 hour).';
$_['help_prefix']                   = 'Sent to CoolPay before the order ID, for example OC-12. Use a different prefix for each shop on the same CoolPay account.';
$_['help_statuses']                 = 'CoolPay moves an order to these statuses. The awaiting status was created when the extension was installed.';
$_['help_debug']                    = 'Writes every CoolPay step to system/storage/logs/coolpay.log. Keys and secrets are always hidden. Errors are always written.';
$_['help_callback_url']             = 'Enter this URL in the CoolPay Dashboard, Integration menu, Callback URL. CoolPay sends payment results there.';
$_['help_cron_url']                 = 'Optional. If your server firewall blocks callbacks, call this URL every 5 minutes from a cron job. It checks orders from the last 48 hours that still await payment.';

// Button
$_['button_test']                   = 'Test connection';

// Error
$_['error_permission']              = 'Warning: You do not have permission to modify CoolPay!';
$_['error_warning']                 = 'Please check the form for errors.';
$_['error_test_secret_key']         = 'The sandbox secret key must start with cp_test_sk_.';
$_['error_test_callback_secret']    = 'The sandbox callback secret must start with cp_test_whsec_.';
$_['error_live_secret_key']         = 'The live secret key must start with cp_live_sk_.';
$_['error_live_callback_secret']    = 'The live callback secret must start with cp_live_whsec_.';
$_['error_secret_in_key_field']     = 'A callback secret (cp_..._whsec_) was entered in a secret key field. Enter it in the callback secret field.';
$_['error_key_in_secret_field']     = 'A secret key (cp_..._sk_) was entered in a callback secret field. Enter it in the secret key field.';
$_['error_mode_keys']               = 'Enter the secret key and the callback secret of %s before you switch to it.';
$_['error_merchant_code']           = 'The merchant code looks wrong. Copy it from the CoolPay Dashboard, for example MRC-1234567.';
$_['error_session_ttl']             = 'The payment time limit must be %d to %d seconds.';
$_['error_prefix']                  = 'The order number prefix may only use letters, digits, "-" and "_", at most 20 characters.';
$_['error_status_id']               = 'Choose an order status.';
$_['error_test_key']                = 'Enter a valid secret key of %s first.';
$_['error_authentication']          = 'CoolPay refused the secret key. Check the key in the CoolPay Dashboard, Integration menu.';
$_['error_live_unavailable']        = 'Live mode is not open for your account yet. Use the sandbox key (cp_test_sk_) for now.';
$_['error_permission_api']          = 'CoolPay refused the request. If you use an IP allowlist, add this server IP in the CoolPay Dashboard, Security settings.';
$_['error_rate_limit']              = 'Too many requests to CoolPay. Wait a moment and try again.';
$_['error_network']                 = 'This server cannot reach CoolPay. Check the internet connection or firewall of the server.';
$_['error_api']                     = 'CoolPay answered with an error (%s). Try again, or contact CoolPay support with request ID %s.';
$_['error_unexpected']              = 'Unexpected answer from CoolPay. Try again in a moment.';
$_['error_library']                 = 'The CoolPay library is missing from the extension folder. Install the extension from the official coolpay.ocmod.zip file.';
