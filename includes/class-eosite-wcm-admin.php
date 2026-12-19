<?php
/**
 * Admin Studio v3 UI for EOSITE Webhook Monitor for WooCommerce.
 *
 * @package Eosite_Webhook_Monitor_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Eosite_Wcm_Admin
 */
class Eosite_Wcm_Admin {

	/**
	 * Hook into WP Admin.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_eosite_wcm_export_csv', array( __CLASS__, 'handle_export_csv' ) );
		add_action( 'admin_post_eosite_wcm_export_missed_csv', array( __CLASS__, 'handle_export_missed_csv' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register_dashboard_widget' ) );
		add_filter( 'plugin_action_links_' . EOSITE_WCM_BASENAME, array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Stream pure in-memory RFC 4180 CSV download of captured webhook deliveries.
	 */
	public static function handle_export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions to export delivery logs.', 'eosite-webhook-monitor-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'eosite_wcm_export_csv' );

		$csv      = Eosite_Wcm_Monitor::build_delivery_log_csv();
		$filename = sanitize_file_name( 'eosite-webhook-log-' . gmdate( 'Y-m-d' ) . '.csv' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Cache-Control: no-store, private' );

		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RFC 4180 CSV download with formula-injection neutralization.
		exit;
	}

	/**
	 * Stream pure in-memory RFC 4180 CSV download of potentially missed orders.
	 */
	public static function handle_export_missed_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions to export missed orders.', 'eosite-webhook-monitor-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'eosite_wcm_export_missed_csv' );

		$wh_id    = isset( $_GET['webhook_id'] ) ? absint( wp_unslash( $_GET['webhook_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked via check_admin_referer above.
		$hours    = isset( $_GET['hours'] ) ? absint( wp_unslash( $_GET['hours'] ) ) : 72; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked via check_admin_referer above.
		$csv      = Eosite_Wcm_Monitor::build_missed_orders_csv( $wh_id, $hours > 0 ? $hours : 72 );
		$filename = sanitize_file_name( 'eosite-missed-orders-' . gmdate( 'Y-m-d' ) . '.csv' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Cache-Control: no-store, private' );

		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RFC 4180 CSV download with masked emails and formula neutralization.
		exit;
	}

	/**
	 * Register compact WooCommerce Webhook Health widget on WP-Admin Dashboard.
	 */
	public static function register_dashboard_widget() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'eosite_wcm_dashboard_widget',
			__( 'EOSITE Webhook Monitor — WooCommerce', 'eosite-webhook-monitor-for-woocommerce' ),
			array( __CLASS__, 'render_dashboard_widget' )
		);
	}

	/**
	 * Render Dashboard widget summary cleanly.
	 */
	public static function render_dashboard_widget() {
		$kpis      = Eosite_Wcm_Monitor::get_kpis();
		$analytics = Eosite_Wcm_Monitor::get_analytics_summary();
		$url       = admin_url( 'tools.php?page=' . EOSITE_WCM_SLUG );
		echo '<p style="font-variant-numeric:tabular-nums;">';
		echo '<strong>' . esc_html__( 'Active:', 'eosite-webhook-monitor-for-woocommerce' ) . '</strong> ' . absint( $kpis['active'] ) . '/' . absint( $kpis['total'] ) . ' &middot; ';
		echo '<strong>' . esc_html__( 'Paused:', 'eosite-webhook-monitor-for-woocommerce' ) . '</strong> ' . absint( $kpis['paused'] ) . ' &middot; ';
		echo '<strong>' . esc_html__( 'Queued Retries:', 'eosite-webhook-monitor-for-woocommerce' ) . '</strong> ' . absint( $kpis['pending_retries'] ) . ' &middot; ';
		echo '<strong>' . esc_html__( 'p95:', 'eosite-webhook-monitor-for-woocommerce' ) . '</strong> ' . absint( $analytics['p95_latency_ms'] ) . ' ms</p>';
		echo '<p><a class="button button-secondary" href="' . esc_url( $url ) . '">' . esc_html__( 'Open Webhook Monitor', 'eosite-webhook-monitor-for-woocommerce' ) . '</a></p>';
	}

	/**
	 * Register submenu under Tools.
	 */
	public static function register_menu() {
		$cap = current_user_can( 'manage_woocommerce' ) ? 'manage_woocommerce' : 'manage_options';
		add_management_page(
			__( 'EOSITE Webhook Monitor', 'eosite-webhook-monitor-for-woocommerce' ),
			__( 'Webhook Monitor', 'eosite-webhook-monitor-for-woocommerce' ),
			$cap,
			EOSITE_WCM_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Add action link on Plugins list.
	 *
	 * @param array<int, string> $links Existing links.
	 * @return array<int, string>
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'tools.php?page=' . EOSITE_WCM_SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open Monitor', 'eosite-webhook-monitor-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Enqueue Studio stylesheet & JS strictly on this admin screen.
	 *
	 * @param string $hook Current admin screen hook.
	 */
	public static function enqueue_assets( $hook ) {
		if ( 'tools_page_' . EOSITE_WCM_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'eosite-wcm-admin', EOSITE_WCM_URL . 'assets/admin.css', array(), EOSITE_WCM_VERSION );
		wp_enqueue_script( 'eosite-wcm-admin', EOSITE_WCM_URL . 'assets/admin.js', array(), EOSITE_WCM_VERSION, true );

		$log_data = get_option( EOSITE_WCM_OPT_LOG, array() );
		$log_data = is_array( $log_data ) ? array_values( $log_data ) : array();

		wp_localize_script(
			'eosite-wcm-admin',
			'eositeWcmData',
			array(
				'restUrl'      => esc_url_raw( rest_url( 'eosite-wcm/v1/' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'maskedSecret' => Eosite_Wcm_Monitor::MASKED_SECRET,
				'snippets'     => Eosite_Wcm_Monitor::get_verification_snippets(),
				'log'          => $log_data,
				'exportMissed' => esc_url_raw( wp_nonce_url( admin_url( 'admin-post.php?action=eosite_wcm_export_missed_csv' ), 'eosite_wcm_export_missed_csv' ) ),
				'i18n'         => array(
					'saved'          => __( 'Settings saved.', 'eosite-webhook-monitor-for-woocommerce' ),
					'replaying'      => __( 'Dispatching signed test delivery…', 'eosite-webhook-monitor-for-woocommerce' ),
					'reactivated'    => __( 'Webhook reactivated and failure counter reset.', 'eosite-webhook-monitor-for-woocommerce' ),
					'hmacDone'       => __( 'HMAC-SHA256 signature computed.', 'eosite-webhook-monitor-for-woocommerce' ),
					'match'          => __( 'VALID — Signature matches payload & secret.', 'eosite-webhook-monitor-for-woocommerce' ),
					'mismatch'       => __( 'INVALID — Signature mismatch.', 'eosite-webhook-monitor-for-woocommerce' ),
					'copied'         => __( 'Verification snippet copied to clipboard.', 'eosite-webhook-monitor-for-woocommerce' ),
					'exported'       => __( 'Settings JSON blueprint exported.', 'eosite-webhook-monitor-for-woocommerce' ),
					'imported'       => __( 'Settings JSON blueprint imported & applied.', 'eosite-webhook-monitor-for-woocommerce' ),
					'invalidJson'    => __( 'Please provide valid blueprint JSON.', 'eosite-webhook-monitor-for-woocommerce' ),
					'selectHook'     => __( 'Select at least one webhook first.', 'eosite-webhook-monitor-for-woocommerce' ),
					'chooseOrderWh'  => __( 'Select a destination webhook above first.', 'eosite-webhook-monitor-for-woocommerce' ),
					'confirmSend'    => __( 'Click again to confirm resend', 'eosite-webhook-monitor-for-woocommerce' ),
					'logCleared'     => __( 'Delivery log cleared.', 'eosite-webhook-monitor-for-woocommerce' ),
					'noLogRows'      => __( 'No webhook deliveries match your filter.', 'eosite-webhook-monitor-for-woocommerce' ),
					'noMissedOrders' => __( 'No orders updated in this lookback window.', 'eosite-webhook-monitor-for-woocommerce' ),
					'delivered'      => __( 'DELIVERED', 'eosite-webhook-monitor-for-woocommerce' ),
					'skipped'        => __( 'SKIPPED', 'eosite-webhook-monitor-for-woocommerce' ),
					'failed'         => __( 'FAILED', 'eosite-webhook-monitor-for-woocommerce' ),
					'details'        => __( 'Details', 'eosite-webhook-monitor-for-woocommerce' ),
					'resendOrder'    => __( 'Resend Order', 'eosite-webhook-monitor-for-woocommerce' ),
					'testPing'       => __( 'Test Ping', 'eosite-webhook-monitor-for-woocommerce' ),
					'reenableBtn'    => __( 'Re-enable & Reset', 'eosite-webhook-monitor-for-woocommerce' ),
					'error'          => __( 'Request failed. Please retry.', 'eosite-webhook-monitor-for-woocommerce' ),
					'noWebhooks'     => __( 'No WooCommerce webhooks found. Create webhooks under WooCommerce -> Settings -> Advanced -> Webhooks.', 'eosite-webhook-monitor-for-woocommerce' ),
					'loading'        => __( 'Loading…', 'eosite-webhook-monitor-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Render Studio v3 engineering console.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$cfg       = Eosite_Wcm_Monitor::get_display_settings( true );
		$kpis      = Eosite_Wcm_Monitor::get_kpis();
		$analytics = Eosite_Wcm_Monitor::get_analytics_summary();
		$hooks     = Eosite_Wcm_Monitor::list_webhooks();
		$log       = get_option( EOSITE_WCM_OPT_LOG, array() );
		$log       = is_array( $log ) ? $log : array();
		$snippets  = Eosite_Wcm_Monitor::get_verification_snippets();
		$csv_url   = wp_nonce_url( admin_url( 'admin-post.php?action=eosite_wcm_export_csv' ), 'eosite_wcm_export_csv' );
		$miss_csv  = wp_nonce_url( admin_url( 'admin-post.php?action=eosite_wcm_export_missed_csv' ), 'eosite_wcm_export_missed_csv' );

		$has_alerts  = ! empty( $cfg['alert_email'] ) || ! empty( $cfg['alert_webhook_url'] ) || ( ! empty( $cfg['telegram_bot_token'] ) && ! empty( $cfg['telegram_chat_id'] ) );
		$sample_json = "{\n  \"id\": 1042,\n  \"status\": \"processing\",\n  \"total\": \"129.00\",\n  \"currency\": \"USD\"\n}";
		$has_as      = function_exists( 'as_schedule_single_action' );
		?>
		<div class="wrap eosite-wcm-studio">
			<header class="eosite-wcm-hero">
				<div class="eosite-wcm-hero-copy">
					<div class="eosite-wcm-kicker">
						<span class="eosite-wcm-dot" aria-hidden="true"></span>
						<span><?php esc_html_e( 'WOOCOMMERCE WEBHOOK RELIABILITY CONSOLE', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
						<span class="eosite-wcm-ver">v<?php echo esc_html( EOSITE_WCM_VERSION ); ?></span>
						<span class="eosite-wcm-chip"><?php echo $has_as ? esc_html__( 'Action Scheduler Ready', 'eosite-webhook-monitor-for-woocommerce' ) : esc_html__( 'WP-Cron Fallback', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
					</div>
					<h1><?php esc_html_e( 'EOSITE Webhook Monitor for WooCommerce', 'eosite-webhook-monitor-for-woocommerce' ); ?></h1>
					<p><?php esc_html_e( 'Prevent silent ERP/3PL sync outages with Action Scheduler exponential-backoff retries, transient/fatal error classification, order state guard, missed-order replay, Telegram/Slack/Discord/email alerts, and HMAC-SHA256 verification.', 'eosite-webhook-monitor-for-woocommerce' ); ?></p>
				</div>
				<div class="eosite-wcm-hero-actions">
					<button type="button" class="eosite-wcm-btn eosite-wcm-btn-primary" id="eosite-wcm-retry-failed-btn"><?php esc_html_e( 'Retry Failing Hooks', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
					<button type="button" class="eosite-wcm-btn eosite-wcm-btn-ghost" id="eosite-wcm-test-alert-btn"><?php esc_html_e( 'Send Test Alert', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
				</div>
			</header>

			<div class="eosite-wcm-kpi-grid" aria-label="<?php esc_attr_e( 'Webhook Health Metrics', 'eosite-webhook-monitor-for-woocommerce' ); ?>">
				<div class="eosite-wcm-card">
					<div class="eosite-wcm-kpi-lbl"><?php esc_html_e( 'Active Webhooks', 'eosite-webhook-monitor-for-woocommerce' ); ?></div>
					<div class="eosite-wcm-kpi-val" id="eosite-wcm-kpi-active"><?php echo absint( $kpis['active'] ); ?><span>/<?php echo absint( $kpis['total'] ); ?></span></div>
					<div class="eosite-wcm-kpi-sub" id="eosite-wcm-kpi-paused-sub">
						<?php
						printf(
							/* translators: %d: number of paused webhooks */
							esc_html__( '%d paused / disabled', 'eosite-webhook-monitor-for-woocommerce' ),
							absint( $kpis['paused'] )
						);
						?>
					</div>
				</div>
				<div class="eosite-wcm-card">
					<div class="eosite-wcm-kpi-lbl"><?php esc_html_e( 'Retry Queue', 'eosite-webhook-monitor-for-woocommerce' ); ?></div>
					<div class="eosite-wcm-kpi-val" id="eosite-wcm-kpi-retries"><?php echo absint( $kpis['pending_retries'] ); ?></div>
					<div class="eosite-wcm-kpi-sub">
						<?php
						printf(
							/* translators: 1: recovered count, 2: skipped stale count */
							esc_html__( '%1$d recovered · %2$d skipped stale', 'eosite-webhook-monitor-for-woocommerce' ),
							absint( $kpis['recovered_total'] ),
							absint( $kpis['skipped_stale'] )
						);
						?>
					</div>
				</div>
				<div class="eosite-wcm-card">
					<div class="eosite-wcm-kpi-lbl"><?php esc_html_e( 'Error Breakdown', 'eosite-webhook-monitor-for-woocommerce' ); ?></div>
					<div class="eosite-wcm-kpi-val" id="eosite-wcm-kpi-failures"><?php echo absint( $kpis['failures'] ); ?></div>
					<div class="eosite-wcm-kpi-sub">
						<?php
						printf(
							/* translators: 1: transient count, 2: fatal count */
							esc_html__( '%1$d transient · %2$d fatal', 'eosite-webhook-monitor-for-woocommerce' ),
							absint( $analytics['transient_count'] ),
							absint( $analytics['fatal_count'] )
						);
						?>
					</div>
				</div>
				<div class="eosite-wcm-card">
					<div class="eosite-wcm-kpi-lbl"><?php esc_html_e( 'p95 Delivery Latency', 'eosite-webhook-monitor-for-woocommerce' ); ?></div>
					<div class="eosite-wcm-kpi-val" id="eosite-wcm-kpi-p95"><?php echo absint( $analytics['p95_latency_ms'] ); ?><span>ms</span></div>
					<div class="eosite-wcm-kpi-sub">
						<?php
						printf(
							/* translators: 1: avg latency ms, 2: alerts configured label */
							esc_html__( 'Avg %1$dms · Alerts: %2$s', 'eosite-webhook-monitor-for-woocommerce' ),
							absint( $analytics['avg_latency_ms'] ),
							$has_alerts ? esc_html__( 'Ready', 'eosite-webhook-monitor-for-woocommerce' ) : esc_html__( 'Not set', 'eosite-webhook-monitor-for-woocommerce' )
						);
						?>
					</div>
				</div>
			</div>

			<div class="eosite-wcm-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Webhook Monitor sections', 'eosite-webhook-monitor-for-woocommerce' ); ?>">
				<button type="button" class="eosite-wcm-tab is-active" role="tab" id="eosite-tab-webhooks" aria-selected="true" aria-controls="eosite-pane-webhooks" data-tab="webhooks"><?php esc_html_e( 'Webhooks & Queue', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
				<button type="button" class="eosite-wcm-tab" role="tab" id="eosite-tab-log" aria-selected="false" aria-controls="eosite-pane-log" data-tab="log" tabindex="-1"><?php esc_html_e( 'Delivery Log', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
				<button type="button" class="eosite-wcm-tab" role="tab" id="eosite-tab-missed" aria-selected="false" aria-controls="eosite-pane-missed" data-tab="missed" tabindex="-1"><?php esc_html_e( 'Missed Orders', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
				<button type="button" class="eosite-wcm-tab" role="tab" id="eosite-tab-hmac" aria-selected="false" aria-controls="eosite-pane-hmac" data-tab="hmac" tabindex="-1"><?php esc_html_e( 'HMAC Workbench', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
				<button type="button" class="eosite-wcm-tab" role="tab" id="eosite-tab-alerts" aria-selected="false" aria-controls="eosite-pane-alerts" data-tab="alerts" tabindex="-1"><?php esc_html_e( 'Alerts & Retries', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
			</div>

			<section class="eosite-wcm-tab-pane is-active" role="tabpanel" id="eosite-pane-webhooks" aria-labelledby="eosite-tab-webhooks" data-pane="webhooks">
				<div class="eosite-wcm-panel">
					<div class="eosite-wcm-panel-head">
						<h2><?php esc_html_e( 'Registered WooCommerce Webhooks', 'eosite-webhook-monitor-for-woocommerce' ); ?></h2>
						<div class="eosite-wcm-row-actions">
							<button type="button" class="eosite-wcm-btn-sm" id="eosite-wcm-bulk-ping-btn"><?php esc_html_e( 'Bulk Test Ping', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
							<button type="button" class="eosite-wcm-btn-sm eosite-wcm-btn-warn" id="eosite-wcm-bulk-reenable-btn"><?php esc_html_e( 'Bulk Re-enable', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
						</div>
					</div>
					<div class="eosite-wcm-table-wrap">
						<table class="eosite-wcm-table">
							<thead>
								<tr>
									<th class="eosite-wcm-col-check"><input type="checkbox" id="eosite-wcm-check-all" aria-label="<?php esc_attr_e( 'Select all webhooks', 'eosite-webhook-monitor-for-woocommerce' ); ?>"></th>
									<th><?php esc_html_e( 'ID / Name', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Topic', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Delivery URL', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Status / Streak', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
								</tr>
							</thead>
							<tbody id="eosite-wcm-hooks-body">
								<?php if ( empty( $hooks ) ) : ?>
									<tr><td colspan="6"><?php esc_html_e( 'No WooCommerce webhooks found. Create webhooks under WooCommerce -> Settings -> Advanced -> Webhooks.', 'eosite-webhook-monitor-for-woocommerce' ); ?></td></tr>
								<?php else : ?>
									<?php foreach ( $hooks as $h ) : ?>
										<tr>
											<td><input type="checkbox" class="eosite-wcm-hook-check" value="<?php echo absint( $h['id'] ); ?>" aria-label="<?php echo esc_attr( sprintf( 'Select webhook %d', absint( $h['id'] ) ) ); ?>"></td>
											<td><strong>#<?php echo absint( $h['id'] ); ?> <?php echo esc_html( $h['name'] ); ?></strong></td>
											<td><code><?php echo esc_html( $h['topic'] ); ?></code></td>
											<td><code class="eosite-wcm-url"><?php echo esc_html( $h['delivery_url'] ); ?></code></td>
											<td>
												<span class="eosite-wcm-pill <?php echo 'active' === $h['status'] ? 'is-good' : 'is-crit'; ?>"><?php echo esc_html( strtoupper( $h['status'] ) ); ?></span>
												<span class="eosite-wcm-muted-inline"><?php echo esc_html( sprintf( '%d wc / %d streak', absint( $h['failure_count'] ), absint( $h['streak'] ) ) ); ?></span>
											</td>
											<td class="eosite-wcm-row-actions">
												<button type="button" class="eosite-wcm-btn-sm eosite-wcm-replay-btn" data-id="<?php echo absint( $h['id'] ); ?>"><?php esc_html_e( 'Test Ping', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
												<?php if ( 'active' !== $h['status'] || $h['failure_count'] > 0 || $h['streak'] > 0 ) : ?>
													<button type="button" class="eosite-wcm-btn-sm eosite-wcm-btn-warn eosite-wcm-reenable-btn" data-id="<?php echo absint( $h['id'] ); ?>"><?php esc_html_e( 'Re-enable & Reset', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
												<?php endif; ?>
											</td>
										</tr>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
				</div>
			</section>

			<section class="eosite-wcm-tab-pane" role="tabpanel" id="eosite-pane-log" aria-labelledby="eosite-tab-log" data-pane="log" hidden>
				<div class="eosite-wcm-panel eosite-wcm-panel-gap">
					<div class="eosite-wcm-panel-head">
						<h2><?php esc_html_e( 'Per-Topic Failure Breakdown & p95 Latency', 'eosite-webhook-monitor-for-woocommerce' ); ?></h2>
					</div>
					<div class="eosite-wcm-table-wrap">
						<table class="eosite-wcm-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Topic', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Deliveries', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Transient / Fatal', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Failure Rate', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'p95 Latency', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
								</tr>
							</thead>
							<tbody id="eosite-wcm-topics-body">
								<?php if ( empty( $analytics['topics'] ) ) : ?>
									<tr><td colspan="5"><?php esc_html_e( 'No topic metrics available yet.', 'eosite-webhook-monitor-for-woocommerce' ); ?></td></tr>
								<?php else : ?>
									<?php foreach ( (array) $analytics['topics'] as $tp ) : ?>
										<tr>
											<td><code><?php echo esc_html( (string) $tp['topic'] ); ?></code></td>
											<td><?php echo absint( $tp['total'] ); ?></td>
											<td>
												<span class="eosite-wcm-pill is-warn"><?php echo absint( $tp['transient'] ); ?> T</span>
												<span class="eosite-wcm-pill is-crit"><?php echo absint( $tp['fatal'] ); ?> F</span>
											</td>
											<td><?php echo esc_html( number_format( (float) $tp['failure_rate'], 1 ) . '%' ); ?></td>
											<td><?php echo absint( $tp['p95_ms'] ); ?> ms</td>
										</tr>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
				</div>

				<div class="eosite-wcm-panel">
					<div class="eosite-wcm-panel-head">
						<h2><?php esc_html_e( 'Delivery Audit Log (Last 150 Events)', 'eosite-webhook-monitor-for-woocommerce' ); ?></h2>
						<div class="eosite-wcm-row-actions">
							<input type="search" id="eosite-wcm-log-search" placeholder="<?php esc_attr_e( 'Search topic, URL, error…', 'eosite-webhook-monitor-for-woocommerce' ); ?>" aria-label="<?php esc_attr_e( 'Filter delivery log', 'eosite-webhook-monitor-for-woocommerce' ); ?>">
							<select id="eosite-wcm-log-filter" aria-label="<?php esc_attr_e( 'Filter by outcome class', 'eosite-webhook-monitor-for-woocommerce' ); ?>">
								<option value="all"><?php esc_html_e( 'All outcomes', 'eosite-webhook-monitor-for-woocommerce' ); ?></option>
								<option value="ok"><?php esc_html_e( 'Delivered (2xx)', 'eosite-webhook-monitor-for-woocommerce' ); ?></option>
								<option value="transient"><?php esc_html_e( 'Transient (Retryable)', 'eosite-webhook-monitor-for-woocommerce' ); ?></option>
								<option value="fatal"><?php esc_html_e( 'Fatal (4xx / TLS)', 'eosite-webhook-monitor-for-woocommerce' ); ?></option>
								<option value="skipped"><?php esc_html_e( 'Skipped Stale', 'eosite-webhook-monitor-for-woocommerce' ); ?></option>
							</select>
							<a class="eosite-wcm-btn-sm" href="<?php echo esc_url( $csv_url ); ?>"><?php esc_html_e( 'Export CSV', 'eosite-webhook-monitor-for-woocommerce' ); ?></a>
							<button type="button" class="eosite-wcm-btn-sm" id="eosite-wcm-clear-log-btn"><?php esc_html_e( 'Clear Log', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
						</div>
					</div>
					<div class="eosite-wcm-table-wrap">
						<table class="eosite-wcm-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'UTC Time', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Webhook / Topic', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'HTTP / Latency / Try', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Class / Outcome', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Inspect', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
								</tr>
							</thead>
							<tbody id="eosite-wcm-log-body">
								<?php if ( empty( $log ) ) : ?>
									<tr><td colspan="5"><?php esc_html_e( 'No webhook deliveries captured yet.', 'eosite-webhook-monitor-for-woocommerce' ); ?></td></tr>
								<?php else : ?>
									<?php foreach ( $log as $idx => $row ) : ?>
										<?php
										$cls   = (string) ( $row['error_class'] ?? ( ! empty( $row['ok'] ) ? 'ok' : 'transient' ) );
										$pill  = 'ok' === $cls ? 'is-good' : ( 'fatal' === $cls ? 'is-crit' : 'is-warn' );
										$label = ! empty( $row['ok'] ) ? 'DELIVERED' : ( 'skipped' === $cls ? 'SKIPPED' : (string) ( $row['error'] ? $row['error'] : 'FAILED' ) );
										?>
										<tr data-log-class="<?php echo esc_attr( $cls ); ?>" data-log-search="<?php echo esc_attr( strtolower( (string) ( $row['topic'] ?? '' ) . ' ' . (string) ( $row['name'] ?? '' ) . ' ' . (string) ( $row['delivery_url'] ?? '' ) . ' ' . (string) ( $row['error'] ?? '' ) ) ); ?>">
											<td><code><?php echo esc_html( (string) ( $row['time'] ?? '' ) ); ?></code></td>
											<td><strong>#<?php echo absint( $row['webhook_id'] ?? 0 ); ?></strong> <code><?php echo esc_html( (string) ( $row['topic'] ?? '' ) ); ?></code></td>
											<td><?php echo absint( $row['http_code'] ?? 0 ); ?> &middot; <?php echo absint( $row['duration_ms'] ?? 0 ); ?> ms &middot; #<?php echo max( 1, absint( $row['attempt'] ?? 1 ) ); ?></td>
											<td><span class="eosite-wcm-pill <?php echo esc_attr( $pill ); ?>"><?php echo esc_html( $label ); ?></span></td>
											<td><button type="button" class="eosite-wcm-btn-sm eosite-wcm-inspect-btn" data-index="<?php echo absint( $idx ); ?>"><?php esc_html_e( 'Details', 'eosite-webhook-monitor-for-woocommerce' ); ?></button></td>
										</tr>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
					<div class="eosite-wcm-detail-drawer" id="eosite-wcm-detail-drawer" hidden>
						<div class="eosite-wcm-panel-head">
							<strong id="eosite-wcm-detail-title"><?php esc_html_e( 'Delivery Inspection', 'eosite-webhook-monitor-for-woocommerce' ); ?></strong>
							<button type="button" class="eosite-wcm-btn-sm" id="eosite-wcm-detail-close"><?php esc_html_e( 'Close', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
						</div>
						<pre class="eosite-wcm-code-pre" id="eosite-wcm-detail-pre"></pre>
					</div>
				</div>
			</section>

			<section class="eosite-wcm-tab-pane" role="tabpanel" id="eosite-pane-missed" aria-labelledby="eosite-tab-missed" data-pane="missed" hidden>
				<div class="eosite-wcm-panel">
					<div class="eosite-wcm-panel-head">
						<div>
							<h2><?php esc_html_e( 'Missed Orders Tracker (HPOS-Safe)', 'eosite-webhook-monitor-for-woocommerce' ); ?></h2>
							<span class="eosite-wcm-muted"><?php esc_html_e( 'Lists orders updated since the webhook’s last successful delivery (or lookback window). Customer emails are masked for privacy.', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
						</div>
						<div class="eosite-wcm-row-actions">
							<label class="screen-reader-text" for="eosite-wcm-missed-wh"><?php esc_html_e( 'Target webhook', 'eosite-webhook-monitor-for-woocommerce' ); ?></label>
							<select id="eosite-wcm-missed-wh">
								<option value="0"><?php esc_html_e( 'Select webhook…', 'eosite-webhook-monitor-for-woocommerce' ); ?></option>
								<?php foreach ( $hooks as $h ) : ?>
									<option value="<?php echo absint( $h['id'] ); ?>"><?php echo esc_html( sprintf( '#%d %s (%s)', absint( $h['id'] ), $h['name'], $h['status'] ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<label class="screen-reader-text" for="eosite-wcm-missed-hours"><?php esc_html_e( 'Lookback window', 'eosite-webhook-monitor-for-woocommerce' ); ?></label>
							<select id="eosite-wcm-missed-hours">
								<option value="24"><?php esc_html_e( 'Last 24h', 'eosite-webhook-monitor-for-woocommerce' ); ?></option>
								<option value="72" selected><?php esc_html_e( 'Last 72h', 'eosite-webhook-monitor-for-woocommerce' ); ?></option>
								<option value="168"><?php esc_html_e( 'Last 7 days', 'eosite-webhook-monitor-for-woocommerce' ); ?></option>
							</select>
							<button type="button" class="eosite-wcm-btn eosite-wcm-btn-primary" id="eosite-wcm-missed-scan-btn"><?php esc_html_e( 'Scan Orders', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
							<a class="eosite-wcm-btn-sm" id="eosite-wcm-missed-csv-link" href="<?php echo esc_url( $miss_csv ); ?>"><?php esc_html_e( 'Export CSV', 'eosite-webhook-monitor-for-woocommerce' ); ?></a>
						</div>
					</div>
					<div class="eosite-wcm-table-wrap">
						<table class="eosite-wcm-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Order', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Status', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Total', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Customer (Masked)', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Updated UTC', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Replay', 'eosite-webhook-monitor-for-woocommerce' ); ?></th>
								</tr>
							</thead>
							<tbody id="eosite-wcm-missed-body">
								<tr><td colspan="6"><?php esc_html_e( 'Select a webhook and click "Scan Orders" to inspect potentially missed orders.', 'eosite-webhook-monitor-for-woocommerce' ); ?></td></tr>
							</tbody>
						</table>
					</div>
				</div>
			</section>

			<section class="eosite-wcm-tab-pane" role="tabpanel" id="eosite-pane-hmac" aria-labelledby="eosite-tab-hmac" data-pane="hmac" hidden>
				<div class="eosite-wcm-two-col">
					<div class="eosite-wcm-panel">
						<div class="eosite-wcm-panel-head">
							<h2><?php esc_html_e( 'HMAC-SHA256 Signer, Verifier & Dispatcher', 'eosite-webhook-monitor-for-woocommerce' ); ?></h2>
						</div>
						<div class="eosite-wcm-form">
							<label for="eosite-wcm-hmac-payload">
								<span><?php esc_html_e( 'JSON Payload Body', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<textarea rows="6" id="eosite-wcm-hmac-payload"><?php echo esc_textarea( $sample_json ); ?></textarea>
							</label>
							<label for="eosite-wcm-hmac-secret">
								<span><?php esc_html_e( 'Webhook Signing Secret', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="text" id="eosite-wcm-hmac-secret" autocomplete="off" placeholder="whsec_example_secret">
							</label>
							<label for="eosite-wcm-hmac-candidate">
								<span><?php esc_html_e( 'Candidate X-WC-Webhook-Signature (optional)', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="text" id="eosite-wcm-hmac-candidate" autocomplete="off" placeholder="Paste base64 signature to verify with hash_equals()">
							</label>
							<label for="eosite-wcm-hmac-url">
								<span><?php esc_html_e( 'Test Destination URL (optional)', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="url" id="eosite-wcm-hmac-url" placeholder="https://receiver.example.com/wc-webhook">
							</label>
							<div class="eosite-wcm-row-actions">
								<button type="button" class="eosite-wcm-btn eosite-wcm-btn-primary" id="eosite-wcm-hmac-sign-btn"><?php esc_html_e( 'Generate & Verify', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
								<button type="button" class="eosite-wcm-btn-sm" id="eosite-wcm-hmac-send-btn"><?php esc_html_e( 'Sign & Dispatch POST', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
							</div>
						</div>
					</div>

					<div class="eosite-wcm-panel">
						<div class="eosite-wcm-panel-head">
							<h2><?php esc_html_e( 'Computed Signature & Receiver Code', 'eosite-webhook-monitor-for-woocommerce' ); ?></h2>
						</div>
						<pre class="eosite-wcm-code-pre" id="eosite-wcm-hmac-output"><?php esc_html_e( 'Click "Generate & Verify" to compute X-WC-Webhook-Signature.', 'eosite-webhook-monitor-for-woocommerce' ); ?></pre>

						<div class="eosite-wcm-snippet-head">
							<strong><?php esc_html_e( 'Receiver Verification Snippets', 'eosite-webhook-monitor-for-woocommerce' ); ?></strong>
							<div class="eosite-wcm-row-actions">
								<button type="button" class="eosite-wcm-btn-sm eosite-wcm-snip-tab is-active" data-lang="php">PHP</button>
								<button type="button" class="eosite-wcm-btn-sm eosite-wcm-snip-tab" data-lang="node">Node.js</button>
								<button type="button" class="eosite-wcm-btn-sm eosite-wcm-snip-tab" data-lang="python">Python</button>
								<button type="button" class="eosite-wcm-btn-sm" id="eosite-wcm-copy-snip-btn"><?php esc_html_e( 'Copy', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
							</div>
						</div>
						<pre class="eosite-wcm-code-pre eosite-wcm-snip-pre" id="eosite-wcm-snip-code"><?php echo esc_html( $snippets['php'] ); ?></pre>
					</div>
				</div>
			</section>

			<section class="eosite-wcm-tab-pane" role="tabpanel" id="eosite-pane-alerts" aria-labelledby="eosite-tab-alerts" data-pane="alerts" hidden>
				<div class="eosite-wcm-two-col">
					<div class="eosite-wcm-panel">
						<div class="eosite-wcm-panel-head">
							<h2><?php esc_html_e( 'Retry Queue & Failure Thresholds', 'eosite-webhook-monitor-for-woocommerce' ); ?></h2>
						</div>
						<div class="eosite-wcm-form">
							<label class="eosite-wcm-inline-check">
								<input type="checkbox" id="eosite-wcm-auto-retry" <?php checked( ! empty( $cfg['auto_retry'] ) ); ?>>
								<span><?php esc_html_e( 'Auto-retry transient errors via Action Scheduler (2m → 10m → 30m backoff)', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
							</label>
							<label for="eosite-wcm-max-retries">
								<span><?php esc_html_e( 'Max Retry Attempts (1–5)', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="number" id="eosite-wcm-max-retries" min="1" max="5" value="<?php echo absint( $cfg['max_retries'] ); ?>">
							</label>
							<label class="eosite-wcm-inline-check">
								<input type="checkbox" id="eosite-wcm-state-guard" <?php checked( ! empty( $cfg['order_state_guard'] ) ); ?>>
								<span><?php esc_html_e( 'Order State Mismatch Guard (skip stale retries if order cancelled/refunded)', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
							</label>
							<label for="eosite-wcm-threshold">
								<span><?php esc_html_e( 'Pre-Failure Alert Threshold (consecutive fails, 1–5)', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="number" id="eosite-wcm-threshold" min="1" max="5" value="<?php echo absint( $cfg['alert_threshold'] ); ?>">
							</label>
							<label for="eosite-wcm-cooldown">
								<span><?php esc_html_e( 'Per-Webhook Alert Cooldown (minutes, 1–1440)', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="number" id="eosite-wcm-cooldown" min="1" max="1440" value="<?php echo absint( $cfg['cooldown_minutes'] ); ?>">
							</label>
							<label class="eosite-wcm-inline-check">
								<input type="checkbox" id="eosite-wcm-alert-fail" <?php checked( ! empty( $cfg['alert_on_failure'] ) ); ?>>
								<span><?php esc_html_e( 'Send alerts when failure threshold is reached', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
							</label>
							<label class="eosite-wcm-inline-check">
								<input type="checkbox" id="eosite-wcm-alert-recovery" <?php checked( ! empty( $cfg['alert_on_recovery'] ) ); ?>>
								<span><?php esc_html_e( 'Send automatic RESOLVED alert when delivery recovers', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
							</label>
							<label class="eosite-wcm-inline-check">
								<input type="checkbox" id="eosite-wcm-log-ok" <?php checked( ! empty( $cfg['log_successes'] ) ); ?>>
								<span><?php esc_html_e( 'Record HTTP 2xx deliveries in 150-event ring log', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
							</label>
						</div>
					</div>

					<div class="eosite-wcm-panel">
						<div class="eosite-wcm-panel-head">
							<h2><?php esc_html_e( 'Alert Channels (Slack, Discord, Telegram, Email)', 'eosite-webhook-monitor-for-woocommerce' ); ?></h2>
						</div>
						<div class="eosite-wcm-form">
							<label for="eosite-wcm-email">
								<span><?php esc_html_e( 'Alert Email Address', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="email" id="eosite-wcm-email" value="<?php echo esc_attr( (string) $cfg['alert_email'] ); ?>" placeholder="ops@example.com">
							</label>
							<label for="eosite-wcm-webhook">
								<span><?php esc_html_e( 'Slack or Discord Incoming Webhook URL', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="text" id="eosite-wcm-webhook" autocomplete="off" value="<?php echo esc_attr( (string) $cfg['alert_webhook_url'] ); ?>" placeholder="https://hooks.slack.com/services/…">
							</label>
							<label for="eosite-wcm-tg-token">
								<span><?php esc_html_e( 'Telegram Bot Token (optional)', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="text" id="eosite-wcm-tg-token" autocomplete="off" value="<?php echo esc_attr( (string) $cfg['telegram_bot_token'] ); ?>" placeholder="123456789:AAH...">
							</label>
							<label for="eosite-wcm-tg-chat">
								<span><?php esc_html_e( 'Telegram Chat ID (optional)', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="text" id="eosite-wcm-tg-chat" autocomplete="off" value="<?php echo esc_attr( (string) $cfg['telegram_chat_id'] ); ?>" placeholder="-1001234567890 or @channel">
							</label>
							<p class="eosite-wcm-muted"><?php esc_html_e( 'Saved webhook URLs and Telegram tokens are masked automatically (***MASKED***). Leave masked to keep your existing secret.', 'eosite-webhook-monitor-for-woocommerce' ); ?></p>
							<button type="button" class="eosite-wcm-btn eosite-wcm-btn-primary" id="eosite-wcm-save-btn"><?php esc_html_e( 'Save Settings', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
						</div>
					</div>
				</div>

				<div class="eosite-wcm-panel eosite-wcm-panel-top">
					<div class="eosite-wcm-panel-head">
						<h2><?php esc_html_e( 'Settings JSON Export / Import', 'eosite-webhook-monitor-for-woocommerce' ); ?></h2>
					</div>
					<div class="eosite-wcm-two-col">
						<div class="eosite-wcm-form">
							<label class="eosite-wcm-inline-check">
								<input type="checkbox" id="eosite-wcm-mask-export" checked="checked">
								<span><?php esc_html_e( 'Mask Slack/Discord URL & Telegram token on export', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
							</label>
							<div>
								<button type="button" class="eosite-wcm-btn eosite-wcm-btn-primary" id="eosite-wcm-export-btn"><?php esc_html_e( 'Export Settings JSON', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
							</div>
						</div>
						<div class="eosite-wcm-form">
							<label for="eosite-wcm-import-file">
								<span><?php esc_html_e( 'Load Blueprint JSON File or Paste Below', 'eosite-webhook-monitor-for-woocommerce' ); ?></span>
								<input type="file" id="eosite-wcm-import-file" accept=".json,application/json">
							</label>
							<textarea rows="3" id="eosite-wcm-import-json" aria-label="<?php esc_attr_e( 'Blueprint JSON payload', 'eosite-webhook-monitor-for-woocommerce' ); ?>" placeholder='{"settings":{"auto_retry":true,"max_retries":3,"alert_threshold":3}}'></textarea>
							<div>
								<button type="button" class="eosite-wcm-btn eosite-wcm-btn-primary" id="eosite-wcm-import-btn"><?php esc_html_e( 'Import Settings JSON', 'eosite-webhook-monitor-for-woocommerce' ); ?></button>
							</div>
						</div>
					</div>
				</div>
			</section>

			<div class="eosite-wcm-toast" id="eosite-wcm-toast" role="status" aria-live="polite"></div>
		</div>
		<?php
	}
}
