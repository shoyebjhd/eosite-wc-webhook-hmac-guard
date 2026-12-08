<?php
/**
 * WP-CLI commands for EOSITE HookWatch Monitor for WooCommerce.
 *
 * @package Eosite_HookWatch_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Eosite_Wchw_Cli
 */
class Eosite_Wchw_Cli {

	/**
	 * Register WP-CLI command namespace.
	 */
	public static function init() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'eosite-wchw', __CLASS__ );
		}
	}

	/**
	 * List WooCommerce webhook health KPIs and statuses.
	 *
	 * ## EXAMPLES
	 *     wp eosite-wchw status
	 */
	public function status() {
		$kpis      = Eosite_Wchw_Monitor::get_kpis();
		$analytics = Eosite_Wchw_Monitor::get_analytics_summary();
		WP_CLI::log( sprintf( 'EOSITE HookWatch v%s | Total: %d | Active: %d | Paused/Disabled: %d | Logged Failures: %d | p95 Latency: %dms', EOSITE_WCHW_VERSION, $kpis['total'], $kpis['active'], $kpis['paused'], $kpis['failures'], $analytics['p95_latency_ms'] ) );
	}

	/**
	 * Reactivate a paused WooCommerce webhook and reset its failure counter.
	 *
	 * ## OPTIONS
	 * <id>
	 * : WooCommerce webhook ID.
	 *
	 * ## EXAMPLES
	 *     wp eosite-wchw reenable 12
	 *
	 * @param array<int, string> $args Positional CLI args.
	 */
	public function reenable( $args ) {
		$id  = isset( $args[0] ) ? absint( $args[0] ) : 0;
		$res = Eosite_Wchw_Monitor::reenable_webhook( $id );
		if ( ! empty( $res['ok'] ) ) {
			WP_CLI::success( (string) $res['message'] );
		} else {
			WP_CLI::error( (string) $res['message'] );
		}
	}

	/**
	 * Dispatch a signed synthetic test ping to a registered WooCommerce webhook.
	 *
	 * ## OPTIONS
	 * <id>
	 * : WooCommerce webhook ID.
	 *
	 * ## EXAMPLES
	 *     wp eosite-wchw replay 12
	 *
	 * @param array<int, string> $args Positional CLI args.
	 */
	public function replay( $args ) {
		$id  = isset( $args[0] ) ? absint( $args[0] ) : 0;
		$res = Eosite_Wchw_Monitor::replay_test_delivery( $id );
		if ( ! empty( $res['ok'] ) ) {
			WP_CLI::success( (string) $res['message'] );
		} else {
			WP_CLI::error( (string) $res['message'] );
		}
	}
}
