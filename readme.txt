=== Webhook Sentinel for WooCommerce ===
Contributors: abdullahalshoyeb
Tags: woocommerce, webhooks, hmac, action-scheduler, hpos
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Zero-bloat monitor for WooCommerce Action Scheduler webhook failures, Email & Slack streak alerts, HPOS/Blocks compatibility & HMAC verification.

== Description ==

**Webhook Sentinel for WooCommerce** prevents silent order and CRM/ERP webhook dropouts without adding frontend overhead or `wp_options` autoload bloat.

= Key Features =

* **Bounded Failure Ring Buffer (`autoload = no`):** Captures the latest 50 failed `woocommerce_webhook_delivery` events cleanly in non-autoloaded storage.
* **Email + Slack/Discord Streak Alerts:** Sends cooled-down notifications when consecutive webhook failures hit your threshold (`3` default).
* **HPOS & Blocks Ready:** Explicitly declares `custom_order_tables` and `cart_checkout_blocks` compatibility for modern WooCommerce installs.
* **Local HMAC-SHA256 Test Vector Generator:** Verify `X-WC-Webhook-Signature` hashes right inside **Tools -> WC Webhook Guard** (or use the browser tool at https://eosite.com/tools/wc-webhook-inspector/).
* **WP-CLI Diagnostics:** Run `wp eosite-webhook status` or `wp eosite-webhook clear`.

== Installation ==

1. Upload `eosite-wc-webhook-hmac-guard` to `/wp-content/plugins/` or install the `.zip` from **Plugins -> Add New**.
2. Activate the plugin and visit **Tools -> WC Webhook Guard**.

== Frequently Asked Questions ==

= Does this plugin add frontend scripts or slow down checkout? =
No. It hooks strictly into background `woocommerce_webhook_delivery` events and `wp-admin` Tools screens.

= Is it compatible with WooCommerce High-Performance Order Storage (HPOS)? =
Yes, both `custom_order_tables` and `cart_checkout_blocks` compatibility are declared cleanly.

== Changelog ==

= 1.1.1 =
* WordPress.org branding & Plugin Check compliance update.

= 1.1.0 =
* Added optional Slack/Discord webhook failure alerts, `cart_checkout_blocks` declaration, Plugins list action link, full i18n escaping, and WordPress.org Plugin Check hardening.

= 1.0.0 =
* Initial release with bounded failure log, streak email alerts, HPOS compatibility, HMAC tester, and WP-CLI support.

