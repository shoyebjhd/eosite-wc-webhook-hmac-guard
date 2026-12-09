<?php
/**
 * WooCommerce Webhook delivery watcher, HMAC-SHA256 signer/verifier, safe re-enable, and Slack/Discord alerts.
 *
 * @package Eosite_HookWatch_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Eosite_Wchw_Monitor
 */
class Eosite_Wchw_Monitor {

	/**
	 * Sentinel used when masking webhook secrets in exported JSON blueprints.
	 */
	const MASKED_SECRET = '***MASKED***';

	/**
	 * Default settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_settings() {
		return array(
			'alert_email'       => '',
			'alert_webhook_url' => '',
			'cooldown_minutes'  => 15,
			'log_successes'     => true,
			'alert_on_failure'  => true,
		);
	}

	/**
	 * Fetch settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings() {
		$saved = get_option( EOSITE_WCHW_OPT_CFG, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::get_default_settings() );
	}

	/**
	 * Sanitize incoming settings payload.
	 *
	 * @param array<string, mixed>      $input    Raw payload.
	 * @param array<string, mixed>|null $existing Optional existing settings to preserve masked secrets.
	 * @return array<string, mixed>
	 */
	public static function sanitize_settings( $input, $existing = null ) {
		$defaults = self::get_default_settings();
		$in       = is_array( $input ) ? $input : array();
		$out      = $defaults;

		$email              = isset( $in['alert_email'] ) ? sanitize_email( trim( (string) $in['alert_email'] ) ) : '';
		$out['alert_email'] = is_email( $email ) ? $email : '';

		$raw_hook = isset( $in['alert_webhook_url'] ) ? trim( (string) $in['alert_webhook_url'] ) : '';
		if ( self::MASKED_SECRET === $raw_hook && is_array( $existing ) && ! empty( $existing['alert_webhook_url'] ) ) {
			$out['alert_webhook_url'] = (string) $existing['alert_webhook_url'];
		} else {
			$hook_raw                 = esc_url_raw( $raw_hook );
			$out['alert_webhook_url'] = ( '' !== $hook_raw && wp_http_validate_url( $hook_raw ) ) ? $hook_raw : '';
		}

		$cd                      = isset( $in['cooldown_minutes'] ) ? absint( $in['cooldown_minutes'] ) : 15;
		$out['cooldown_minutes'] = max( 1, min( 1440, $cd ) );
		$out['log_successes']    = ! empty( $in['log_successes'] );
		$out['alert_on_failure'] = ! empty( $in['alert_on_failure'] );

		return $out;
	}

	/**
	 * Export HookWatch settings as a portable JSON-ready array.
	 *
	 * @param bool $mask_secrets Whether to mask alert_webhook_url when non-empty.
	 * @return array<string, mixed>
	 */
	public static function export_blueprint( $mask_secrets = true ) {
		$cfg = self::get_settings();
		if ( $mask_secrets && ! empty( $cfg['alert_webhook_url'] ) ) {
			$cfg['alert_webhook_url'] = self::MASKED_SECRET;
		}
		return array(
			'plugin'      => 'eosite-hookwatch-for-woocommerce',
			'version'     => EOSITE_WCHW_VERSION,
			'exported_at' => gmdate( 'c' ),
			'masked'      => (bool) $mask_secrets,
			'settings'    => $cfg,
		);
	}

	/**
	 * Compute percentile value from an array of integer latencies.
	 *
	 * @param array<int, int> $values Latency values in ms.
	 * @param float           $pct    Percentile (0..1), e.g. 0.95.
	 * @return int
	 */
	private static function compute_percentile( $values, $pct = 0.95 ) {
		if ( empty( $values ) ) {
			return 0;
		}
		sort( $values, SORT_NUMERIC );
		$count = count( $values );
		$idx   = (int) max( 0, min( $count - 1, ceil( $pct * $count ) - 1 ) );
		return (int) $values[ $idx ];
	}

