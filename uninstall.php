<?php
/**
 * Uninstall cleanup for EOSITE Webhook Monitor for WooCommerce.
 *
 * @package Eosite_Webhook_Monitor_For_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'eosite_wcm_retry_delivery', null, 'eosite-wcm' );
}
wp_clear_scheduled_hook( 'eosite_wcm_retry_delivery' );

delete_option( 'eosite_wcm_settings' );
delete_option( 'eosite_wcm_delivery_log' );
delete_option( 'eosite_wcm_retry_stats' );

$eosite_wcm_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
if ( is_object( $eosite_wcm_wpdb ) && isset( $eosite_wcm_wpdb->options ) && method_exists( $eosite_wcm_wpdb, 'query' ) ) {
	$eosite_wcm_prefixes = array(
		'_transient_eosite_wcm_%',
		'_transient_timeout_eosite_wcm_%',
	);
	foreach ( $eosite_wcm_prefixes as $eosite_wcm_like ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of plugin-owned transients only.
		$eosite_wcm_wpdb->query(
			$eosite_wcm_wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s',
				$eosite_wcm_wpdb->options,
				$eosite_wcm_like
			)
		);
	}
}
