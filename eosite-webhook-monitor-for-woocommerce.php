<?php
/**
 * Plugin Name:       EOSITE Webhook Monitor for WooCommerce
 * Plugin URI:        https://eosite.com/open-source/
 * Description:       WooCommerce webhook failure monitor with Action Scheduler auto-retries, transient/fatal classifier, order state guard, missed orders tracker & CSV, Telegram/Slack/Discord/email alerts, HMAC-SHA256 workbench, and Abilities API.
 * Version:           3.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Abdullah Al Shoyeb
 * Author URI:        https://eosite.com/about/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       eosite-webhook-monitor-for-woocommerce
 * Domain Path:       /languages
 *
 * @package Eosite_Webhook_Monitor_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EOSITE_WCM_VERSION', '3.0.0' );
define( 'EOSITE_WCM_SLUG', 'eosite-webhook-monitor-for-woocommerce' );
define( 'EOSITE_WCM_PATH', plugin_dir_path( __FILE__ ) );
define( 'EOSITE_WCM_URL', plugin_dir_url( __FILE__ ) );
define( 'EOSITE_WCM_BASENAME', plugin_basename( __FILE__ ) );
define( 'EOSITE_WCM_OPT_CFG', 'eosite_wcm_settings' );
define( 'EOSITE_WCM_OPT_LOG', 'eosite_wcm_delivery_log' );
define( 'EOSITE_WCM_OPT_RETRY_STATS', 'eosite_wcm_retry_stats' );

require_once EOSITE_WCM_PATH . 'includes/class-eosite-wcm-monitor.php';
require_once EOSITE_WCM_PATH . 'includes/class-eosite-wcm-health.php';
require_once EOSITE_WCM_PATH . 'includes/class-eosite-wcm-rest.php';
require_once EOSITE_WCM_PATH . 'includes/class-eosite-wcm-admin.php';
require_once EOSITE_WCM_PATH . 'includes/class-eosite-wcm-cli.php';

/**
 * Declare WooCommerce HPOS and Cart/Checkout Blocks compatibility.
 */
function eosite_wcm_declare_wc_compat() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'eosite_wcm_declare_wc_compat' );

/**
 * Retrieve plugin settings merged with defaults.
 *
 * @return array<string, mixed>
 */
function eosite_wcm_get_settings() {
	return Eosite_Wcm_Monitor::get_settings();
}

/**
 * Activation hook: seed non-autoloaded defaults cleanly.
 */
function eosite_wcm_activate() {
	if ( false === get_option( EOSITE_WCM_OPT_CFG, false ) ) {
		add_option( EOSITE_WCM_OPT_CFG, Eosite_Wcm_Monitor::get_default_settings(), '', false );
	}
	if ( false === get_option( EOSITE_WCM_OPT_RETRY_STATS, false ) ) {
		add_option( EOSITE_WCM_OPT_RETRY_STATS, array( 'queued' => 0, 'retried' => 0, 'recovered' => 0, 'skipped_stale' => 0 ), '', false );
	}
}
register_activation_hook( __FILE__, 'eosite_wcm_activate' );

/**
 * Deactivation hook: unschedule queued retry jobs cleanly.
 */
function eosite_wcm_deactivate() {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'eosite_wcm_retry_delivery', null, 'eosite-wcm' );
	}
	wp_clear_scheduled_hook( 'eosite_wcm_retry_delivery' );
}
register_deactivation_hook( __FILE__, 'eosite_wcm_deactivate' );

/**
 * Boot plugin modules.
 */
function eosite_wcm_boot() {
	Eosite_Wcm_Monitor::init();
	Eosite_Wcm_Health::init();
	Eosite_Wcm_Rest::init();
	if ( is_admin() ) {
		Eosite_Wcm_Admin::init();
	}
	Eosite_Wcm_Cli::init();
}
add_action( 'plugins_loaded', 'eosite_wcm_boot' );
