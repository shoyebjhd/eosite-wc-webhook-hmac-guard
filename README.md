# EOSITE Webhook Monitor for WooCommerce

[![Plugin CI](https://github.com/shoyebjhd/eosite-wc-webhook-hmac-guard/actions/workflows/ci.yml/badge.svg)](https://github.com/shoyebjhd/eosite-wc-webhook-hmac-guard/actions/workflows/ci.yml)
![WordPress 6.2–7.2](https://img.shields.io/badge/WordPress-6.2%E2%80%937.2-21759b?style=flat-square)
![PHP 7.4–8.3](https://img.shields.io/badge/PHP-7.4%E2%80%938.3-777bb4?style=flat-square)
![WooCommerce HPOS](https://img.shields.io/badge/WooCommerce-HPOS%20%26%20Blocks-059669?style=flat-square)
![License GPLv2+](https://img.shields.io/badge/License-GPLv2%2B-059669?style=flat-square)
![Release v3.0.0](https://img.shields.io/badge/Release-v3.0.0-0f172a?style=flat-square)

**All-in-one WooCommerce webhook reliability console** featuring Action Scheduler exponential-backoff retries, transient vs. fatal error classification, HPOS-safe order state mismatch guard, missed-order tracking & replay, pre-failure & auto-recovery alerts across **Telegram / Slack / Discord / Email**, and an interactive **HMAC-SHA256 Workbench** with PHP, Node.js, and Python receiver snippets.

- **WordPress.org Plugin Directory:** [`wordpress.org/plugins/eosite-webhook-monitor-for-woocommerce`](https://wordpress.org/plugins/eosite-webhook-monitor-for-woocommerce/)
- **Direct WordPress.org Install ZIP (v3.0.0):** [`eosite-webhook-monitor-for-woocommerce.latest-stable.zip`](https://downloads.wordpress.org/plugin/eosite-webhook-monitor-for-woocommerce.latest-stable.zip) ([GitHub Release](https://github.com/shoyebjhd/eosite-wc-webhook-hmac-guard/releases/latest/download/eosite-webhook-monitor-for-woocommerce.zip))
- **Plugin Slug / Text Domain:** `eosite-webhook-monitor-for-woocommerce`
- **Author:** [Abdullah Al Shoyeb](https://eosite.com/about/) (`@abdullahalshoyeb` / `@shoyebjhd`)

---

## Why EOSITE Webhook Monitor for WooCommerce?

| Capability | EOSITE Webhook Monitor | Webhook Recovery | Hookvigil | WebhookX |
| :--- | :---: | :---: | :---: | :---: |
| **Action Scheduler Exponential Backoff Retries** | Built-In | Built-In | — | — |
| **Transient vs. Fatal Error Classifier** | Built-In | Built-In | — | — |
| **Order State Mismatch Guard (HPOS-Safe)** | Built-In | Built-In | — | — |
| **`X-Idempotency-Key` Header on Retries/Replays** | Built-In | Built-In | — | — |
| **Pre-Failure Early Warning + Auto-Recovery Alerts** | Built-In | — | Warning Only | — |
| **Telegram + Slack + Discord + Email Alerts** | All 4 | — | Email / TG / Slack | — |
| **Missed Orders Tracker, Masked CSV & 2-Step Replay** | Built-In | Replay | Missed CSV | Manual |
| **150-Event Log + Redacted Response Snippet Drawer** | Built-In | Log | — | Full Log |
| **HMAC-SHA256 Workbench + PHP/Node/Python Snippets** | Built-In | — | — | — |
| **Bulk Actions, WP-CLI & WordPress 6.9+ Abilities API** | Built-In | Bulk | — | — |
| **Zero Custom DB Tables** | Yes | Custom Table | — | Custom Table |

---

## Screenshots

### 1. Webhooks & Queue Console
![Webhooks & Queue Console](.wordpress-org/screenshot-1.png)

### 2. Delivery Audit Log, Per-Topic p95 & Redacted Inspection Drawer
![Delivery Audit Log](.wordpress-org/screenshot-2.png)

### 3. Missed Orders Tracker (HPOS-Safe) & Real Order Replay
![Missed Orders Tracker](.wordpress-org/screenshot-3.png)

### 4. HMAC-SHA256 Workbench & Receiver Code Snippets
![HMAC-SHA256 Workbench](.wordpress-org/screenshot-4.png)

### 5. Alerts & Retries (Action Scheduler Backoff, Telegram, Slack, Discord & Email)
![Alerts & Retries](.wordpress-org/screenshot-5.png)

---

## WP-CLI Reference

```bash
wp eosite-wcm status
wp eosite-wcm reenable <webhook_id>
wp eosite-wcm replay <webhook_id>
wp eosite-wcm replay-order <webhook_id> <order_id>
wp eosite-wcm retry-failed
wp eosite-wcm missed-orders [--webhook=<id>] [--hours=72]
wp eosite-wcm clear-log
```

## License

GPLv2 or later — see [LICENSE](LICENSE).
