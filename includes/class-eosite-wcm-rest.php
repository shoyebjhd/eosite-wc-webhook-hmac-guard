<?php
/**
 * Authenticated REST API endpoints for EOSITE Webhook Monitor for WooCommerce.
 *
 * @package Eosite_Webhook_Monitor_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Eosite_Wcm_Rest
 */
class Eosite_Wcm_Rest {

	/**
	 * Register REST init hook.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Shop manager or admin capability check.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Register routes under eosite-wcm/v1.
	 */
	public static function register_routes() {
		register_rest_route(
			'eosite-wcm/v1',
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_state' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'save_settings' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
			)
		);

		$post_routes = array(
			'/reenable'        => 'reenable',
			'/replay'          => 'replay',
			'/replay-order'    => 'replay_order',
			'/bulk'            => 'bulk',
			'/hmac'            => 'hmac_workbench',
			'/test-alert'      => 'test_alert',
			'/clear-log'       => 'clear_log',
			'/import-settings' => 'import_settings',
		);

		foreach ( $post_routes as $route => $cb ) {
			register_rest_route(
				'eosite-wcm/v1',
				$route,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, $cb ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				)
			);
		}

		register_rest_route(
			'eosite-wcm/v1',
			'/missed-orders',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'missed_orders' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			'eosite-wcm/v1',
			'/export-settings',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'export_settings' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/**
	 * Build fresh live state payload for SPA-style dashboard refreshes.
	 *
	 * @return array<string, mixed>
	 */
	private static function state_payload() {
		return array(
			'settings'  => Eosite_Wcm_Monitor::get_display_settings( true ),
			'kpis'      => Eosite_Wcm_Monitor::get_kpis(),
			'analytics' => Eosite_Wcm_Monitor::get_analytics_summary(),
			'webhooks'  => Eosite_Wcm_Monitor::list_webhooks(),
			'log'       => get_option( EOSITE_WCM_OPT_LOG, array() ),
		);
	}

	/**
	 * GET /settings
	 *
	 * @return WP_REST_Response
	 */
	public static function get_state() {
		return rest_ensure_response( self::state_payload() );
	}

	/**
	 * POST /settings
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function save_settings( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}
		$existing = Eosite_Wcm_Monitor::get_settings();
		$clean    = Eosite_Wcm_Monitor::sanitize_settings( is_array( $params ) ? $params : array(), $existing );
		update_option( EOSITE_WCM_OPT_CFG, $clean, false );

		return rest_ensure_response(
			array(
				'saved'    => true,
				'settings' => Eosite_Wcm_Monitor::get_display_settings( true ),
			)
		);
	}

	/**
	 * POST /reenable
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function reenable( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		$id     = isset( $params['webhook_id'] ) ? absint( $params['webhook_id'] ) : 0;
		$res    = Eosite_Wcm_Monitor::reenable_webhook( $id );
		return rest_ensure_response( array_merge( $res, self::state_payload() ) );
	}

	/**
	 * POST /replay
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function replay( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		$id     = isset( $params['webhook_id'] ) ? absint( $params['webhook_id'] ) : 0;
		$res    = Eosite_Wcm_Monitor::replay_test_delivery( $id );
		return rest_ensure_response( array_merge( $res, self::state_payload() ) );
	}

	/**
	 * POST /replay-order
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function replay_order( WP_REST_Request $request ) {
		$params   = (array) $request->get_json_params();
		$wh_id    = isset( $params['webhook_id'] ) ? absint( $params['webhook_id'] ) : 0;
		$order_id = isset( $params['order_id'] ) ? absint( $params['order_id'] ) : 0;
		$res      = Eosite_Wcm_Monitor::replay_order_delivery( $wh_id, $order_id );
		return rest_ensure_response( array_merge( $res, self::state_payload() ) );
	}

	/**
	 * POST /bulk
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function bulk( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		$action = sanitize_key( (string) ( $params['action'] ?? '' ) );
		$ids    = isset( $params['ids'] ) && is_array( $params['ids'] ) ? $params['ids'] : array();
		$res    = Eosite_Wcm_Monitor::run_bulk_action( $action, $ids );
		return rest_ensure_response( array_merge( $res, self::state_payload() ) );
	}

	/**
	 * GET /missed-orders
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function missed_orders( WP_REST_Request $request ) {
		$wh_id  = absint( $request->get_param( 'webhook_id' ) );
		$hours  = absint( $request->get_param( 'hours' ) );
		$orders = Eosite_Wcm_Monitor::get_missed_orders( $wh_id, $hours > 0 ? $hours : 72, 100 );
		return rest_ensure_response(
			array(
				'count'  => count( $orders ),
				'orders' => $orders,
			)
		);
	}

	/**
	 * POST /hmac — sign, verify, or optionally dispatch a signed payload.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function hmac_workbench( WP_REST_Request $request ) {
		$params    = (array) $request->get_json_params();
		$payload   = isset( $params['payload'] ) ? (string) $params['payload'] : '{}';
		$secret    = isset( $params['secret'] ) ? (string) $params['secret'] : '';
		$candidate = isset( $params['signature'] ) ? trim( (string) $params['signature'] ) : '';
		$dispatch  = ! empty( $params['dispatch'] );
		$dest_url  = isset( $params['destination_url'] ) ? trim( (string) $params['destination_url'] ) : '';

		$sig      = Eosite_Wcm_Monitor::sign_payload( $payload, $secret );
		$verified = '' !== $candidate ? Eosite_Wcm_Monitor::verify_signature( $payload, $secret, $candidate ) : null;
		$delivery = null;

		if ( $dispatch && '' !== $dest_url ) {
			$delivery = Eosite_Wcm_Monitor::dispatch_signed_request( $dest_url, $payload, $secret, 'eosite.workbench', 0 );
		}

		return rest_ensure_response(
			array(
				'signature' => $sig,
				'verified'  => $verified,
				'delivery'  => $delivery,
			)
		);
	}

	/**
	 * POST /test-alert
	 *
	 * @return WP_REST_Response
	 */
	public static function test_alert() {
		return rest_ensure_response( Eosite_Wcm_Monitor::maybe_send_alert( array(), 'test' ) );
	}

	/**
	 * POST /clear-log
	 *
	 * @return WP_REST_Response
	 */
	public static function clear_log() {
		Eosite_Wcm_Monitor::clear_log();
		return rest_ensure_response( array_merge( array( 'ok' => true ), self::state_payload() ) );
	}

	/**
	 * GET /export-settings
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function export_settings( WP_REST_Request $request ) {
		$mask_param = $request->get_param( 'mask' );
		$mask       = null === $mask_param ? true : ! in_array( strtolower( (string) $mask_param ), array( '0', 'false', 'no' ), true );
		return rest_ensure_response( Eosite_Wcm_Monitor::export_blueprint( $mask ) );
	}

	/**
	 * POST /import-settings
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import_settings( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			return new WP_Error( 'invalid_blueprint', __( 'Invalid JSON settings payload.', 'eosite-webhook-monitor-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$raw_settings = isset( $params['settings'] ) && is_array( $params['settings'] ) ? $params['settings'] : $params;
		if ( empty( $raw_settings ) || ! is_array( $raw_settings ) ) {
			return new WP_Error( 'empty_blueprint', __( 'Payload contains no recognizable settings.', 'eosite-webhook-monitor-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$existing = Eosite_Wcm_Monitor::get_settings();
		$clean    = Eosite_Wcm_Monitor::sanitize_settings( $raw_settings, $existing );
		update_option( EOSITE_WCM_OPT_CFG, $clean, false );

		return rest_ensure_response(
			array(
				'imported' => true,
				'settings' => Eosite_Wcm_Monitor::get_display_settings( true ),
			)
		);
	}
}
