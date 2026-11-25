<?php
// Removes the plugin's settings when it is deleted from the Plugins screen (Manova keeps the shop until it is disconnected in the panel).
defined('WP_UNINSTALL_PLUGIN') || exit;
delete_option('manova_settings');
delete_option('manova_sync');
delete_option('manova_queue');
delete_option('manova_version');
wp_clear_scheduled_hook('manova_sync_batch');
wp_clear_scheduled_hook('manova_push_queue');
wp_clear_scheduled_hook('manova_daily_sync');
wp_clear_scheduled_hook('manova_refresh');
// The kept abandoned carts (only the products in them, for the restore link).
global $wpdb;
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'manova_carts'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
