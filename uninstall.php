<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('eosite_wh_guard_ring_log');
delete_option('eosite_wh_guard_settings');
delete_option('eosite_wh_guard_fail_streak');
delete_transient('eosite_wh_guard_alert_cooldown');

