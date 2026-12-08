<?php
/**
 * Uninstall cleanup for EOSITE HookWatch Monitor for WooCommerce.
 *
 * @package Eosite_HookWatch_For_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'eosite_wchw_settings' );
delete_option( 'eosite_wchw_delivery_log' );
