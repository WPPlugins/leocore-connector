<?php
/**
 * Shared settings documents (profiles, price rules, category maps, ignored
 * items) so every paired PC sees the same setup. Optimistic concurrency:
 * a write must name the version it was based on.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Settings_Store {

	const MAX_BYTES = 1048576;
	/** Most settings documents a store keeps. */
	const MAX_KEYS = 200;

	public static function valid_key( $k ) {
		return is_string( $k ) && preg_match( '#^[a-z0-9][a-z0-9_\-]{0,60}(/[a-z0-9][a-z0-9_\-]{0,60}){0,2}$#', $k );
	}

	/** REST: GET /settings  (list keys) */
	public static function rest_list( \WP_REST_Request $r ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT setting_key, version, updated_at, updated_by_client FROM %i ORDER BY setting_key', Install::table( 'settings' ) ), ARRAY_A );
		foreach ( $rows as &$row ) {
			$row['version']    = (int) $row['version'];
			$row['updated_at'] = Util::iso( $row['updated_at'] );
		}
		return rest_ensure_response( $rows );
	}

	/** REST: GET /settings/{key} */
	public static function rest_get( \WP_REST_Request $r ) {
		global $wpdb;
		$key = (string) $r['key'];
		if ( ! self::valid_key( $key ) ) {
			return new \WP_Error( 'leocore_bad_key', 'Invalid settings key.', array( 'status' => 400 ) );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE setting_key = %s', Install::table( 'settings' ), $key ), ARRAY_A );
		if ( ! $row ) {
			return rest_ensure_response(
				array(
					'key'     => $key,
					'version' => 0,
					'value'   => null,
				)
			);
		}
		return rest_ensure_response(
			array(
				'key'               => $key,
				'version'           => (int) $row['version'],
				'value'             => json_decode( $row['setting_json'], true ),
				'updated_at'        => Util::iso( $row['updated_at'] ),
				'updated_by_client' => $row['updated_by_client'],
			)
		);
	}

	/** REST: PUT /settings/{key}  body {version, value} — version = the version you read (0 for new). */
	public static function rest_put( \WP_REST_Request $r ) {
		global $wpdb;
		$key = (string) $r['key'];
		if ( ! self::valid_key( $key ) ) {
			return new \WP_Error( 'leocore_bad_key', 'Invalid settings key.', array( 'status' => 400 ) );
		}
		$b = $r->get_json_params();
		if ( ! is_array( $b ) || ! isset( $b['version'] ) || ! array_key_exists( 'value', $b ) ) {
			return new \WP_Error( 'leocore_bad_request', 'Body must be {version, value}.', array( 'status' => 400 ) );
		}
		$json = Util::json( $b['value'] );
		if ( strlen( $json ) > self::MAX_BYTES ) {
			return new \WP_Error( 'leocore_too_large', 'Settings document too large.', array( 'status' => 413 ) );
		}
		$client = Auth::client();
		$base   = (int) $b['version'];

		if ( 0 === $base ) {
			$exists = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE setting_key = %s', Install::table( 'settings' ), $key ) );
			if ( ! $exists && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Install::table( 'settings' ) ) ) >= self::MAX_KEYS ) {
				return new \WP_Error( 'leocore_too_many_settings', 'This store already keeps the most settings documents allowed (' . self::MAX_KEYS . ').', array( 'status' => 413 ) );
			}
			$ok = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (setting_key, setting_json, version, updated_at, updated_by_client) VALUES (%s, %s, 1, %s, %s)',
					Install::table( 'settings' ),
					$key,
					$json,
					Util::now(),
					$client['client_id']
				)
			);
		} else {
			$ok = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET setting_json = %s, version = version + 1, updated_at = %s, updated_by_client = %s WHERE setting_key = %s AND version = %d',
					Install::table( 'settings' ),
					$json,
					Util::now(),
					$client['client_id'],
					$key,
					$base
				)
			);
		}
		if ( 1 !== (int) $ok ) {
			$current = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT version FROM %i WHERE setting_key = %s', Install::table( 'settings' ), $key ) );
			return new \WP_Error( 'leocore_version_conflict', 'Settings were changed by another device. Reload and try again.', array( 'status' => 412, 'current_version' => $current ) );
		}
		return self::rest_get( $r );
	}
}
