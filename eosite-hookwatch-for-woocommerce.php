<?php
/**
 * Plugin Name:       EOSITE HookWatch Monitor for WooCommerce
 * Plugin URI:        https://eosite.com/open-source/
 * Description:       Real-time WooCommerce webhook failure monitor with topic & URL delivery audit log, 1-click WC_Webhook re-enable & signed test replay, HMAC-SHA256 signature workbench, Site Health alerts, and Slack, Discord & email notifications.
 * Version:           2.5.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Abdullah Al Shoyeb
 * Author URI:        https://eosite.com/about/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       eosite-hookwatch-for-woocommerce
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EOSITE_WCHW_VERSION', '2.5.0' );
define( 'EOSITE_WCHW_PATH', plugin_dir_path( __FILE__ ) );
define( 'EOSITE_WCHW_URL', plugin_dir_url( __FILE__ ) );
define( 'EOSITE_WCHW_BASENAME', plugin_basename( __FILE__ ) );
define( 'EOSITE_WCHW_OPT_CFG', 'eosite_wchw_settings' );
define( 'EOSITE_WCHW_OPT_LOG', 'eosite_wchw_delivery_log' );

require_once EOSITE_WCHW_PATH . 'includes/class-eosite-wchw-monitor.php';
require_once EOSITE_WCHW_PATH . 'includes/class-eosite-wchw-rest.php';
require_once EOSITE_WCHW_PATH . 'includes/class-eosite-wchw-admin.php';
require_once EOSITE_WCHW_PATH . 'includes/class-eosite-wchw-cli.php';

/**
 * Declare WooCommerce HPOS and Cart/Checkout Blocks compatibility.
 */
function eosite_wchw_declare_wc_compat() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'eosite_wchw_declare_wc_compat' );

/**
 * Retrieve HookWatch settings merged with defaults.
 *
 * @return array<string, mixed>
 */
function eosite_wchw_get_settings() {
	return Eosite_Wchw_Monitor::get_settings();
}

/**
 * Activation hook: seed non-autoloaded settings safely.
 */
function eosite_wchw_activate() {
	if ( false === get_option( EOSITE_WCHW_OPT_CFG, false ) ) {
		add_option( EOSITE_WCHW_OPT_CFG, Eosite_Wchw_Monitor::get_default_settings(), '', false );
	}
}
register_activation_hook( __FILE__, 'eosite_wchw_activate' );

/**
 * Boot HookWatch modules.
 */
function eosite_wchw_boot() {
	Eosite_Wchw_Monitor::init();
	Eosite_Wchw_Rest::init();
	if ( is_admin() ) {
		Eosite_Wchw_Admin::init();
	}
	Eosite_Wchw_Cli::init();
}
add_action( 'plugins_loaded', 'eosite_wchw_boot' );
