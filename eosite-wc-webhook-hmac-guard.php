<?php
/**
 * Plugin Name:       EOSITE WooCommerce Webhook HMAC & Retry Guard
 * Plugin URI:        https://github.com/shoyebjhd/eosite-wc-webhook-hmac-guard
 * Description:       Monitors WooCommerce Action Scheduler webhook failures in a bounded zero-bloat ring buffer, alerts store admins after consecutive 4xx/5xx failures, declares HPOS compatibility, and adds live HMAC-SHA256 verification tools + WP-CLI diagnostics.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Abdullah Al Shoyeb (EOSITE)
 * Author URI:        https://eosite.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       eosite-wc-webhook-hmac-guard
 */

if (!defined('ABSPATH')) {
    exit;
}

define('EOSITE_WH_GUARD_VERSION', '1.0.0');
define('EOSITE_WH_GUARD_LOG_OPT', 'eosite_wh_guard_ring_log');
define('EOSITE_WH_GUARD_SETTINGS_OPT', 'eosite_wh_guard_settings');
define('EOSITE_WH_GUARD_STREAK_OPT', 'eosite_wh_guard_fail_streak');

/**
 * Declare WooCommerce HPOS (High-Performance Order Storage) compatibility.
 */
add_action('before_woocommerce_init', static function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

/**
 * Default settings with zero-bloat defaults.
 */
function eosite_wh_guard_get_settings() {
    $defaults = [
        'alert_threshold' => 3,
        'alert_email'     => (string) get_option('admin_email', ''),
        'max_ring_size'   => 50,
    ];
    $saved = get_option(EOSITE_WH_GUARD_SETTINGS_OPT, []);
    if (!is_array($saved)) {
        $saved = [];
    }
    return array_merge($defaults, $saved);
}

/**
 * Record failed WooCommerce webhook deliveries into a capped, non-autoloaded ring buffer.
 */
add_action('woocommerce_webhook_delivery', static function ($http_args, $response, $duration, $arg, $webhook_id) {
    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $is_failure = is_wp_error($response) || $code === 0 || $code >= 400;

    if (!$is_failure) {
        if ((int) get_option(EOSITE_WH_GUARD_STREAK_OPT, 0) > 0) {
            update_option(EOSITE_WH_GUARD_STREAK_OPT, 0, false);
        }
        return;
    }

    $settings = eosite_wh_guard_get_settings();
    $max_rows = max(10, min(100, (int) $settings['max_ring_size']));
    $log = get_option(EOSITE_WH_GUARD_LOG_OPT, []);
    if (!is_array($log)) {
        $log = [];
    }

    $msg = is_wp_error($response)
        ? $response->get_error_message()
        : ('HTTP ' . $code . ' (' . round((float) $duration * 1000) . 'ms)');

    array_unshift($log, [
        'ts'         => gmdate('Y-m-d H:i:s') . ' UTC',
        'webhook_id' => (int) $webhook_id,
        'arg'        => is_scalar($arg) ? sanitize_text_field((string) $arg) : '',
        'code'       => $code,
        'message'    => sanitize_text_field(substr($msg, 0, 180)),
    ]);

    if (count($log) > $max_rows) {
        $log = array_slice($log, 0, $max_rows);
    }
    update_option(EOSITE_WH_GUARD_LOG_OPT, $log, false);

    $streak = (int) get_option(EOSITE_WH_GUARD_STREAK_OPT, 0) + 1;
    update_option(EOSITE_WH_GUARD_STREAK_OPT, $streak, false);

    $threshold = max(1, (int) $settings['alert_threshold']);
    if ($streak >= $threshold && !get_transient('eosite_wh_guard_alert_cooldown')) {
        $to = sanitize_email((string) $settings['alert_email']);
        if ($to !== '') {
            $site = wp_parse_url(home_url('/'), PHP_URL_HOST);
            $subject = sprintf('[%s] WooCommerce Webhook Alert (%d consecutive failures)', $site, $streak);
            $body = sprintf(
                "Webhook ID: %d\nStatus: %s\nConsecutive Failures: %d\n\nInspect recent events in WordPress -> Tools -> WC Webhook Guard, or validate signatures at https://eosite.com/tools/wc-webhook-inspector/.",
                (int) $webhook_id,
                $msg,
                $streak
            );
            wp_mail($to, $subject, $body);
        }
        set_transient('eosite_wh_guard_alert_cooldown', 1, 30 * MINUTE_IN_SECONDS);
    }
}, 10, 5);

/**
 * Add Tools -> WC Webhook Guard admin diagnostic page.
 */
add_action('admin_menu', static function () {
    add_management_page(
        __('WC Webhook Guard', 'eosite-wc-webhook-hmac-guard'),
        __('WC Webhook Guard', 'eosite-wc-webhook-hmac-guard'),
        'manage_options',
        'eosite-wc-webhook-guard',
        'eosite_wh_guard_render_admin_page'
    );
});

/**
 * Render Tools -> WC Webhook Guard dashboard.
 */
function eosite_wh_guard_render_admin_page() {
    if (!current_user_can('manage_options')) {
        return;
    }

    if (isset($_POST['eosite_wh_save_settings']) && check_admin_referer('eosite_wh_guard_save')) {
        $thresh = isset($_POST['alert_threshold']) ? max(1, min(20, (int) $_POST['alert_threshold'])) : 3;
        $email  = isset($_POST['alert_email']) ? sanitize_email(wp_unslash($_POST['alert_email'])) : '';
        update_option(EOSITE_WH_GUARD_SETTINGS_OPT, [
            'alert_threshold' => $thresh,
            'alert_email'     => $email,
            'max_ring_size'   => 50,
        ], false);
        echo '<div class="notice notice-success"><p>' . esc_html__('Webhook guard settings saved.', 'eosite-wc-webhook-hmac-guard') . '</p></div>';
    }

    if (isset($_POST['eosite_wh_clear_log']) && check_admin_referer('eosite_wh_guard_clear')) {
        update_option(EOSITE_WH_GUARD_LOG_OPT, [], false);
        update_option(EOSITE_WH_GUARD_STREAK_OPT, 0, false);
        echo '<div class="notice notice-info"><p>' . esc_html__('Failure ring buffer cleared.', 'eosite-wc-webhook-hmac-guard') . '</p></div>';
    }

    $settings   = eosite_wh_guard_get_settings();
    $log        = get_option(EOSITE_WH_GUARD_LOG_OPT, []);
    $streak     = (int) get_option(EOSITE_WH_GUARD_STREAK_OPT, 0);
    $hmac_out   = '';

    if (isset($_POST['eosite_wh_test_hmac']) && check_admin_referer('eosite_wh_guard_hmac')) {
        $test_secret  = isset($_POST['test_secret']) ? (string) wp_unslash($_POST['test_secret']) : '';
        $test_payload = isset($_POST['test_payload']) ? (string) wp_unslash($_POST['test_payload']) : '';
        $hmac_out     = base64_encode(hash_hmac('sha256', $test_payload, $test_secret, true));
    }
    ?>
    <div class="wrap">
      <h1><?php esc_html_e('EOSITE WooCommerce Webhook HMAC & Retry Guard', 'eosite-wc-webhook-hmac-guard'); ?></h1>
      <p><?php esc_html_e('Zero-bloat monitor for WooCommerce webhook deliveries, HPOS compatibility, and HMAC-SHA256 verification.', 'eosite-wc-webhook-hmac-guard'); ?>
        <a href="https://eosite.com/tools/wc-webhook-inspector/" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open Live Webhook Inspector ->', 'eosite-wc-webhook-hmac-guard'); ?></a> |
        <a href="https://eosite.com/wordpress-api-webhook-development/" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Custom API Engineering', 'eosite-wc-webhook-hmac-guard'); ?></a>
      </p>

      <div class="card" style="max-width:780px;padding:16px 20px;margin-bottom:20px;">
        <h2><?php esc_html_e('Alert & Ring Buffer Settings', 'eosite-wc-webhook-hmac-guard'); ?></h2>
        <p><strong><?php esc_html_e('Current Consecutive Failure Streak:', 'eosite-wc-webhook-hmac-guard'); ?></strong> <?php echo esc_html((string) $streak); ?></p>
        <form method="post">
          <?php wp_nonce_field('eosite_wh_guard_save'); ?>
          <table class="form-table">
            <tr>
              <th><label for="alert_threshold"><?php esc_html_e('Failure Streak Threshold', 'eosite-wc-webhook-hmac-guard'); ?></label></th>
              <td><input type="number" id="alert_threshold" name="alert_threshold" min="1" max="20" value="<?php echo esc_attr((string) $settings['alert_threshold']); ?>"></td>
            </tr>
            <tr>
              <th><label for="alert_email"><?php esc_html_e('Alert Recipient Email', 'eosite-wc-webhook-hmac-guard'); ?></label></th>
              <td><input type="email" id="alert_email" name="alert_email" class="regular-text" value="<?php echo esc_attr((string) $settings['alert_email']); ?>"></td>
            </tr>
          </table>
          <button type="submit" name="eosite_wh_save_settings" class="button button-primary"><?php esc_html_e('Save Guard Settings', 'eosite-wc-webhook-hmac-guard'); ?></button>
        </form>
      </div>

      <div class="card" style="max-width:780px;padding:16px 20px;margin-bottom:20px;">
        <h2><?php esc_html_e('Local HMAC-SHA256 Test Vector Generator', 'eosite-wc-webhook-hmac-guard'); ?></h2>
        <form method="post">
          <?php wp_nonce_field('eosite_wh_guard_hmac'); ?>
          <p><label for="test_secret"><strong><?php esc_html_e('Webhook Secret', 'eosite-wc-webhook-hmac-guard'); ?></strong></label><br>
          <input type="text" id="test_secret" name="test_secret" class="regular-text" value="demo_secret_key"></p>
          <p><label for="test_payload"><strong><?php esc_html_e('Raw JSON Payload', 'eosite-wc-webhook-hmac-guard'); ?></strong></label><br>
          <textarea id="test_payload" name="test_payload" rows="4" class="large-text code">{"id":1001,"status":"processing","total":"149.00"}</textarea></p>
          <button type="submit" name="eosite_wh_test_hmac" class="button button-secondary"><?php esc_html_e('Compute X-WC-Webhook-Signature', 'eosite-wc-webhook-hmac-guard'); ?></button>
        </form>
        <?php if ($hmac_out !== '') : ?>
          <p style="margin-top:12px;"><code>X-WC-Webhook-Signature: <?php echo esc_html($hmac_out); ?></code></p>
        <?php endif; ?>
      </div>

      <h2><?php esc_html_e('Recent Webhook Delivery Failures (Max 50 Entries, Non-Autoloaded)', 'eosite-wc-webhook-hmac-guard'); ?></h2>
      <form method="post" style="margin-bottom:10px;">
        <?php wp_nonce_field('eosite_wh_guard_clear'); ?>
        <button type="submit" name="eosite_wh_clear_log" class="button"><?php esc_html_e('Clear Failure Log', 'eosite-wc-webhook-hmac-guard'); ?></button>
      </form>
      <table class="widefat striped" style="max-width:960px;">
        <thead><tr><th>Timestamp</th><th>Webhook ID</th><th>Resource ID</th><th>HTTP Code</th><th>Detail</th></tr></thead>
        <tbody>
          <?php if (empty($log)) : ?>
            <tr><td colspan="5"><?php esc_html_e('No webhook delivery failures recorded cleanly.', 'eosite-wc-webhook-hmac-guard'); ?></td></tr>
          <?php else : ?>
            <?php foreach ($log as $row) : ?>
              <tr>
                <td><?php echo esc_html($row['ts'] ?? ''); ?></td>
                <td><?php echo esc_html((string) ($row['webhook_id'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($row['arg'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($row['code'] ?? '')); ?></td>
                <td><?php echo esc_html($row['message'] ?? ''); ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php
}

/**
 * WP-CLI diagnostics command (`wp eosite-webhook status`).
 */
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('eosite-webhook', static function ($args) {
        $sub = $args[0] ?? 'status';
        if ($sub === 'clear') {
            update_option(EOSITE_WH_GUARD_LOG_OPT, [], false);
            update_option(EOSITE_WH_GUARD_STREAK_OPT, 0, false);
            WP_CLI::success('Cleared EOSITE WooCommerce webhook failure ring buffer.');
            return;
        }
        $log = get_option(EOSITE_WH_GUARD_LOG_OPT, []);
        $streak = (int) get_option(EOSITE_WH_GUARD_STREAK_OPT, 0);
        WP_CLI::line('Consecutive Failure Streak: ' . $streak);
        WP_CLI::line('Logged Failures: ' . (is_array($log) ? count($log) : 0));
        if (!empty($log) && is_array($log)) {
            WP_CLI\Utils\format_items('table', array_slice($log, 0, 15), ['ts', 'webhook_id', 'arg', 'code', 'message']);
        }
    });
}
