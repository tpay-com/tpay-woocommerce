# Upgrade guide: Tpay Payment Gateway for WooCommerce 1.16.2 → 2.0.0

[English](#english) · [Polski](#polski)

## English

### Summary

- Version 2.0.0 is a new major release because it contains the backward-incompatible changes listed below. Read the whole guide before you upgrade.
- A new setting, `Merchant ID`, has to be filled in after the upgrade. Without it every BLIK One-Click (BLIK alias) notification from Tpay is rejected, and a warning is shown in the WordPress admin panel until the value is saved. **Breaking for shops that use BLIK One-Click.**
- A payment notification marks an order as paid only when the paid amount equals the order total exactly, the notification reports no error and the currency is PLN. An order that is already paid or refunded is no longer changed by a repeated notification. **Breaking for shops that relied on over- or underpayments being accepted, or that take orders in a currency other than PLN.**
- The plugin ships with `tpay-com/tpay-openapi-php` `3.0.0` (previously `2.6.0`), a new major version of the SDK. The libraries used by the SDK are shipped under the `Tpay\Vendor\` namespace prefix. **Breaking for custom code that uses plugin internals removed in this release** (see the developer steps).
- The `Security code` and `Secret` values are no longer shown in the settings forms and are returned as `********` by the WooCommerce REST API. **Breaking for scripts that read these values over REST.**
- The BLIK level 0 "thank you" page now polls the payment status from the browser. The AJAX responses and two PHP methods of `Tpay\TpayBlik` changed. **Breaking for custom JavaScript or PHP that calls them.**
- The order meta `md5_checksum` is no longer written and is removed from existing Tpay orders by a one-time routine. An optional `wp-config.php` constant, `TPAY_JWS_ROOT_CA_FILE`, was added. The supported PHP versions did not change.

### Requirements

| Component | 1.16.2 | 2.0.0 |
| --- | --- | --- |
| PHP | `>=7.1` | `>=7.1` (unchanged) |
| PHP extension | `ext-json` | `ext-json` (unchanged) |
| `tpay-com/tpay-openapi-php` | `^2.6.0` (shipped: `2.6.0`) | `^3.0` (shipped: `3.0.0`) |
| `psr/http-message` | not required | `~1.0.1` |
| `phpseclib/phpseclib` (bundled, prefixed) | `3.0.52` | `3.0.59` |
| Shop currency | Polish Zloty (PLN) | Polish Zloty (PLN), now enforced when a notification is processed |
| Database | MySQL / MariaDB | MySQL / MariaDB with named locks (`GET_LOCK`, `RELEASE_LOCK`) available to the WordPress database user |

The plugin always sends its HTTP requests with the cURL client shipped with the SDK, so the PHP `curl` extension must be enabled.

The requirements listed in `README.md` (WordPress, WooCommerce above 6.x.x, an active Tpay account with Open API access) did not change.

### Before you start

1. Make a full backup of the WordPress database.
2. Make a backup of the plugin folder in `wp-content/plugins/`.
3. Look up your **Merchant ID**. It is your login to the Tpay Merchant Panel and it is a number.
4. Keep your `Security code`, `Client ID` and `Secret` at hand. After the upgrade the settings forms no longer display the stored `Security code` and `Secret`, so you cannot read them back from WordPress. The field descriptions tell you where to find them: `Security code` in the Merchant's Panel under Settings -> Notifications, `Client ID` and `Secret` under Integration -> API -> Open Api Keys.
5. If some payment methods have `Use global values` turned off and use credentials of another Tpay account, also look up the Merchant ID of that account.
6. Check the currency of your shop. Notifications for orders in a currency other than PLN are rejected after the upgrade.
7. Plan the upgrade for a time with little traffic and, if you can, turn on a maintenance mode so that no payment is started on the old version and finished on the new one.
8. If you install the plugin with Composer (package `tpay/woocommerce`), change the version constraint explicitly to `^2.0`. A constraint such as `^1.16` or `~1.16.2` never installs 2.0.0, because it is a new major version.

### Upgrade steps for shop owners and administrators

1. Download the release ZIP of version 2.0.0 from `https://github.com/tpay-com/tpay-woocommerce/releases/latest`. Use the release ZIP, not a source code archive: the plugin stops with the message "Please download release version of module" when the `vendor/` folder is missing.
2. In the WordPress admin panel open Plugins → Add New → Upload Plugin and upload the ZIP.
3. Confirm that WordPress should replace the installed version with the uploaded one.
4. If you see the message "Payment Gateway is already installed. Remove it before uploading a new version.", the ZIP was unpacked into a folder with a different name than the installed plugin. Deactivate and delete the installed Tpay plugin, then upload the ZIP again. The plugin does not register an uninstall routine, so its settings stay in the database.
5. Make sure the plugin "Tpay Payment Gateway" is active.
6. Open WooCommerce → `Tpay settings` (`wp-admin/admin.php?page=tpay-settings`).
7. Enter your Merchant Panel login in the new `Merchant ID` field. Only a positive integer is accepted. If you enter anything else, the message "Tpay: Merchant ID must be a positive integer. The previous value has been kept." is shown and the previous value stays.
8. Leave the `Security code` and `Secret` fields empty unless you want to change them. They are now rendered empty with the placeholder `********` when a value is stored; an empty field keeps the stored value.
9. Save the settings.
10. Check that the admin warning "Tpay: the Merchant ID (your login to the Tpay Merchant Panel) is not set. …" is gone. It is shown to users who can open the Tpay settings page until a valid global `Merchant ID` is saved.
11. For every payment method that has `Use global values` turned off, open WooCommerce → Settings → Payments, open the method and fill in its own `Merchant ID` field. If you leave it empty, the global `Merchant ID` is used for that method.
12. If you use the card form in the checkout (Tpay Credit Card SF), open that method and save it once. The RSA key field now accepts only the Base64 key from the Merchant Panel. A key pasted in PEM form (with the `-----BEGIN PUBLIC KEY-----` / `-----END PUBLIC KEY-----` lines) or as bare Base64 is converted to that form on save. An invalid value is rejected with the message "Tpay: invalid RSA key format (only the Base64 key from the Merchant Panel is allowed). The previous value has been kept."
13. Open any page of the admin panel once more. On admin requests the plugin runs two one-time clean-ups: it removes the `md5_checksum` meta from existing Tpay orders (in batches, on consecutive admin requests for a large shop) and removes the access-token cache of the previous version.
14. Do **not** add `TPAY_JWS_ROOT_CA_FILE` to `wp-config.php` in a production or sandbox shop. By default the plugin downloads the Tpay CA from Tpay and caches it for 2 hours, and no configuration is needed. See the developer steps for the cases where the constant is useful.
15. Turn the maintenance mode off and go through the checklist in "Verify the upgrade".

What changes in daily operation:

- An order is completed only when the amount paid (`tr_paid`) and the transaction amount (`tr_amount`) both equal the order total exactly and the notification has `tr_error` equal to `none`. A notification with any other amount is rejected and the order is left unchanged. Review such payments in the Tpay Merchant Panel.
- When Tpay confirms a payment for an order that is already paid or refunded, the order status does not change. The order gets one note: "Tpay: payment confirmation … received for an order that is already paid or refunded (status: …). The order status was not changed - please verify the payment manually."
- On the BLIK level 0 "thank you" page the payer can enter at most 3 further BLIK codes after the one from the checkout. The limit is stored in the order, so reloading the page or clearing the browser storage does not reset it. After the limit the payer can only choose the bank transfer.
- Switching a BLIK order to a bank transfer on the "thank you" page works only for an unpaid BLIK level 0 order and only when the Tpay bank transfer method is enabled.
- The "thank you" page no longer loads an icon stylesheet from `cdn.jsdelivr.net`.

### Upgrade steps for developers and integrators

1. **Update the plugin code in your deployment.** If you build the plugin from source, require `tpay-com/tpay-openapi-php` `^3.0` and `psr/http-message` `~1.0.1`. The previous constraint `^2.6.0` does not allow the new major version of the SDK, so change it explicitly (`composer require tpay-com/tpay-openapi-php:^3.0`). Build the prefixed dependencies the same way the release workflow does (`php-scoper` with `.dev-tools/scoper.inc.php`). The release ZIP already contains `vendor/` and `vendor_prefixed/`.

2. **SDK 3.0 and the scoped vendor.**
   - What changed: the SDK classes stay in the `Tpay\OpenApi\` namespace, but every `Psr\…` reference inside the SDK is rewritten to `Tpay\Vendor\Psr\…`, and the `psr`, `phpseclib` and `paragonie` packages are shipped only in `vendor_prefixed/`. The plugin builds every SDK object that sends HTTP requests or verifies notifications in `Tpay\Helpers\SdkFactory`, always with `Tpay\OpenApi\Http\Transport::curl()`.
   - Who is affected: code that creates `Tpay\OpenApi\Api\TpayApi` itself, or that passes its own PSR objects to the bundled SDK.
   - Before:
     ```php
     $api = new \Tpay\OpenApi\Api\TpayApi($cache, $clientId, $clientSecret, $isProd, null, buildInfo());
     ```
   - After:
     ```php
     $api = \Tpay\Helpers\SdkFactory::api(new \Tpay\Helpers\Cache(), $clientId, $clientSecret, $isProd, buildInfo());
     ```
   - What to do: obtain API objects from `SdkFactory::api()` or, with the configured credentials, from `(new \Tpay\Api\Client())->connect()` or a gateway's `tpay_api()`. Both return `false` when the Tpay API is unavailable.

3. **Access-token handling.**
   - What changed: the plugin no longer keeps its own copy of the OAuth token. The SDK caches the token per set of credentials. `Tpay\Api\Client::TOKEN_CACHE_KEY`, `Tpay\Api\Client::INVALID_AUTH`, the static property `Tpay\Api\Client::$api` and the static property `Tpay\TpayGateways::$tpayConnection` were removed. Connections are created by `Tpay\Helpers\ApiConnection::connect()`, one per set of credentials. A failed authorization is remembered for `ApiConnection::AUTH_FAILED_TTL` (60) seconds.
   - Who is affected: code that reads or deletes the `tpay_token` transient or uses the removed constants and properties.
   - Before:
     ```php
     $token = (new \Tpay\Helpers\Cache())->get(\Tpay\Api\Client::TOKEN_CACHE_KEY);
     ```
   - After:
     ```php
     $api = (new \Tpay\Api\Client())->connect();
     if (false !== $api) {
         // use $api; the token is managed by the SDK
     }
     ```
   - What to do: remove every use of the removed members. Do not pass a token to the SDK yourself.

4. **`Tpay\Helpers\Cache::get()` returns `null` for a missing entry.**
   - Before: `false` (the return value of `get_transient()`).
   - After: `null`.
   - What to do: replace checks such as `false === $cache->get($key)` with `null === $cache->get($key)`.

5. **Notification endpoint (`?wc-api=…`).**
   - What changed: every response is sent as `Content-Type: text/plain; charset=UTF-8` with `X-Content-Type-Options: nosniff`, a restrictive `Content-Security-Policy` and `Cache-Control: no-store`. A rejected notification is answered with HTTP `400` and the body `FALSE`. Previously the body was `False - ` followed by the exception message. The reason is written only to the WooCommerce log (source `tpay`).
   - What changed in PHP: `Tpay\Ipn\UpdateOrderStatus::handle()` throws `Tpay\OpenApi\Utilities\TpayException` for a currency or amount mismatch (previously `RuntimeException`), and `completeOrder()` no longer sends the response or calls `exit()`; the response is sent by `Tpay\TpayGateways::gateway_ipn()`.
   - Who is affected: monitoring or proxies that parse the response body, and code that calls or extends `UpdateOrderStatus`.
   - What to do: rely on the HTTP status and on `TRUE` / `FALSE` only, and read the reason from the log.

6. **Exact amount and currency verification.**
   - What changed: the decision is made by `Tpay\Ipn\PaymentVerifier`. Amounts are compared as integer minor units. For `tr_status` `TRUE` the notification must have `tr_error` equal to `none` and `tr_paid` equal to the order total; `tr_amount` must equal the order total for every status. The currency of the order must be PLN; a missing or empty `tr_currency` is treated as PLN. Previously only `tr_amount` was compared and a missing `tr_currency` was accepted for any order currency.
   - What changed for repeated notifications: notifications for one order are processed one at a time (a MySQL named lock, waiting up to `UpdateOrderStatus::LOCK_TIMEOUT` = 10 seconds). An order for which `UpdateOrderStatus::isSettled()` is true is not changed by a `TRUE` notification. If the order status is not one of the statuses accepted by `WC_Order::payment_complete()` (filter `woocommerce_valid_order_statuses_for_payment_complete`), the notification is rejected instead of the status being forced. Notifications and the BLIK level 0 actions on the "thank you" page (new code, switch to bank transfer) share this lock. A `TRUE` notification of a BLIK transaction that was replaced by a bank transfer completes the order with the BLIK transaction id and payment method. A `CHARGEBACK` notification changes the status to refunded only for the transaction that paid the order; for another transaction (e.g. a refunded duplicate payment) an order note is added and the status is not changed.
   - Who is affected: integrations that change the order total after the Tpay transaction was created, and shops with custom order statuses.
   - What to do: make sure the order total at notification time equals the amount sent to Tpay. If you use custom statuses for unpaid orders, add them with the WooCommerce filter `woocommerce_valid_order_statuses_for_payment_complete`.

7. **Merchant ID.**
   - What changed: the settings key `global_merchant_id` in the option `tpay_settings_option_name`, and the key `merchant_id` in each gateway option `woocommerce_<gateway id>_settings`, hold the Merchant ID. `Tpay\Helpers\ConfigProvider::get_config()` returns it as `merchant_id`, and `Tpay\Ipn\IpnContext` passes it to `JWSVerifiedPaymentNotification`. BLIK alias notifications are processed only when the merchant id signed in the notification equals the configured one.
   - What changed for aliases: `Tpay\Ipn\UpdateBlikAlias` accepts only an alias in the plugin's format `<random>_<WordPress user id>` of an existing user, and an unregister notification removes the alias only when it equals the alias currently saved for that user.
   - What to do when you provision shops automatically: write the value together with the other settings, for example with WP-CLI:
     ```bash
     wp option patch update tpay_settings_option_name global_merchant_id 12345
     ```
     Replace `12345` with the real Merchant ID.

8. **Gateway secrets in the REST API and on every settings write.**
   - What changed: `GET /wp-json/wc/v3/payment_gateways/<id>` returns `********` as the value of `security_code` and `api_key_password` for Tpay gateways (an empty string when nothing is stored). The same applies to `/wc/v4/settings/payment-gateways/<id>`, to `GET /wp-json/wc-admin/options` (the Tpay gateway options and the global `tpay_settings_option_name`, where the fields are `global_security_code` and `global_api_key_password`) and to the Blueprint export (`/wc-admin/blueprint/export`). On every write of a Tpay gateway option or of `tpay_settings_option_name` (`pre_update_option`: REST, Blueprint import, WP-CLI, `update_option()`), an empty value or `********` in these secret fields keeps the stored secret, an invalid `merchant_id` / `global_merchant_id` keeps the previous one and an invalid `sf_rsa` keeps the previous key.
   - Who is affected: scripts that read the secrets over REST, and scripts that clear a secret by sending an empty value.
   - Before (response fragment):
     ```json
     {"settings": {"security_code": {"value": "the-real-security-code"}}}
     ```
   - After:
     ```json
     {"settings": {"security_code": {"value": "********"}}}
     ```
   - What to do: keep the secrets in your own secret store. To change a secret, send the new value; to leave it unchanged, send `********`, an empty value, or omit the field.

9. **The `md5_checksum` order meta is gone.**
   - What changed: no gateway writes the order meta `md5_checksum` any more. `Tpay\Helpers\LegacyOrderMetaCleanup` deletes it once from existing orders that also have the Tpay `crc` meta, in classic order storage and in HPOS, and then sets the option `tpay_md5_checksum_meta_removed` to `yes`.
   - Who is affected: reports, exports or custom code that read `md5_checksum`.
   - What to do: stop reading it. Use the `crc` meta and the order's transaction id (`WC_Order::get_transaction_id()`) to match an order with a Tpay transaction.

10. **BLIK level 0: AJAX actions and PHP methods.**
    - What changed in PHP: `Tpay\TpayBlik::payBlikTransaction($transactionId, $blikCode, $transactionCounter)` was removed. `Tpay\TpayBlik::checkTransactionStatus(string $transactionId): array` now reads the transaction once and returns at once; it no longer waits for the payer. New methods: `blikZeroStatus(WC_Order $order): array` and `repayBlikZero(WC_Order $order, string $blikCode): array`. The rules live in `Tpay\Helpers\BlikZeroPolicy` (`MAX_REPAY_ATTEMPTS` = 3, `STATUS_WINDOW` = 300 seconds).
    - What changed in AJAX:

      | Action | 1.16.2 response | 2.0.0 response |
      | --- | --- | --- |
      | `tpay_blik0_transaction_status` | `{"status": …}` after waiting on the server | `{"status": "correct" \| "pending" \| "error", "attemptsLeft": n}` returned at once |
      | `tpay_blik0_repay` | `{"result": …}` after waiting on the server | `{"result": "pending" \| "error" \| "busy" \| "limit" \| "not_allowed", "attemptsLeft": n}` with HTTP `200`, `409` (`not_allowed`) or `429` (`busy`, `limit`) |
      | `tpay_pay_by_transfer` | `{"status": …, "payment_url": …}` | the same fields; HTTP `409` when the order may not be switched, `429` when another request for the order is in progress |

      The `transactionCounter` request parameter is ignored. The request parameters `orderId`, `orderKey` and `nonce` did not change.
    - Before:
      ```php
      $result = (new \Tpay\TpayBlik())->payBlikTransaction($order->get_transaction_id(), $blikCode, $counter);
      ```
    - After:
      ```php
      $result = (new \Tpay\TpayBlik())->repayBlikZero($order, $blikCode);
      // $result['result'] is 'pending' when the code was accepted for processing;
      // read the final state later with blikZeroStatus($order)
      ```
    - What to do: when a status is `pending`, ask again after a few seconds, as `_dev/js/thank-you.js` does (every 3 seconds, at most 30 times).

11. **Templates, JavaScript and CSS.** The plugin includes its templates directly from `views/html/` and its built assets from `views/assets/`; this guide found no theme-override mechanism for them. If you keep patched copies of plugin files or replace its scripts, re-apply your changes:
    - `views/html/sf.php`: the RSA key is printed with `esc_attr()` in the `data-pubkey` attribute. No other file in `views/html/` changed.
    - `views/assets/thank-you.min.js` (source `_dev/js/thank-you.js`): rewritten to poll the status. It no longer uses the `tpay_transaction_counter` entry in `localStorage`. It still uses the same CSS selectors of `views/html/thank-you-blik0.php` and the same `tpayThankYou` object (`url`, `nonce`, `orderId`, `orderKey`).
    - `views/assets/thank-you.css` and `thank-you-rtl.css`: the `@import` of the Tabler icons web font from `cdn.jsdelivr.net` was removed. If your own markup on that page used Tabler icon classes, load the font yourself.
    - `views/assets/admin.min.js` (source `_dev/js/admin.ts`): the global value shown next to a gateway field is inserted as text, not as HTML.
    - `Tpay\TpayGateways::getCartTotal()` on the `order-pay` page returns the order total only when the request carries the valid order `key` of an order that still needs payment and belongs to the current user or to a guest. Otherwise it returns `0`.

12. **Optional: your own root CA for notification signatures.** Notifications are signed (JWS) and the signing certificate must be issued by the Tpay CA, which the plugin downloads from Tpay. Only for a test environment with its own certificates, or to pin the Tpay CA to a local file, define in `wp-config.php`:
    ```php
    define('TPAY_JWS_ROOT_CA_FILE', '/path/outside/the/web/root/tpay-jws-root.pem');
    ```
    - The file replaces the downloaded Tpay CA for both environments.
    - It must be a readable local PEM file (no URL) of at most 65536 bytes.
    - If the constant is set but the file cannot be used, every notification is rejected; the plugin does not fall back to the downloaded CA.
    - There is no settings field, option, filter or request parameter for it. Remove the constant to return to the default.

### Verify the upgrade

- [ ] The plugins list shows "Tpay Payment Gateway" as active and no PHP error is logged when the admin panel and the checkout are opened.
- [ ] WooCommerce → `Tpay settings` shows a saved `Merchant ID`, and the Merchant ID warning is no longer displayed in the admin panel.
- [ ] The `Security code` and `Secret` fields are empty with the placeholder `********`, and saving the form without touching them does not break payments.
- [ ] A test payment by bank transfer ends with the order in the status configured for paid orders, and the order has the note with the CRC number. A notification that Tpay marks as test mode (`test_mode` = `1`) only adds the order note "Odebrano potwierdzenie płatności Tpay w trybie testowym - środki nie zostały pobrane od klienta" and does not complete the order; this did not change in 2.0.0.
- [ ] A test BLIK payment with the code entered in the shop (BLIK level 0) shows the waiting screen and then the confirmation on the "thank you" page.
- [ ] A wrong BLIK code on the "thank you" page shows the error and lets the payer enter a new code; after 3 further codes only the bank transfer is offered.
- [ ] If you use BLIK One-Click: a logged-in customer pays with BLIK and saves the alias, and the next payment can use it.
- [ ] If you use card payments in the checkout: the card form is displayed and a test card payment succeeds.
- [ ] A refund made from the WooCommerce order screen is accepted by Tpay.
- [ ] WooCommerce → Status → Logs, source `tpay`, contains no line starting with `IPN error:` or `Odrzucono powiadomienie Tpay` for your test payments.
- [ ] `GET /wp-json/wc/v3/payment_gateways/tpayblik` (with your REST keys) returns `********` for `security_code` and `api_key_password`.

### Rollback

1. Turn on the maintenance mode.
2. Deactivate and delete the plugin in version 2.0.0 in the WordPress admin panel.
3. Restore the plugin folder from your backup, or install the 1.16.2 release ZIP. If you install the plugin with Composer, set the constraint back to `1.16.2` (for example `composer require tpay/woocommerce:1.16.2`).
4. Activate the plugin.
5. Open WooCommerce → `Tpay settings` and check `Security code`, `Client ID` and `Secret`. If you changed them after the upgrade, they keep the new values.
6. Restore the database backup only if you need the state from before the upgrade. Orders placed after the backup would be lost, so prefer keeping the current database.

What stays in the database after a rollback, and is harmless for 1.16.2: the `global_merchant_id` and `merchant_id` settings, the options `tpay_md5_checksum_meta_removed` and `tpay_token_transient_removed`, and the order meta `_tpay_paid_tr_id`, `_tpay_ignored_tr_id`, `_tpay_paid_crc`, `_tpay_ignored_chargeback_tr_id`, `_tpay_previous_crc`, `_tpay_previous_transactions`, `_tpay_blik0_repay_count`, `_tpay_blik0_last_pay_at` and `_tpay_blik0_last_pay_failed`. The removed `md5_checksum` meta is not restored; version 1.16.2 only wrote it and never read it.

### Troubleshooting

| Symptom | Cause | Fix |
| --- | --- | --- |
| The admin panel shows "Tpay: the Merchant ID (your login to the Tpay Merchant Panel) is not set. …" | The global `Merchant ID` is empty or invalid. | Enter the Merchant ID in WooCommerce → `Tpay settings` and save. |
| BLIK One-Click aliases are not saved, or saved aliases are not removed. | The `Merchant ID` is missing or differs from the account that sends the notification. For a method with `Use global values` off, its own `Merchant ID` is used first. | Enter the correct Merchant ID globally and, where needed, in the payment method. |
| "Tpay: Merchant ID must be a positive integer. The previous value has been kept." | The value contains something other than digits. | Enter only the number. |
| An order stays unpaid although the customer paid; the log has `Odrzucono powiadomienie Tpay (amount_mismatch)` or `(tr_amount_mismatch)`. | The amount paid or the transaction amount differs from the order total, for example because the order was edited after the payment was started. | Verify the payment in the Tpay Merchant Panel and settle the order manually. Do not change the order total after the payment was started. |
| The log has `Odrzucono powiadomienie Tpay (currency_mismatch)`. | The order currency is not PLN, or the notification currency differs from it. | Set the shop currency to PLN for Tpay payments. |
| The log has `Odrzucono powiadomienie Tpay (payment_complete_refused)`. | The order is in a status from which WooCommerce does not allow completing a payment. | Add the status with the filter `woocommerce_valid_order_statuses_for_payment_complete`, or settle the order manually. |
| The log has `Odrzucono powiadomienie Tpay (locked)`. | Another notification for the same order was still being processed after 10 seconds, or the database user cannot use `GET_LOCK`. | A rejected notification does not change the order. Check a single occurrence in the Tpay Merchant Panel. If it happens for every notification, check that the database supports named locks. |
| An order note says a payment confirmation was received for an order that is already paid or refunded. | Tpay sent a `TRUE` notification for an order that was settled earlier. | Check in the Merchant Panel whether the customer paid twice and refund if needed. |
| An order note says a refund (chargeback) was received for a transaction that did not pay the order. | A second payment of the order (e.g. BLIK and then a bank transfer) was refunded. | No action is needed when the refunded transaction is the duplicate one. The order keeps its status. |
| Every notification is rejected and the log mentions `TPAY_JWS_ROOT_CA_FILE`. | The constant is defined, but the file is missing, unreadable, not a local path or not a PEM certificate. | Fix the path and permissions, or remove the constant from `wp-config.php`. |
| The settings page shows "Tpay: Authorization error, wrong credentials." and the same error persists for about a minute after a correction. | The `Client ID` or `Secret` is wrong; a failed authorization is remembered for 60 seconds. | Correct the credentials, wait a minute and reload the page. |
| "Tpay: invalid RSA key format (only the Base64 key from the Merchant Panel is allowed). The previous value has been kept." | The RSA key field contains characters outside Base64, or a PEM block that is not a public key. | Paste the key exactly as shown in the Merchant Panel. |
| A REST client now stores or shows `********` as the security code. | The REST API masks the secrets. | Read the secrets from your own secret store. Sending `********` back does not overwrite the stored value. |
| On the BLIK "thank you" page the code field disappears and only the bank transfer is offered. | The payer used the 3 additional BLIK codes allowed for the order. | The payer can pay by bank transfer or place a new order. |
| "Payment Gateway is already installed. Remove it before uploading a new version." | The uploaded ZIP was unpacked into a different folder than the installed plugin. | Delete the installed plugin (the settings stay) and upload the ZIP again. |
| "Please download release version of module from: …" | The plugin was installed from a source archive without `vendor/`. | Install the release ZIP. |

## Polski

### Podsumowanie

- Wersja 2.0.0 jest nowym wydaniem głównym (major), ponieważ zawiera opisane niżej zmiany łamiące zgodność wsteczną. Przed aktualizacją przeczytaj cały przewodnik.
- Po aktualizacji trzeba uzupełnić nowe ustawienie `ID sprzedawcy (Merchant ID)`. Bez niego każde powiadomienie BLIK One-Click (alias BLIK) z Tpay jest odrzucane, a w panelu WordPress widać ostrzeżenie do czasu zapisania wartości. **Zmiana łamiąca zgodność dla sklepów korzystających z BLIK One-Click.**
- Powiadomienie o płatności oznacza zamówienie jako opłacone tylko wtedy, gdy wpłacona kwota jest dokładnie równa wartości zamówienia, powiadomienie nie zgłasza błędu, a walutą jest PLN. Zamówienie już opłacone lub zwrócone nie jest zmieniane przez powtórne powiadomienie. **Zmiana łamiąca zgodność dla sklepów, które polegały na przyjmowaniu nadpłat i niedopłat albo przyjmują zamówienia w walucie innej niż PLN.**
- Wtyczka jest dostarczana z `tpay-com/tpay-openapi-php` `3.0.0` (wcześniej `2.6.0`), czyli z nową wersją główną SDK. Biblioteki używane przez SDK mają prefiks przestrzeni nazw `Tpay\Vendor\`. **Zmiana łamiąca zgodność dla własnego kodu, który korzysta z usuniętych w tym wydaniu elementów wewnętrznych wtyczki** (zobacz kroki dla programistów).
- Wartości pól `Kod bezpieczeństwa` i `Secret` nie są już pokazywane w formularzach ustawień, a REST API WooCommerce zwraca w ich miejscu `********`. **Zmiana łamiąca zgodność dla skryptów, które odczytują te wartości przez REST.**
- Strona podziękowania BLIK level 0 odpytuje teraz o status płatności z przeglądarki. Zmieniły się odpowiedzi AJAX i dwie metody PHP klasy `Tpay\TpayBlik`. **Zmiana łamiąca zgodność dla własnego JavaScriptu lub PHP, który je wywołuje.**
- Meta zamówienia `md5_checksum` nie jest już zapisywana, a z istniejących zamówień Tpay usuwa ją jednorazowa procedura. Doszła opcjonalna stała `TPAY_JWS_ROOT_CA_FILE` w `wp-config.php`. Obsługiwane wersje PHP się nie zmieniły.

### Wymagania

| Składnik | 1.16.2 | 2.0.0 |
| --- | --- | --- |
| PHP | `>=7.1` | `>=7.1` (bez zmian) |
| Rozszerzenie PHP | `ext-json` | `ext-json` (bez zmian) |
| `tpay-com/tpay-openapi-php` | `^2.6.0` (w paczce: `2.6.0`) | `^3.0` (w paczce: `3.0.0`) |
| `psr/http-message` | niewymagane | `~1.0.1` |
| `phpseclib/phpseclib` (w paczce, z prefiksem) | `3.0.52` | `3.0.59` |
| Waluta sklepu | złoty polski (PLN) | złoty polski (PLN), teraz sprawdzana przy obsłudze powiadomienia |
| Baza danych | MySQL / MariaDB | MySQL / MariaDB z blokadami nazwanymi (`GET_LOCK`, `RELEASE_LOCK`) dostępnymi dla użytkownika bazy WordPress |

Wtyczka zawsze wysyła żądania HTTP klientem cURL dostarczanym z SDK, więc rozszerzenie PHP `curl` musi być włączone.

Wymagania opisane w `README.md` (WordPress, WooCommerce powyżej 6.x.x, aktywne konto Tpay z dostępem do Open API) się nie zmieniły.

### Zanim zaczniesz

1. Wykonaj pełną kopię bazy danych WordPress.
2. Wykonaj kopię katalogu wtyczki z `wp-content/plugins/`.
3. Ustal swoje **ID sprzedawcy (Merchant ID)**. To Twój login do Panelu Akceptanta Tpay; jest liczbą.
4. Przygotuj `Kod bezpieczeństwa`, `Client ID` i `Secret`. Po aktualizacji formularze ustawień nie wyświetlają zapisanych wartości `Kod bezpieczeństwa` i `Secret`, więc nie odczytasz ich już z WordPressa. Opisy pól podają, gdzie ich szukać: `Kod bezpieczeństwa` w Panelu Akceptanta w Ustawienia -> Powiadomienia, a `Client ID` i `Secret` w Integracje -> API -> sekcja Klucze do nowego Open Api.
5. Jeśli część metod płatności ma wyłączoną opcję `Użyj wartości globalnych` i korzysta z danych innego konta Tpay, ustal także Merchant ID tego konta.
6. Sprawdź walutę sklepu. Po aktualizacji powiadomienia dla zamówień w walucie innej niż PLN są odrzucane.
7. Zaplanuj aktualizację na porę małego ruchu i, jeśli to możliwe, włącz tryb konserwacji, aby żadna płatność nie zaczęła się na starej wersji, a skończyła na nowej.
8. Jeśli instalujesz wtyczkę przez Composer (pakiet `tpay/woocommerce`), jawnie zmień ograniczenie wersji na `^2.0`. Ograniczenie takie jak `^1.16` czy `~1.16.2` nigdy nie zainstaluje 2.0.0, bo jest to nowa wersja główna.

### Kroki dla właścicieli sklepów i administratorów

1. Pobierz paczkę ZIP wydania 2.0.0 z `https://github.com/tpay-com/tpay-woocommerce/releases/latest`. Użyj paczki wydania, a nie archiwum kodu źródłowego: bez katalogu `vendor/` wtyczka zatrzymuje się z komunikatem „Please download release version of module”.
2. W panelu WordPress otwórz Wtyczki → Dodaj nową → Wyślij wtyczkę i wgraj plik ZIP.
3. Potwierdź, że WordPress ma zastąpić zainstalowaną wersję wersją wgraną.
4. Jeśli zobaczysz komunikat „Payment Gateway is already installed. Remove it before uploading a new version.”, paczka rozpakowała się do katalogu o innej nazwie niż zainstalowana wtyczka. Wyłącz i usuń zainstalowaną wtyczkę Tpay, a potem wgraj ZIP ponownie. Wtyczka nie rejestruje procedury odinstalowania, więc jej ustawienia zostają w bazie.
5. Upewnij się, że wtyczka „Tpay Payment Gateway” jest włączona.
6. Otwórz WooCommerce → `Ustawienia Tpay` (`wp-admin/admin.php?page=tpay-settings`).
7. W nowym polu `ID sprzedawcy (Merchant ID)` wpisz swój login do Panelu Akceptanta. Przyjmowana jest tylko dodatnia liczba całkowita. Po wpisaniu czegokolwiek innego pojawia się komunikat „Tpay: ID sprzedawcy (Merchant ID) musi być dodatnią liczbą całkowitą. Pozostawiono poprzednią wartość.” i zostaje poprzednia wartość.
8. Pola `Kod bezpieczeństwa` i `Secret` zostaw puste, chyba że chcesz je zmienić. Są teraz wyświetlane jako puste, z podpowiedzią `********`, gdy wartość jest zapisana; puste pole zachowuje zapisaną wartość.
9. Zapisz ustawienia.
10. Sprawdź, czy zniknęło ostrzeżenie „Tpay: nie ustawiono ID sprzedawcy (Merchant ID), czyli Twojego loginu do Panelu Akceptanta Tpay. …”. Widzą je użytkownicy z dostępem do strony ustawień Tpay, dopóki nie zostanie zapisane poprawne globalne `ID sprzedawcy (Merchant ID)`.
11. Dla każdej metody płatności z wyłączoną opcją `Użyj wartości globalnych` otwórz WooCommerce → Ustawienia → Płatności, wejdź w metodę i uzupełnij jej własne pole `ID sprzedawcy (Merchant ID)`. Jeśli zostawisz je puste, dla tej metody użyta zostanie wartość globalna.
12. Jeśli używasz formularza karty w koszyku (Tpay Credit Card SF), otwórz tę metodę i zapisz ją raz. Pole klucza RSA przyjmuje teraz wyłącznie klucz Base64 z Panelu Akceptanta. Klucz wklejony w postaci PEM (z liniami `-----BEGIN PUBLIC KEY-----` / `-----END PUBLIC KEY-----`) albo jako sam Base64 jest przy zapisie zamieniany na tę postać. Nieprawidłowa wartość jest odrzucana z komunikatem „Tpay: nieprawidłowy format klucza RSA (dozwolony jest tylko klucz Base64 z Panelu Akceptanta). Pozostawiono poprzednią wartość.”
13. Otwórz jeszcze raz dowolną stronę panelu administracyjnego. Przy żądaniach do panelu wtyczka wykonuje dwa jednorazowe porządki: usuwa metę `md5_checksum` z istniejących zamówień Tpay (partiami, w dużym sklepie przy kolejnych żądaniach do panelu) oraz usuwa pamięć podręczną tokenu dostępowego poprzedniej wersji.
14. W sklepie produkcyjnym i w sandboksie **nie** dodawaj stałej `TPAY_JWS_ROOT_CA_FILE` do `wp-config.php`. Domyślnie wtyczka pobiera CA Tpay z Tpay i przechowuje je w pamięci podręcznej przez 2 godziny; żadna konfiguracja nie jest potrzebna. Przypadki, w których stała się przydaje, opisują kroki dla programistów.
15. Wyłącz tryb konserwacji i przejdź listę z sekcji „Sprawdzenie aktualizacji”.

Co zmienia się w codziennej pracy:

- Zamówienie jest realizowane tylko wtedy, gdy kwota wpłacona (`tr_paid`) i kwota transakcji (`tr_amount`) są dokładnie równe wartości zamówienia, a powiadomienie ma `tr_error` równe `none`. Powiadomienie z inną kwotą jest odrzucane, a zamówienie pozostaje bez zmian. Takie wpłaty sprawdzaj w Panelu Akceptanta Tpay.
- Gdy Tpay potwierdzi płatność za zamówienie, które jest już opłacone lub zwrócone, status zamówienia się nie zmienia. Do zamówienia trafia jedna notatka: „Tpay: otrzymano potwierdzenie płatności … dla zamówienia, które jest już opłacone lub zwrócone (status: …). Status zamówienia nie został zmieniony - zweryfikuj płatność ręcznie.”
- Na stronie podziękowania BLIK level 0 płacący może wpisać najwyżej 3 kolejne kody BLIK po kodzie podanym w koszyku. Limit jest zapisany w zamówieniu, więc odświeżenie strony ani wyczyszczenie danych przeglądarki go nie zeruje. Po wyczerpaniu limitu pozostaje tylko przelew.
- Zmiana płatności BLIK na przelew na stronie podziękowania działa tylko dla nieopłaconego zamówienia BLIK level 0 i tylko wtedy, gdy metoda przelewu Tpay jest włączona.
- Strona podziękowania nie pobiera już arkusza stylów z ikonami z `cdn.jsdelivr.net`.

### Kroki dla programistów i integratorów

1. **Zaktualizuj kod wtyczki we wdrożeniu.** Jeśli budujesz wtyczkę ze źródeł, wymagaj `tpay-com/tpay-openapi-php` `^3.0` oraz `psr/http-message` `~1.0.1`. Dotychczasowe ograniczenie `^2.6.0` nie dopuszcza nowej wersji głównej SDK, więc zmień je jawnie (`composer require tpay-com/tpay-openapi-php:^3.0`). Zbuduj zależności z prefiksem tak samo, jak robi to proces wydania (`php-scoper` z `.dev-tools/scoper.inc.php`). Paczka ZIP wydania zawiera już `vendor/` i `vendor_prefixed/`.

2. **SDK 3.0 i vendor z prefiksem.**
   - Co się zmieniło: klasy SDK pozostają w przestrzeni nazw `Tpay\OpenApi\`, ale każde odwołanie do `Psr\…` wewnątrz SDK jest przepisane na `Tpay\Vendor\Psr\…`, a pakiety `psr`, `phpseclib` i `paragonie` są dostarczane wyłącznie w `vendor_prefixed/`. Wtyczka tworzy każdy obiekt SDK, który wysyła żądania HTTP lub weryfikuje powiadomienia, w `Tpay\Helpers\SdkFactory`, zawsze z `Tpay\OpenApi\Http\Transport::curl()`.
   - Kogo dotyczy: kodu, który sam tworzy `Tpay\OpenApi\Api\TpayApi` albo przekazuje własne obiekty PSR do SDK z paczki.
   - Przed:
     ```php
     $api = new \Tpay\OpenApi\Api\TpayApi($cache, $clientId, $clientSecret, $isProd, null, buildInfo());
     ```
   - Po:
     ```php
     $api = \Tpay\Helpers\SdkFactory::api(new \Tpay\Helpers\Cache(), $clientId, $clientSecret, $isProd, buildInfo());
     ```
   - Co zrobić: pobieraj obiekty API z `SdkFactory::api()` albo, dla skonfigurowanych danych dostępowych, z `(new \Tpay\Api\Client())->connect()` lub z metody `tpay_api()` bramki. Obie zwracają `false`, gdy API Tpay jest niedostępne.

3. **Obsługa tokenu dostępowego.**
   - Co się zmieniło: wtyczka nie przechowuje już własnej kopii tokenu OAuth. Token przechowuje SDK, osobno dla każdego zestawu danych dostępowych. Usunięto `Tpay\Api\Client::TOKEN_CACHE_KEY`, `Tpay\Api\Client::INVALID_AUTH`, statyczną właściwość `Tpay\Api\Client::$api` oraz statyczną właściwość `Tpay\TpayGateways::$tpayConnection`. Połączenia tworzy `Tpay\Helpers\ApiConnection::connect()`, po jednym na zestaw danych dostępowych. Nieudana autoryzacja jest pamiętana przez `ApiConnection::AUTH_FAILED_TTL` (60) sekund.
   - Kogo dotyczy: kodu, który czyta lub usuwa transient `tpay_token` albo używa usuniętych stałych i właściwości.
   - Przed:
     ```php
     $token = (new \Tpay\Helpers\Cache())->get(\Tpay\Api\Client::TOKEN_CACHE_KEY);
     ```
   - Po:
     ```php
     $api = (new \Tpay\Api\Client())->connect();
     if (false !== $api) {
         // użyj $api; tokenem zarządza SDK
     }
     ```
   - Co zrobić: usuń wszystkie użycia usuniętych elementów. Nie przekazuj tokenu do SDK samodzielnie.

4. **`Tpay\Helpers\Cache::get()` zwraca `null` dla brakującego wpisu.**
   - Przed: `false` (wynik `get_transient()`).
   - Po: `null`.
   - Co zrobić: zamień warunki typu `false === $cache->get($key)` na `null === $cache->get($key)`.

5. **Punkt odbioru powiadomień (`?wc-api=…`).**
   - Co się zmieniło: każda odpowiedź ma `Content-Type: text/plain; charset=UTF-8`, `X-Content-Type-Options: nosniff`, restrykcyjny nagłówek `Content-Security-Policy` oraz `Cache-Control: no-store`. Odrzucone powiadomienie dostaje odpowiedź HTTP `400` z treścią `FALSE`. Wcześniej treścią było `False - ` i komunikat wyjątku. Przyczyna trafia wyłącznie do logu WooCommerce (źródło `tpay`).
   - Co się zmieniło w PHP: `Tpay\Ipn\UpdateOrderStatus::handle()` rzuca `Tpay\OpenApi\Utilities\TpayException` przy niezgodnej walucie lub kwocie (wcześniej `RuntimeException`), a `completeOrder()` nie wysyła już odpowiedzi i nie wywołuje `exit()`; odpowiedź wysyła `Tpay\TpayGateways::gateway_ipn()`.
   - Kogo dotyczy: monitoringu i serwerów pośredniczących, które analizują treść odpowiedzi, oraz kodu, który wywołuje lub rozszerza `UpdateOrderStatus`.
   - Co zrobić: opieraj się wyłącznie na kodzie HTTP i treści `TRUE` / `FALSE`, a przyczynę odczytuj z logu.

6. **Dokładna weryfikacja kwoty i waluty.**
   - Co się zmieniło: decyzję podejmuje `Tpay\Ipn\PaymentVerifier`. Kwoty są porównywane jako liczby całkowite w groszach. Dla `tr_status` `TRUE` powiadomienie musi mieć `tr_error` równe `none` oraz `tr_paid` równe wartości zamówienia; `tr_amount` musi być równe wartości zamówienia przy każdym statusie. Walutą zamówienia musi być PLN; brak lub pusta wartość `tr_currency` oznacza PLN. Wcześniej porównywano tylko `tr_amount`, a brak `tr_currency` był akceptowany przy dowolnej walucie zamówienia.
   - Co się zmieniło dla powtórnych powiadomień: powiadomienia dla jednego zamówienia są obsługiwane pojedynczo (blokada nazwana MySQL, oczekiwanie do `UpdateOrderStatus::LOCK_TIMEOUT` = 10 sekund). Zamówienie, dla którego `UpdateOrderStatus::isSettled()` zwraca prawdę, nie jest zmieniane przez powiadomienie `TRUE`. Jeśli status zamówienia nie należy do statusów przyjmowanych przez `WC_Order::payment_complete()` (filtr `woocommerce_valid_order_statuses_for_payment_complete`), powiadomienie jest odrzucane, a status nie jest wymuszany. Z tej samej blokady korzystają akcje BLIK level 0 na stronie podziękowania (nowy kod, przejście na przelew). Powiadomienie `TRUE` transakcji BLIK zastąpionej przelewem kończy zamówienie z identyfikatorem transakcji i metodą płatności BLIK. Powiadomienie `CHARGEBACK` zmienia status na zwrócony tylko dla transakcji, która opłaciła zamówienie; dla innej transakcji (np. zwróconej podwójnej wpłaty) dodawana jest notatka, a status się nie zmienia.
   - Kogo dotyczy: integracji, które zmieniają wartość zamówienia po utworzeniu transakcji Tpay, oraz sklepów z własnymi statusami zamówień.
   - Co zrobić: zadbaj, aby wartość zamówienia w chwili powiadomienia była równa kwocie wysłanej do Tpay. Jeśli używasz własnych statusów dla nieopłaconych zamówień, dodaj je filtrem WooCommerce `woocommerce_valid_order_statuses_for_payment_complete`.

7. **Merchant ID.**
   - Co się zmieniło: Merchant ID jest przechowywany pod kluczem `global_merchant_id` w opcji `tpay_settings_option_name` oraz pod kluczem `merchant_id` w opcji każdej bramki `woocommerce_<id bramki>_settings`. `Tpay\Helpers\ConfigProvider::get_config()` zwraca go jako `merchant_id`, a `Tpay\Ipn\IpnContext` przekazuje do `JWSVerifiedPaymentNotification`. Powiadomienia o aliasach BLIK są obsługiwane tylko wtedy, gdy identyfikator sprzedawcy podpisany w powiadomieniu jest równy skonfigurowanemu.
   - Co się zmieniło dla aliasów: `Tpay\Ipn\UpdateBlikAlias` przyjmuje wyłącznie alias w formacie wtyczki `<losowy ciąg>_<id użytkownika WordPress>` należący do istniejącego użytkownika, a powiadomienie o wyrejestrowaniu usuwa alias tylko wtedy, gdy jest on równy aliasowi aktualnie zapisanemu dla tego użytkownika.
   - Co zrobić, gdy konfigurujesz sklepy automatycznie: zapisuj tę wartość razem z pozostałymi ustawieniami, na przykład przez WP-CLI:
     ```bash
     wp option patch update tpay_settings_option_name global_merchant_id 12345
     ```
     Zamień `12345` na rzeczywisty Merchant ID.

8. **Sekrety bramek w REST API i przy każdym zapisie ustawień.**
   - Co się zmieniło: `GET /wp-json/wc/v3/payment_gateways/<id>` zwraca dla bramek Tpay `********` jako wartość pól `security_code` i `api_key_password` (pusty ciąg, gdy nic nie zapisano). To samo dotyczy `/wc/v4/settings/payment-gateways/<id>`, `GET /wp-json/wc-admin/options` (opcje bramek Tpay i globalna `tpay_settings_option_name`, w której pola nazywają się `global_security_code` i `global_api_key_password`) oraz eksportu Blueprint (`/wc-admin/blueprint/export`). Przy każdym zapisie opcji bramki Tpay albo `tpay_settings_option_name` (`pre_update_option`: REST, import Blueprint, WP-CLI, `update_option()`) pusta wartość lub `********` w tych polach sekretów zachowuje zapisany sekret, nieprawidłowy `merchant_id` / `global_merchant_id` zachowuje poprzedni, a nieprawidłowy `sf_rsa` zachowuje poprzedni klucz.
   - Kogo dotyczy: skryptów, które odczytują sekrety przez REST, oraz skryptów, które czyszczą sekret, wysyłając pustą wartość.
   - Przed (fragment odpowiedzi):
     ```json
     {"settings": {"security_code": {"value": "the-real-security-code"}}}
     ```
   - Po:
     ```json
     {"settings": {"security_code": {"value": "********"}}}
     ```
   - Co zrobić: trzymaj sekrety we własnym magazynie sekretów. Aby zmienić sekret, wyślij nową wartość; aby go nie zmieniać, wyślij `********`, pustą wartość albo pomiń pole.

9. **Meta zamówienia `md5_checksum` znika.**
   - Co się zmieniło: żadna bramka nie zapisuje już mety zamówienia `md5_checksum`. `Tpay\Helpers\LegacyOrderMetaCleanup` usuwa ją jednorazowo z istniejących zamówień, które mają także metę Tpay `crc`, zarówno w klasycznym magazynie zamówień, jak i w HPOS, po czym ustawia opcję `tpay_md5_checksum_meta_removed` na `yes`.
   - Kogo dotyczy: raportów, eksportów i własnego kodu, które czytają `md5_checksum`.
   - Co zrobić: przestań ją czytać. Do powiązania zamówienia z transakcją Tpay używaj mety `crc` i identyfikatora transakcji zamówienia (`WC_Order::get_transaction_id()`).

10. **BLIK level 0: akcje AJAX i metody PHP.**
    - Co się zmieniło w PHP: usunięto `Tpay\TpayBlik::payBlikTransaction($transactionId, $blikCode, $transactionCounter)`. `Tpay\TpayBlik::checkTransactionStatus(string $transactionId): array` odczytuje teraz transakcję jeden raz i od razu zwraca wynik; nie czeka już na płacącego. Nowe metody: `blikZeroStatus(WC_Order $order): array` oraz `repayBlikZero(WC_Order $order, string $blikCode): array`. Reguły znajdują się w `Tpay\Helpers\BlikZeroPolicy` (`MAX_REPAY_ATTEMPTS` = 3, `STATUS_WINDOW` = 300 sekund).
    - Co się zmieniło w AJAX:

      | Akcja | Odpowiedź w 1.16.2 | Odpowiedź w 2.0.0 |
      | --- | --- | --- |
      | `tpay_blik0_transaction_status` | `{"status": …}` po oczekiwaniu na serwerze | `{"status": "correct" \| "pending" \| "error", "attemptsLeft": n}` zwracane od razu |
      | `tpay_blik0_repay` | `{"result": …}` po oczekiwaniu na serwerze | `{"result": "pending" \| "error" \| "busy" \| "limit" \| "not_allowed", "attemptsLeft": n}` z kodem HTTP `200`, `409` (`not_allowed`) lub `429` (`busy`, `limit`) |
      | `tpay_pay_by_transfer` | `{"status": …, "payment_url": …}` | te same pola; HTTP `409`, gdy zamówienia nie wolno przełączyć, `429`, gdy trwa inne żądanie dla tego zamówienia |

      Parametr żądania `transactionCounter` jest ignorowany. Parametry `orderId`, `orderKey` i `nonce` się nie zmieniły.
    - Przed:
      ```php
      $result = (new \Tpay\TpayBlik())->payBlikTransaction($order->get_transaction_id(), $blikCode, $counter);
      ```
    - Po:
      ```php
      $result = (new \Tpay\TpayBlik())->repayBlikZero($order, $blikCode);
      // $result['result'] ma wartość 'pending', gdy kod został przyjęty do przetworzenia;
      // stan końcowy odczytaj później przez blikZeroStatus($order)
      ```
    - Co zrobić: gdy status to `pending`, zapytaj ponownie po kilku sekundach, tak jak robi to `_dev/js/thank-you.js` (co 3 sekundy, najwyżej 30 razy).

11. **Szablony, JavaScript i CSS.** Wtyczka dołącza szablony bezpośrednio z `views/html/`, a zbudowane zasoby z `views/assets/`; przy pisaniu tego przewodnika nie znaleziono mechanizmu nadpisywania ich w motywie. Jeśli utrzymujesz zmodyfikowane kopie plików wtyczki albo podmieniasz jej skrypty, nanieś swoje zmiany ponownie:
    - `views/html/sf.php`: klucz RSA jest wypisywany w atrybucie `data-pubkey` przez `esc_attr()`. Żaden inny plik w `views/html/` się nie zmienił.
    - `views/assets/thank-you.min.js` (źródło `_dev/js/thank-you.js`): przepisany na odpytywanie o status. Nie używa już wpisu `tpay_transaction_counter` w `localStorage`. Nadal korzysta z tych samych selektorów CSS szablonu `views/html/thank-you-blik0.php` i z tego samego obiektu `tpayThankYou` (`url`, `nonce`, `orderId`, `orderKey`).
    - `views/assets/thank-you.css` i `thank-you-rtl.css`: usunięto `@import` fontu ikon Tabler z `cdn.jsdelivr.net`. Jeśli Twój własny kod HTML na tej stronie używał klas ikon Tabler, załaduj font samodzielnie.
    - `views/assets/admin.min.js` (źródło `_dev/js/admin.ts`): wartość globalna pokazywana obok pola bramki jest wstawiana jako tekst, a nie jako HTML.
    - `Tpay\TpayGateways::getCartTotal()` na stronie `order-pay` zwraca wartość zamówienia tylko wtedy, gdy żądanie zawiera poprawny klucz `key` zamówienia, które nadal wymaga płatności i należy do bieżącego użytkownika albo do gościa. W przeciwnym razie zwraca `0`.

12. **Opcjonalnie: własne główne CA dla podpisów powiadomień.** Powiadomienia są podpisane (JWS), a certyfikat podpisujący musi być wystawiony przez CA Tpay, które wtyczka pobiera z Tpay. Wyłącznie dla środowiska testowego z własnymi certyfikatami albo po to, by przypiąć CA Tpay do pliku lokalnego, zdefiniuj w `wp-config.php`:
    ```php
    define('TPAY_JWS_ROOT_CA_FILE', '/path/outside/the/web/root/tpay-jws-root.pem');
    ```
    - Plik zastępuje pobierane CA Tpay dla obu środowisk.
    - Musi to być czytelny plik lokalny w formacie PEM (nie adres URL) o rozmiarze najwyżej 65536 bajtów.
    - Jeśli stała jest ustawiona, a pliku nie da się użyć, każde powiadomienie jest odrzucane; wtyczka nie wraca do pobieranego CA.
    - Nie ma dla niej pola w ustawieniach, opcji, filtra ani parametru żądania. Usuń stałą, aby wrócić do ustawienia domyślnego.

### Sprawdzenie aktualizacji

- [ ] Lista wtyczek pokazuje „Tpay Payment Gateway” jako włączoną, a otwarcie panelu i koszyka nie zapisuje błędów PHP w logu.
- [ ] WooCommerce → `Ustawienia Tpay` pokazuje zapisane `ID sprzedawcy (Merchant ID)`, a ostrzeżenie o Merchant ID nie jest już wyświetlane w panelu.
- [ ] Pola `Kod bezpieczeństwa` i `Secret` są puste, z podpowiedzią `********`, a zapisanie formularza bez ich zmiany nie psuje płatności.
- [ ] Testowa płatność przelewem kończy się zamówieniem w statusie ustawionym dla opłaconych zamówień, a zamówienie ma notatkę z numerem CRC. Powiadomienie oznaczone przez Tpay jako tryb testowy (`test_mode` = `1`) dodaje tylko notatkę „Odebrano potwierdzenie płatności Tpay w trybie testowym - środki nie zostały pobrane od klienta” i nie realizuje zamówienia; to zachowanie nie zmieniło się w 2.0.0.
- [ ] Testowa płatność BLIK z kodem wpisanym w sklepie (BLIK level 0) pokazuje ekran oczekiwania, a potem potwierdzenie na stronie podziękowania.
- [ ] Błędny kod BLIK na stronie podziękowania pokazuje błąd i pozwala wpisać nowy kod; po 3 kolejnych kodach dostępny jest tylko przelew.
- [ ] Jeśli używasz BLIK One-Click: zalogowany klient płaci BLIK-iem i zapisuje alias, a następna płatność może z niego skorzystać.
- [ ] Jeśli używasz płatności kartą w koszyku: formularz karty się wyświetla, a testowa płatność kartą się udaje.
- [ ] Zwrot zlecony z ekranu zamówienia WooCommerce jest przyjmowany przez Tpay.
- [ ] WooCommerce → Status → Logi, źródło `tpay`, nie zawiera dla testowych płatności wierszy zaczynających się od `IPN error:` ani `Odrzucono powiadomienie Tpay`.
- [ ] `GET /wp-json/wc/v3/payment_gateways/tpayblik` (z Twoimi kluczami REST) zwraca `********` dla `security_code` i `api_key_password`.

### Wycofanie zmian

1. Włącz tryb konserwacji.
2. Wyłącz i usuń wtyczkę w wersji 2.0.0 w panelu WordPress.
3. Przywróć katalog wtyczki z kopii albo zainstaluj paczkę ZIP wydania 1.16.2. Jeśli instalujesz wtyczkę przez Composer, przywróć ograniczenie `1.16.2` (na przykład `composer require tpay/woocommerce:1.16.2`).
4. Włącz wtyczkę.
5. Otwórz WooCommerce → `Ustawienia Tpay` i sprawdź `Kod bezpieczeństwa`, `Client ID` oraz `Secret`. Jeśli zmieniono je po aktualizacji, zachowują nowe wartości.
6. Kopię bazy danych przywracaj tylko wtedy, gdy potrzebujesz stanu sprzed aktualizacji. Zamówienia złożone po wykonaniu kopii zostałyby utracone, dlatego lepiej zostawić bieżącą bazę.

Co zostaje w bazie po wycofaniu i nie szkodzi wersji 1.16.2: ustawienia `global_merchant_id` i `merchant_id`, opcje `tpay_md5_checksum_meta_removed` i `tpay_token_transient_removed` oraz mety zamówień `_tpay_paid_tr_id`, `_tpay_ignored_tr_id`, `_tpay_paid_crc`, `_tpay_ignored_chargeback_tr_id`, `_tpay_previous_crc`, `_tpay_previous_transactions`, `_tpay_blik0_repay_count`, `_tpay_blik0_last_pay_at` i `_tpay_blik0_last_pay_failed`. Usunięta meta `md5_checksum` nie jest przywracana; wersja 1.16.2 tylko ją zapisywała i nigdy jej nie czytała.

### Rozwiązywanie problemów

| Objaw | Przyczyna | Rozwiązanie |
| --- | --- | --- |
| W panelu widać „Tpay: nie ustawiono ID sprzedawcy (Merchant ID), czyli Twojego loginu do Panelu Akceptanta Tpay. …” | Globalne `ID sprzedawcy (Merchant ID)` jest puste lub nieprawidłowe. | Wpisz Merchant ID w WooCommerce → `Ustawienia Tpay` i zapisz. |
| Aliasy BLIK One-Click nie zapisują się albo zapisane aliasy nie są usuwane. | Brakuje `ID sprzedawcy (Merchant ID)` albo różni się ono od konta, które wysyła powiadomienie. Dla metody z wyłączoną opcją `Użyj wartości globalnych` najpierw brana jest jej własna wartość. | Wpisz poprawny Merchant ID globalnie i, gdzie trzeba, w metodzie płatności. |
| „Tpay: ID sprzedawcy (Merchant ID) musi być dodatnią liczbą całkowitą. Pozostawiono poprzednią wartość.” | Wartość zawiera coś innego niż cyfry. | Wpisz samą liczbę. |
| Zamówienie pozostaje nieopłacone, choć klient zapłacił; w logu jest `Odrzucono powiadomienie Tpay (amount_mismatch)` lub `(tr_amount_mismatch)`. | Kwota wpłacona albo kwota transakcji różni się od wartości zamówienia, na przykład dlatego, że zamówienie zmieniono po rozpoczęciu płatności. | Zweryfikuj wpłatę w Panelu Akceptanta Tpay i rozlicz zamówienie ręcznie. Nie zmieniaj wartości zamówienia po rozpoczęciu płatności. |
| W logu jest `Odrzucono powiadomienie Tpay (currency_mismatch)`. | Waluta zamówienia jest inna niż PLN albo waluta powiadomienia się od niej różni. | Ustaw w sklepie walutę PLN dla płatności Tpay. |
| W logu jest `Odrzucono powiadomienie Tpay (payment_complete_refused)`. | Zamówienie ma status, z którego WooCommerce nie pozwala zakończyć płatności. | Dodaj ten status filtrem `woocommerce_valid_order_statuses_for_payment_complete` albo rozlicz zamówienie ręcznie. |
| W logu jest `Odrzucono powiadomienie Tpay (locked)`. | Po 10 sekundach nadal trwała obsługa innego powiadomienia dla tego samego zamówienia albo użytkownik bazy nie może użyć `GET_LOCK`. | Odrzucone powiadomienie nie zmienia zamówienia. Pojedynczy przypadek sprawdź w Panelu Akceptanta Tpay. Jeśli dotyczy każdego powiadomienia, sprawdź, czy baza obsługuje blokady nazwane. |
| Notatka w zamówieniu informuje o potwierdzeniu płatności dla zamówienia już opłaconego lub zwróconego. | Tpay przysłał powiadomienie `TRUE` dla zamówienia rozliczonego wcześniej. | Sprawdź w Panelu Akceptanta, czy klient nie zapłacił dwa razy, i w razie potrzeby zleć zwrot. |
| Notatka w zamówieniu informuje o zwrocie (chargeback) transakcji, która nie opłaciła zamówienia. | Zwrócono drugą wpłatę za zamówienie (np. BLIK, a potem przelew). | Jeśli zwrócona transakcja to ta podwójna, nic nie trzeba robić. Zamówienie zachowuje swój status. |
| Każde powiadomienie jest odrzucane, a log wspomina o `TPAY_JWS_ROOT_CA_FILE`. | Stała jest zdefiniowana, ale plik nie istnieje, nie da się go odczytać, nie jest ścieżką lokalną albo nie zawiera certyfikatu PEM. | Popraw ścieżkę i uprawnienia albo usuń stałą z `wp-config.php`. |
| Strona ustawień pokazuje „Tpay: Authorization error, wrong credentials.”, a błąd utrzymuje się około minuty po poprawce. | `Client ID` lub `Secret` są błędne; nieudana autoryzacja jest pamiętana przez 60 sekund. | Popraw dane dostępowe, odczekaj minutę i odśwież stronę. |
| „Tpay: nieprawidłowy format klucza RSA (dozwolony jest tylko klucz Base64 z Panelu Akceptanta). Pozostawiono poprzednią wartość.” | Pole klucza RSA zawiera znaki spoza Base64 albo blok PEM, który nie jest kluczem publicznym. | Wklej klucz dokładnie w postaci pokazanej w Panelu Akceptanta. |
| Klient REST zapisuje lub pokazuje teraz `********` jako kod bezpieczeństwa. | REST API maskuje sekrety. | Odczytuj sekrety z własnego magazynu sekretów. Odesłanie `********` nie nadpisuje zapisanej wartości. |
| Na stronie podziękowania BLIK znika pole kodu i zostaje tylko przelew. | Płacący wykorzystał 3 dodatkowe kody BLIK dozwolone dla zamówienia. | Płacący może zapłacić przelewem albo złożyć nowe zamówienie. |
| „Payment Gateway is already installed. Remove it before uploading a new version.” | Wgrana paczka ZIP rozpakowała się do innego katalogu niż zainstalowana wtyczka. | Usuń zainstalowaną wtyczkę (ustawienia zostają) i wgraj ZIP ponownie. |
| „Please download release version of module from: …” | Wtyczkę zainstalowano z archiwum źródeł bez katalogu `vendor/`. | Zainstaluj paczkę ZIP wydania. |
