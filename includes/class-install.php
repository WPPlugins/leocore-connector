<?php
/**
 * Installation: tables, keys, scheduled housekeeping.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Install {

	public static function activate() {
		self::create_tables();
		Keys::ensure();
		self::schedule_housekeeping();
	}

	private static function schedule_housekeeping() {
		if ( ! wp_next_scheduled( 'leocore_connector_housekeeping' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'leocore_connector_housekeeping' );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'leocore_connector_housekeeping' );
		self::clear_run_jobs();
	}

	/**
	 * Background jobs for runs. While the plugin is off nothing could run them (Action Scheduler would only
	 * log them as failed). A run left open is not resumed by itself after the plugin is switched on again:
	 * the app carries it on while it watches it, or the next run stops it as interrupted.
	 */
	public static function clear_run_jobs() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'leocore_connector_process_run' ); // hook only: every run's job, whatever its arguments
		}
		wp_unschedule_hook( 'leocore_connector_process_run' ); // the WP-Cron fallback
	}

	/** Run on every load; cheap unless the schema version changed. */
	public static function maybe_upgrade() {
		if ( (int) get_option( 'leocore_connector_db_version', 0 ) < LEOCORE_CONNECTOR_DB_VERSION ) {
			self::rename_old_tables();
			self::create_tables();
		}
		Keys::ensure();
		// From 1.0.9 sale dates are recorded in real UTC; runs finished before this moment used local time.
		if ( false === get_option( 'leocore_connector_utc_dates_since', false ) ) {
			add_option( 'leocore_connector_utc_dates_since', time(), '', 'no' );
		}
		// Updating the plugin by replacing its files does not run activation, so the daily job is checked here.
		self::schedule_housekeeping();
	}

	const TABLES = array( 'clients', 'runs', 'run_parts', 'run_items', 'links', 'settings', 'nonces' );

	/** Prefix of the plugin's tables (after the site's own prefix): wp_leocore_connector_runs and so on. */
	const TABLE_PREFIX = 'leocore_connector_';

	/** Prefix the tables had up to plugin 1.0.17. */
	const OLD_TABLE_PREFIX = 'lcs_';

	/**
	 * One of the plugin's tables, for the current site ($wpdb->prefix changes with switch_to_blog on a
	 * multisite network, where each site has its own tables). Queries pass it as an %i placeholder.
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_PREFIX . $name;
	}

	/**
	 * Up to plugin 1.0.17 the tables were named wp_lcs_*. They are renamed, data and all, the first time the
	 * new version loads; a table already under its new name is left as it is.
	 */
	private static function rename_old_tables() {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$old = $wpdb->prefix . self::OLD_TABLE_PREFIX . $name;
			$new = self::table( $name );
			if ( self::table_exists( $old ) && ! self::table_exists( $new ) ) {
				$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old, $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-time rename of the plugin's own tables on update.
			}
		}
	}

	public static function table_exists( $table ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$sql = array();

		$sql[] = 'CREATE TABLE ' . self::table( 'clients' ) . " (
			client_id varchar(40) NOT NULL,
			client_kind varchar(20) NOT NULL DEFAULT 'sync',
			device_name varchar(190) NOT NULL DEFAULT '',
			dev_pk varchar(64) NOT NULL,
			app_version varchar(40) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			last_seen_at datetime NULL,
			revoked_at datetime NULL,
			PRIMARY KEY  (client_id)
		) $c;";

		$sql[] = 'CREATE TABLE ' . self::table( 'runs' ) . " (
			run_id varchar(64) NOT NULL,
			client_id varchar(40) NOT NULL,
			profile_id varchar(100) NOT NULL DEFAULT '',
			source_id varchar(100) NOT NULL DEFAULT '',
			type varchar(10) NOT NULL DEFAULT 'sync',
			undo_of varchar(64) NULL,
			source_file longtext NULL,
			items_hash varchar(128) NOT NULL DEFAULT '',
			parts smallint(5) unsigned NOT NULL DEFAULT 1,
			parts_received smallint(5) unsigned NOT NULL DEFAULT 0,
			status varchar(30) NOT NULL DEFAULT 'received',
			counts longtext NULL,
			created_at datetime NOT NULL,
			committed_at datetime NULL,
			finished_at datetime NULL,
			last_progress_at datetime NULL,
			PRIMARY KEY  (run_id),
			KEY created_at (created_at),
			KEY status (status)
		) $c;";

		$sql[] = 'CREATE TABLE ' . self::table( 'run_parts' ) . " (
			run_id varchar(64) NOT NULL,
			part smallint(5) unsigned NOT NULL,
			item_count int(10) unsigned NOT NULL DEFAULT 0,
			received_at datetime NOT NULL,
			PRIMARY KEY  (run_id,part)
		) $c;";

		$sql[] = 'CREATE TABLE ' . self::table( 'run_items' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			run_id varchar(64) NOT NULL,
			op_id int(10) unsigned NOT NULL,
			op varchar(20) NOT NULL,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			link_json text NULL,
			expect_json longtext NULL,
			set_json longtext NULL,
			before_json longtext NULL,
			after_json longtext NULL,
			status varchar(40) NOT NULL DEFAULT 'pending',
			message varchar(255) NOT NULL DEFAULT '',
			undo_op int(10) unsigned NOT NULL DEFAULT 0,
			claimed_at datetime NULL,
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY run_op (run_id,op_id),
			KEY run_status (run_id,status),
			KEY product_id (product_id)
		) $c;";

		$sql[] = 'CREATE TABLE ' . self::table( 'links' ) . " (
			source_id varchar(100) NOT NULL,
			source_code varchar(190) NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			created_run varchar(64) NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (source_id,source_code),
			UNIQUE KEY source_product (source_id,product_id),
			KEY product_id (product_id)
		) $c;";

		$sql[] = 'CREATE TABLE ' . self::table( 'settings' ) . " (
			setting_key varchar(190) NOT NULL,
			setting_json longtext NOT NULL,
			version int(10) unsigned NOT NULL DEFAULT 1,
			updated_at datetime NOT NULL,
			updated_by_client varchar(40) NOT NULL DEFAULT '',
			PRIMARY KEY  (setting_key)
		) $c;";

		$sql[] = 'CREATE TABLE ' . self::table( 'nonces' ) . " (
			client_id varchar(40) NOT NULL,
			nonce varchar(64) NOT NULL,
			expires_at int(10) unsigned NOT NULL,
			PRIMARY KEY  (client_id,nonce),
			KEY expires_at (expires_at)
		) $c;";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
		update_option( 'leocore_connector_db_version', LEOCORE_CONNECTOR_DB_VERSION, false );
	}

	/** Daily: prune nonces and old run items (keeps run headers for ever). */
	public static function housekeeping() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %d', self::table( 'nonces' ), time() ) );
		$days = max( 30, (int) get_option( 'leocore_connector_retention_days', 180 ) );
		$cut  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$wpdb->query(
			$wpdb->prepare(
				'DELETE i FROM %i i JOIN %i r ON r.run_id = i.run_id WHERE r.created_at < %s',
				self::table( 'run_items' ),
				self::table( 'runs' ),
				$cut
			)
		);
	}
}
