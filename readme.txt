=== Webhook Sentinel for WooCommerce ===
Contributors: abdullahalshoyeb
Tags: woocommerce, webhooks, hmac, action scheduler, hpos
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Zero-bloat monitor for WooCommerce Action Scheduler webhook failures, Email & Slack streak alerts, HPOS/Blocks readiness & HMAC testing.

== Description ==

**Webhook Sentinel for WooCommerce** prevents silent CRM, ERP, LMS, and fulfillment webhook dropouts without adding frontend scripts or `wp_options` autoload bloat.

= Key Features =

* **Bounded Failure Ring Buffer (`autoload = no`):** Captures the latest 50 failed `woocommerce_webhook_delivery` attempts cleanly inside non-autoloaded options.
* **Email + Slack/Discord Streak Alerts:** Fires cooled-down alerts when consecutive delivery errors hit your configured threshold (`3` default).
* **HPOS & Checkout Blocks Ready:** Explicitly declares `custom_order_tables` and `cart_checkout_blocks` compatibility.
* **Local HMAC-SHA256 Test Vector Generator:** Compute live `X-WC-Webhook-Signature` Base64 digests right inside **Tools -> Webhook Sentinel**.
* **WP-CLI Diagnostics:** Run `wp eosite-webhook status` or `wp eosite-webhook clear`.

== Installation ==

1. Install and activate `webhook-sentinel-for-woocommerce.zip` alongside WooCommerce.
2. Configure alert thresholds, Email/Slack targets, or test HMAC signatures inside **Tools -> Webhook Sentinel**.

== Frequently Asked Questions ==

= Does Webhook Sentinel load scripts or styles on WooCommerce store pages? =
No. It hooks exclusively into backend `woocommerce_webhook_delivery` events and `wp-admin` Tools.

= Is it safe for High-Performance Order Storage (HPOS) stores? =
Yes—both `custom_order_tables` and `cart_checkout_blocks` compatibility are explicitly declared.

== Changelog ==

= 1.1.1 =
* Updated to standalone trademark-compliant slug `webhook-sentinel-for-woocommerce` and aligned `Contributors: abdullahalshoyeb`.

= 1.1.0 =
* Added Slack/Discord alert webhook support, Blocks compatibility, action link, and Plugin Check escaping.
