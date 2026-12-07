<?php
/**
 * Plugin Name:       Webhook Sentinel for WooCommerce
 * Plugin URI:        https://eosite.com/open-source/
 * Description:       Monitors WooCommerce Action Scheduler webhook deliveries inside a non-autoloaded ring buffer, dispatches Email & Slack/Discord alerts after consecutive failures, lists live WooCommerce webhook states, and includes a built-in HMAC-SHA256 signature signer & verifier workbench.
 * Version:           2.3.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 * WC tested up to:   9.8
 * Author:            Abdullah Al Shoyeb
 * Author URI:        https://eosite.com/about/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       webhook-sentinel-for-woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EOSITE_WH_GUARD_VERSION', '2.3.1' );
define( 'WSENT_URL', plugin_dir_url( __FILE__ ) );
define( 'EOSITE_WH_GUARD_LOG_OPT', 'eosite_wh_guard_ring_log' );
define( 'EOSITE_WH_GUARD_SETTINGS_OPT', 'eosite_wh_guard_settings' );
define( 'EOSITE_WH_GUARD_STREAK_OPT', 'eosite_wh_guard_fail_streak' );

function eosite_wh_guard_declare_wc_compat() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'eosite_wh_guard_declare_wc_compat' );

function eosite_wh_guard_action_links( $links ) {
	array_unshift(
		$links,
		sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'tools.php?page=eosite-wc-webhook-guard' ) ),
			esc_html__( 'Webhook Sentinel Studio', 'webhook-sentinel-for-woocommerce' )
		)
	);
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'eosite_wh_guard_action_links' );

/**
 * Retrieve plugin settings with zero-bloat defaults.
 *
 * @return array<string, mixed>
 */
function eosite_wh_guard_get_settings() {
	$defaults = array(
		'alert_threshold' => 3,
		'alert_email'     => (string) get_option( 'admin_email', '' ),
		'slack_webhook'   => '',
		'max_ring_size'   => 50,
	);
	$saved = get_option( EOSITE_WH_GUARD_SETTINGS_OPT, array() );
	return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
}

/**
 * Record failed WooCommerce webhook deliveries cleanly.
 */
function eosite_wh_guard_record_delivery( $http_args, $response, $duration, $arg, $webhook_id ) {
	$code       = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	$is_failure = is_wp_error( $response ) || 0 === $code || $code >= 400;

	if ( ! $is_failure ) {
		if ( (int) get_option( EOSITE_WH_GUARD_STREAK_OPT, 0 ) > 0 ) {
			update_option( EOSITE_WH_GUARD_STREAK_OPT, 0, false );
		}
		return;
	}

	$settings = eosite_wh_guard_get_settings();
	$max_rows = max( 10, min( 100, (int) $settings['max_ring_size'] ) );
	$log      = get_option( EOSITE_WH_GUARD_LOG_OPT, array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}

	$msg = is_wp_error( $response )
		? $response->get_error_message()
		: ( 'HTTP ' . $code . ' (' . round( (float) $duration * 1000 ) . 'ms)' );

	array_unshift(
		$log,
		array(
			'ts'         => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'webhook_id' => (int) $webhook_id,
			'arg'        => is_scalar( $arg ) ? sanitize_text_field( (string) $arg ) : '',
			'code'       => $code,
			'message'    => sanitize_text_field( substr( $msg, 0, 180 ) ),
		)
	);

	update_option( EOSITE_WH_GUARD_LOG_OPT, array_slice( $log, 0, $max_rows ), false );

	$streak = (int) get_option( EOSITE_WH_GUARD_STREAK_OPT, 0 ) + 1;
	update_option( EOSITE_WH_GUARD_STREAK_OPT, $streak, false );

	$threshold = max( 1, (int) $settings['alert_threshold'] );
	if ( $streak >= $threshold && ! get_transient( 'eosite_wh_guard_alert_cooldown' ) ) {
		$site    = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$subject = sprintf( '[%s] WooCommerce Webhook Alert (%d consecutive failures)', $site, $streak );
		$body    = sprintf(
			"Webhook ID: %d\nStatus: %s\nConsecutive Failures: %d\nInspect in WordPress -> Tools -> Webhook Sentinel.",
			(int) $webhook_id,
			$msg,
			$streak
		);
		$to = sanitize_email( (string) $settings['alert_email'] );
		if ( '' !== $to ) {
			wp_mail( $to, $subject, $body );
		}
		$slack = esc_url_raw( (string) $settings['slack_webhook'] );
		if ( '' !== $slack && 0 === stripos( $slack, 'https://' ) ) {
			wp_remote_post(
				$slack,
				array(
					'timeout'  => 4,
					'blocking' => false,
					'headers'  => array( 'Content-Type' => 'application/json' ),
					'body'     => wp_json_encode( array( 'text' => $subject . "\n" . $body ) ),
				)
			);
		}
		set_transient( 'eosite_wh_guard_alert_cooldown', 1, 30 * MINUTE_IN_SECONDS );
	}
}
add_action( 'woocommerce_webhook_delivery', 'eosite_wh_guard_record_delivery', 10, 5 );

