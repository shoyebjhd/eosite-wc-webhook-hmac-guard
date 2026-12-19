<?php
/**
 * Core WooCommerce Webhook monitor, Action Scheduler retry engine, error classifier,
 * missed-orders tracker, multi-channel alerting, and HMAC-SHA256 workbench.
 *
 * @package Eosite_Webhook_Monitor_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Eosite_Wcm_Monitor
 */
class Eosite_Wcm_Monitor {

	/**
	 * Sentinel used when masking secrets in exported JSON blueprints or admin fields.
	 */
	const MASKED_SECRET = '***MASKED***';

	/**
	 * Action Scheduler group name for retry jobs.
	 */
	const AS_GROUP = 'eosite-wcm';

	/**
	 * Action hook name for scheduled delivery retries.
	 */
	const RETRY_HOOK = 'eosite_wcm_retry_delivery';

	/**
	 * Maximum entries retained in the non-autoloaded ring log.
	 */
	const MAX_LOG_ENTRIES = 150;

	/**
	 * Backoff delays (in minutes) indexed by retry attempt (1-based).
	 *
	 * @var array<int, int>
	 */
	const BACKOFF_MINUTES = array( 2, 10, 30, 60, 120 );

	/**
	 * Default plugin settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_settings() {
		return array(
			'alert_email'        => '',
			'alert_webhook_url'  => '',
			'telegram_bot_token' => '',
			'telegram_chat_id'   => '',
			'cooldown_minutes'   => 15,
			'alert_threshold'    => 1,
			'alert_on_failure'   => true,
			'alert_on_recovery'  => true,
			'log_successes'      => true,
			'auto_retry'         => true,
			'max_retries'        => 3,
			'order_state_guard'  => true,
		);
	}

	/**
	 * Fetch settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings() {
		$saved = get_option( EOSITE_WCM_OPT_CFG, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::get_default_settings() );
	}

	/**
	 * Fetch retry counters safely.
	 *
	 * @return array<string, int>
	 */
	public static function get_retry_stats() {
		$raw = get_option( EOSITE_WCM_OPT_RETRY_STATS, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'queued'        => absint( $raw['queued'] ?? 0 ),
			'retried'       => absint( $raw['retried'] ?? 0 ),
			'recovered'     => absint( $raw['recovered'] ?? 0 ),
			'skipped_stale' => absint( $raw['skipped_stale'] ?? 0 ),
		);
	}

	/**
	 * Increment a single retry stat counter safely.
	 *
	 * @param string $key Counter key.
	 */
	private static function bump_retry_stat( $key ) {
		$stats = self::get_retry_stats();
		if ( isset( $stats[ $key ] ) ) {
			++$stats[ $key ];
			update_option( EOSITE_WCM_OPT_RETRY_STATS, $stats, false );
		}
	}

	/**
	 * Sanitize incoming settings payload while preserving masked secrets.
	 *
	 * @param array<string, mixed>      $input    Raw payload.
	 * @param array<string, mixed>|null $existing Existing settings for masked-value preservation.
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

		$raw_tg_token = isset( $in['telegram_bot_token'] ) ? trim( (string) $in['telegram_bot_token'] ) : '';
		if ( self::MASKED_SECRET === $raw_tg_token && is_array( $existing ) && ! empty( $existing['telegram_bot_token'] ) ) {
			$out['telegram_bot_token'] = (string) $existing['telegram_bot_token'];
		} elseif ( '' !== $raw_tg_token && preg_match( '/^[0-9]{5,20}:[A-Za-z0-9_-]{20,80}$/', $raw_tg_token ) ) {
			$out['telegram_bot_token'] = $raw_tg_token;
		} else {
			$out['telegram_bot_token'] = '';
		}

		$raw_chat_id             = isset( $in['telegram_chat_id'] ) ? trim( (string) $in['telegram_chat_id'] ) : '';
		$out['telegram_chat_id'] = preg_match( '/^(?:@?[A-Za-z0-9_]{3,64}|-?[0-9]{4,24})$/', $raw_chat_id ) ? $raw_chat_id : '';

		$cd                       = isset( $in['cooldown_minutes'] ) ? absint( $in['cooldown_minutes'] ) : 15;
		$out['cooldown_minutes']  = max( 1, min( 1440, $cd ) );
		$thr                      = isset( $in['alert_threshold'] ) ? absint( $in['alert_threshold'] ) : 1;
		$out['alert_threshold']   = max( 1, min( 5, $thr ) );
		$max_r                    = isset( $in['max_retries'] ) ? absint( $in['max_retries'] ) : 3;
		$out['max_retries']       = max( 1, min( 5, $max_r ) );
		$out['log_successes']     = ! empty( $in['log_successes'] );
		$out['alert_on_failure']  = ! empty( $in['alert_on_failure'] );
		$out['alert_on_recovery'] = ! empty( $in['alert_on_recovery'] );
		$out['auto_retry']        = ! empty( $in['auto_retry'] );
		$out['order_state_guard'] = ! empty( $in['order_state_guard'] );

		return $out;
	}

	/**
	 * Return settings safe to render in admin UI / REST responses (secrets optionally masked).
	 *
	 * @param bool $mask_secrets Whether to mask alert webhook URL and Telegram bot token.
	 * @return array<string, mixed>
	 */
	public static function get_display_settings( $mask_secrets = true ) {
		$cfg = self::get_settings();
		if ( $mask_secrets ) {
			if ( ! empty( $cfg['alert_webhook_url'] ) ) {
				$cfg['alert_webhook_url'] = self::MASKED_SECRET;
			}
			if ( ! empty( $cfg['telegram_bot_token'] ) ) {
				$cfg['telegram_bot_token'] = self::MASKED_SECRET;
			}
		}
		return $cfg;
	}

	/**
	 * Export plugin settings as a portable JSON-ready blueprint array.
	 *
	 * @param bool $mask_secrets Whether to mask secret credentials.
	 * @return array<string, mixed>
	 */
	public static function export_blueprint( $mask_secrets = true ) {
		return array(
			'plugin'      => EOSITE_WCM_SLUG,
			'version'     => EOSITE_WCM_VERSION,
			'exported_at' => gmdate( 'c' ),
			'masked'      => (bool) $mask_secrets,
			'settings'    => self::get_display_settings( $mask_secrets ),
		);
	}

