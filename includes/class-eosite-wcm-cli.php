<?php
/**
 * WP-CLI commands for EOSITE Webhook Monitor for WooCommerce.
 *
 * @package Eosite_Webhook_Monitor_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Eosite_Wcm_Cli
 */
class Eosite_Wcm_Cli {

	/**
	 * Register WP-CLI command namespace.
	 */
	public static function init() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'eosite-wcm', __CLASS__ );
		}
	}

	/**
	 * List WooCommerce webhook health KPIs, retries, and latency metrics.
	 *
	 * ## EXAMPLES
	 *     wp eosite-wcm status
	 */
	public function status() {
		$kpis      = Eosite_Wcm_Monitor::get_kpis();
		$analytics = Eosite_Wcm_Monitor::get_analytics_summary();
		WP_CLI::log(
			sprintf(
				'EOSITE Webhook Monitor v%s | Total: %d | Active: %d | Paused: %d | Pending Retries: %d | Failures: %d (T:%d F:%d) | p95: %dms',
				EOSITE_WCM_VERSION,
				$kpis['total'],
				$kpis['active'],
				$kpis['paused'],
				$kpis['pending_retries'],
				$kpis['failures'],
				$analytics['transient_count'],
				$analytics['fatal_count'],
				$analytics['p95_latency_ms']
			)
		);
	}

	/**
	 * Reactivate a paused WooCommerce webhook and reset its failure counter and streak.
	 *
	 * ## OPTIONS
	 * <id>
	 * : WooCommerce webhook ID.
	 *
	 * ## EXAMPLES
	 *     wp eosite-wcm reenable 12
	 *
	 * @param array<int, string> $args Positional CLI args.
	 */
	public function reenable( $args ) {
		$id  = isset( $args[0] ) ? absint( $args[0] ) : 0;
		$res = Eosite_Wcm_Monitor::reenable_webhook( $id );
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
	 *     wp eosite-wcm replay 12
	 *
	 * @param array<int, string> $args Positional CLI args.
	 */
	public function replay( $args ) {
		$id  = isset( $args[0] ) ? absint( $args[0] ) : 0;
		$res = Eosite_Wcm_Monitor::replay_test_delivery( $id );
		if ( ! empty( $res['ok'] ) ) {
			WP_CLI::success( (string) $res['message'] );
		} else {
			WP_CLI::error( (string) $res['message'] );
		}
	}

	/**
	 * Replay a real WooCommerce order webhook payload with X-Idempotency-Key.
	 *
	 * ## OPTIONS
	 * <webhook_id>
	 * : WooCommerce webhook ID.
	 * <order_id>
	 * : WooCommerce order ID.
	 *
	 * @subcommand replay-order
	 * @param array<int, string> $args Positional CLI args.
	 */
	public function replay_order( $args ) {
		$wh_id    = isset( $args[0] ) ? absint( $args[0] ) : 0;
		$order_id = isset( $args[1] ) ? absint( $args[1] ) : 0;
		$res      = Eosite_Wcm_Monitor::replay_order_delivery( $wh_id, $order_id );
		if ( ! empty( $res['ok'] ) ) {
			WP_CLI::success( (string) $res['message'] );
		} else {
			WP_CLI::error( (string) $res['message'] );
		}
	}

	/**
	 * Retry all paused or failing registered webhooks with a signed test ping.
	 *
	 * @subcommand retry-failed
	 */
	public function retry_failed() {
		$res = Eosite_Wcm_Monitor::run_bulk_action( 'retry_failed' );
		WP_CLI::success( (string) $res['message'] );
	}

	/**
	 * List potentially missed orders updated within the lookback window.
	 *
	 * ## OPTIONS
	 * [--webhook=<id>]
	 * : Optional webhook ID to anchor since last success.
	 * [--hours=<hours>]
	 * : Lookback window in hours. Default: 72.
	 *
	 * @subcommand missed-orders
	 * @param array<int, string>   $args       Positional args.
	 * @param array<string, mixed> $assoc_args Flag args.
	 */
	public function missed_orders( $args, $assoc_args ) {
		unset( $args );
		$wh_id  = absint( $assoc_args['webhook'] ?? 0 );
		$hours  = absint( $assoc_args['hours'] ?? 72 );
		$orders = Eosite_Wcm_Monitor::get_missed_orders( $wh_id, $hours > 0 ? $hours : 72, 100 );
		WP_CLI::log( sprintf( 'Found %d order(s) updated in window.', count( $orders ) ) );
		foreach ( $orders as $o ) {
			WP_CLI::log( sprintf( '  #%s | %s | %s %s | %s | %s', $o['number'], $o['status'], $o['total'], $o['currency'], $o['customer_masked'], $o['date_gmt'] ) );
		}
	}

	/**
	 * Clear the captured delivery log ring buffer.
	 *
	 * @subcommand clear-log
	 */
	public function clear_log() {
		Eosite_Wcm_Monitor::clear_log();
		WP_CLI::success( 'Delivery log cleared.' );
	}
}