function eosite_wh_guard_admin_menu() {
	add_management_page(
		__( 'Webhook Sentinel Studio', 'webhook-sentinel-for-woocommerce' ),
		__( 'Webhook Sentinel', 'webhook-sentinel-for-woocommerce' ),
		'manage_options',
		'eosite-wc-webhook-guard',
		'eosite_wh_guard_render_admin_page'
	);
}
add_action( 'admin_menu', 'eosite_wh_guard_admin_menu' );

add_action(
	'admin_enqueue_scripts',
	static function ( $hook ) {
		if ( 'tools_page_eosite-wc-webhook-guard' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wsent-admin', WSENT_URL . 'assets/admin.css', array(), EOSITE_WH_GUARD_VERSION );
		wp_enqueue_script( 'wsent-admin', WSENT_URL . 'assets/admin.js', array(), EOSITE_WH_GUARD_VERSION, true );
		wp_localize_script(
			'wsent-admin',
			'WSENT_DATA',
			array(
				'copied' => __( 'HMAC Signature copied to clipboard!', 'webhook-sentinel-for-woocommerce' ),
			)
		);
	}
);

/**
 * Render Tools -> Webhook Sentinel Studio dashboard.
 */
function eosite_wh_guard_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$notice_msg = '';

	if ( isset( $_POST['eosite_wh_save_settings'] ) && check_admin_referer( 'eosite_wh_guard_save' ) ) {
		update_option(
			EOSITE_WH_GUARD_SETTINGS_OPT,
			array(
				'alert_threshold' => isset( $_POST['alert_threshold'] ) ? max( 1, min( 20, absint( wp_unslash( $_POST['alert_threshold'] ) ) ) ) : 3,
				'alert_email'     => isset( $_POST['alert_email'] ) ? sanitize_email( wp_unslash( $_POST['alert_email'] ) ) : '',
				'slack_webhook'   => isset( $_POST['slack_webhook'] ) ? esc_url_raw( wp_unslash( $_POST['slack_webhook'] ) ) : '',
				'max_ring_size'   => 50,
			),
			false
		);
		$notice_msg = __( 'Webhook guard settings saved.', 'webhook-sentinel-for-woocommerce' );
	}

	if ( isset( $_POST['eosite_wh_clear_log'] ) && check_admin_referer( 'eosite_wh_guard_clear' ) ) {
		update_option( EOSITE_WH_GUARD_LOG_OPT, array(), false );
		update_option( EOSITE_WH_GUARD_STREAK_OPT, 0, false );
		$notice_msg = __( 'Failure ring buffer cleared.', 'webhook-sentinel-for-woocommerce' );
	}

	if ( isset( $_POST['eosite_wh_reenable_hooks'] ) && check_admin_referer( 'eosite_wh_guard_reenable' ) ) {
		global $wpdb;
		$wh_tbl = $wpdb->prefix . 'wc_webhooks';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wh_tbl ) ) === $wh_tbl ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$updated_hooks = (int) $wpdb->query( "UPDATE {$wh_tbl} SET status = 'active', failure_count = 0 WHERE status IN ('paused','disabled')" );
			/* translators: %d: count of WooCommerce webhooks restored to active state. */
			$notice_msg    = sprintf( __( 'Restored %d paused/disabled webhook(s) to active status.', 'webhook-sentinel-for-woocommerce' ), $updated_hooks );
		}
	}

	$hmac_out  = '';
	$sig_match = '';
	if ( isset( $_POST['eosite_wh_test_hmac'] ) && check_admin_referer( 'eosite_wh_guard_hmac' ) ) {
		$test_secret  = isset( $_POST['test_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['test_secret'] ) ) : '';
		$test_payload = isset( $_POST['test_payload'] ) ? (string) wp_unslash( $_POST['test_payload'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$expected_sig = isset( $_POST['verify_sig'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['verify_sig'] ) ) ) : '';
		$hmac_out     = base64_encode( hash_hmac( 'sha256', $test_payload, $test_secret, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		if ( '' !== $expected_sig ) {
			$sig_match = hash_equals( $hmac_out, $expected_sig ) ? 'MATCH' : 'MISMATCH';
		}
		$probe_endpoint = isset( $_POST['test_target_url'] ) ? esc_url_raw( wp_unslash( $_POST['test_target_url'] ) ) : '';
		if ( '' !== $probe_endpoint ) {
			$wh_rsp = wp_http_validate_url( $probe_endpoint )
				? wp_safe_remote_post(
					$probe_endpoint,
					array(
						'timeout' => 5,
						'headers' => array(
							'Content-Type'           => 'application/json',
							'X-WC-Webhook-Signature' => $hmac_out,
						),
						'body'    => $test_payload,
					)
				)
				: new WP_Error( 'invalid_url', __( 'Blocked disallowed target webhook URL.', 'webhook-sentinel-for-woocommerce' ) );
			$wh_code    = is_wp_error( $wh_rsp ) ? $wh_rsp->get_error_message() : (string) wp_remote_retrieve_response_code( $wh_rsp );
			/* translators: %s: HTTP status code or error message from test webhook endpoint. */
			$notice_msg = sprintf( __( 'Test webhook dispatched -> Response: %s', 'webhook-sentinel-for-woocommerce' ), $wh_code );
		}
	}

	$settings = eosite_wh_guard_get_settings();
	$log      = get_option( EOSITE_WH_GUARD_LOG_OPT, array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	$streak  = (int) get_option( EOSITE_WH_GUARD_STREAK_OPT, 0 );
	$wc_hooks = array();
	if ( class_exists( 'WC_Data_Store' ) ) {
		global $wpdb;
		$wh_table = $wpdb->prefix . 'wc_webhooks';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wh_table ) ) === $wh_table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wc_hooks = $wpdb->get_results( "SELECT webhook_id, name, status, topic, failure_count FROM {$wh_table} ORDER BY webhook_id DESC LIMIT 20", ARRAY_A );
		}
	}
	$health_pct = max( 10, 100 - min( 90, $streak * 15 ) );
	?>
	<div class="wrap ws-studio">
		<div class="ws-toast <?php echo '' !== $notice_msg ? 'is-visible' : ''; ?>" id="ws-toast" role="status"><?php echo esc_html( $notice_msg ); ?></div>

		<div class="ws-hero">
			<div>
				<div class="ws-kicker">
					<span class="ws-dot"></span>
					<?php esc_html_e( 'WOOCOMMERCE WEBHOOK HEALTH & HMAC DEBUGGER', 'webhook-sentinel-for-woocommerce' ); ?>
					<span class="ws-ver">v<?php echo esc_html( EOSITE_WH_GUARD_VERSION ); ?></span>
				</div>
				<h1><?php esc_html_e( 'Webhook Sentinel Studio', 'webhook-sentinel-for-woocommerce' ); ?></h1>
				<p><?php esc_html_e( 'Track failing WooCommerce webhooks cleanly without database bloat, inspect paused webhooks, verify HMAC-SHA256 signatures & trigger Email/Slack alerts.', 'webhook-sentinel-for-woocommerce' ); ?></p>
			</div>
			<div class="ws-hero-actions" style="display:flex;gap:8px;flex-wrap:wrap;">
				<form method="post" action="">
					<?php wp_nonce_field( 'eosite_wh_guard_reenable' ); ?>
					<button type="submit" name="eosite_wh_reenable_hooks" class="ws-btn ws-btn-primary"><?php esc_html_e( 'Re-Enable Paused Webhooks', 'webhook-sentinel-for-woocommerce' ); ?></button>
				</form>
				<form method="post" action="">
					<?php wp_nonce_field( 'eosite_wh_guard_clear' ); ?>
					<button type="submit" name="eosite_wh_clear_log" class="ws-btn ws-btn-ghost"><?php esc_html_e( 'Reset Streak & Clear Log', 'webhook-sentinel-for-woocommerce' ); ?></button>
				</form>
			</div>
		</div>

		<div class="ws-kpi-grid">
			<div class="ws-card">
				<div class="ws-kpi-lbl"><?php esc_html_e( 'Delivery Health', 'webhook-sentinel-for-woocommerce' ); ?></div>
				<div class="ws-kpi-val"><?php echo esc_html( (string) $health_pct ); ?><span>%</span></div>
				<div class="ws-kpi-sub"><?php esc_html_e( 'HPOS & Blocks compatible', 'webhook-sentinel-for-woocommerce' ); ?></div>
			</div>
			<div class="ws-card">
				<div class="ws-kpi-lbl"><?php esc_html_e( 'Failure Streak', 'webhook-sentinel-for-woocommerce' ); ?></div>
				<div class="ws-kpi-val"><?php echo esc_html( (string) $streak ); ?></div>
				/* translators: %d: Number of consecutive failed webhooks before alert dispatch. */
				<div class="ws-kpi-sub"><?php echo esc_html( sprintf( __( 'Alert triggers at >= %d', 'webhook-sentinel-for-woocommerce' ), (int) $settings['alert_threshold'] ) ); ?></div>
			</div>
			<div class="ws-card">
				<div class="ws-kpi-lbl"><?php esc_html_e( 'Logged Failures', 'webhook-sentinel-for-woocommerce' ); ?></div>
				<div class="ws-kpi-val"><?php echo esc_html( (string) count( $log ) ); ?></div>
				<div class="ws-kpi-sub"><?php esc_html_e( 'Bounded non-autoloaded ring', 'webhook-sentinel-for-woocommerce' ); ?></div>
			</div>
			<div class="ws-card">
				<div class="ws-kpi-lbl"><?php esc_html_e( 'Registered Hooks', 'webhook-sentinel-for-woocommerce' ); ?></div>
				<div class="ws-kpi-val"><?php echo esc_html( (string) count( (array) $wc_hooks ) ); ?></div>
				<div class="ws-kpi-sub"><?php echo class_exists( 'WooCommerce' ) ? esc_html__( 'WooCommerce detected', 'webhook-sentinel-for-woocommerce' ) : esc_html__( 'Install WooCommerce for live hooks', 'webhook-sentinel-for-woocommerce' ); ?></div>
			</div>
		</div>

		<div class="ws-two-col">
			<div class="ws-panel">
				<h2><?php esc_html_e( 'HMAC-SHA256 Signer & Verifier Lab', 'webhook-sentinel-for-woocommerce' ); ?></h2>
				<form method="post" action="">
					<?php wp_nonce_field( 'eosite_wh_guard_hmac' ); ?>
					<p><label for="test_secret"><strong><?php esc_html_e( 'Webhook Secret', 'webhook-sentinel-for-woocommerce' ); ?></strong></label><br>
					<input type="text" id="test_secret" name="test_secret" class="regular-text" value="demo_secret_key"></p>
					<p><label for="test_payload"><strong><?php esc_html_e( 'Raw JSON Body', 'webhook-sentinel-for-woocommerce' ); ?></strong></label><br>
					<textarea id="test_payload" name="test_payload" rows="4" class="large-text code">{"id":1001,"status":"processing","total":"149.00"}</textarea></p>
					<p><label for="verify_sig"><strong><?php esc_html_e( 'Compare Incoming X-WC-Webhook-Signature (Optional)', 'webhook-sentinel-for-woocommerce' ); ?></strong></label><br>
					<input type="text" id="verify_sig" name="verify_sig" class="regular-text" placeholder="Base64 HMAC signature to verify..."></p>
					<p><label for="test_target_url"><strong><?php esc_html_e( 'Optional Live Endpoint URL (Dispatches Signed Test POST)', 'webhook-sentinel-for-woocommerce' ); ?></strong></label><br>
					<input type="url" id="test_target_url" name="test_target_url" class="regular-text" placeholder="https://hooks.example.com/wc-order"></p>
					<button type="submit" name="eosite_wh_test_hmac" class="ws-btn ws-btn-primary"><?php esc_html_e( 'Compute, Verify or Dispatch Test', 'webhook-sentinel-for-woocommerce' ); ?></button>
				</form>
				<?php if ( '' !== $hmac_out ) : ?>
					<div class="ws-sig-box">
						<code><?php echo esc_html( $hmac_out ); ?></code>
						<button type="button" class="ws-btn-sm" id="ws-copy-sig" data-sig="<?php echo esc_attr( $hmac_out ); ?>"><?php esc_html_e( 'Copy', 'webhook-sentinel-for-woocommerce' ); ?></button>
						<?php if ( '' !== $sig_match ) : ?>
							<span class="ws-badge is-<?php echo 'MATCH' === $sig_match ? 'pass' : 'fail'; ?>"><?php echo esc_html( $sig_match ); ?></span>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>

			<div class="ws-panel">
				<h2><?php esc_html_e( 'Failure Alert Threshold & Dispatch', 'webhook-sentinel-for-woocommerce' ); ?></h2>
				<form method="post" action="">
					<?php wp_nonce_field( 'eosite_wh_guard_save' ); ?>
					<p><label for="alert_threshold"><strong><?php esc_html_e( 'Consecutive Failure Threshold', 'webhook-sentinel-for-woocommerce' ); ?></strong></label><br>
					<input type="number" id="alert_threshold" name="alert_threshold" min="1" max="20" value="<?php echo esc_attr( (string) $settings['alert_threshold'] ); ?>" class="small-text"></p>
					<p><label for="alert_email"><strong><?php esc_html_e( 'Alert Email', 'webhook-sentinel-for-woocommerce' ); ?></strong></label><br>
					<input type="email" id="alert_email" name="alert_email" class="regular-text" value="<?php echo esc_attr( (string) $settings['alert_email'] ); ?>"></p>
					<p><label for="slack_webhook"><strong><?php esc_html_e( 'Slack / Discord Alert URL', 'webhook-sentinel-for-woocommerce' ); ?></strong></label><br>
					<input type="url" id="slack_webhook" name="slack_webhook" class="regular-text" value="<?php echo esc_attr( (string) $settings['slack_webhook'] ); ?>"></p>
					<button type="submit" name="eosite_wh_save_settings" class="ws-btn ws-btn-primary"><?php esc_html_e( 'Save Alert Guard Settings', 'webhook-sentinel-for-woocommerce' ); ?></button>
				</form>
			</div>
		</div>

		<?php if ( ! empty( $wc_hooks ) ) : ?>
			<div class="ws-panel">
				<h2><?php esc_html_e( 'Registered WooCommerce Webhooks', 'webhook-sentinel-for-woocommerce' ); ?></h2>
				<table class="ws-table">
					<thead><tr><th>ID</th><th><?php esc_html_e( 'Name', 'webhook-sentinel-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Topic', 'webhook-sentinel-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Status', 'webhook-sentinel-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Failures', 'webhook-sentinel-for-woocommerce' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $wc_hooks as $wh ) : ?>
							<tr>
								<td>#<?php echo esc_html( (string) $wh['webhook_id'] ); ?></td>
								<td><?php echo esc_html( (string) $wh['name'] ); ?></td>
								<td><code><?php echo esc_html( (string) $wh['topic'] ); ?></code></td>
								<td><span class="ws-badge is-<?php echo 'active' === ( $wh['status'] ?? '' ) ? 'pass' : 'fail'; ?>"><?php echo esc_html( (string) $wh['status'] ); ?></span></td>
								<td><?php echo esc_html( (string) $wh['failure_count'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>

		<div class="ws-panel">
			<h2><?php esc_html_e( 'Recent Webhook Delivery Failures (Max 50 Entries)', 'webhook-sentinel-for-woocommerce' ); ?></h2>
			<table class="ws-table">
				<thead><tr><th><?php esc_html_e( 'Timestamp', 'webhook-sentinel-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Webhook ID', 'webhook-sentinel-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Resource', 'webhook-sentinel-for-woocommerce' ); ?></th><th><?php esc_html_e( 'HTTP Code', 'webhook-sentinel-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Detail', 'webhook-sentinel-for-woocommerce' ); ?></th></tr></thead>
				<tbody>
					<?php if ( empty( $log ) ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No webhook delivery failures recorded cleanly.', 'webhook-sentinel-for-woocommerce' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $log as $row ) : ?>
							<tr>
								<td><?php echo esc_html( (string) ( $row['ts'] ?? '' ) ); ?></td>
								<td>#<?php echo esc_html( (string) ( $row['webhook_id'] ?? '' ) ); ?></td>
								<td><?php echo esc_html( (string) ( $row['arg'] ?? '' ) ); ?></td>
								<td><code><?php echo esc_html( (string) ( $row['code'] ?? '' ) ); ?></code></td>
								<td><?php echo esc_html( (string) ( $row['message'] ?? '' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
	</div>
	<?php
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command(
		'eosite-webhook',
		static function ( $args ) {
			$sub = $args[0] ?? 'status';
			if ( 'clear' === $sub ) {
				update_option( EOSITE_WH_GUARD_LOG_OPT, array(), false );
				update_option( EOSITE_WH_GUARD_STREAK_OPT, 0, false );
				WP_CLI::success( 'Cleared WooCommerce webhook failure ring buffer.' );
				return;
			}
			$log    = get_option( EOSITE_WH_GUARD_LOG_OPT, array() );
			$streak = (int) get_option( EOSITE_WH_GUARD_STREAK_OPT, 0 );
			WP_CLI::line( 'Consecutive Failure Streak: ' . $streak );
			WP_CLI::line( 'Logged Failures: ' . ( is_array( $log ) ? count( $log ) : 0 ) );
		}
	);
}
