=== EOSITE Webhook Monitor for WooCommerce ===
Contributors: abdullahalshoyeb
Tags: woocommerce, webhooks, webhook retry, hmac, action scheduler
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce webhook monitor with Action Scheduler retries, error classifier, missed order replay, Telegram/Slack/Discord alerts & HMAC-SHA256 tools.

== Description ==

**EOSITE Webhook Monitor for WooCommerce** eliminates silent ERP, CRM, 3PL warehouse, and accounting fulfillment blackouts caused when WooCommerce drops failed requests or automatically disables webhooks after 5 consecutive failures.

By combining automated **Action Scheduler exponential-backoff retries**, a **transient vs. fatal error classifier**, **order state mismatch protection**, **missed-order tracking & CSV export**, **pre-failure & auto-recovery alerts**, **Telegram / Slack / Discord / email channels**, and an interactive **HMAC-SHA256 Signature Workbench** in one lightweight GPLv2 plugin, it delivers end-to-end WooCommerce webhook reliability with zero custom database tables and zero frontend bloat.

### What Makes EOSITE Webhook Monitor Stand Out

* **Automated Action Scheduler Retry Queue (Exponential Backoff):** Intercepts transient failures (timeouts, `408`, `425`, `429`, `5xx`) and schedules background retries via WooCommerce's native Action Scheduler (`2m -> 10m -> 30m -> 60m -> 120m` backoff, configurable 1–5 attempts), with clean WP-Cron fallback.
* **Transient vs. Fatal Error Classifier:** Automatically distinguishes retryable network/server glitches from fatal errors (`400`, `401`, `403`, `404`, `405`, `410`, `422`, TLS/SSL certificate failures) so retry queues never thrash on broken endpoints.
* **Order State Mismatch Guard (HPOS-Safe):** Optional `wc_get_order()` check before dispatching queued `order.*` retries—automatically skips stale payloads if an order was cancelled, refunded, failed, or deleted while waiting in the queue.
* **Deterministic `X-Idempotency-Key` Header:** Attaches a consistent idempotency key (`wcm-<webhook_id>-<delivery_id>`) across retries and manual replays so downstream receivers can safely reject duplicate deliveries.
* **Pre-Failure Early Warning & Auto-Recovery Alerts:** Configure a consecutive failure streak threshold (e.g., alert at failure #3 *before* WooCommerce disables the webhook at #5), cooldown windows (`1–1440` minutes), and automatic **RESOLVED** alerts once delivery recovers.
* **Missed Orders Tracker (HPOS-Safe), Masked CSV & 1-Click Replay:** Scans orders updated since a webhook's last successful delivery (or 24h / 72h / 7-day lookback) with masked customer emails (`j***@example.com`), RFC 4180 CSV export, and two-step confirmed real order resend via `WC_Webhook::deliver()`.
* **Telegram, Slack, Discord & Email Alerts:** Built-in support for Telegram Bot API, Slack incoming webhooks, Discord incoming webhooks, and WordPress `wp_mail()`—with automatic credential masking (`***MASKED***`) on the admin screen and exported JSON blueprints.
* **150-Entry Delivery Audit Log with Response Snippets:** Records HTTP status, latency, retry attempt #, error class, `delivery_id`, `resource_id`, `idempotency_key`, and a redacted 512-byte response body snippet—complete with live search/filtering, inspection drawer, per-topic p95 latency breakdown, and formula-injection-safe RFC 4180 CSV export.
* **Bulk Actions & Zero-Reload Console:** Bulk **Test Ping**, **Re-enable & Reset**, and **Retry Failing Hooks** right inside **Tools -> Webhook Monitor**, with full ARIA keyboard tab navigation and zero page reloads.
* **HMAC-SHA256 Workbench + Receiver Code Snippets:** Sign payloads, verify incoming `X-WC-Webhook-Signature` headers using constant-time `hash_equals()`, dispatch signed test POST requests, and copy ready-to-use verification snippets for **PHP**, **Node.js**, and **Python**.
* **Site Health, Dashboard Widget, WP-CLI & WordPress 6.9+ Abilities API:** Surfaces paused hooks and fatal errors under **Tools -> Site Health**, displays a compact status widget on the WP-Admin Dashboard, ships 7 `wp eosite-wcm` CLI commands, and registers 4 permission-checked Abilities under `eosite-woocommerce-webhooks`.

### WP-CLI & REST API Reference

`wp eosite-wcm status`
`wp eosite-wcm reenable <webhook_id>`
`wp eosite-wcm replay <webhook_id>`
`wp eosite-wcm replay-order <webhook_id> <order_id>`
`wp eosite-wcm retry-failed`
`wp eosite-wcm missed-orders [--webhook=<id>] [--hours=72]`
`wp eosite-wcm clear-log`

Authenticated admin/shop-manager REST endpoints (`manage_woocommerce` or `manage_options`) live under `/wp-json/eosite-wcm/v1/`: `/settings`, `/reenable`, `/replay`, `/replay-order`, `/bulk`, `/missed-orders`, `/hmac`, `/test-alert`, `/clear-log`, `/export-settings`, and `/import-settings`.

== External services ==

This plugin makes outbound HTTP requests via `wp_safe_remote_post()` (validated with `wp_http_validate_url()`) **only** when configured or triggered by a store manager or administrator:

1. **Slack or Discord Incoming Webhooks (Optional):** Sends a concise failure, recovery, or test text summary (site hostname, webhook ID/name, topic, HTTP error, classification, latency, and streak—no customer PII or order bodies). Policies: [Slack Privacy Policy](https://slack.com/trust/privacy/privacy-policy) / [Discord Privacy Policy](https://discord.com/privacy).
2. **Telegram Bot API (Optional):** When an administrator configures a Telegram Bot Token and Chat ID, alerts are posted to `https://api.telegram.org/bot<token>/sendMessage` with the same concise non-PII status summary. Policy: [Telegram Privacy Policy](https://telegram.org/privacy).
3. **Action Scheduler Retries, Manual Replay & HMAC Dispatcher:** Sends signed payloads strictly to the store's own configured WooCommerce webhook delivery URLs or a destination URL entered manually inside the HMAC Workbench.

== Installation ==

1. Ensure **WooCommerce** is installed and active.
2. Upload `eosite-webhook-monitor-for-woocommerce` to `/wp-content/plugins/` or install the ZIP via **Plugins -> Add New -> Upload Plugin**.
3. Activate and open **Tools -> Webhook Monitor**.
4. Configure your retry queue, pre-failure threshold, and Email / Slack / Discord / Telegram alert channels under **Alerts & Retries**, then click **Send Test Alert**.

== Frequently Asked Questions ==

= Does this plugin create custom database tables? =
No. Delivery logs are bounded cleanly to a 150-entry non-autoloaded option (`autoload = false`), and background retries use WooCommerce's built-in Action Scheduler. Uninstalling deletes all options, cooldown/streak transients, and scheduled jobs completely.

= Are my WooCommerce webhook secrets or Telegram bot tokens exposed in browser HTML/JS? =
No. Stored WooCommerce webhook secrets are loaded strictly inside server-side PHP during test signing. Saved Slack/Discord alert URLs and Telegram bot tokens are masked as `***MASKED***` in admin HTML, REST responses, and exported JSON blueprints.

= What is the difference between "Test Ping" and "Resend Order"? =
**Test Ping** sends a harmless synthetic JSON event (`"eosite_wcm_test": true`) signed with the webhook's real secret to verify connectivity safely. **Resend Order** (inside the **Missed Orders** tab, protected by a 2-step confirmation) dispatches the real WooCommerce order payload via `WC_Webhook::deliver()` with an `X-Idempotency-Key` header.

= What happens if an order is cancelled while a webhook retry is queued? =
With **Order State Mismatch Guard** enabled (default: on), the retry worker checks the live order status via `wc_get_order()`. If the order was deleted or moved to `cancelled`, `refunded`, `failed`, or `trash`, the stale retry is skipped and logged as `SKIPPED`.

= Does this plugin work with WooCommerce HPOS and Cart/Checkout Blocks? =
Yes. It declares full compatibility with `custom_order_tables` (HPOS) and `cart_checkout_blocks`, and uses `wc_get_orders()` / `wc_get_order()` exclusively.

== Screenshots ==

1. Webhooks & Queue console with KPI cards, Action Scheduler retry queue, error breakdown, bulk actions, and 1-click Test Ping / Re-enable.
2. Delivery Audit Log with per-topic p95 latency, transient vs. fatal breakdown, live search/filter, CSV export, and redacted inspection drawer.
3. Missed Orders HPOS-safe tracker with masked customer emails, lookback windows, RFC 4180 CSV export, and 2-step real order resend.
4. Interactive HMAC-SHA256 Signer, Verifier, Dispatcher, and copy-ready PHP / Node.js / Python receiver verification snippets.
5. Alerts & Retries settings with exponential backoff, Order State Guard, pre-failure threshold, Telegram/Slack/Discord/Email channels, and JSON blueprints.

== Changelog ==

= 3.0.0 =
* Renamed cleanly to **EOSITE Webhook Monitor for WooCommerce** (`eosite-webhook-monitor-for-woocommerce`).
* Added **Action Scheduler Exponential-Backoff Retry Queue** (`2m -> 10m -> 30m -> 60m -> 120m`) with WP-Cron fallback and pending retry counter.
* Added **Transient vs. Fatal Error Classifier** (`ok`, `transient`, `fatal`) and deterministic **`X-Idempotency-Key`** headers across retries and replays.
* Added **Order State Mismatch Guard** (`wc_get_order()`) to skip stale order webhook retries when orders are deleted/cancelled/refunded/failed.
* Added **Pre-Failure Early Warning Threshold** (alert at streak #1–#5 before WooCommerce disables the hook) and automatic **RESOLVED / Recovery** alerts.
* Added **Missed Orders HPOS-Safe Tracker**, masked customer emails, RFC 4180 CSV export, and 2-step confirmed **Real Order Replay** via `WC_Webhook::deliver()`.
* Added **Telegram Bot API** alert channel alongside Slack, Discord, and Email with automatic `***MASKED***` credential protection in UI, REST, and JSON blueprints.
* Expanded delivery log to **150 events** with secret-redacted 512-byte response body snippets, live search/filtering, inspection drawer, and zero-reload table refresh.
* Added **Bulk Actions** (`Bulk Test Ping`, `Bulk Re-enable`, `Retry Failing Hooks`), **HMAC-SHA256 PHP/Node.js/Python receiver snippets**, **Site Health Debug Info**, **WordPress 6.9+ Abilities API** (4 abilities under `eosite-woocommerce-webhooks`), and 4 new WP-CLI commands.
* Redesigned admin console with high-contrast slate/emerald/amber/crimson telemetry styling, `tabular-nums`, `:focus-visible`, `prefers-reduced-motion`, full ARIA keyboard tabs, and complete `uninstall.php` transient cleanup.

= 2.6.0 =
* Added RFC 4180 CSV delivery log export, per-topic failure breakdown, p95 latency, and JSON settings export/import.

== Upgrade Notice ==

= 3.0.0 =
Major release adding Action Scheduler auto-retries, transient/fatal error classification, Order State Guard, Missed Orders tracker & real order replay, Telegram alerts, response snippet inspection drawer, HMAC code snippets, bulk actions, and WordPress 6.9+ Abilities API support.
