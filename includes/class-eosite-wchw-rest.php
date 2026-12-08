<?php
/**
 * REST API endpoints for EOSITE HookWatch Monitor for WooCommerce.
 *
 * @package Eosite_HookWatch_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Eosite_Wchw_Rest
 */
class Eosite_Wchw_Rest {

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
	 * Register routes under eosite-wchw/v1.
	 */
	public static function register_routes() {
		register_rest_route(
			'eosite-wchw/v1',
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

		register_rest_route(
			'eosite-wchw/v1',
			'/reenable',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'reenable' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			'eosite-wchw/v1',
			'/replay',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'replay' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			'eosite-wchw/v1',
			'/hmac',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'hmac_workbench' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			'eosite-wchw/v1',
			'/test-alert',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'test_alert' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			'eosite-wchw/v1',
			'/export-settings',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'export_settings' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);

		register_rest_route(
			'eosite-wchw/v1',
			'/import-settings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'import_settings' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/**
	 * GET /settings
	 *
	 * @return WP_REST_Response
	 */
	public static function get_state() {
		return rest_ensure_response(
			array(
				'settings'  => Eosite_Wchw_Monitor::get_settings(),
				'kpis'      => Eosite_Wchw_Monitor::get_kpis(),
				'analytics' => Eosite_Wchw_Monitor::get_analytics_summary(),
				'webhooks'  => Eosite_Wchw_Monitor::list_webhooks(),
				'log'       => get_option( EOSITE_WCHW_OPT_LOG, array() ),
			)
		);
	}

	/**
	 * POST /settings
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public static function save_settings( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}
		$existing = Eosite_Wchw_Monitor::get_settings();
		$clean    = Eosite_Wchw_Monitor::sanitize_settings( is_array( $params ) ? $params : array(), $existing );
		update_option( EOSITE_WCHW_OPT_CFG, $clean, false );

		return rest_ensure_response(
			array(
				'saved'    => true,
				'settings' => $clean,
			)
		);
	}

	/**
	 * POST /reenable
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public static function reenable( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$id     = isset( $params['webhook_id'] ) ? absint( $params['webhook_id'] ) : 0;
		$res    = Eosite_Wchw_Monitor::reenable_webhook( $id );
		$res['webhooks'] = Eosite_Wchw_Monitor::list_webhooks();
		return rest_ensure_response( $res );
	}

	/**
	 * POST /replay
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public static function replay( WP_REST_Request $request ) {
		$params     = $request->get_json_params();
		$id         = isset( $params['webhook_id'] ) ? absint( $params['webhook_id'] ) : 0;
		$res        = Eosite_Wchw_Monitor::replay_test_delivery( $id );
		$res['log'] = get_option( EOSITE_WCHW_OPT_LOG, array() );
		return rest_ensure_response( $res );
	}

	/**
	 * POST /hmac — sign, verify, or optionally dispatch a signed payload.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public static function hmac_workbench( WP_REST_Request $request ) {
		$params    = $request->get_json_params();
		$payload   = isset( $params['payload'] ) ? (string) $params['payload'] : '{}';
		$secret    = isset( $params['secret'] ) ? (string) $params['secret'] : '';
		$candidate = isset( $params['signature'] ) ? trim( (string) $params['signature'] ) : '';
		$dispatch  = ! empty( $params['dispatch'] );
		$dest_url  = isset( $params['destination_url'] ) ? trim( (string) $params['destination_url'] ) : '';

		$sig      = Eosite_Wchw_Monitor::sign_payload( $payload, $secret );
		$verified = '' !== $candidate ? Eosite_Wchw_Monitor::verify_signature( $payload, $secret, $candidate ) : null;
		$delivery = null;

		if ( $dispatch && '' !== $dest_url ) {
			$delivery = Eosite_Wchw_Monitor::dispatch_signed_request( $dest_url, $payload, $secret, 'eosite.workbench', 0 );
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
		return rest_ensure_response( Eosite_Wchw_Monitor::maybe_send_failure_alert( array(), true ) );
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
		return rest_ensure_response( Eosite_Wchw_Monitor::export_blueprint( $mask ) );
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
			return new WP_Error( 'invalid_blueprint', __( 'Invalid JSON settings payload.', 'eosite-hookwatch-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$raw_settings = isset( $params['settings'] ) && is_array( $params['settings'] ) ? $params['settings'] : $params;
		if ( empty( $raw_settings ) || ! is_array( $raw_settings ) ) {
			return new WP_Error( 'empty_blueprint', __( 'Payload contains no recognizable settings.', 'eosite-hookwatch-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$existing = Eosite_Wchw_Monitor::get_settings();
		$clean    = Eosite_Wchw_Monitor::sanitize_settings( $raw_settings, $existing );
		update_option( EOSITE_WCHW_OPT_CFG, $clean, false );

		return rest_ensure_response(
			array(
				'imported' => true,
				'settings' => $clean,
			)
		);
	}
}