	/**
	 * Register WooCommerce delivery listener and Action Scheduler retry worker.
	 */
	public static function init() {
		add_action( 'woocommerce_webhook_delivery', array( __CLASS__, 'on_webhook_delivery' ), 10, 5 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'process_retry_job' ), 10, 1 );
	}

	/**
	 * Classify a webhook delivery outcome as ok, transient (retryable), or fatal (non-retryable).
	 *
	 * @param int    $http_code   HTTP status code (0 on transport error).
	 * @param string $error_msg   Error message string.
	 * @param bool   $is_wp_error True when response was a WP_Error.
	 * @return array<string, mixed>
	 */
	public static function classify_error( $http_code, $error_msg = '', $is_wp_error = false ) {
		$code = (int) $http_code;
		$msg  = strtolower( (string) $error_msg );

		if ( ! $is_wp_error && $code >= 200 && $code < 300 ) {
			return array(
				'class'     => 'ok',
				'retryable' => false,
				'reason'    => 'HTTP 2xx delivered',
			);
		}

		// SSL / TLS certificate and DNS/configuration errors require manual fix.
		if ( false !== strpos( $msg, 'ssl' ) || false !== strpos( $msg, 'certificate' ) || false !== strpos( $msg, 'tls' ) ) {
			return array(
				'class'     => 'fatal',
				'retryable' => false,
				'reason'    => 'TLS/SSL error',
			);
		}

		if ( in_array( $code, array( 408, 425, 429, 500, 502, 503, 504 ), true ) ) {
			return array(
				'class'     => 'transient',
				'retryable' => true,
				'reason'    => sprintf( 'Transient HTTP %d', $code ),
			);
		}

		if ( in_array( $code, array( 400, 401, 403, 404, 405, 410, 422 ), true ) ) {
			return array(
				'class'     => 'fatal',
				'retryable' => false,
				'reason'    => sprintf( 'Fatal client HTTP %d', $code ),
			);
		}

		if ( $is_wp_error || 0 === $code ) {
			if ( false !== strpos( $msg, 'not a valid url' ) || false !== strpos( $msg, 'disallowed' ) || false !== strpos( $msg, 'blocked' ) ) {
				return array(
					'class'     => 'fatal',
					'retryable' => false,
					'reason'    => 'Invalid or blocked destination URL',
				);
			}
			return array(
				'class'     => 'transient',
				'retryable' => true,
				'reason'    => 'Network timeout or transport error',
			);
		}

		if ( $code >= 500 ) {
			return array(
				'class'     => 'transient',
				'retryable' => true,
				'reason'    => sprintf( 'Server HTTP %d', $code ),
			);
		}

		return array(
			'class'     => 'fatal',
			'retryable' => false,
			'reason'    => sprintf( 'Non-retryable HTTP %d', $code ),
		);
	}

	/**
	 * Truncate and redact sensitive secrets/tokens from an HTTP response body snippet.
	 *
	 * @param string $raw_body Raw response body string.
	 * @param int    $max_len  Maximum output characters (default 512).
	 * @return string
	 */
	public static function redact_snippet( $raw_body, $max_len = 512 ) {
		$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $raw_body ) ) );
		if ( '' === $text ) {
			return '';
		}
		$text = (string) preg_replace( '/(Bearer\s+)[A-Za-z0-9._\-]{8,}/i', '$1[REDACTED]', $text );
		$text = (string) preg_replace( '/(["\']?(?:api[_-]?key|secret|token|password|authorization)["\']?\s*[:=]\s*["\']?)[^"\'\s,}]{4,}/i', '$1[REDACTED]', $text );
		if ( strlen( $text ) > $max_len ) {
			$text = substr( $text, 0, max( 0, $max_len - 3 ) ) . '...';
		}
		return sanitize_text_field( $text );
	}

	/**
	 * Mask a customer email address for privacy-safe display and CSV exports.
	 *
	 * @param string $email Raw email address.
	 * @return string
	 */
	public static function mask_email( $email ) {
		$email = trim( (string) $email );
		if ( '' === $email || false === strpos( $email, '@' ) ) {
			return '';
		}
		list( $local, $domain ) = explode( '@', $email, 2 );
		$prefix                 = substr( $local, 0, 1 );
		return $prefix . '***@' . $domain;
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
	 * Compute per-topic failure breakdown, transient/fatal counts, average latency, and p95 latency.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_analytics_summary() {
		$log       = get_option( EOSITE_WCM_OPT_LOG, array() );
		$log       = is_array( $log ) ? $log : array();
		$durations = array();
		$by_topic  = array();
		$transient = 0;
		$fatal     = 0;

		foreach ( $log as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$topic = sanitize_text_field( (string) ( $row['topic'] ?? '' ) );
			if ( '' === $topic ) {
				$topic = 'unknown';
			}
			$ms  = absint( $row['duration_ms'] ?? 0 );
			$ok  = ! empty( $row['ok'] );
			$cls = (string) ( $row['error_class'] ?? ( $ok ? 'ok' : 'transient' ) );

			if ( 'transient' === $cls ) {
				++$transient;
			} elseif ( 'fatal' === $cls ) {
				++$fatal;
			}

			$durations[] = $ms;
			if ( ! isset( $by_topic[ $topic ] ) ) {
				$by_topic[ $topic ] = array(
					'topic'     => $topic,
					'total'     => 0,
					'failures'  => 0,
					'transient' => 0,
					'fatal'     => 0,
					'durations' => array(),
				);
			}
			++$by_topic[ $topic ]['total'];
			if ( ! $ok && 'skipped' !== $cls ) {
				++$by_topic[ $topic ]['failures'];
				if ( 'transient' === $cls ) {
					++$by_topic[ $topic ]['transient'];
				} elseif ( 'fatal' === $cls ) {
					++$by_topic[ $topic ]['fatal'];
				}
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
				'transient'    => (int) $t['transient'],
				'fatal'        => (int) $t['fatal'],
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
			'total_logged'    => count( $durations ),
			'transient_count' => $transient,
			'fatal_count'     => $fatal,
			'avg_latency_ms'  => $avg_ms,
			'p95_latency_ms'  => self::compute_percentile( $durations, 0.95 ),
			'topics'          => $topics,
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
		$log = get_option( EOSITE_WCM_OPT_LOG, array() );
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
			'Error Class',
			'Attempt',
			'Resource ID',
			'Idempotency Key',
			'Error',
			'Response Snippet',
		);

		$lines   = array();
		$lines[] = implode( ',', array_map( array( __CLASS__, 'format_csv_cell' ), $headers ) );

		foreach ( $log as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$outcome = ! empty( $row['ok'] ) ? 'DELIVERED' : ( 'skipped' === ( $row['error_class'] ?? '' ) ? 'SKIPPED_STALE' : 'FAILED' );
			$cells   = array(
				(string) ( $row['time'] ?? '' ),
				absint( $row['webhook_id'] ?? 0 ),
				(string) ( $row['name'] ?? '' ),
				(string) ( $row['topic'] ?? '' ),
				(string) ( $row['delivery_url'] ?? '' ),
				absint( $row['http_code'] ?? 0 ),
				absint( $row['duration_ms'] ?? 0 ),
				$outcome,
				(string) ( $row['error_class'] ?? '' ),
				absint( $row['attempt'] ?? 1 ),
				absint( $row['resource_id'] ?? 0 ),
				(string) ( $row['idempotency_key'] ?? '' ),
				(string) ( $row['error'] ?? '' ),
				(string) ( $row['response_snippet'] ?? '' ),
			);
			$lines[] = implode( ',', array_map( array( __CLASS__, 'format_csv_cell' ), $cells ) );
		}

		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Build a pure in-memory RFC 4180 CSV export for missed orders.
	 *
	 * @param int $webhook_id Optional webhook ID filter.
	 * @param int $hours      Lookback window in hours.
	 * @return string
	 */
	public static function build_missed_orders_csv( $webhook_id = 0, $hours = 72 ) {
		$rows    = self::get_missed_orders( $webhook_id, $hours, 200 );
		$headers = array( 'Order ID', 'Order Number', 'Status', 'Total', 'Currency', 'Customer (Masked)', 'Updated UTC' );
		$lines   = array( implode( ',', array_map( array( __CLASS__, 'format_csv_cell' ), $headers ) ) );

		foreach ( $rows as $r ) {
			$cells   = array(
				absint( $r['id'] ?? 0 ),
				(string) ( $r['number'] ?? '' ),
				(string) ( $r['status'] ?? '' ),
				(string) ( $r['total'] ?? '' ),
				(string) ( $r['currency'] ?? '' ),
				(string) ( $r['customer_masked'] ?? '' ),
				(string) ( $r['date_gmt'] ?? '' ),
			);
			$lines[] = implode( ',', array_map( array( __CLASS__, 'format_csv_cell' ), $cells ) );
		}

		return implode( "\r\n", $lines ) . "\r\n";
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
	 * Return ready-to-copy WooCommerce HMAC verification snippets for PHP, Node.js, and Python.
	 *
	 * @return array<string, string>
	 */
	public static function get_verification_snippets() {
		return array(
			'php'    => "<?php\n\$rawBody = file_get_contents('php://input');\n\$sig     = \$_SERVER['HTTP_X_WC_WEBHOOK_SIGNATURE'] ?? '';\n\$secret  = getenv('WC_WEBHOOK_SECRET');\n\$calc    = base64_encode(hash_hmac('sha256', \$rawBody, \$secret, true));\nif (!hash_equals(\$calc, \$sig)) {\n    http_response_code(401);\n    exit('Invalid signature');\n}\nhttp_response_code(200);\n",
			'node'   => "const crypto = require('node:crypto');\n\nfunction verifyWooWebhook(rawBody, signature, secret) {\n  const expected = crypto\n    .createHmac('sha256', secret)\n    .update(rawBody, 'utf8')\n    .digest('base64');\n  const a = Buffer.from(expected);\n  const b = Buffer.from(String(signature || ''));\n  return a.length === b.length && crypto.timingSafeEqual(a, b);\n}\n",
			'python' => "import base64, hashlib, hmac\n\ndef verify_woo_webhook(raw_body: bytes, signature: str, secret: str) -> bool:\n    digest = hmac.new(secret.encode('utf-8'), raw_body, hashlib.sha256).digest()\n    expected = base64.b64encode(digest).decode('utf-8')\n    return hmac.compare_digest(expected, signature.strip())\n",
		);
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
	 * List all registered WooCommerce webhooks safely from wc_webhooks table (no secrets loaded).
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only read of WooCommerce wc_webhooks table without secret column.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT webhook_id, status, name, delivery_url, topic, failure_count, date_modified_gmt FROM %i ORDER BY webhook_id DESC LIMIT 100',
				$table
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $r ) {
			$id     = absint( $r['webhook_id'] ?? 0 );
			$streak = absint( get_transient( 'eosite_wcm_streak_' . $id ) );
			$out[]  = array(
				'id'            => $id,
				'status'        => sanitize_key( (string) ( $r['status'] ?? 'disabled' ) ),
				'name'          => sanitize_text_field( (string) ( $r['name'] ?? '' ) ),
				'delivery_url'  => esc_url_raw( (string) ( $r['delivery_url'] ?? '' ) ),
				'topic'         => sanitize_text_field( (string) ( $r['topic'] ?? '' ) ),
				'failure_count' => absint( $r['failure_count'] ?? 0 ),
				'streak'        => $streak,
				'modified_gmt'  => sanitize_text_field( (string) ( $r['date_modified_gmt'] ?? '' ) ),
			);
		}
		return $out;
	}

	/**
	 * Fetch least-privilege webhook summary (name, topic, URL, status — never secret).
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return array<string, mixed>|null
	 */
	private static function get_webhook_summary( $webhook_id ) {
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
					'status'       => (string) $wh->get_status(),
				);
			}
		}

		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_row' ) ) {
			$table = $wpdb->prefix . 'wc_webhooks';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Least-privilege read without secret column.
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT webhook_id, name, topic, delivery_url, status FROM %i WHERE webhook_id = %d', $table, $id ),
				ARRAY_A
			);
			if ( is_array( $row ) ) {
				return array(
					'id'           => absint( $row['webhook_id'] ),
					'name'         => (string) $row['name'],
					'topic'        => (string) $row['topic'],
					'delivery_url' => (string) $row['delivery_url'],
					'status'       => (string) $row['status'],
				);
			}
		}
		return null;
	}

	/**
	 * Fetch a single webhook record including secret strictly for server-side signing/replay.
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
			$table = $wpdb->prefix . 'wc_webhooks';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Server-side signing fallback read.
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT webhook_id, name, topic, delivery_url, secret, status FROM %i WHERE webhook_id = %d', $table, $id ),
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
	 * Re-enable a paused or disabled WooCommerce webhook and reset its failure counter and streak.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return array<string, mixed>
	 */
	public static function reenable_webhook( $webhook_id ) {
		$id = absint( $webhook_id );
		if ( $id <= 0 ) {
			return array(
				'ok'      => false,
				'message' => __( 'Invalid webhook ID.', 'eosite-webhook-monitor-for-woocommerce' ),
			);
		}

		delete_transient( 'eosite_wcm_streak_' . $id );
		delete_transient( 'eosite_wcm_cd_' . $id );
		delete_transient( 'eosite_wcm_alerted_' . $id );

		if ( class_exists( 'WC_Webhook' ) ) {
			$wh = new WC_Webhook( $id );
			if ( $wh->get_id() > 0 ) {
				$wh->set_status( 'active' );
				$wh->set_failure_count( 0 );
				$wh->save();
				return array(
					'ok'      => true,
					'id'      => $id,
					'message' => __( 'Webhook reactivated via WC_Webhook API and failure counter reset.', 'eosite-webhook-monitor-for-woocommerce' ),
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
					'message' => __( 'Webhook status restored to active and failure count reset.', 'eosite-webhook-monitor-for-woocommerce' ),
				);
			}
		}

		return array(
			'ok'      => false,
			'message' => __( 'Unable to update webhook status.', 'eosite-webhook-monitor-for-woocommerce' ),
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
				'message' => __( 'Webhook not found or has no delivery URL.', 'eosite-webhook-monitor-for-woocommerce' ),
			);
		}

		$delivery_id = wp_generate_uuid4();
		$idem_key    = 'wcm-test-' . $wh['id'] . '-' . $delivery_id;
		$payload     = wp_json_encode(
			array(
				'eosite_wcm_test' => true,
				'webhook_id'      => $wh['id'],
				'topic'           => $wh['topic'],
				'idempotency_key' => $idem_key,
				'timestamp_utc'   => gmdate( 'c' ),
			)
		);

		$res = self::dispatch_signed_request(
			$wh['delivery_url'],
			(string) $payload,
			(string) $wh['secret'],
			(string) $wh['topic'],
			(int) $wh['id'],
			$idem_key,
			$delivery_id,
			1
		);

		self::append_log(
			array(
				'id'               => wp_generate_uuid4(),
				'time'             => gmdate( 'Y-m-d H:i:s' ),
				'webhook_id'       => $wh['id'],
				'name'             => $wh['name'],
				'topic'            => '' !== $wh['topic'] ? $wh['topic'] : 'test.replay',
				'delivery_url'     => $wh['delivery_url'],
				'http_code'        => absint( $res['http_code'] ?? 0 ),
				'duration_ms'      => absint( $res['duration_ms'] ?? 0 ),
				'ok'               => ! empty( $res['ok'] ),
				'error'            => empty( $res['ok'] ) ? sanitize_text_field( (string) ( $res['message'] ?? '' ) ) : '',
				'error_class'      => (string) ( $res['error_class'] ?? ( ! empty( $res['ok'] ) ? 'ok' : 'transient' ) ),
				'attempt'          => 1,
				'delivery_id'      => $delivery_id,
				'resource_id'      => 0,
				'order_status'     => '',
				'idempotency_key'  => $idem_key,
				'response_snippet' => (string) ( $res['response_snippet'] ?? '' ),
			)
		);

		return $res;
	}

	/**
	 * Replay a real WooCommerce order webhook delivery safely (with idempotency key header).
	 *
	 * @param int $webhook_id Registered webhook ID.
	 * @param int $order_id   WooCommerce order ID.
	 * @return array<string, mixed>
	 */
	public static function replay_order_delivery( $webhook_id, $order_id ) {
		$wh  = self::get_webhook_internal( $webhook_id );
		$oid = absint( $order_id );
		if ( ! $wh || empty( $wh['delivery_url'] ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Webhook not found or has no delivery URL.', 'eosite-webhook-monitor-for-woocommerce' ),
			);
		}
		if ( $oid <= 0 ) {
			return array(
				'ok'      => false,
				'message' => __( 'Invalid order ID.', 'eosite-webhook-monitor-for-woocommerce' ),
			);
		}

		$order_data = null;
		if ( function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $oid );
			if ( ! $order ) {
				return array(
					'ok'      => false,
					'message' => __( 'Order not found.', 'eosite-webhook-monitor-for-woocommerce' ),
				);
			}
			$order_data = array(
				'id'       => $order->get_id(),
				'number'   => (string) $order->get_order_number(),
				'status'   => (string) $order->get_status(),
				'currency' => (string) $order->get_currency(),
				'total'    => (string) $order->get_total(),
			);
		}

		$delivery_id = wp_generate_uuid4();
		$idem_key    = 'wcm-order-' . $wh['id'] . '-' . $oid . '-' . substr( $delivery_id, 0, 8 );

		// Prefer WooCommerce native WC_Webhook::deliver() when available so exact store payload matches.
		if ( class_exists( 'WC_Webhook' ) && method_exists( 'WC_Webhook', 'deliver' ) ) {
			$wc_wh = new WC_Webhook( (int) $wh['id'] );
			if ( $wc_wh->get_id() > 0 && 0 === strpos( (string) $wc_wh->get_topic(), 'order.' ) ) {
				$header_filter = static function ( $args ) use ( $idem_key ) {
					if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
						$args['headers'] = array();
					}
					$args['headers']['X-Idempotency-Key'] = $idem_key;
					$args['headers']['X-WCM-Replay']      = '1';
					return $args;
				};
				add_filter( 'woocommerce_webhook_http_args', $header_filter, 20 );
				$wc_wh->deliver( $oid );
				remove_filter( 'woocommerce_webhook_http_args', $header_filter, 20 );

				return array(
					'ok'              => true,
					'order_id'        => $oid,
					'webhook_id'      => (int) $wh['id'],
					'idempotency_key' => $idem_key,
					/* translators: 1: order ID, 2: webhook ID */
					'message'         => sprintf( __( 'Order #%1$d dispatched via WC_Webhook::deliver() to webhook #%2$d.', 'eosite-webhook-monitor-for-woocommerce' ), $oid, (int) $wh['id'] ),
				);
			}
		}

		$payload = wp_json_encode(
			array(
				'eosite_wcm_order_replay' => true,
				'webhook_id'              => (int) $wh['id'],
				'order'                   => $order_data ? $order_data : array( 'id' => $oid ),
				'idempotency_key'         => $idem_key,
				'timestamp_utc'           => gmdate( 'c' ),
			)
		);
		$res = self::dispatch_signed_request(
			$wh['delivery_url'],
			(string) $payload,
			(string) $wh['secret'],
			(string) $wh['topic'],
			(int) $wh['id'],
			$idem_key,
			$delivery_id,
			1
		);

		self::append_log(
			array(
				'id'               => wp_generate_uuid4(),
				'time'             => gmdate( 'Y-m-d H:i:s' ),
				'webhook_id'       => (int) $wh['id'],
				'name'             => $wh['name'],
				'topic'            => '' !== $wh['topic'] ? $wh['topic'] : 'order.replay',
				'delivery_url'     => $wh['delivery_url'],
				'http_code'        => absint( $res['http_code'] ?? 0 ),
				'duration_ms'      => absint( $res['duration_ms'] ?? 0 ),
				'ok'               => ! empty( $res['ok'] ),
				'error'            => empty( $res['ok'] ) ? sanitize_text_field( (string) ( $res['message'] ?? '' ) ) : '',
				'error_class'      => (string) ( $res['error_class'] ?? ( ! empty( $res['ok'] ) ? 'ok' : 'transient' ) ),
				'attempt'          => 1,
				'delivery_id'      => $delivery_id,
				'resource_id'      => $oid,
				'order_status'     => $order_data ? (string) $order_data['status'] : '',
				'idempotency_key'  => $idem_key,
				'response_snippet' => (string) ( $res['response_snippet'] ?? '' ),
			)
		);

		return $res;
	}

	/**
	 * Dispatch an HMAC-SHA256 signed JSON webhook request via wp_safe_remote_post().
	 *
	 * @param string $url             Destination URL.
	 * @param string $payload         Raw JSON body.
	 * @param string $secret          Signing secret.
	 * @param string $topic           Webhook topic header.
	 * @param int    $webhook_id      Optional webhook ID.
	 * @param string $idempotency_key Optional X-Idempotency-Key header.
	 * @param string $delivery_id     Optional X-WC-Webhook-Delivery-ID header.
	 * @param int    $attempt         Attempt number (1-based).
	 * @return array<string, mixed>
	 */
	public static function dispatch_signed_request( $url, $payload, $secret, $topic = 'eosite.test', $webhook_id = 0, $idempotency_key = '', $delivery_id = '', $attempt = 1 ) {
		$clean_url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $clean_url || ! wp_http_validate_url( $clean_url ) ) {
			return array(
				'ok'               => false,
				'http_code'        => 0,
				'duration_ms'      => 0,
				'signature'        => '',
				'error_class'      => 'fatal',
				'retryable'        => false,
				'response_snippet' => '',
				'message'          => __( 'Invalid or disallowed destination URL.', 'eosite-webhook-monitor-for-woocommerce' ),
			);
		}

		$sig         = self::sign_payload( $payload, $secret );
		$delivery_id = '' !== $delivery_id ? $delivery_id : wp_generate_uuid4();
		$idem_key    = '' !== $idempotency_key ? $idempotency_key : ( 'wcm-' . absint( $webhook_id ) . '-' . $delivery_id );

		$start = microtime( true );
		$resp  = wp_safe_remote_post(
			$clean_url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Content-Type'             => 'application/json',
					'User-Agent'               => 'EOSITE-Webhook-Monitor/' . EOSITE_WCM_VERSION,
					'X-WC-Webhook-Topic'       => sanitize_text_field( (string) $topic ),
					'X-WC-Webhook-Event'       => 'eosite_wcm_delivery',
					'X-WC-Webhook-ID'          => (string) absint( $webhook_id ),
					'X-WC-Webhook-Delivery-ID' => sanitize_text_field( $delivery_id ),
					'X-WC-Webhook-Signature'   => $sig,
					'X-Idempotency-Key'        => sanitize_text_field( $idem_key ),
					'X-WCM-Attempt'            => (string) max( 1, absint( $attempt ) ),
				),
				'body'    => (string) $payload,
			)
		);
		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $resp ) ) {
			$err_msg = $resp->get_error_message();
			$class   = self::classify_error( 0, $err_msg, true );
			return array(
				'ok'               => false,
				'http_code'        => 0,
				'duration_ms'      => $ms,
				'signature'        => $sig,
				'idempotency_key'  => $idem_key,
				'error_class'      => $class['class'],
				'retryable'        => $class['retryable'],
				'response_snippet' => '',
				'message'          => $err_msg,
			);
		}

		$code    = (int) wp_remote_retrieve_response_code( $resp );
		$snippet = self::redact_snippet( wp_remote_retrieve_body( $resp ) );
		$class   = self::classify_error( $code, $snippet, false );
		$ok      = 'ok' === $class['class'];

		return array(
			'ok'               => $ok,
			'http_code'        => $code,
			'duration_ms'      => $ms,
			'signature'        => $sig,
			'idempotency_key'  => $idem_key,
			'error_class'      => $class['class'],
			'retryable'        => $class['retryable'],
			'response_snippet' => $snippet,
			'message'          => $ok
				/* translators: 1: HTTP status, 2: latency ms */
				? sprintf( __( 'Signed delivery accepted (HTTP %1$d in %2$dms).', 'eosite-webhook-monitor-for-woocommerce' ), $code, $ms )
				/* translators: 1: HTTP status, 2: latency ms, 3: classification reason */
				: sprintf( __( 'Destination rejected delivery (HTTP %1$d in %2$dms — %3$s).', 'eosite-webhook-monitor-for-woocommerce' ), $code, $ms, $class['reason'] ),
		);
	}

	/**
	 * Schedule a single Action Scheduler (or WP-Cron fallback) exponential-backoff retry job.
	 *
	 * @param array<string, mixed> $job Retry job payload.
	 * @return bool True when scheduled.
	 */
	public static function schedule_retry( $job ) {
		$attempt = max( 1, absint( $job['attempt'] ?? 1 ) );
		$idx     = min( count( self::BACKOFF_MINUTES ) - 1, $attempt - 1 );
		$delay   = self::BACKOFF_MINUTES[ $idx ] * MINUTE_IN_SECONDS;
		$when    = time() + $delay;

		if ( function_exists( 'as_schedule_single_action' ) ) {
			$action_id = as_schedule_single_action( $when, self::RETRY_HOOK, array( $job ), self::AS_GROUP );
			if ( $action_id ) {
				self::bump_retry_stat( 'queued' );
				return true;
			}
		}

		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( $when, self::RETRY_HOOK, array( $job ) );
			self::bump_retry_stat( 'queued' );
			return true;
		}

		return false;
	}

	/**
	 * Return count of currently pending scheduled retries.
	 *
	 * @return int
	 */
	public static function get_pending_retry_count() {
		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			$actions = as_get_scheduled_actions(
				array(
					'hook'   => self::RETRY_HOOK,
					'group'  => self::AS_GROUP,
					'status' => class_exists( 'ActionScheduler_Store' ) ? ActionScheduler_Store::STATUS_PENDING : 'pending',
				),
				'ids'
			);
			return is_array( $actions ) ? count( $actions ) : 0;
		}
		return 0;
	}

	/**
	 * Worker callback executed by Action Scheduler (or WP-Cron) to retry a transient failure.
	 *
	 * @param array<string, mixed> $job Serialized retry job data.
	 */
	public static function process_retry_job( $job ) {
		if ( ! is_array( $job ) ) {
			return;
		}
		$cfg         = self::get_settings();
		$webhook_id  = absint( $job['webhook_id'] ?? 0 );
		$resource_id = absint( $job['resource_id'] ?? 0 );
		$attempt     = max( 2, absint( $job['attempt'] ?? 2 ) );
		$orig_status = sanitize_key( (string) ( $job['order_status'] ?? '' ) );
		$idem_key    = sanitize_text_field( (string) ( $job['idempotency_key'] ?? '' ) );
		$delivery_id = sanitize_text_field( (string) ( $job['delivery_id'] ?? wp_generate_uuid4() ) );
		$payload     = isset( $job['payload'] ) ? (string) $job['payload'] : '';

		$wh = self::get_webhook_internal( $webhook_id );
		if ( ! $wh || empty( $wh['delivery_url'] ) ) {
			return;
		}

		// Order State Mismatch Guard: skip stale order webhook retries when status changed significantly.
		if ( ! empty( $cfg['order_state_guard'] ) && $resource_id > 0 && 0 === strpos( (string) $wh['topic'], 'order.' ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $resource_id );
			if ( ! $order ) {
				self::bump_retry_stat( 'skipped_stale' );
				self::append_log(
					array(
						'id'               => wp_generate_uuid4(),
						'time'             => gmdate( 'Y-m-d H:i:s' ),
						'webhook_id'       => $webhook_id,
						'name'             => $wh['name'],
						'topic'            => $wh['topic'],
						'delivery_url'     => $wh['delivery_url'],
						'http_code'        => 0,
						'duration_ms'      => 0,
						'ok'               => false,
						'error'            => __( 'Skipped retry: order no longer exists.', 'eosite-webhook-monitor-for-woocommerce' ),
						'error_class'      => 'skipped',
						'attempt'          => $attempt,
						'delivery_id'      => $delivery_id,
						'resource_id'      => $resource_id,
						'order_status'     => 'deleted',
						'idempotency_key'  => $idem_key,
						'response_snippet' => '',
					)
				);
				return;
			}
			$current_status = sanitize_key( (string) $order->get_status() );
			if ( '' !== $orig_status && $current_status !== $orig_status && in_array( $current_status, array( 'cancelled', 'refunded', 'failed', 'trash' ), true ) ) {
				self::bump_retry_stat( 'skipped_stale' );
				self::append_log(
					array(
						'id'               => wp_generate_uuid4(),
						'time'             => gmdate( 'Y-m-d H:i:s' ),
						'webhook_id'       => $webhook_id,
						'name'             => $wh['name'],
						'topic'            => $wh['topic'],
						'delivery_url'     => $wh['delivery_url'],
						'http_code'        => 0,
						'duration_ms'      => 0,
						'ok'               => false,
						'error'            => sprintf( 'Skipped stale retry: order moved %s -> %s', $orig_status, $current_status ),
						'error_class'      => 'skipped',
						'attempt'          => $attempt,
						'delivery_id'      => $delivery_id,
						'resource_id'      => $resource_id,
						'order_status'     => $current_status,
						'idempotency_key'  => $idem_key,
						'response_snippet' => '',
					)
				);
				return;
			}
		}

		self::bump_retry_stat( 'retried' );
		$res = self::dispatch_signed_request( $wh['delivery_url'], $payload, (string) $wh['secret'], (string) $wh['topic'], $webhook_id, $idem_key, $delivery_id, $attempt );

		$entry = array(
			'id'               => wp_generate_uuid4(),
			'time'             => gmdate( 'Y-m-d H:i:s' ),
			'webhook_id'       => $webhook_id,
			'name'             => $wh['name'],
			'topic'            => $wh['topic'],
			'delivery_url'     => $wh['delivery_url'],
			'http_code'        => absint( $res['http_code'] ?? 0 ),
			'duration_ms'      => absint( $res['duration_ms'] ?? 0 ),
			'ok'               => ! empty( $res['ok'] ),
			'error'            => empty( $res['ok'] ) ? sanitize_text_field( (string) ( $res['message'] ?? '' ) ) : '',
			'error_class'      => (string) ( $res['error_class'] ?? ( ! empty( $res['ok'] ) ? 'ok' : 'transient' ) ),
			'attempt'          => $attempt,
			'delivery_id'      => $delivery_id,
			'resource_id'      => $resource_id,
			'order_status'     => $orig_status,
			'idempotency_key'  => $idem_key,
			'response_snippet' => (string) ( $res['response_snippet'] ?? '' ),
		);
		self::append_log( $entry );

		if ( ! empty( $res['ok'] ) ) {
			self::bump_retry_stat( 'recovered' );
			self::handle_recovery( $entry );
			return;
		}

		$max_retries = max( 1, min( 5, absint( $cfg['max_retries'] ?? 3 ) ) );
		if ( ! empty( $cfg['auto_retry'] ) && ! empty( $res['retryable'] ) && $attempt <= $max_retries ) {
			$job['attempt'] = $attempt + 1;
			self::schedule_retry( $job );
		}
	}

	/**
	 * Reset failure streak and emit a recovery alert if this webhook previously alerted.
	 *
	 * @param array<string, mixed> $entry Successful delivery entry.
	 */
	private static function handle_recovery( $entry ) {
		$id = absint( $entry['webhook_id'] ?? 0 );
		if ( $id <= 0 ) {
			return;
		}
		delete_transient( 'eosite_wcm_streak_' . $id );
		$was_alerted = (bool) get_transient( 'eosite_wcm_alerted_' . $id );
		if ( $was_alerted ) {
			delete_transient( 'eosite_wcm_alerted_' . $id );
			$cfg = self::get_settings();
			if ( ! empty( $cfg['alert_on_recovery'] ) ) {
				self::maybe_send_alert( $entry, 'recovery' );
			}
		}
	}

	/**
	 * Listener for WooCommerce woocommerce_webhook_delivery action (least-privilege — never reads secrets).
	 *
	 * @param array<string, mixed> $http_args  Request args.
	 * @param mixed                $response   WP_Error or response array.
	 * @param float                $duration   Delivery duration in seconds.
	 * @param mixed                $arg        Topic resource argument (often order ID).
	 * @param int                  $webhook_id WooCommerce webhook ID.
	 */
	public static function on_webhook_delivery( $http_args, $response, $duration, $arg, $webhook_id ) {
		$cfg         = self::get_settings();
		$is_er       = is_wp_error( $response );
		$code        = $is_er ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$raw_body    = $is_er ? '' : (string) wp_remote_retrieve_body( $response );
		$err_raw     = $is_er ? $response->get_error_message() : ( ( $code >= 200 && $code < 300 ) ? '' : sprintf( 'HTTP %d', $code ) );
		$class       = self::classify_error( $code, $err_raw, $is_er );
		$ok          = 'ok' === $class['class'];
		$snippet     = self::redact_snippet( $raw_body );
		$wh_id       = absint( $webhook_id );
		$resource_id = is_numeric( $arg ) ? absint( $arg ) : 0;

		$headers     = ( is_array( $http_args ) && isset( $http_args['headers'] ) && is_array( $http_args['headers'] ) ) ? $http_args['headers'] : array();
		$delivery_id = isset( $headers['X-WC-Webhook-Delivery-ID'] ) ? sanitize_text_field( (string) $headers['X-WC-Webhook-Delivery-ID'] ) : wp_generate_uuid4();
		$idem_key    = isset( $headers['X-Idempotency-Key'] ) ? sanitize_text_field( (string) $headers['X-Idempotency-Key'] ) : ( 'wcm-' . $wh_id . '-' . $delivery_id );
		$is_replay   = ! empty( $headers['X-WCM-Replay'] );

		$wh = self::get_webhook_summary( $wh_id );

		$order_status = '';
		if ( $resource_id > 0 && $wh && 0 === strpos( (string) $wh['topic'], 'order.' ) && function_exists( 'wc_get_order' ) ) {
			$ord = wc_get_order( $resource_id );
			if ( $ord ) {
				$order_status = sanitize_key( (string) $ord->get_status() );
			}
		}

		$entry = array(
			'id'               => wp_generate_uuid4(),
			'time'             => gmdate( 'Y-m-d H:i:s' ),
			'webhook_id'       => $wh_id,
			'name'             => $wh ? $wh['name'] : sprintf( 'Webhook #%d', $wh_id ),
			'topic'            => $wh ? $wh['topic'] : '',
			'delivery_url'     => $wh ? $wh['delivery_url'] : '',
			'http_code'        => $code,
			'duration_ms'      => (int) round( (float) $duration * 1000 ),
			'ok'               => $ok,
			'error'            => sanitize_text_field( (string) $err_raw ),
			'error_class'      => (string) $class['class'],
			'attempt'          => 1,
			'delivery_id'      => $delivery_id,
			'resource_id'      => $resource_id,
			'order_status'     => $order_status,
			'idempotency_key'  => $idem_key,
			'response_snippet' => $snippet,
		);

		if ( $ok ) {
			self::handle_recovery( $entry );
			if ( ! empty( $cfg['log_successes'] ) ) {
				self::append_log( $entry );
			}
			return;
		}

		self::append_log( $entry );

		// Track consecutive failure streak for pre-failure early warning threshold.
		$streak_key = 'eosite_wcm_streak_' . $wh_id;
		$streak     = absint( get_transient( $streak_key ) ) + 1;
		set_transient( $streak_key, $streak, DAY_IN_SECONDS );

		$threshold = max( 1, min( 5, absint( $cfg['alert_threshold'] ?? 1 ) ) );
		if ( ! empty( $cfg['alert_on_failure'] ) && $streak >= $threshold ) {
			$entry['streak'] = $streak;
			self::maybe_send_alert( $entry, 'failure' );
		}

		// Queue exponential-backoff retry via Action Scheduler strictly for transient errors.
		if ( ! $is_replay && ! empty( $cfg['auto_retry'] ) && ! empty( $class['retryable'] ) && is_array( $http_args ) && isset( $http_args['body'] ) ) {
			$payload = is_string( $http_args['body'] ) ? $http_args['body'] : (string) wp_json_encode( $http_args['body'] );
			if ( '' !== $payload && strlen( $payload ) <= 262144 ) {
				self::schedule_retry(
					array(
						'webhook_id'      => $wh_id,
						'resource_id'     => $resource_id,
						'order_status'    => $order_status,
						'attempt'         => 2,
						'delivery_id'     => $delivery_id,
						'idempotency_key' => $idem_key,
						'payload'         => $payload,
					)
				);
			}
		}
	}

	/**
	 * Append a delivery entry to the 150-item non-autoloaded ring buffer.
	 *
	 * @param array<string, mixed> $entry Log row.
	 */
	public static function append_log( $entry ) {
		$log = get_option( EOSITE_WCM_OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift( $log, $entry );
		update_option( EOSITE_WCM_OPT_LOG, array_slice( $log, 0, self::MAX_LOG_ENTRIES ), false );
	}

	/**
	 * Clear captured delivery log ring buffer.
	 */
	public static function clear_log() {
		update_option( EOSITE_WCM_OPT_LOG, array(), false );
	}

	/**
	 * Dispatch rate-limited failure, recovery, or test alert to Slack, Discord, Telegram, and/or Email.
	 *
	 * @param array<string, mixed> $entry Delivery entry.
	 * @param string               $mode  'failure', 'recovery', or 'test'.
	 * @return array<string, mixed>
	 */
	public static function maybe_send_alert( $entry, $mode = 'failure' ) {
		$cfg   = self::get_settings();
		$wh_id = absint( $entry['webhook_id'] ?? 0 );

		if ( 'failure' === $mode ) {
			$cd_key = 'eosite_wcm_cd_' . $wh_id;
			if ( get_transient( $cd_key ) ) {
				return array(
					'ok'        => true,
					'throttled' => true,
				);
			}
			set_transient( $cd_key, 1, max( 1, absint( $cfg['cooldown_minutes'] ) ) * MINUTE_IN_SECONDS );
			set_transient( 'eosite_wcm_alerted_' . $wh_id, 1, DAY_IN_SECONDS );
		}

		$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( 'test' === $mode ) {
			$text    = sprintf( '[EOSITE Webhook Monitor TEST] Alert channel verified for %s (%s UTC).', $site, gmdate( 'Y-m-d H:i:s' ) );
			$subject = sprintf( '[Webhook Monitor Test] %s', $site );
		} elseif ( 'recovery' === $mode ) {
			$text    = sprintf(
				'[EOSITE Webhook Monitor RESOLVED] %s — Webhook #%d (%s | %s) recovered with HTTP %d (%dms).',
				$site,
				$wh_id,
				(string) ( $entry['name'] ?? '' ),
				(string) ( $entry['topic'] ?? '' ),
				absint( $entry['http_code'] ?? 200 ),
				absint( $entry['duration_ms'] ?? 0 )
			);
			$subject = sprintf( '[Webhook Monitor Resolved] Webhook #%d recovered on %s', $wh_id, $site );
		} else {
			$streak_note = ! empty( $entry['streak'] ) ? sprintf( ' | Streak #%d', absint( $entry['streak'] ) ) : '';
			$cls_label   = strtoupper( (string) ( $entry['error_class'] ?? 'error' ) );
			$text        = sprintf(
				'[EOSITE Webhook Monitor FAIL | %s] %s — Webhook #%d (%s | %s) failed: %s (%dms%s)',
				$cls_label,
				$site,
				$wh_id,
				(string) ( $entry['name'] ?? '' ),
				(string) ( $entry['topic'] ?? '' ),
				(string) ( $entry['error'] ?? 'HTTP error' ),
				absint( $entry['duration_ms'] ?? 0 ),
				$streak_note
			);
			$subject     = sprintf( '[Webhook Monitor Alert] WooCommerce Webhook #%d Failure on %s', $wh_id, $site );
		}

		$hook_ok  = false;
		$tg_ok    = false;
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

		if ( ! empty( $cfg['telegram_bot_token'] ) && ! empty( $cfg['telegram_chat_id'] ) ) {
			$tg_url = 'https://api.telegram.org/bot' . rawurlencode( (string) $cfg['telegram_bot_token'] ) . '/sendMessage';
			if ( wp_http_validate_url( $tg_url ) ) {
				$resp = wp_safe_remote_post(
					$tg_url,
					array(
						'timeout' => 8,
						'headers' => array( 'Content-Type' => 'application/json' ),
						'body'    => wp_json_encode(
							array(
								'chat_id'                  => (string) $cfg['telegram_chat_id'],
								'text'                     => $text,
								'disable_web_page_preview' => true,
							)
						),
					)
				);
				if ( ! is_wp_error( $resp ) ) {
					$c     = (int) wp_remote_retrieve_response_code( $resp );
					$tg_ok = $c >= 200 && $c < 300;
				}
			}
		}

		if ( ! empty( $cfg['alert_email'] ) && is_email( $cfg['alert_email'] ) ) {
			$email_ok = (bool) wp_mail( $cfg['alert_email'], $subject, $text );
		}

		$any_ok = $hook_ok || $tg_ok || $email_ok;
		return array(
			'ok'          => $any_ok,
			'webhook_ok'  => $hook_ok,
			'telegram_ok' => $tg_ok,
			'email_ok'    => $email_ok,
			'message'     => $any_ok
				? __( 'Alert delivered successfully.', 'eosite-webhook-monitor-for-woocommerce' )
				: __( 'Configure an email, Slack/Discord webhook URL, or Telegram bot first.', 'eosite-webhook-monitor-for-woocommerce' ),
		);
	}

	/**
	 * Query HPOS-safe WooCommerce orders potentially missed while a webhook was paused/failing.
	 *
	 * @param int $webhook_id Optional webhook ID to anchor since timestamp.
	 * @param int $hours      Fallback lookback window in hours (1–720).
	 * @param int $limit      Max orders returned.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_missed_orders( $webhook_id = 0, $hours = 72, $limit = 50 ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$hours   = max( 1, min( 720, absint( $hours ) ) );
		$limit   = max( 1, min( 200, absint( $limit ) ) );
		$since   = time() - ( $hours * HOUR_IN_SECONDS );
		$wh_id   = absint( $webhook_id );

		if ( $wh_id > 0 ) {
			$log = get_option( EOSITE_WCM_OPT_LOG, array() );
			if ( is_array( $log ) ) {
				foreach ( $log as $row ) {
					if ( is_array( $row ) && absint( $row['webhook_id'] ?? 0 ) === $wh_id && ! empty( $row['ok'] ) && ! empty( $row['time'] ) ) {
						$ts = strtotime( (string) $row['time'] . ' UTC' );
						if ( $ts && $ts > $since ) {
							$since = $ts;
						}
						break;
					}
				}
			}
		}

		$orders = wc_get_orders(
			array(
				'limit'         => $limit,
				'orderby'       => 'date',
				'order'         => 'DESC',
				'date_modified' => '>=' . $since,
				'return'        => 'objects',
			)
		);

		if ( ! is_array( $orders ) ) {
			return array();
		}

		$out = array();
		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
				continue;
			}
			$mod   = method_exists( $order, 'get_date_modified' ) ? $order->get_date_modified() : null;
			$email = method_exists( $order, 'get_billing_email' ) ? (string) $order->get_billing_email() : '';
			$out[] = array(
				'id'              => absint( $order->get_id() ),
				'number'          => method_exists( $order, 'get_order_number' ) ? (string) $order->get_order_number() : (string) $order->get_id(),
				'status'          => method_exists( $order, 'get_status' ) ? sanitize_key( (string) $order->get_status() ) : '',
				'total'           => method_exists( $order, 'get_total' ) ? (string) $order->get_total() : '0.00',
				'currency'        => method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : '',
				'customer_masked' => self::mask_email( $email ),
				'date_gmt'        => ( is_object( $mod ) && method_exists( $mod, 'date' ) ) ? gmdate( 'Y-m-d H:i:s', (int) $mod->getTimestamp() ) : '',
			);
		}
		return $out;
	}

	/**
	 * Execute bulk admin actions across multiple webhook IDs.
	 *
	 * @param string          $action Action name ('reenable', 'replay', 'retry_failed').
	 * @param array<int, int> $ids    Target webhook IDs.
	 * @return array<string, mixed>
	 */
	public static function run_bulk_action( $action, $ids = array() ) {
		$clean_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		$ok_count  = 0;
		$fail_cnt  = 0;

		if ( 'reenable' === $action ) {
			foreach ( $clean_ids as $id ) {
				$r = self::reenable_webhook( $id );
				! empty( $r['ok'] ) ? ++$ok_count : ++$fail_cnt;
			}
			return array(
				'ok'      => $ok_count > 0 || 0 === $fail_cnt,
				'success' => $ok_count,
				'failed'  => $fail_cnt,
				/* translators: 1: count reactivated, 2: count failed */
				'message' => sprintf( __( 'Reactivated %1$d webhook(s) (%2$d failed).', 'eosite-webhook-monitor-for-woocommerce' ), $ok_count, $fail_cnt ),
			);
		}

		if ( 'replay' === $action ) {
			foreach ( $clean_ids as $id ) {
				$r = self::replay_test_delivery( $id );
				! empty( $r['ok'] ) ? ++$ok_count : ++$fail_cnt;
			}
			return array(
				'ok'      => $ok_count > 0 || 0 === $fail_cnt,
				'success' => $ok_count,
				'failed'  => $fail_cnt,
				/* translators: 1: count accepted, 2: count failed */
				'message' => sprintf( __( 'Test ping complete: %1$d accepted, %2$d failed.', 'eosite-webhook-monitor-for-woocommerce' ), $ok_count, $fail_cnt ),
			);
		}

		if ( 'retry_failed' === $action ) {
			$hooks = self::list_webhooks();
			foreach ( $hooks as $h ) {
				if ( 'active' !== $h['status'] || $h['failure_count'] > 0 ) {
					$r = self::replay_test_delivery( (int) $h['id'] );
					! empty( $r['ok'] ) ? ++$ok_count : ++$fail_cnt;
				}
			}
			return array(
				'ok'      => true,
				'success' => $ok_count,
				'failed'  => $fail_cnt,
				/* translators: 1: count accepted, 2: count failed */
				'message' => sprintf( __( 'Retried failing/paused webhooks: %1$d accepted, %2$d failed.', 'eosite-webhook-monitor-for-woocommerce' ), $ok_count, $fail_cnt ),
			);
		}

		return array(
			'ok'      => false,
			'message' => __( 'Unknown bulk action.', 'eosite-webhook-monitor-for-woocommerce' ),
		);
	}

	/**
	 * Compute dashboard KPI summary.
	 *
	 * @return array<string, int>
	 */
	public static function get_kpis() {
		$hooks  = self::list_webhooks();
		$log    = get_option( EOSITE_WCM_OPT_LOG, array() );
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
			if ( empty( $row['ok'] ) && 'skipped' !== ( $row['error_class'] ?? '' ) ) {
				++$failures;
			}
		}

		$rstats = self::get_retry_stats();

		return array(
			'total'           => count( $hooks ),
			'active'          => $active,
			'paused'          => $paused,
			'failures'        => $failures,
			'logged'          => count( $log ),
			'pending_retries' => self::get_pending_retry_count(),
			'recovered_total' => $rstats['recovered'],
			'skipped_stale'   => $rstats['skipped_stale'],
		);
	}
}
