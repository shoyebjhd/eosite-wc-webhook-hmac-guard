<?php
/**
 * Admin Studio UI for EOSITE HookWatch Monitor for WooCommerce.
 *
 * @package Eosite_HookWatch_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Eosite_Wchw_Admin
 */
class Eosite_Wchw_Admin {

	/**
	 * Hook into WP Admin.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_eosite_wchw_export_csv', array( __CLASS__, 'handle_export_csv' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register_dashboard_widget' ) );
		add_filter( 'plugin_action_links_' . EOSITE_WCHW_BASENAME, array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Stream pure in-memory RFC 4180 CSV download of captured webhook deliveries.
	 */
	public static function handle_export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions to export delivery logs.', 'eosite-hookwatch-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'eosite_wchw_export_csv' );

		$csv      = Eosite_Wchw_Monitor::build_delivery_log_csv();
		$filename = 'hookwatch-delivery-log-' . gmdate( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Cache-Control: no-store, private' );

		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RFC 4180 CSV download payload with formula-injection neutralization.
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
			'eosite_wchw_dashboard_widget',
			__( 'EOSITE HookWatch — WooCommerce Webhooks', 'eosite-hookwatch-for-woocommerce' ),
			array( __CLASS__, 'render_dashboard_widget' )
		);
	}

	/**
	 * Render Dashboard widget summary cleanly.
	 */
	public static function render_dashboard_widget() {
		$kpis      = Eosite_Wchw_Monitor::get_kpis();
		$analytics = Eosite_Wchw_Monitor::get_analytics_summary();
		$url       = admin_url( 'tools.php?page=eosite-hookwatch-for-woocommerce' );
		echo '<p><strong>' . esc_html__( 'Active:', 'eosite-hookwatch-for-woocommerce' ) . '</strong> ' . absint( $kpis['active'] ) . '/' . absint( $kpis['total'] ) . ' &middot; ';
		echo '<strong>' . esc_html__( 'Paused:', 'eosite-hookwatch-for-woocommerce' ) . '</strong> ' . absint( $kpis['paused'] ) . ' &middot; ';
		echo '<strong>' . esc_html__( 'Failures:', 'eosite-hookwatch-for-woocommerce' ) . '</strong> ' . absint( $kpis['failures'] ) . ' &middot; ';
		echo '<strong>' . esc_html__( 'p95:', 'eosite-hookwatch-for-woocommerce' ) . '</strong> ' . absint( $analytics['p95_latency_ms'] ) . ' ms</p>';
		echo '<p><a class="button button-secondary" href="' . esc_url( $url ) . '">' . esc_html__( 'Open HookWatch Studio', 'eosite-hookwatch-for-woocommerce' ) . '</a></p>';
	}

	/**
	 * Register submenu under Tools.
	 */
	public static function register_menu() {
		$cap = current_user_can( 'manage_woocommerce' ) ? 'manage_woocommerce' : 'manage_options';
		add_management_page(
			__( 'EOSITE HookWatch WC', 'eosite-hookwatch-for-woocommerce' ),
			__( 'HookWatch WC', 'eosite-hookwatch-for-woocommerce' ),
			$cap,
			'eosite-hookwatch-for-woocommerce',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Add Studio action link on Plugins list.
	 *
	 * @param array<int, string> $links Existing links.
	 * @return array<int, string>
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'tools.php?page=eosite-hookwatch-for-woocommerce' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open Studio', 'eosite-hookwatch-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Enqueue Studio stylesheet & JS strictly on this admin screen.
	 *
	 * @param string $hook Current page hook.
	 */
	public static function enqueue_assets( $hook ) {
		if ( 'tools_page_eosite-hookwatch-for-woocommerce' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'eosite-wchw-admin', EOSITE_WCHW_URL . 'assets/admin.css', array(), EOSITE_WCHW_VERSION );
		wp_enqueue_script( 'eosite-wchw-admin', EOSITE_WCHW_URL . 'assets/admin.js', array(), EOSITE_WCHW_VERSION, true );

		wp_localize_script(
			'eosite-wchw-admin',
			'eositeWchwData',
			array(
				'restUrl' => esc_url_raw( rest_url( 'eosite-wchw/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'saved'       => __( 'HookWatch alert settings saved.', 'eosite-hookwatch-for-woocommerce' ),
					'replaying'   => __( 'Dispatching signed test delivery...', 'eosite-hookwatch-for-woocommerce' ),
					'reactivated' => __( 'Webhook reactivated and failure counter reset.', 'eosite-hookwatch-for-woocommerce' ),
					'match'       => __( 'VALID — Signature matches payload & secret.', 'eosite-hookwatch-for-woocommerce' ),
					'mismatch'    => __( 'INVALID — Signature mismatch.', 'eosite-hookwatch-for-woocommerce' ),
					'exported'    => __( 'Settings JSON blueprint exported.', 'eosite-hookwatch-for-woocommerce' ),
					'imported'    => __( 'Settings JSON blueprint imported & applied.', 'eosite-hookwatch-for-woocommerce' ),
					'invalidJson' => __( 'Please provide valid HookWatch blueprint JSON.', 'eosite-hookwatch-for-woocommerce' ),
					'error'       => __( 'Request failed. Please retry.', 'eosite-hookwatch-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Render Studio v2 UI (clean PHP tags, zero stray translator text).
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$cfg       = Eosite_Wchw_Monitor::get_settings();
		$kpis      = Eosite_Wchw_Monitor::get_kpis();
		$analytics = Eosite_Wchw_Monitor::get_analytics_summary();
		$hooks     = Eosite_Wchw_Monitor::list_webhooks();
		$log       = get_option( EOSITE_WCHW_OPT_LOG, array() );
		$log       = is_array( $log ) ? $log : array();
		$csv_url   = wp_nonce_url( admin_url( 'admin-post.php?action=eosite_wchw_export_csv' ), 'eosite_wchw_export_csv' );

		$has_alerts = ! empty( $cfg['alert_email'] ) || ! empty( $cfg['alert_webhook_url'] );
		$sample_json = "{\n  \"id\": 1042,\n  \"status\": \"processing\",\n  \"total\": \"129.00\",\n  \"currency\": \"USD\"\n}";
		?>
		<div class="wrap eosite-wchw-studio">
			<div class="eosite-wchw-hero">
				<div>
					<div class="eosite-wchw-kicker">
						<span class="eosite-wchw-dot"></span>
						<span><?php esc_html_e( 'EOSITE WOOCOMMERCE INTEGRATION STUDIO', 'eosite-hookwatch-for-woocommerce' ); ?></span>
						<span class="eosite-wchw-ver">v<?php echo esc_html( EOSITE_WCHW_VERSION ); ?></span>
					</div>
					<h1><?php esc_html_e( 'EOSITE HookWatch Monitor for WooCommerce', 'eosite-hookwatch-for-woocommerce' ); ?></h1>
					<p><?php esc_html_e( 'Detect silent WooCommerce webhook failures, prevent ERP/fulfillment sync blackouts, replay signed test payloads in one click, and verify HMAC-SHA256 signatures.', 'eosite-hookwatch-for-woocommerce' ); ?></p>
				</div>
				<div class="eosite-wchw-hero-actions">
					<button type="button" class="eosite-wchw-btn eosite-wchw-btn-ghost" id="eosite-wchw-test-alert-btn"><?php esc_html_e( 'Send Test Alert', 'eosite-hookwatch-for-woocommerce' ); ?></button>
				</div>
			</div>

			<div class="eosite-wchw-checklist">
				<div class="eosite-wchw-step <?php echo $kpis['total'] > 0 ? 'is-done' : ''; ?>">
					<span class="eosite-wchw-step-num">1</span>
					<div>
						<strong><?php esc_html_e( 'Audit Registered WooCommerce Webhooks', 'eosite-hookwatch-for-woocommerce' ); ?></strong>
						<span><?php esc_html_e( 'Inspect status, topic, destination URL & failure counters.', 'eosite-hookwatch-for-woocommerce' ); ?></span>
					</div>
				</div>
				<div class="eosite-wchw-step <?php echo $has_alerts ? 'is-done' : ''; ?>">
					<span class="eosite-wchw-step-num">2</span>
					<div>
						<strong><?php esc_html_e( 'Enable Cooldown-Protected Alerts', 'eosite-hookwatch-for-woocommerce' ); ?></strong>
						<span><?php esc_html_e( 'Route HTTP 4xx/5xx or timeout alerts to Slack, Discord, or email.', 'eosite-hookwatch-for-woocommerce' ); ?></span>
					</div>
				</div>
				<div class="eosite-wchw-step <?php echo 0 === $kpis['paused'] ? 'is-done' : ''; ?>">
					<span class="eosite-wchw-step-num">3</span>
					<div>
						<strong><?php esc_html_e( 'Replay & Verify HMAC-SHA256 Signatures', 'eosite-hookwatch-for-woocommerce' ); ?></strong>
						<span><?php esc_html_e( 'Test endpoints with live signed deliveries and reset paused hooks.', 'eosite-hookwatch-for-woocommerce' ); ?></span>
					</div>
				</div>
			</div>

			<div class="eosite-wchw-kpi-grid">
				<div class="eosite-wchw-card">
					<div class="eosite-wchw-kpi-lbl"><?php esc_html_e( 'Active Webhooks', 'eosite-hookwatch-for-woocommerce' ); ?></div>
					<div class="eosite-wchw-kpi-val"><?php echo absint( $kpis['active'] ); ?><span>/<?php echo absint( $kpis['total'] ); ?></span></div>
					<div class="eosite-wchw-kpi-sub"><?php esc_html_e( 'Registered in wc_webhooks table', 'eosite-hookwatch-for-woocommerce' ); ?></div>
				</div>
				<div class="eosite-wchw-card">
					<div class="eosite-wchw-kpi-lbl"><?php esc_html_e( 'Paused / Auto-Disabled', 'eosite-hookwatch-for-woocommerce' ); ?></div>
					<div class="eosite-wchw-kpi-val"><?php echo absint( $kpis['paused'] ); ?></div>
					<div class="eosite-wchw-kpi-sub">
						<?php
						printf(
							/* translators: %d: number of paused webhooks */
							esc_html__( '%d webhook(s) require attention', 'eosite-hookwatch-for-woocommerce' ),
							absint( $kpis['paused'] )
						);
						?>
					</div>
				</div>
				<div class="eosite-wchw-card">
					<div class="eosite-wchw-kpi-lbl"><?php esc_html_e( 'Logged Delivery Failures', 'eosite-hookwatch-for-woocommerce' ); ?></div>
					<div class="eosite-wchw-kpi-val"><?php echo absint( $kpis['failures'] ); ?></div>
					<div class="eosite-wchw-kpi-sub">
						<?php
						printf(
							/* translators: %d: total deliveries stored in ring buffer */
							esc_html__( 'Out of last %d captured deliveries', 'eosite-hookwatch-for-woocommerce' ),
							absint( $kpis['logged'] )
						);
						?>
					</div>
				</div>
				<div class="eosite-wchw-card">
					<div class="eosite-wchw-kpi-lbl"><?php esc_html_e( 'p95 Delivery Latency', 'eosite-hookwatch-for-woocommerce' ); ?></div>
					<div class="eosite-wchw-kpi-val"><?php echo absint( $analytics['p95_latency_ms'] ); ?><span>ms</span></div>
					<div class="eosite-wchw-kpi-sub">
						<?php
						printf(
							/* translators: 1: avg latency ms, 2: alert cooldown minutes */
							esc_html__( 'Avg: %1$dms · Cooldown: %2$dm', 'eosite-hookwatch-for-woocommerce' ),
							absint( $analytics['avg_latency_ms'] ),
							absint( $cfg['cooldown_minutes'] )
						);
						?>
					</div>
				</div>
			</div>

			<div class="eosite-wchw-tabs" role="tablist">
				<button type="button" class="eosite-wchw-tab is-active" data-tab="webhooks" role="tab" aria-selected="true"><?php esc_html_e( 'Registered Webhooks', 'eosite-hookwatch-for-woocommerce' ); ?></button>
				<button type="button" class="eosite-wchw-tab" data-tab="log" role="tab" aria-selected="false"><?php esc_html_e( 'Delivery Audit Log', 'eosite-hookwatch-for-woocommerce' ); ?></button>
				<button type="button" class="eosite-wchw-tab" data-tab="hmac" role="tab" aria-selected="false"><?php esc_html_e( 'HMAC-SHA256 Workbench', 'eosite-hookwatch-for-woocommerce' ); ?></button>
				<button type="button" class="eosite-wchw-tab" data-tab="alerts" role="tab" aria-selected="false"><?php esc_html_e( 'Alert Settings', 'eosite-hookwatch-for-woocommerce' ); ?></button>
			</div>

			<section class="eosite-wchw-tab-pane is-active" data-pane="webhooks">
				<div class="eosite-wchw-panel">
					<div class="eosite-wchw-panel-head">
						<h2><?php esc_html_e( 'WooCommerce Webhooks & 1-Click Replay / Reactivation', 'eosite-hookwatch-for-woocommerce' ); ?></h2>
					</div>
					<div class="eosite-wchw-table-wrap">
						<table class="eosite-wchw-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'ID / Name', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Topic', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Delivery URL', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Status / Failures', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'eosite-hookwatch-for-woocommerce' ); ?></th>
								</tr>
							</thead>
							<tbody id="eosite-wchw-hooks-body">
								<?php if ( empty( $hooks ) ) : ?>
									<tr><td colspan="5"><?php esc_html_e( 'No WooCommerce webhooks found. Create webhooks under WooCommerce -> Settings -> Advanced -> Webhooks.', 'eosite-hookwatch-for-woocommerce' ); ?></td></tr>
								<?php else : ?>
									<?php foreach ( $hooks as $h ) : ?>
										<tr>
											<td><strong>#<?php echo absint( $h['id'] ); ?> <?php echo esc_html( $h['name'] ); ?></strong></td>
											<td><code><?php echo esc_html( $h['topic'] ); ?></code></td>
											<td><code><?php echo esc_html( $h['delivery_url'] ); ?></code></td>
											<td>
												<span class="eosite-wchw-pill <?php echo 'active' === $h['status'] ? 'is-good' : 'is-crit'; ?>">
													<?php echo esc_html( strtoupper( $h['status'] ) ); ?>
												</span>
												<span class="eosite-wchw-muted-inline">
													<?php
													printf(
														/* translators: %d: failure count */
														esc_html__( '(%d fails)', 'eosite-hookwatch-for-woocommerce' ),
														absint( $h['failure_count'] )
													);
													?>
												</span>
											</td>
											<td class="eosite-wchw-row-actions">
												<button type="button" class="eosite-wchw-btn-sm eosite-wchw-replay-btn" data-id="<?php echo absint( $h['id'] ); ?>"><?php esc_html_e( 'Replay Signed Test', 'eosite-hookwatch-for-woocommerce' ); ?></button>
												<?php if ( 'active' !== $h['status'] || $h['failure_count'] > 0 ) : ?>
													<button type="button" class="eosite-wchw-btn-sm eosite-wchw-btn-warn eosite-wchw-reenable-btn" data-id="<?php echo absint( $h['id'] ); ?>"><?php esc_html_e( 'Re-enable & Reset', 'eosite-hookwatch-for-woocommerce' ); ?></button>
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

			<section class="eosite-wchw-tab-pane" data-pane="log">
				<div class="eosite-wchw-panel eosite-wchw-panel-gap">
					<div class="eosite-wchw-panel-head">
						<h2><?php esc_html_e( 'Per-Topic Failure Breakdown & p95 Latency', 'eosite-hookwatch-for-woocommerce' ); ?></h2>
					</div>
					<div class="eosite-wchw-table-wrap">
						<table class="eosite-wchw-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Topic', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Deliveries', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Failures', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Failure Rate', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'p95 Latency', 'eosite-hookwatch-for-woocommerce' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php if ( empty( $analytics['topics'] ) ) : ?>
									<tr><td colspan="5"><?php esc_html_e( 'No topic metrics available yet.', 'eosite-hookwatch-for-woocommerce' ); ?></td></tr>
								<?php else : ?>
									<?php foreach ( (array) $analytics['topics'] as $tp ) : ?>
										<tr>
											<td><code><?php echo esc_html( (string) $tp['topic'] ); ?></code></td>
											<td><?php echo absint( $tp['total'] ); ?></td>
											<td>
												<span class="eosite-wchw-pill <?php echo (int) $tp['failures'] > 0 ? 'is-crit' : 'is-good'; ?>">
													<?php echo absint( $tp['failures'] ); ?>
												</span>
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

				<div class="eosite-wchw-panel">
					<div class="eosite-wchw-panel-head">
						<h2><?php esc_html_e( 'Recent Webhook Delivery Log (Last 80 Events)', 'eosite-hookwatch-for-woocommerce' ); ?></h2>
						<a class="eosite-wchw-btn-sm" href="<?php echo esc_url( $csv_url ); ?>"><?php esc_html_e( 'Export CSV (RFC 4180)', 'eosite-hookwatch-for-woocommerce' ); ?></a>
					</div>
					<div class="eosite-wchw-table-wrap">
						<table class="eosite-wchw-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'UTC Time', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Webhook', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Topic', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'HTTP / Latency', 'eosite-hookwatch-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Outcome', 'eosite-hookwatch-for-woocommerce' ); ?></th>
								</tr>
							</thead>
							<tbody id="eosite-wchw-log-body">
								<?php if ( empty( $log ) ) : ?>
									<tr><td colspan="5"><?php esc_html_e( 'No webhook deliveries captured yet.', 'eosite-hookwatch-for-woocommerce' ); ?></td></tr>
								<?php else : ?>
									<?php foreach ( $log as $row ) : ?>
										<tr>
											<td><code><?php echo esc_html( (string) ( $row['time'] ?? '' ) ); ?></code></td>
											<td>#<?php echo absint( $row['webhook_id'] ?? 0 ); ?> <?php echo esc_html( (string) ( $row['name'] ?? '' ) ); ?></td>
											<td><code><?php echo esc_html( (string) ( $row['topic'] ?? '' ) ); ?></code></td>
											<td><?php echo absint( $row['http_code'] ?? 0 ); ?> / <?php echo absint( $row['duration_ms'] ?? 0 ); ?> ms</td>
											<td>
												<span class="eosite-wchw-pill <?php echo ! empty( $row['ok'] ) ? 'is-good' : 'is-crit'; ?>">
													<?php echo ! empty( $row['ok'] ) ? esc_html__( 'DELIVERED', 'eosite-hookwatch-for-woocommerce' ) : esc_html( (string) ( $row['error'] ? $row['error'] : 'FAILED' ) ); ?>
												</span>
											</td>
										</tr>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
				</div>
			</section>

			<section class="eosite-wchw-tab-pane" data-pane="hmac">
				<div class="eosite-wchw-two-col">
					<div class="eosite-wchw-panel">
						<div class="eosite-wchw-panel-head">
							<h2><?php esc_html_e( 'HMAC-SHA256 Signer, Verifier & Live Dispatcher', 'eosite-hookwatch-for-woocommerce' ); ?></h2>
						</div>
						<div class="eosite-wchw-form">
							<label>
								<span><?php esc_html_e( 'JSON Payload Body', 'eosite-hookwatch-for-woocommerce' ); ?></span>
								<textarea rows="6" id="eosite-wchw-hmac-payload"><?php echo esc_textarea( $sample_json ); ?></textarea>
							</label>
							<label>
								<span><?php esc_html_e( 'Webhook Signing Secret', 'eosite-hookwatch-for-woocommerce' ); ?></span>
								<input type="text" id="eosite-wchw-hmac-secret" placeholder="whsec_example_secret">
							</label>
							<label>
								<span><?php esc_html_e( 'Candidate X-WC-Webhook-Signature to Verify (optional)', 'eosite-hookwatch-for-woocommerce' ); ?></span>
								<input type="text" id="eosite-wchw-hmac-candidate" placeholder="Paste base64 signature to verify with hash_equals()">
							</label>
							<label>
								<span><?php esc_html_e( 'Test Destination URL (optional — only used when clicking Dispatch)', 'eosite-hookwatch-for-woocommerce' ); ?></span>
								<input type="url" id="eosite-wchw-hmac-url" placeholder="https://receiver.example.com/wc-webhook">
							</label>
							<div class="eosite-wchw-row-actions">
								<button type="button" class="eosite-wchw-btn eosite-wchw-btn-primary" id="eosite-wchw-hmac-sign-btn"><?php esc_html_e( 'Generate & Verify Signature', 'eosite-hookwatch-for-woocommerce' ); ?></button>
								<button type="button" class="eosite-wchw-btn-sm" id="eosite-wchw-hmac-send-btn"><?php esc_html_e( 'Sign & Dispatch POST', 'eosite-hookwatch-for-woocommerce' ); ?></button>
							</div>
						</div>
					</div>

					<div class="eosite-wchw-panel">
						<div class="eosite-wchw-panel-head">
							<h2><?php esc_html_e( 'Computed Signature & Dispatch Result', 'eosite-hookwatch-for-woocommerce' ); ?></h2>
						</div>
						<p class="eosite-wchw-muted"><?php esc_html_e( 'Matches WooCommerce core base64_encode(hash_hmac("sha256", $payload, $secret, true)) specification.', 'eosite-hookwatch-for-woocommerce' ); ?></p>
						<pre class="eosite-wchw-code-pre" id="eosite-wchw-hmac-output"><?php esc_html_e( 'Click "Generate & Verify Signature" to compute X-WC-Webhook-Signature.', 'eosite-hookwatch-for-woocommerce' ); ?></pre>
					</div>
				</div>
			</section>

			<section class="eosite-wchw-tab-pane" data-pane="alerts">
				<div class="eosite-wchw-panel">
					<div class="eosite-wchw-panel-head">
						<h2><?php esc_html_e( 'Webhook Failure Alert Channels & Cooldown', 'eosite-hookwatch-for-woocommerce' ); ?></h2>
					</div>
					<div class="eosite-wchw-form" style="max-width:620px;">
						<label>
							<span><?php esc_html_e( 'Alert Email Address (optional)', 'eosite-hookwatch-for-woocommerce' ); ?></span>
							<input type="email" id="eosite-wchw-email" value="<?php echo esc_attr( (string) $cfg['alert_email'] ); ?>" placeholder="dev@example.com">
						</label>
						<label>
							<span><?php esc_html_e( 'Slack or Discord Incoming Webhook URL (optional)', 'eosite-hookwatch-for-woocommerce' ); ?></span>
							<input type="url" id="eosite-wchw-webhook" value="<?php echo esc_attr( (string) $cfg['alert_webhook_url'] ); ?>" placeholder="https://hooks.slack.com/services/... or https://discord.com/api/webhooks/...">
						</label>
						<label>
							<span><?php esc_html_e( 'Per-Webhook Alert Cooldown (minutes, 1–1440)', 'eosite-hookwatch-for-woocommerce' ); ?></span>
							<input type="number" id="eosite-wchw-cooldown" min="1" max="1440" value="<?php echo absint( $cfg['cooldown_minutes'] ); ?>">
						</label>
						<label class="eosite-wchw-inline-check">
							<input type="checkbox" id="eosite-wchw-alert-fail" <?php checked( ! empty( $cfg['alert_on_failure'] ) ); ?>>
							<span><?php esc_html_e( 'Dispatch alerts immediately when a WooCommerce webhook delivery fails', 'eosite-hookwatch-for-woocommerce' ); ?></span>
						</label>
						<label class="eosite-wchw-inline-check">
							<input type="checkbox" id="eosite-wchw-log-ok" <?php checked( ! empty( $cfg['log_successes'] ) ); ?>>
							<span><?php esc_html_e( 'Record successful HTTP 2xx deliveries in the 80-event ring log', 'eosite-hookwatch-for-woocommerce' ); ?></span>
						</label>
						<button type="button" class="eosite-wchw-btn eosite-wchw-btn-primary" id="eosite-wchw-save-btn"><?php esc_html_e( 'Save Alert Settings', 'eosite-hookwatch-for-woocommerce' ); ?></button>
					</div>
				</div>

				<div class="eosite-wchw-panel eosite-wchw-panel-top">
					<div class="eosite-wchw-panel-head">
						<h2><?php esc_html_e( 'Settings JSON Export / Import', 'eosite-hookwatch-for-woocommerce' ); ?></h2>
					</div>
					<div class="eosite-wchw-two-col">
						<div class="eosite-wchw-form">
							<label class="eosite-wchw-inline-check">
								<input type="checkbox" id="eosite-wchw-mask-export" checked="checked">
								<span><?php esc_html_e( 'Mask Slack/Discord webhook URL on export (preserves existing secret on re-import)', 'eosite-hookwatch-for-woocommerce' ); ?></span>
							</label>
							<div>
								<button type="button" class="eosite-wchw-btn eosite-wchw-btn-primary" id="eosite-wchw-export-btn"><?php esc_html_e( 'Export Settings JSON', 'eosite-hookwatch-for-woocommerce' ); ?></button>
							</div>
						</div>
						<div class="eosite-wchw-form">
							<label>
								<span><?php esc_html_e( 'Load Blueprint JSON File or Paste JSON Below', 'eosite-hookwatch-for-woocommerce' ); ?></span>
								<input type="file" id="eosite-wchw-import-file" accept=".json,application/json">
							</label>
							<textarea rows="4" id="eosite-wchw-import-json" placeholder='{"settings":{"cooldown_minutes":15,"alert_on_failure":true}}'></textarea>
							<div>
								<button type="button" class="eosite-wchw-btn eosite-wchw-btn-primary" id="eosite-wchw-import-btn"><?php esc_html_e( 'Import Settings JSON', 'eosite-hookwatch-for-woocommerce' ); ?></button>
							</div>
						</div>
					</div>
				</div>
			</section>

			<div class="eosite-wchw-toast" id="eosite-wchw-toast" role="status" aria-live="polite"></div>
		</div>
		<?php
	}
}
