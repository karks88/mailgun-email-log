<?php
/**
 * Remove the log tables and options when the plugin is deleted.
 *
 * @package Mailgun_Email_Log
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping our own tables.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i', $wpdb->prefix . 'mglog_events', $wpdb->prefix . 'mglog_messages' ) );

foreach ( array( 'mglog_db_version', 'mglog_cursor', 'mglog_last_sync', 'mglog_retention_days', 'mglog_api_key' ) as $mglog_option ) {
	delete_option( $mglog_option );
}

delete_transient( 'mglog_sync_lock' );
wp_clear_scheduled_hook( 'mglog_sync' );
wp_clear_scheduled_hook( 'mglog_purge' );
