<?php
/**
 * Plugin Name:       Webhook Sentinel for WooCommerce
 * Plugin URI:        https://eosite.com/open-source/
 * Description:       Monitors WooCommerce Action Scheduler webhook failures in a bounded zero-bloat ring buffer, alerts store admins via Email & Slack/Discord webhooks after consecutive failures, declares HPOS & Cart/Checkout Blocks compatibility, and adds local HMAC-SHA256 verification + WP-CLI diagnostics.
 * Version:           1.1.1
 * Requires at least: 6.0
 * Tested up to:      6.7
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 * WC tested up to:   9.5
 * Author:            Abdullah Al Shoyeb
 * Author URI:        https://eosite.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       webhook-sentinel-for-woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EOSITE_WH_GUARD_VERSION', '1.1.0' );
define( 'EOSITE_WH_GUARD_LOG_OPT', 'eosite_wh_guard_ring_log' );
define( 'EOSITE_WH_GUARD_SETTINGS_OPT', 'eosite_wh_guard_settings' );
define( 'EOSITE_WH_GUARD_STREAK_OPT', 'eosite_wh_guard_fail_streak' );

/**
 * Declare WooCommerce HPOS and Cart/Checkout Blocks compatibility.
 */
function eosite_wh_guard_declare_wc_compat() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'eosite_wh_guard_declare_wc_compat' );

/**
 * Add direct Settings link in Plugins screen.
 *
 * @param array<int, string> $links Plugin action links.
 * @return array<int, string>
 */
function eosite_wh_guard_action_links( $links ) {
	array_unshift(
		$links,
		sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'tools.php?page=eosite-wc-webhook-guard' ) ),
			esc_html__( 'Webhook Guard', 'webhook-sentinel-for-woocommerce' )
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
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, $defaults );
}

/**
 * Record failed WooCommerce webhook deliveries into a capped, non-autoloaded ring buffer.
 *
 * @param array<string, mixed> $http_args Request arguments.
 * @param array<string, mixed>|WP_Error $response HTTP response.
 * @param float $duration Request duration in seconds.
 * @param mixed $arg Resource ID or argument.
 * @param int $webhook_id WooCommerce Webhook ID.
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

	if ( count( $log ) > $max_rows ) {
		$log = array_slice( $log, 0, $max_rows );
	}
	update_option( EOSITE_WH_GUARD_LOG_OPT, $log, false );

	$streak = (int) get_option( EOSITE_WH_GUARD_STREAK_OPT, 0 ) + 1;
	update_option( EOSITE_WH_GUARD_STREAK_OPT, $streak, false );

	$threshold = max( 1, (int) $settings['alert_threshold'] );
	if ( $streak >= $threshold && ! get_transient( 'eosite_wh_guard_alert_cooldown' ) ) {
		$site    = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$subject = sprintf( '[%s] WooCommerce Webhook Alert (%d consecutive failures)', $site, $streak );
		$body    = sprintf(
			"Webhook ID: %d\nStatus: %s\nConsecutive Failures: %d\n\nInspect recent events in WordPress -> Tools -> Webhook Sentinel, or validate signatures at https://eosite.com/tools/wc-webhook-inspector/.",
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

/**
 * Register Tools -> Webhook Sentinel admin screen.
 */
function eosite_wh_guard_admin_menu() {
	add_management_page(
		__( 'Webhook Sentinel', 'webhook-sentinel-for-woocommerce' ),
		__( 'Webhook Sentinel', 'webhook-sentinel-for-woocommerce' ),
		'manage_options',
		'eosite-wc-webhook-guard',
		'eosite_wh_guard_render_admin_page'
	);
}
add_action( 'admin_menu', 'eosite_wh_guard_admin_menu' );

/**
 * Render Tools -> Webhook Sentinel dashboard.
 */
