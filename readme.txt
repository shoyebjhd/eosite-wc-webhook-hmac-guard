=== EOSITE HookWatch Monitor for WooCommerce ===
Contributors: abdullahalshoyeb
Tags: woocommerce, webhooks, hmac, webhook monitor, integration
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce webhook failure monitor with Dashboard widget, delivery log, 1-click WC_Webhook reactivation, signed replay & HMAC-SHA256 workbench.

== Description ==

**EOSITE HookWatch Monitor for WooCommerce** eliminates silent ERP, CRM, warehouse 3PL, and accounting fulfillment blackouts caused when WooCommerce silently pauses webhooks after 5 consecutive delivery failures.

By default, WooCommerce never emails or alerts store managers when a third-party receiver times out and flips a webhook to `disabled`. HookWatch hooks directly into `woocommerce_webhook_delivery`, logs every delivery outcome with topic and latency, alerts your engineering channel immediately (with anti-flood cooldowns), shows live webhook status on the WP-Admin Dashboard, and gives you 1-click `WC_Webhook` reactivation plus a built-in **HMAC-SHA256 Signature Workbench**.

### Ideal Use Cases

* **ERP, 3PL & Warehouse Order Sync:** Detect failed `order.created` or `order.updated` deliveries within seconds instead of discovering missing fulfillment batches days later.
* **CRM, Marketing & Automation Pipelines:** Monitor integrations with external automation hubs, verify `X-WC-Webhook-Signature` HMAC headers during endpoint development, and replay signed test payloads safely.
* **WooCommerce Agencies & DevOps Teams:** Monitor paused webhooks across client stores via **Tools -> Site Health**, the WP-Admin Dashboard widget, or WP-CLI automation (`wp eosite-wchw status`).
* **Debugging Staging vs. Production Webhooks:** Generate and verify WooCommerce-compatible `base64_encode(hash_hmac('sha256', $payload, $secret, true))` signatures using constant-time `hash_equals()` without exposing production webhook secrets in browser JavaScript.

### Key Capabilities

* **Per-Topic Failure Breakdown, p95 Latency & RFC 4180 CSV Export (New in 2.6.0):** Inspect per-topic failure rates and p95 latency across captured deliveries right inside the Studio and Dashboard widget, and download a formula-injection-safe RFC 4180 CSV delivery audit log (`admin_post_eosite_wchw_export_csv`).
* **Settings JSON Export / Import (New in 2.6.0):** Export HookWatch alert configurations as JSON (with optional webhook secret masking) and import cleanly across stores without losing existing secrets.
* **WP-Admin Dashboard Webhook Status Widget:** View active vs. paused/disabled WooCommerce webhooks, failure counts, and p95 delivery latency immediately on the WordPress Dashboard (`EOSITE HookWatch WC Status`).
* **80-Entry Real-Time Webhook Delivery Ring Log:** Records recent `woocommerce_webhook_delivery` events including Webhook ID, Name, Topic (`order.created`, `product.updated`, `customer.created`), Delivery URL, HTTP status code, latency in ms, and error strings—bounded cleanly in a ring buffer so your database never bloats.
* **1-Click `WC_Webhook` Reactivation & Signed Test Replay:** Reactivate paused or auto-disabled webhooks using WooCommerce's native `WC_Webhook` API (resetting failure counters cleanly to `0`), or click **Replay Signed Test** to dispatch a server-signed `X-WC-Webhook-Signature` ping to verify the downstream receiver is back online before re-enabling.
* **Interactive HMAC-SHA256 Signature Workbench:** Compute exact WooCommerce `X-WC-Webhook-Signature` headers, verify incoming webhook signatures with timing-safe `hash_equals()`, or dispatch signed JSON test payloads via `wp_safe_remote_post()` + `wp_http_validate_url()`.
* **Cooldown-Protected Slack, Discord & Email Alerts:** Automatically formats Discord (`content`) vs. Slack (`text`) incoming webhook payloads and applies per-webhook cooldown windows (`5–1440` minutes) to prevent alert storms during upstream receiver outages.
* **HPOS, Checkout Blocks, Site Health & WP-CLI:** Declares `custom_order_tables` and `cart_checkout_blocks` compatibility, uses `Requires Plugins: woocommerce`, surfaces paused webhooks in **Tools -> Site Health**, and ships with full WP-CLI tooling.

### WP-CLI & REST API Reference

Audit, replay, or re-enable disabled WooCommerce webhooks directly from SSH:

`wp eosite-wchw status`
`wp eosite-wchw replay 12`
`wp eosite-wchw reenable 12`

Authenticated admin REST endpoints live under `eosite-wchw/v1` (`/settings`, `/reenable`, `/replay`, `/hmac`, `/test-alert`, `/export-settings`, `/import-settings`).

== External services ==

HookWatch transmits outbound HTTP requests via `wp_safe_remote_post()` **only** in the following user-initiated or user-configured cases:

