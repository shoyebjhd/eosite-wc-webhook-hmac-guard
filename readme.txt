=== Webhook Sentinel for WooCommerce ===
Contributors: abdullahalshoyeb
Tags: woocommerce, webhooks, hmac, action scheduler, debugging
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce webhook failure monitor, Slack/Email alert guard, live paused hook inventory & interactive HMAC-SHA256 signature signer and test runner.

== Description ==

**Webhook Sentinel for WooCommerce** captures webhook delivery errors inside a compact, non-autoloaded ring buffer, alerts engineers before WooCommerce silently pauses broken webhooks, lists registered hook statuses, and includes an interactive `X-WC-Webhook-Signature` HMAC-SHA256 workbench with live endpoint test dispatch.

### Key Features

* **Bounded Failure Ring Buffer & Alert Threshold:** Logs up to 50 recent HTTP/transport webhook failures without bloating `wp_options` and fires Email/Slack/Discord alerts after consecutive failures.
* **Interactive HMAC-SHA256 Signer, Verifier & Live Dispatcher:** Compute valid WooCommerce base64 HMAC signatures locally, compare incoming headers against shared secrets, or dispatch a signed test JSON POST straight to any endpoint URL.
* **Registered WooCommerce Webhooks Inventory:** Inspect live `active` vs `paused` / `disabled` webhook states and accumulated failure counts in one screen.
* **HPOS, Blocks & WP-CLI Ready:** Cleanly compatible with High-Performance Order Storage (`custom_order_tables`) and includes `wp eosite-webhook` CLI diagnostics.

== Installation ==

1. Upload `webhook-sentinel-for-woocommerce.zip` via **Plugins -> Add New -> Upload Plugin** and activate.
2. Open **Tools -> Webhook Sentinel** inside `wp-admin`.

== Changelog ==

= 2.3.1 =
* Enforced wp_safe_remote_post with wp_http_validate_url on test webhook dispatch and added i18n translator comments.

= 2.3.0 =
* Added 1-click Re-Enable Paused Webhooks recovery action directly inside WP-Admin Studio header.

= 2.2.0 =
* Added WP-Admin mobile & tablet responsiveness (`<= 782px`) for HMAC signer/verifier panels and failure ring tables.

= 2.1.0 =
* Added live signed test webhook HTTP POST dispatcher directly inside the HMAC Workbench.

= 2.0.0 =
* Visual Studio dashboard with Delivery Health KPI, registered WooCommerce webhooks inventory, live HMAC signature verification comparator, and clean admin assets.