function eosite_wh_guard_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( isset( $_POST['eosite_wh_save_settings'] ) && check_admin_referer( 'eosite_wh_guard_save' ) ) {
		$thresh = isset( $_POST['alert_threshold'] ) ? max( 1, min( 20, absint( wp_unslash( $_POST['alert_threshold'] ) ) ) ) : 3;
		$email  = isset( $_POST['alert_email'] ) ? sanitize_email( wp_unslash( $_POST['alert_email'] ) ) : '';
		$slack  = isset( $_POST['slack_webhook'] ) ? esc_url_raw( wp_unslash( $_POST['slack_webhook'] ) ) : '';
		update_option(
			EOSITE_WH_GUARD_SETTINGS_OPT,
			array(
				'alert_threshold' => $thresh,
				'alert_email'     => $email,
				'slack_webhook'   => $slack,
				'max_ring_size'   => 50,
			),
			false
		);
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Webhook guard settings saved.', 'webhook-sentinel-for-woocommerce' ) . '</p></div>';
	}

	if ( isset( $_POST['eosite_wh_clear_log'] ) && check_admin_referer( 'eosite_wh_guard_clear' ) ) {
		update_option( EOSITE_WH_GUARD_LOG_OPT, array(), false );
		update_option( EOSITE_WH_GUARD_STREAK_OPT, 0, false );
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'Failure ring buffer cleared.', 'webhook-sentinel-for-woocommerce' ) . '</p></div>';
	}

	$settings = eosite_wh_guard_get_settings();
	$log      = get_option( EOSITE_WH_GUARD_LOG_OPT, array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	$streak   = (int) get_option( EOSITE_WH_GUARD_STREAK_OPT, 0 );
	$hmac_out = '';

	if ( isset( $_POST['eosite_wh_test_hmac'] ) && check_admin_referer( 'eosite_wh_guard_hmac' ) ) {
		$test_secret  = isset( $_POST['test_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['test_secret'] ) ) : '';
		$test_payload = isset( $_POST['test_payload'] ) ? (string) wp_unslash( $_POST['test_payload'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$hmac_out     = base64_encode( hash_hmac( 'sha256', $test_payload, $test_secret, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Webhook Sentinel for WooCommerce', 'webhook-sentinel-for-woocommerce' ); ?></h1>
		<p>
			<?php esc_html_e( 'Zero-bloat monitor for WooCommerce webhook deliveries, HPOS compatibility, and HMAC-SHA256 verification.', 'webhook-sentinel-for-woocommerce' ); ?>
			<a href="https://eosite.com/tools/wc-webhook-inspector/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Live Webhook Inspector ->', 'webhook-sentinel-for-woocommerce' ); ?></a> |
			<a href="https://eosite.com/wordpress-api-webhook-development/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Custom API Engineering', 'webhook-sentinel-for-woocommerce' ); ?></a>
		</p>

		<div class="card" style="max-width:820px;padding:16px 20px;margin-bottom:20px;">
			<h2><?php esc_html_e( 'Alert & Ring Buffer Settings', 'webhook-sentinel-for-woocommerce' ); ?></h2>
			<p><strong><?php esc_html_e( 'Current Consecutive Failure Streak:', 'webhook-sentinel-for-woocommerce' ); ?></strong> <?php echo esc_html( (string) $streak ); ?></p>
			<form method="post" action="">
				<?php wp_nonce_field( 'eosite_wh_guard_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="alert_threshold"><?php esc_html_e( 'Failure Streak Threshold', 'webhook-sentinel-for-woocommerce' ); ?></label></th>
						<td><input type="number" id="alert_threshold" name="alert_threshold" min="1" max="20" value="<?php echo esc_attr( (string) $settings['alert_threshold'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="alert_email"><?php esc_html_e( 'Alert Recipient Email', 'webhook-sentinel-for-woocommerce' ); ?></label></th>
						<td><input type="email" id="alert_email" name="alert_email" class="regular-text" value="<?php echo esc_attr( (string) $settings['alert_email'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="slack_webhook"><?php esc_html_e( 'Slack / Discord Alert Webhook URL (Optional)', 'webhook-sentinel-for-woocommerce' ); ?></label></th>
						<td><input type="url" id="slack_webhook" name="slack_webhook" class="regular-text" placeholder="https://hooks.slack.com/services/..." value="<?php echo esc_attr( (string) $settings['slack_webhook'] ); ?>"></td>
					</tr>
				</table>
				<button type="submit" name="eosite_wh_save_settings" class="button button-primary"><?php esc_html_e( 'Save Guard Settings', 'webhook-sentinel-for-woocommerce' ); ?></button>
			</form>
		</div>

		<div class="card" style="max-width:820px;padding:16px 20px;margin-bottom:20px;">
			<h2><?php esc_html_e( 'Local HMAC-SHA256 Test Vector Generator', 'webhook-sentinel-for-woocommerce' ); ?></h2>
			<form method="post" action="">
				<?php wp_nonce_field( 'eosite_wh_guard_hmac' ); ?>
				<p><label for="test_secret"><strong><?php esc_html_e( 'Webhook Secret', 'webhook-sentinel-for-woocommerce' ); ?></strong></label><br>
				<input type="text" id="test_secret" name="test_secret" class="regular-text" value="demo_secret_key"></p>
				<p><label for="test_payload"><strong><?php esc_html_e( 'Raw JSON Payload', 'webhook-sentinel-for-woocommerce' ); ?></strong></label><br>
				<textarea id="test_payload" name="test_payload" rows="4" class="large-text code">{"id":1001,"status":"processing","total":"149.00"}</textarea></p>
				<button type="submit" name="eosite_wh_test_hmac" class="button button-secondary"><?php esc_html_e( 'Compute X-WC-Webhook-Signature', 'webhook-sentinel-for-woocommerce' ); ?></button>
			</form>
			<?php if ( '' !== $hmac_out ) : ?>
				<p style="margin-top:12px;"><code>X-WC-Webhook-Signature: <?php echo esc_html( $hmac_out ); ?></code></p>
			<?php endif; ?>
		</div>

		<h2><?php esc_html_e( 'Recent Webhook Delivery Failures (Max 50 Entries, Non-Autoloaded)', 'webhook-sentinel-for-woocommerce' ); ?></h2>
		<form method="post" action="" style="margin-bottom:10px;">
			<?php wp_nonce_field( 'eosite_wh_guard_clear' ); ?>
			<button type="submit" name="eosite_wh_clear_log" class="button"><?php esc_html_e( 'Clear Failure Log', 'webhook-sentinel-for-woocommerce' ); ?></button>
		</form>
		<table class="widefat striped" style="max-width:960px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Timestamp', 'webhook-sentinel-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Webhook ID', 'webhook-sentinel-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Resource ID', 'webhook-sentinel-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'HTTP Code', 'webhook-sentinel-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Detail', 'webhook-sentinel-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $log ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No webhook delivery failures recorded cleanly.', 'webhook-sentinel-for-woocommerce' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $log as $row ) : ?>
						<tr>
							<td><?php echo esc_html( (string) ( $row['ts'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $row['webhook_id'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $row['arg'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $row['code'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $row['message'] ?? '' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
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
				WP_CLI::success( 'Cleared EOSITE WooCommerce webhook failure ring buffer.' );
				return;
			}
			$log    = get_option( EOSITE_WH_GUARD_LOG_OPT, array() );
			$streak = (int) get_option( EOSITE_WH_GUARD_STREAK_OPT, 0 );
			WP_CLI::line( 'Consecutive Failure Streak: ' . $streak );
			WP_CLI::line( 'Logged Failures: ' . ( is_array( $log ) ? count( $log ) : 0 ) );
			if ( ! empty( $log ) && is_array( $log ) ) {
				WP_CLI\Utils\format_items( 'table', array_slice( $log, 0, 15 ), array( 'ts', 'webhook_id', 'arg', 'code', 'message' ) );
			}
		}
	);
}

