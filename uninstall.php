<?php

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('magpie_settings');
delete_option('magpie_platform');
delete_site_transient('magpie_update_release');
wp_clear_scheduled_hook('magpie_heartbeat');