1. **Optional Slack or Discord Alert Webhooks:** If an administrator configures an alert webhook URL in **Tools -> HookWatch WC -> Alert Settings**, HookWatch sends a short text summary (site hostname, webhook ID/name, topic, HTTP error, and latency—no customer PII or order payloads) whenever a WooCommerce webhook delivery fails or when clicking **Send Test Alert**. Policies: [Slack Privacy Policy](https://slack.com/trust/privacy/privacy-policy) / [Discord Privacy Policy](https://discord.com/privacy).
2. **Manual Replay & HMAC Workbench Test Dispatch:** When an administrator explicitly clicks **Replay Signed Test** or **Sign & Dispatch POST**, HookWatch sends a signed synthetic JSON test event to the selected registered WooCommerce webhook URL or the manually entered test destination URL.

== Installation ==

1. Ensure **WooCommerce** is installed and active.
2. Upload the `eosite-hookwatch-for-woocommerce` folder to `/wp-content/plugins/` or install the ZIP via **Plugins -> Add New -> Upload Plugin**.
3. Activate and open **Tools -> HookWatch WC** (or review the **EOSITE HookWatch WC Status** widget on your WP Dashboard).
4. Configure your cooldown-protected Slack, Discord, or email failure alerts under **Alert Settings** and click **Send Test Alert** to verify delivery.

== Frequently Asked Questions ==

= Why does WooCommerce disable my webhooks silently? =
By default, WooCommerce automatically changes a webhook's status to `disabled` after 5 consecutive failed deliveries (HTTP non-2xx or timeout) without alerting administrators. HookWatch intercepts delivery failures immediately, notifies your team, and lets you replay a test ping and reactivate the webhook in one click.

= Does HookWatch ever expose my WooCommerce webhook secrets in browser JavaScript? =
No. When you click **Replay Signed Test**, HookWatch loads the stored webhook secret strictly inside server-side PHP, computes the HMAC-SHA256 signature on the server, and never transmits stored secrets into admin HTML or browser JavaScript.

= How does alert cooldown protection work? =
If a downstream ERP or CRM goes down for 20 minutes while orders arrive, HookWatch caches a per-webhook transient lock for your configured cooldown period (e.g., 15 minutes) so you get one clean actionable alert instead of hundreds of duplicate notifications.

= Does HookWatch modify customer order data or resend real orders automatically? =
No. **Replay Signed Test** sends a harmless, clearly labeled synthetic test JSON payload (`"eosite_hookwatch_test": true`) signed with your webhook's real secret so you can verify connectivity safely without creating duplicate ERP orders.

= Is HookWatch compatible with WooCommerce HPOS and Cart/Checkout Blocks? =
Yes. HookWatch declares full compatibility with `custom_order_tables` (HPOS) and `cart_checkout_blocks`.

= How large can the delivery log grow in `wp_options`? =
HookWatch stores deliveries in a fixed 80-entry ring buffer with `autoload = false`, so it never bloats your `wp_options` autoload memory or database tables.

= Does HookWatch load any scripts or styles on the storefront? =
Never. All Studio assets enqueue strictly on `tools_page_eosite-hookwatch-for-woocommerce` inside WP-Admin.

= What happens when I uninstall HookWatch? =
Uninstalling removes all `eosite_wchw_*` options and cooldown transients cleanly with zero database leftovers.

== Screenshots ==

1. EOSITE HookWatch Studio showing active/paused webhook KPIs and 1-click Replay Signed Test & Re-enable actions.
2. Recent WooCommerce Webhook Delivery Log capturing topics, HTTP status codes, and delivery latency.
3. Interactive HMAC-SHA256 Signer, Verifier & Signed Payload Dispatcher Workbench.
4. Cooldown-protected Slack, Discord, and email failure alert configuration.

== Changelog ==

= 2.6.0 =
* Added pure in-memory RFC 4180 CSV Delivery Log Export (`admin_post_eosite_wchw_export_csv`) with spreadsheet formula-injection neutralization (`'`).
* Added per-topic failure breakdown and p95 delivery latency metrics to the Studio UI, Dashboard widget, REST `/settings`, and `wp eosite-wchw status`.
* Added Settings JSON Export/Import (`GET /eosite-wchw/v1/export-settings` & `POST /eosite-wchw/v1/import-settings`) plus Studio UI with optional webhook masking.

= 2.5.0 =
* Added **EOSITE HookWatch WC Status** WP-Admin Dashboard Widget (`wp_dashboard_setup`) displaying active vs. paused webhook counts and recent delivery failures at a glance.
* Expanded WordPress.org SEO documentation, WP-CLI reference, and FAQs; verified full WordPress 7.1 + PHP 8.3 Plugin Check compliance.

= 2.4.0 =
* Re-architected as modular **EOSITE HookWatch Monitor for WooCommerce** (`eosite-hookwatch-for-woocommerce`) with unified `eosite_wchw_` prefixing, `Requires Plugins: woocommerce` header, and REST API (`eosite-wchw/v1`).
* Fixed visible stray translator comment markup in admin KPI templates, added topic & delivery URL tracking, 1-click signed test replay, `WC_Webhook` API reactivation, dual Slack/Discord alert payloads with per-webhook cooldown, and `wp_safe_remote_post()` + `wp_http_validate_url()` hardening.

= 2.3.0 =
* Initial webhook delivery audit ring log, HMAC-SHA256 signature helper, and Site Health check.

== Upgrade Notice ==

= 2.6.0 =
Adds RFC 4180 CSV delivery log export, per-topic failure breakdown & p95 latency analytics, plus JSON Settings Export/Import.

= 2.5.0 =
Adds the EOSITE HookWatch WC Status WP-Admin Dashboard Widget for instant visibility into paused WooCommerce webhooks plus full WordPress 7.1 compatibility.
