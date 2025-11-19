<?php
/**
 * Discourse Murmurations Uninstall
 *
 * This file runs when the plugin is uninstalled via WordPress.
 */

// Prevent direct access
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Clean up database tables
global $wpdb;

$tables = array(
    $wpdb->prefix . 'murmurations_users',
    $wpdb->prefix . 'murmurations_cache',
);

foreach ($tables as $table) {
    $wpdb->query("DROP TABLE IF EXISTS $table");
}

// Clean up options
delete_option('discourse_murmurations_settings');
delete_option('murmurations_last_updated');

// Clean up transients
delete_transient('murmurations_map_data');

// Clear scheduled events
wp_clear_scheduled_hook('murmurations_update_data');
wp_clear_scheduled_hook('murmurations_cleanup_cache');