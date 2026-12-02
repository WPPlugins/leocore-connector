<?php
/**
 * On uninstall, paired devices are always revoked, so installing the plugin again never silently lets
 * old devices back in. Everything else is removed only when the admin opted in. On a multisite network
 * every site is cleaned, each by its own "delete data" choice.
 *
 * @package LeoCore\Connector
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Removes the plugin's own tables and rows; there is no WordPress API for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/** Cleans the current site. */
function leocore_connector_uninstall_site() {
	global $wpdb;

	// The tables are wp_leocore_connector_*; up to plugin 1.0.17 they were wp_lcs_* (renamed when 1.0.18 first loads).
	foreach ( array( 'leocore_connector_', 'lcs_' ) as $table_prefix ) {
		$clients = $wpdb->prefix . $table_prefix . 'clients';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $clients ) ) ) === $clients ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE revoked_at IS NULL', $clients, gmdate( 'Y-m-d H:i:s' ) ) );
		}
	}
	// An open pairing code is cancelled too.
	delete_option( 'leocore_connector_pairing' );
	delete_option( 'leocore_connector_pairing_attempts' );
	delete_option( 'leocore_connector_run_lock' );
	wp_clear_scheduled_hook( 'leocore_connector_housekeeping' );
	// Background jobs for runs (nothing would run them any more).
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'leocore_connector_process_run' );
	}
	wp_unschedule_hook( 'leocore_connector_process_run' );

	if ( 'yes' !== get_option( 'leocore_connector_delete_data', 'no' ) ) {
		return;
	}

	foreach ( array( 'leocore_connector_', 'lcs_' ) as $table_prefix ) {
		foreach ( array( 'clients', 'runs', 'run_parts', 'run_items', 'links', 'settings', 'nonces' ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table_prefix . $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own tables when the admin chose to delete its data.
		}
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key IN (%s, %s)', $wpdb->postmeta, '_leocore_source_code', '_leocore_sha256' ) );
	foreach ( array( 'leocore_connector_keys', 'leocore_connector_site_id', 'leocore_connector_db_version', 'leocore_connector_retention_days', 'leocore_connector_link_meta', 'leocore_connector_delete_data', 'leocore_connector_barcode_key', 'leocore_connector_deleted', 'leocore_connector_utc_dates_since' ) as $o ) {
		delete_option( $o );
	}
	// Short-lived counters: request rate limits, pairing attempts per address (per hour and per code), codes shown to admins.
	foreach ( array( '_transient_leocore_connector_rl_', '_transient_timeout_leocore_connector_rl_', '_transient_leocore_connector_pair_ip', '_transient_timeout_leocore_connector_pair_ip', '_transient_leocore_connector_show_code_', '_transient_timeout_leocore_connector_show_code_' ) as $prefix ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ) );
	}
}

delete_site_transient( 'leocore_connector_update_info' );

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $leocore_connector_site ) {
		switch_to_blog( (int) $leocore_connector_site );
		leocore_connector_uninstall_site();
		restore_current_blog();
	}
} else {
	leocore_connector_uninstall_site();
}
