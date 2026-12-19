<?php
/**
 * WordPress Site Health checks, Debug Info & WordPress 6.9+ Abilities API integration.
 *
 * @package Eosite_Webhook_Monitor_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Eosite_Wcm_Health
 */
class Eosite_Wcm_Health {

	/**
	 * Register Site Health and Abilities API hooks.
	 */
	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'register_site_health_test' ) );
		add_filter( 'debug_information', array( __CLASS__, 'register_debug_info' ) );
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_ability_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	/**
	 * Register Site Health direct test for paused/failing WooCommerce webhooks.
	 *
	 * @param array<string, mixed> $tests Site Health tests.
	 * @return array<string, mixed>
	 */
	public static function register_site_health_test( $tests ) {
		$tests['direct']['eosite_wcm_webhook_health'] = array(
			'label' => __( 'EOSITE Webhook Monitor Health', 'eosite-webhook-monitor-for-woocommerce' ),
			'test'  => array( __CLASS__, 'site_health_callback' ),
		);
		return $tests;
	}

	/**
	 * Site Health test result callback.
	 *
	 * @return array<string, mixed>
	 */
	public static function site_health_callback() {
		$kpis      = Eosite_Wcm_Monitor::get_kpis();
		$analytics = Eosite_Wcm_Monitor::get_analytics_summary();

		if ( $kpis['paused'] > 0 ) {
			return array(
				'label'       => sprintf(
					/* translators: %d: number of paused or disabled webhooks */
					__( '%d WooCommerce webhook(s) are paused or disabled', 'eosite-webhook-monitor-for-woocommerce' ),
					absint( $kpis['paused'] )
				),
				'status'      => 'critical',
				'badge'       => array(
					'label' => __( 'WooCommerce', 'eosite-webhook-monitor-for-woocommerce' ),
					'color' => 'red',
				),
				'description' => '<p>' . esc_html__( 'WooCommerce disables webhooks after 5 consecutive failures. Open Tools -> Webhook Monitor to inspect missed orders, replay a signed test, and reactivate them.', 'eosite-webhook-monitor-for-woocommerce' ) . '</p>',
				'test'        => 'eosite_wcm_webhook_health',
			);
		}

		if ( (int) $analytics['fatal_count'] > 0 ) {
			return array(
				'label'       => sprintf(
					/* translators: %d: count of fatal delivery errors */
					__( '%d fatal WooCommerce webhook error(s) detected in recent log', 'eosite-webhook-monitor-for-woocommerce' ),
					absint( $analytics['fatal_count'] )
				),
				'status'      => 'recommended',
				'badge'       => array(
					'label' => __( 'WooCommerce', 'eosite-webhook-monitor-for-woocommerce' ),
					'color' => 'orange',
				),
				'description' => '<p>' . esc_html__( 'Fatal HTTP 4xx or TLS/SSL errors cannot be auto-retried. Review the Delivery Log inside Tools -> Webhook Monitor.', 'eosite-webhook-monitor-for-woocommerce' ) . '</p>',
				'test'        => 'eosite_wcm_webhook_health',
			);
		}

		return array(
			'label'       => __( 'All registered WooCommerce webhooks are active', 'eosite-webhook-monitor-for-woocommerce' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'WooCommerce', 'eosite-webhook-monitor-for-woocommerce' ),
				'color' => 'green',
			),
			'description' => '<p>' . esc_html__( 'No paused webhooks or fatal delivery errors detected.', 'eosite-webhook-monitor-for-woocommerce' ) . '</p>',
			'test'        => 'eosite_wcm_webhook_health',
		);
	}

	/**
	 * Add Site Health Debug Info panel.
	 *
	 * @param array<string, mixed> $info Existing debug info sections.
	 * @return array<string, mixed>
	 */
	public static function register_debug_info( $info ) {
		$cfg       = Eosite_Wcm_Monitor::get_settings();
		$kpis      = Eosite_Wcm_Monitor::get_kpis();
		$analytics = Eosite_Wcm_Monitor::get_analytics_summary();

		$info['eosite_wcm'] = array(
			'label'  => __( 'EOSITE Webhook Monitor for WooCommerce', 'eosite-webhook-monitor-for-woocommerce' ),
			'fields' => array(
				'version'          => array(
					'label' => __( 'Plugin Version', 'eosite-webhook-monitor-for-woocommerce' ),
					'value' => EOSITE_WCM_VERSION,
				),
				'active_webhooks'  => array(
					'label' => __( 'Active / Total Webhooks', 'eosite-webhook-monitor-for-woocommerce' ),
					'value' => sprintf( '%d / %d', $kpis['active'], $kpis['total'] ),
				),
				'pending_retries'  => array(
					'label' => __( 'Action Scheduler Pending Retries', 'eosite-webhook-monitor-for-woocommerce' ),
					'value' => (string) $kpis['pending_retries'],
				),
				'action_scheduler' => array(
					'label' => __( 'Action Scheduler Available', 'eosite-webhook-monitor-for-woocommerce' ),
					'value' => function_exists( 'as_schedule_single_action' ) ? 'Yes' : 'No (WP-Cron fallback)',
				),
				'auto_retry'       => array(
					'label' => __( 'Auto-Retry Queue', 'eosite-webhook-monitor-for-woocommerce' ),
					'value' => ! empty( $cfg['auto_retry'] ) ? sprintf( 'Enabled (max %d)', absint( $cfg['max_retries'] ) ) : 'Disabled',
				),
				'p95_latency'      => array(
					'label' => __( 'p95 / Avg Latency', 'eosite-webhook-monitor-for-woocommerce' ),
					'value' => sprintf( '%dms / %dms', $analytics['p95_latency_ms'], $analytics['avg_latency_ms'] ),
				),
			),
		);
		return $info;
	}

	/**
	 * Register WordPress 6.9+ Abilities API category.
	 */
	public static function register_ability_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			'eosite-woocommerce-webhooks',
			array(
				'label'       => __( 'WooCommerce Webhook Monitoring', 'eosite-webhook-monitor-for-woocommerce' ),
				'description' => __( 'Monitor, diagnose, replay, and recover WooCommerce webhooks safely.', 'eosite-webhook-monitor-for-woocommerce' ),
			)
		);
	}

	/**
	 * Return definitions for the 4 WordPress 6.9+ Abilities.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_ability_definitions() {
		return array(
			'eosite-wcm/status'        => array(
				'label'               => __( 'Get Webhook Health Status', 'eosite-webhook-monitor-for-woocommerce' ),
				'description'         => __( 'Returns WooCommerce webhook KPIs, pending Action Scheduler retries, and per-topic p95 latency.', 'eosite-webhook-monitor-for-woocommerce' ),
				'category'            => 'eosite-woocommerce-webhooks',
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'execute_callback'    => array( __CLASS__, 'ability_status' ),
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array( 'type' => 'object' ),
			),
			'eosite-wcm/reenable'      => array(
				'label'               => __( 'Re-enable Paused Webhook', 'eosite-webhook-monitor-for-woocommerce' ),
				'description'         => __( 'Reactivates a paused or auto-disabled WooCommerce webhook and resets its failure counter.', 'eosite-webhook-monitor-for-woocommerce' ),
				'category'            => 'eosite-woocommerce-webhooks',
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'execute_callback'    => array( __CLASS__, 'ability_reenable' ),
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'webhook_id' => array( 'type' => 'integer' ),
					),
					'required'   => array( 'webhook_id' ),
				),
				'output_schema'       => array( 'type' => 'object' ),
			),
			'eosite-wcm/replay-test'   => array(
				'label'               => __( 'Replay Signed Test Webhook', 'eosite-webhook-monitor-for-woocommerce' ),
				'description'         => __( 'Dispatches a safe synthetic HMAC-SHA256 signed test ping to a registered WooCommerce webhook.', 'eosite-webhook-monitor-for-woocommerce' ),
				'category'            => 'eosite-woocommerce-webhooks',
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'execute_callback'    => array( __CLASS__, 'ability_replay_test' ),
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'webhook_id' => array( 'type' => 'integer' ),
					),
					'required'   => array( 'webhook_id' ),
				),
				'output_schema'       => array( 'type' => 'object' ),
			),
			'eosite-wcm/missed-orders' => array(
				'label'               => __( 'List Potentially Missed Orders', 'eosite-webhook-monitor-for-woocommerce' ),
				'description'         => __( 'Lists recent HPOS-compatible WooCommerce orders created or updated during webhook downtime (emails masked).', 'eosite-webhook-monitor-for-woocommerce' ),
				'category'            => 'eosite-woocommerce-webhooks',
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'execute_callback'    => array( __CLASS__, 'ability_missed_orders' ),
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'webhook_id' => array( 'type' => 'integer' ),
						'hours'      => array( 'type' => 'integer' ),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
			),
		);
	}

	/**
	 * Register abilities on WordPress 6.9+ sites.
	 */
	public static function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::get_ability_definitions() as $name => $args ) {
			wp_register_ability( $name, $args );
		}
	}

	/**
	 * Capability check for Site Health & Abilities API callbacks.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Ability: status.
	 *
	 * @return array<string, mixed>
	 */
	public static function ability_status() {
		return array(
			'kpis'      => Eosite_Wcm_Monitor::get_kpis(),
			'analytics' => Eosite_Wcm_Monitor::get_analytics_summary(),
		);
	}

	/**
	 * Ability: reenable.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function ability_reenable( $input ) {
		return Eosite_Wcm_Monitor::reenable_webhook( absint( $input['webhook_id'] ?? 0 ) );
	}

	/**
	 * Ability: replay-test.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function ability_replay_test( $input ) {
		return Eosite_Wcm_Monitor::replay_test_delivery( absint( $input['webhook_id'] ?? 0 ) );
	}

	/**
	 * Ability: missed-orders.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function ability_missed_orders( $input ) {
		$wh_id  = absint( $input['webhook_id'] ?? 0 );
		$hours  = absint( $input['hours'] ?? 72 );
		$orders = Eosite_Wcm_Monitor::get_missed_orders( $wh_id, $hours > 0 ? $hours : 72, 50 );
		return array(
			'count'  => count( $orders ),
			'orders' => $orders,
		);
	}
}
