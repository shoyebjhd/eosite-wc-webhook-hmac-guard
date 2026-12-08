# EOSITE HookWatch Monitor for WooCommerce

[![Plugin CI](https://github.com/shoyebjhd/eosite-wc-webhook-hmac-guard/actions/workflows/ci.yml/badge.svg)](https://github.com/shoyebjhd/eosite-wc-webhook-hmac-guard/actions/workflows/ci.yml)
![WordPress 6.2–7.1](https://img.shields.io/badge/WordPress-6.2%E2%80%937.1-21759b?style=flat-square)
![PHP 7.4–8.3](https://img.shields.io/badge/PHP-7.4%E2%80%938.3-777bb4?style=flat-square)
![License GPLv2+](https://img.shields.io/badge/License-GPLv2%2B-10b981?style=flat-square)
![Release v2.6.0](https://img.shields.io/badge/Release-v2.6.0-6366f1?style=flat-square)

WooCommerce webhook failure monitor with per-topic failure breakdown, p95 latency telemetry, RFC 4180 CSV export, signed replay & HMAC workbench.

- **Direct WordPress Install ZIP (v2.6.0):** [eosite-hookwatch-for-woocommerce.zip](https://github.com/shoyebjhd/eosite-wc-webhook-hmac-guard/releases/latest/download/eosite-hookwatch-for-woocommerce.zip)
- **Try Live in Browser (WordPress Playground):** [Launch Interactive Demo](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/shoyebjhd/eosite-wc-webhook-hmac-guard/main/.wordpress-org/blueprints/blueprint.json)
- **EOSITE Open-Source Hub & Companion Tools:** [https://eosite.com/open-source/#eosite-hookwatch-for-woocommerce](https://eosite.com/open-source/#eosite-hookwatch-for-woocommerce)
- **Plugin Slug / Text Domain:** `eosite-hookwatch-for-woocommerce`
- **Author:** [Abdullah Al Shoyeb](https://eosite.com/about/) (`@abdullahalshoyeb` / `@shoyebjhd`)

## Highlights in v2.6.0

- In-Memory RFC 4180 CSV Delivery Log Export with spreadsheet formula neutralization, Per-Topic Failure & p95 Latency Telemetry, and JSON Blueprints
- WP Dashboard Status Widget, 80-event ring log, 1-click `WC_Webhook` reactivation, Replay Test, and HMAC-SHA256 workbench
- GitHub Actions PHP 7.4–8.3 CI + CORS-safe WordPress Playground (`git:directory`) live demo blueprint
- WordPress 7.1 + PHP 8.3 verified: 0 PCP errors, 0 warnings

## Quick Installation

1. Download the ready-to-install ZIP from the [Latest Release](https://github.com/shoyebjhd/eosite-wc-webhook-hmac-guard/releases/latest/download/eosite-hookwatch-for-woocommerce.zip).
2. In your WordPress Admin, open **Plugins -> Add New -> Upload Plugin**.
3. Upload `eosite-hookwatch-for-woocommerce.zip`, click **Install Now**, and activate.

For full documentation, FAQs, WP-CLI commands, and External Services disclosures, see [`readme.txt`](./readme.txt).

## License

Licensed under the [GNU General Public License v2 or later](https://www.gnu.org/licenses/gpl-2.0.html).
