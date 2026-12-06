=== Webhook Sentinel for WooCommerce ===
Contributors: abdullahalshoyeb
Tags: woocommerce, webhooks, hmac, action scheduler, monitoring
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce webhook failure ring buffer, Slack/Email alert guard, live hook status table & HMAC-SHA256 signature signer/verifier.

== Description ==

**Webhook Sentinel for WooCommerce** captures webhook delivery failures cleanly, alerts store admins on consecutive outages, monitors registered hooks, and lets engineers compute/verify `X-WC-Webhook-Signature` HMAC headers locally.

== Installation ==

1. Upload `webhook-sentinel-for-woocommerce.zip` via **Plugins -> Add New -> Upload Plugin** and activate.
2. Open **Tools -> Webhook Sentinel** inside `wp-admin`.

== Changelog ==

= 2.0.0 =
* Visual Studio dashboard with Delivery Health KPI, registered WooCommerce webhooks inventory, live HMAC signature verification comparator, and clean admin assets.
* Fixed header compliance and WordPress 7.1 compatibility.