	/**
	 * Compute per-topic failure breakdown, average latency, and p95 latency across captured deliveries.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_analytics_summary() {
		$log       = get_option( EOSITE_WCHW_OPT_LOG, array() );
		$log       = is_array( $log ) ? $log : array();
		$durations = array();
		$by_topic  = array();

		foreach ( $log as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$topic = sanitize_text_field( (string) ( $row['topic'] ?? '' ) );
			if ( '' === $topic ) {
				$topic = 'unknown';
			}
			$ms = absint( $row['duration_ms'] ?? 0 );
			$ok = ! empty( $row['ok'] );

			$durations[] = $ms;
			if ( ! isset( $by_topic[ $topic ] ) ) {
				$by_topic[ $topic ] = array(
					'topic'     => $topic,
					'total'     => 0,
					'failures'  => 0,
					'durations' => array(),
				);
			}
			++$by_topic[ $topic ]['total'];
			if ( ! $ok ) {
				++$by_topic[ $topic ]['failures'];
			}
			$by_topic[ $topic ]['durations'][] = $ms;
		}

		$topics = array();
		foreach ( $by_topic as $t ) {
			$total    = (int) $t['total'];
			$failures = (int) $t['failures'];
			$topics[] = array(
				'topic'        => $t['topic'],
				'total'        => $total,
				'failures'     => $failures,
				'failure_rate' => $total > 0 ? round( ( $failures / $total ) * 100, 1 ) : 0.0,
				'p95_ms'       => self::compute_percentile( $t['durations'], 0.95 ),
			);
		}

		usort(
			$topics,
			static function ( $a, $b ) {
				if ( $a['failures'] !== $b['failures'] ) {
					return $b['failures'] <=> $a['failures'];
				}
				return $b['total'] <=> $a['total'];
			}
		);

		$avg_ms = ! empty( $durations ) ? (int) round( array_sum( $durations ) / count( $durations ) ) : 0;

		return array(
			'total_logged'   => count( $durations ),
			'avg_latency_ms' => $avg_ms,
			'p95_latency_ms' => self::compute_percentile( $durations, 0.95 ),
			'topics'         => $topics,
		);
	}

	/**
	 * Format and neutralize a single RFC 4180 CSV cell against spreadsheet formula injection.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function format_csv_cell( $value ) {
		$str = (string) $value;
		if ( '' !== $str && in_array( $str[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$str = "'" . $str;
		}
		return '"' . str_replace( '"', '""', $str ) . '"';
	}

	/**
	 * Build a pure in-memory RFC 4180 CSV string of captured webhook deliveries.
	 *
	 * @return string
	 */
	public static function build_delivery_log_csv() {
		$log = get_option( EOSITE_WCHW_OPT_LOG, array() );
		$log = is_array( $log ) ? $log : array();

		$headers = array(
			'UTC Time',
			'Webhook ID',
			'Name',
			'Topic',
			'Delivery URL',
			'HTTP Code',
			'Duration (ms)',
			'Outcome',
			'Error',
		);

		$lines   = array();
		$lines[] = implode( ',', array_map( array( __CLASS__, 'format_csv_cell' ), $headers ) );

		foreach ( $log as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$cells   = array(
				(string) ( $row['time'] ?? '' ),
				absint( $row['webhook_id'] ?? 0 ),
				(string) ( $row['name'] ?? '' ),
				(string) ( $row['topic'] ?? '' ),
				(string) ( $row['delivery_url'] ?? '' ),
				absint( $row['http_code'] ?? 0 ),
				absint( $row['duration_ms'] ?? 0 ),
				! empty( $row['ok'] ) ? 'DELIVERED' : 'FAILED',
				(string) ( $row['error'] ?? '' ),
			);
			$lines[] = implode( ',', array_map( array( __CLASS__, 'format_csv_cell' ), $cells ) );
		}

		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Register WooCommerce delivery listener & Site Health test.
	 */
	public static function init() {
		add_action( 'woocommerce_webhook_delivery', array( __CLASS__, 'on_webhook_delivery' ), 10, 5 );
		add_filter( 'site_status_tests', array( __CLASS__, 'register_site_health_test' ) );
	}

	/**
	 * Compute WooCommerce-compatible HMAC-SHA256 Base64 signature.
	 *
	 * @param string $payload Raw JSON payload string.
	 * @param string $secret  Webhook signing secret.
	 * @return string
	 */
	public static function sign_payload( $payload, $secret ) {
		return base64_encode( hash_hmac( 'sha256', (string) $payload, (string) $secret, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Standard WooCommerce HMAC-SHA256 base64 header format.
	}

	/**
	 * Verify an incoming X-WC-Webhook-Signature header using constant-time comparison.
	 *
	 * @param string $payload   Raw JSON payload string.
	 * @param string $secret    Webhook secret.
	 * @param string $signature Candidate X-WC-Webhook-Signature header value.
	 * @return bool
	 */
	public static function verify_signature( $payload, $secret, $signature ) {
		$expected = self::sign_payload( $payload, $secret );
		return hash_equals( $expected, trim( (string) $signature ) );
	}

	/**
	 * Build Slack (`text`) or Discord (`content`) alert payload based on webhook host.
	 *
	 * @param string $webhook_url Destination webhook URL.
	 * @param string $message     Alert body text.
	 * @return array<string, string>
	 */
	public static function build_alert_payload( $webhook_url, $message ) {
		$host = strtolower( (string) wp_parse_url( $webhook_url, PHP_URL_HOST ) );
		if ( false !== strpos( $host, 'discord.com' ) || false !== strpos( $host, 'discordapp.com' ) ) {
			return array( 'content' => $message );
		}
		return array( 'text' => $message );
	}

	/**
	 * List all registered WooCommerce webhooks safely from wc_webhooks table.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_webhooks() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return array();
		}
		$table  = $wpdb->prefix . 'wc_webhooks';
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $exists !== $table ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only read of WooCommerce wc_webhooks table.
		$rows = $wpdb->get_results(
			"SELECT webhook_id, status, name, delivery_url, topic, failure_count, date_modified_gmt FROM `{$wpdb->prefix}wc_webhooks` ORDER BY webhook_id DESC LIMIT 100",
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'id'            => absint( $r['webhook_id'] ?? 0 ),
				'status'        => sanitize_key( (string) ( $r['status'] ?? 'disabled' ) ),
				'name'          => sanitize_text_field( (string) ( $r['name'] ?? '' ) ),
				'delivery_url'  => esc_url_raw( (string) ( $r['delivery_url'] ?? '' ) ),
				'topic'         => sanitize_text_field( (string) ( $r['topic'] ?? '' ) ),
				'failure_count' => absint( $r['failure_count'] ?? 0 ),
				'modified_gmt'  => sanitize_text_field( (string) ( $r['date_modified_gmt'] ?? '' ) ),
			);
		}
		return $out;
	}

	/**
	 * Fetch a single webhook record including secret for server-side test replay (never exposed to browser JS).
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return array<string, mixed>|null
	 */
	private static function get_webhook_internal( $webhook_id ) {
		$id = absint( $webhook_id );
		if ( $id <= 0 ) {
			return null;
		}
		if ( class_exists( 'WC_Webhook' ) ) {
			$wh = new WC_Webhook( $id );
			if ( $wh->get_id() > 0 ) {
				return array(
					'id'           => $wh->get_id(),
					'name'         => (string) $wh->get_name(),
					'topic'        => (string) $wh->get_topic(),
					'delivery_url' => (string) $wh->get_delivery_url(),
					'secret'       => (string) $wh->get_secret(),
					'status'       => (string) $wh->get_status(),
				);
			}
		}

		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_row' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only fallback read of WooCommerce wc_webhooks table.
			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT webhook_id, name, topic, delivery_url, secret, status FROM `{$wpdb->prefix}wc_webhooks` WHERE webhook_id = %d", $id ),
				ARRAY_A
			);
			if ( is_array( $row ) ) {
				return array(
					'id'           => absint( $row['webhook_id'] ),
					'name'         => (string) $row['name'],
					'topic'        => (string) $row['topic'],
					'delivery_url' => (string) $row['delivery_url'],
					'secret'       => (string) $row['secret'],
					'status'       => (string) $row['status'],
				);
			}
		}
		return null;
	}

	/**
	 * Re-enable a paused or disabled WooCommerce webhook and reset its failure counter.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return array<string, mixed>
	 */
	public static function reenable_webhook( $webhook_id ) {
		$id = absint( $webhook_id );
		if ( $id <= 0 ) {
			return array(
				'ok'      => false,
				'message' => __( 'Invalid webhook ID.', 'eosite-hookwatch-for-woocommerce' ),
			);
		}

		if ( class_exists( 'WC_Webhook' ) ) {
			$wh = new WC_Webhook( $id );
			if ( $wh->get_id() > 0 ) {
				$wh->set_status( 'active' );
				$wh->set_failure_count( 0 );
				$wh->save();
				return array(
					'ok'      => true,
					'id'      => $id,
					'message' => __( 'Webhook reactivated via WC_Webhook API and failure count reset.', 'eosite-hookwatch-for-woocommerce' ),
				);
			}
		}

		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'update' ) ) {
			$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prefix . 'wc_webhooks',
				array(
					'status'        => 'active',
					'failure_count' => 0,
				),
				array( 'webhook_id' => $id ),
				array( '%s', '%d' ),
				array( '%d' )
			);
			if ( false !== $updated ) {
				return array(
					'ok'      => true,
					'id'      => $id,
					'message' => __( 'Webhook status restored to active and failure count reset.', 'eosite-hookwatch-for-woocommerce' ),
				);
			}
		}

		return array(
			'ok'      => false,
			'message' => __( 'Unable to update webhook status.', 'eosite-hookwatch-for-woocommerce' ),
		);
	}

	/**
	 * Send a signed synthetic test ping to a registered WooCommerce webhook's delivery URL.
	 *
	 * @param int $webhook_id Registered webhook ID.
	 * @return array<string, mixed>
	 */
	public static function replay_test_delivery( $webhook_id ) {
		$wh = self::get_webhook_internal( $webhook_id );
		if ( ! $wh || empty( $wh['delivery_url'] ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Webhook not found or has no delivery URL.', 'eosite-hookwatch-for-woocommerce' ),
			);
		}

		$payload = wp_json_encode(
			array(
				'eosite_hookwatch_test' => true,
				'webhook_id'            => $wh['id'],
				'topic'                 => $wh['topic'],
				'timestamp_utc'         => gmdate( 'c' ),
			)
		);

		$res = self::dispatch_signed_request( $wh['delivery_url'], (string) $payload, (string) $wh['secret'], (string) $wh['topic'], (int) $wh['id'] );

		self::append_log(
			array(
				'time'         => gmdate( 'Y-m-d H:i:s' ),
				'webhook_id'   => $wh['id'],
				'name'         => $wh['name'],
				'topic'        => $wh['topic'] ? $wh['topic'] : 'test.replay',
				'delivery_url' => $wh['delivery_url'],
				'http_code'    => absint( $res['http_code'] ?? 0 ),
				'duration_ms'  => absint( $res['duration_ms'] ?? 0 ),
				'ok'           => ! empty( $res['ok'] ),
				'error'        => empty( $res['ok'] ) ? (string) ( $res['message'] ?? '' ) : '',
			)
		);

		return $res;
	}

	/**
	 * Dispatch an HMAC-SHA256 signed JSON webhook request via wp_safe_remote_post().
	 *
	 * @param string $url        Destination URL.
	 * @param string $payload    Raw JSON body.
	 * @param string $secret     Signing secret.
	 * @param string $topic      Webhook topic header.
	 * @param int    $webhook_id Optional webhook ID.
	 * @return array<string, mixed>
	 */
	public static function dispatch_signed_request( $url, $payload, $secret, $topic = 'eosite.test', $webhook_id = 0 ) {
		$clean_url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $clean_url || ! wp_http_validate_url( $clean_url ) ) {
			return array(
				'ok'          => false,
				'http_code'   => 0,
				'duration_ms' => 0,
				'signature'   => '',
				'message'     => __( 'Invalid or disallowed destination URL.', 'eosite-hookwatch-for-woocommerce' ),
			);
		}

		$sig   = self::sign_payload( $payload, $secret );
		$start = microtime( true );
		$resp  = wp_safe_remote_post(
			$clean_url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Content-Type'              => 'application/json',
					'User-Agent'                => 'EOSITE-HookWatch/' . EOSITE_WCHW_VERSION,
					'X-WC-Webhook-Topic'        => sanitize_text_field( (string) $topic ),
					'X-WC-Webhook-Event'        => 'eosite_test',
					'X-WC-Webhook-ID'           => (string) absint( $webhook_id ),
					'X-WC-Webhook-Delivery-ID'  => wp_generate_uuid4(),
					'X-WC-Webhook-Signature'    => $sig,
				),
				'body'    => (string) $payload,
			)
		);
		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $resp ) ) {
			return array(
				'ok'          => false,
				'http_code'   => 0,
				'duration_ms' => $ms,
				'signature'   => $sig,
				'message'     => $resp->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $resp );
		$ok   = $code >= 200 && $code < 300;
		return array(
			'ok'          => $ok,
			'http_code'   => $code,
			'duration_ms' => $ms,
			'signature'   => $sig,
			'message'     => $ok
				/* translators: 1: HTTP status, 2: latency ms */
				? sprintf( __( 'Signed delivery accepted (HTTP %1$d in %2$dms).', 'eosite-hookwatch-for-woocommerce' ), $code, $ms )
				/* translators: 1: HTTP status, 2: latency ms */
				: sprintf( __( 'Destination rejected delivery (HTTP %1$d in %2$dms).', 'eosite-hookwatch-for-woocommerce' ), $code, $ms ),
		);
	}

	/**
	 * Listener for WooCommerce woocommerce_webhook_delivery action.
	 *
	 * @param array<string, mixed> $http_args  Request args.
	 * @param mixed                $response   WP_Error or response array.
	 * @param float                $duration   Delivery duration in seconds.
	 * @param mixed                $arg        Topic resource argument.
	 * @param int                  $webhook_id WooCommerce webhook ID.
	 */
	public static function on_webhook_delivery( $http_args, $response, $duration, $arg, $webhook_id ) {
		$cfg   = self::get_settings();
		$is_er = is_wp_error( $response );
		$code  = $is_er ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$ok    = ! $is_er && $code >= 200 && $code < 300;
		$err   = $is_er ? $response->get_error_message() : ( $ok ? '' : sprintf( 'HTTP %d', $code ) );

		if ( $ok && empty( $cfg['log_successes'] ) ) {
			return;
		}

		$wh = self::get_webhook_internal( (int) $webhook_id );
		$entry = array(
			'time'         => gmdate( 'Y-m-d H:i:s' ),
			'webhook_id'   => absint( $webhook_id ),
			'name'         => $wh ? $wh['name'] : sprintf( 'Webhook #%d', absint( $webhook_id ) ),
			'topic'        => $wh ? $wh['topic'] : '',
			'delivery_url' => $wh ? $wh['delivery_url'] : '',
			'http_code'    => $code,
			'duration_ms'  => (int) round( (float) $duration * 1000 ),
			'ok'           => $ok,
			'error'        => sanitize_text_field( (string) $err ),
		);

		self::append_log( $entry );

		if ( ! $ok && ! empty( $cfg['alert_on_failure'] ) ) {
			self::maybe_send_failure_alert( $entry );
		}
	}

	/**
	 * Append a delivery entry to the 80-item ring buffer.
	 *
	 * @param array<string, mixed> $entry Log row.
	 */
	public static function append_log( $entry ) {
		$log = get_option( EOSITE_WCHW_OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift( $log, $entry );
		update_option( EOSITE_WCHW_OPT_LOG, array_slice( $log, 0, 80 ), false );
	}

	/**
	 * Dispatch rate-limited failure alert (or unthrottled test alert) to Slack, Discord, and/or email.
	 *
	 * @param array<string, mixed> $entry   Delivery failure entry.
	 * @param bool                 $is_test Manual test mode flag.
	 * @return array<string, mixed>
	 */
	public static function maybe_send_failure_alert( $entry, $is_test = false ) {
		$cfg = self::get_settings();
		if ( ! $is_test ) {
			$cd_key = 'eosite_wchw_cd_' . absint( $entry['webhook_id'] ?? 0 );
			if ( get_transient( $cd_key ) ) {
				return array(
					'ok'        => true,
					'throttled' => true,
				);
			}
			set_transient( $cd_key, 1, max( 1, absint( $cfg['cooldown_minutes'] ) ) * MINUTE_IN_SECONDS );
		}

		$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$text = $is_test
			? sprintf( '[EOSITE HookWatch TEST] Alert channel verified for %s (%s UTC).', $site, gmdate( 'Y-m-d H:i:s' ) )
			: sprintf(
				'[EOSITE HookWatch FAIL] %s — Webhook #%d (%s | %s) failed: %s (%dms)',
				$site,
				absint( $entry['webhook_id'] ?? 0 ),
				(string) ( $entry['name'] ?? '' ),
				(string) ( $entry['topic'] ?? '' ),
				(string) ( $entry['error'] ?? 'HTTP error' ),
				absint( $entry['duration_ms'] ?? 0 )
			);

		$hook_ok  = false;
		$email_ok = false;

		if ( ! empty( $cfg['alert_webhook_url'] ) && wp_http_validate_url( $cfg['alert_webhook_url'] ) ) {
			$payload = self::build_alert_payload( $cfg['alert_webhook_url'], $text );
			$resp    = wp_safe_remote_post(
				$cfg['alert_webhook_url'],
				array(
					'timeout' => 8,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( $payload ),
				)
			);
			if ( ! is_wp_error( $resp ) ) {
				$c       = (int) wp_remote_retrieve_response_code( $resp );
				$hook_ok = $c >= 200 && $c < 300;
			}
		}

		if ( ! empty( $cfg['alert_email'] ) && is_email( $cfg['alert_email'] ) ) {
			$subject  = $is_test
				? sprintf( '[HookWatch Test] %s', $site )
				: sprintf( '[HookWatch Alert] WooCommerce Webhook Failure on %s', $site );
			$email_ok = (bool) wp_mail( $cfg['alert_email'], $subject, $text );
		}

		return array(
			'ok'         => $hook_ok || $email_ok,
			'webhook_ok' => $hook_ok,
			'email_ok'   => $email_ok,
			'message'    => ( $hook_ok || $email_ok )
				? __( 'Alert delivered successfully.', 'eosite-hookwatch-for-woocommerce' )
				: __( 'Configure an alert email or valid Slack/Discord webhook URL first.', 'eosite-hookwatch-for-woocommerce' ),
		);
	}

	/**
	 * Compute dashboard KPI summary.
	 *
	 * @return array<string, int>
	 */
	public static function get_kpis() {
		$hooks  = self::list_webhooks();
		$log    = get_option( EOSITE_WCHW_OPT_LOG, array() );
		$log    = is_array( $log ) ? $log : array();
		$active = 0;
		$paused = 0;

		foreach ( $hooks as $h ) {
			if ( 'active' === $h['status'] ) {
				++$active;
			} else {
				++$paused;
			}
		}

		$failures = 0;
		foreach ( $log as $row ) {
			if ( empty( $row['ok'] ) ) {
				++$failures;
			}
		}

		return array(
			'total'    => count( $hooks ),
			'active'   => $active,
			'paused'   => $paused,
			'failures' => $failures,
			'logged'   => count( $log ),
		);
	}

	/**
	 * Register Site Health direct test for paused/failing WooCommerce webhooks.
	 *
	 * @param array<string, mixed> $tests Site Health tests.
	 * @return array<string, mixed>
	 */
	public static function register_site_health_test( $tests ) {
		$tests['direct']['eosite_wchw_webhook_health'] = array(
			'label' => __( 'EOSITE HookWatch Webhook Health', 'eosite-hookwatch-for-woocommerce' ),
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
		$kpis = self::get_kpis();
		if ( $kpis['paused'] > 0 ) {
			return array(
				'label'       => sprintf(
					/* translators: %d: number of paused or disabled webhooks */
					__( '%d WooCommerce webhook(s) are paused or disabled', 'eosite-hookwatch-for-woocommerce' ),
					absint( $kpis['paused'] )
				),
				'status'      => 'critical',
				'badge'       => array(
					'label' => __( 'WooCommerce', 'eosite-hookwatch-for-woocommerce' ),
					'color' => 'red',
				),
				'description' => '<p>' . esc_html__( 'WooCommerce automatically disables webhooks after consecutive delivery failures. Review Tools -> HookWatch WC to replay and reactivate them.', 'eosite-hookwatch-for-woocommerce' ) . '</p>',
				'test'        => 'eosite_wchw_webhook_health',
			);
		}

		return array(
			'label'       => __( 'All registered WooCommerce webhooks are active', 'eosite-hookwatch-for-woocommerce' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'WooCommerce', 'eosite-hookwatch-for-woocommerce' ),
				'color' => 'green',
			),
			'description' => '<p>' . esc_html__( 'No paused or auto-disabled WooCommerce webhooks detected.', 'eosite-hookwatch-for-woocommerce' ) . '</p>',
			'test'        => 'eosite_wchw_webhook_health',
		);
	}
}
