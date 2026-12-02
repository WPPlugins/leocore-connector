<?php
/**
 * Request authentication: Ed25519 signatures from paired devices.
 *
 * Canonical string (the app builds the same bytes):
 *   "LCS1\n" METHOD "\n" route "\n" canonical_query "\n" timestamp "\n" nonce "\n" hex(sha256(body)) "\n" client_id
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Auth {

	const WINDOW        = 300;   // seconds of allowed clock skew
	const NONCE_TTL     = 600;   // seconds a nonce is remembered
	const RATE_PER_MIN  = 120;
	const MAX_BODY      = 4194304;

	/** @var array|null client row of the current authenticated request */
	private static $client = null;

	public static function client() {
		return self::$client;
	}

	/** True when $client_id is a device this store paired (removed ones included). */
	public static function is_known_client( $client_id ) {
		global $wpdb;
		if ( ! preg_match( '/^c_[a-f0-9]{16}$/', (string) $client_id ) ) {
			return false;
		}
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE client_id = %s', Install::table( 'clients' ), $client_id ) );
	}

	public static function canonical( \WP_REST_Request $r, $ts, $nonce, $client_id ) {
		return implode(
			"\n",
			array(
				'LCS1',
				strtoupper( $r->get_method() ),
				$r->get_route(),
				Util::canonical_query( $r->get_query_params() ),
				(string) $ts,
				(string) $nonce,
				hash( 'sha256', (string) $r->get_body() ),
				(string) $client_id,
			)
		);
	}

	/**
	 * permission_callback for every signed route.
	 *
	 * @return true|\WP_Error
	 */
	public static function check( \WP_REST_Request $r ) {
		global $wpdb;

		$client_id = (string) $r->get_header( 'x_leocore_client' );
		$ts        = (string) $r->get_header( 'x_leocore_timestamp' );
		$nonce     = (string) $r->get_header( 'x_leocore_nonce' );
		$sig       = (string) $r->get_header( 'x_leocore_signature' );

		if ( '' === $client_id || '' === $ts || '' === $nonce || '' === $sig ) {
			return self::deny( 'missing_signature', 'Request is not signed.' );
		}
		if ( ! preg_match( '/^c_[a-f0-9]{16}$/', $client_id ) || ! preg_match( '/^[A-Za-z0-9\-_]{16,64}$/', $nonce ) || ! ctype_digit( $ts ) ) {
			return self::deny( 'bad_signature_headers', 'Malformed signature headers.' );
		}
		if ( abs( time() - (int) $ts ) > self::WINDOW ) {
			return self::deny( 'clock_skew', 'Request timestamp is outside the allowed window. Check the PC clock.', array( 'server_time' => time() ) );
		}
		if ( strlen( (string) $r->get_body() ) > self::MAX_BODY ) {
			return new \WP_Error( 'leocore_body_too_large', 'Request body too large.', array( 'status' => 413 ) );
		}

		// A list in the query string (a[]=1&a[]=2) has no single canonical form; the app never sends one.
		if ( Util::has_array_param( $r->get_query_params() ) ) {
			return self::deny( 'bad_query', 'Query parameters must be single values.' );
		}

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %s', Install::table( 'clients' ), $client_id ), ARRAY_A );
		if ( ! $row || ! empty( $row['revoked_at'] ) ) {
			return self::deny( 'unknown_client', 'This device is not paired with the store (or was revoked). Pair it again.' );
		}
		// The device acts for the store manager who paired it: once that person can no longer manage the
		// shop (role changed, user deleted), the device stops working too. Devices recorded without a user
		// (created_by 0) are left as they are.
		$owner = (int) $row['created_by'];
		if ( $owner > 0 && ! user_can( $owner, 'manage_woocommerce' ) ) {
			return self::deny( 'owner_not_allowed', 'The store user who paired this device can no longer manage the shop. Pair the device again from an account that can.' );
		}

		if ( ! Keys::verify( self::canonical( $r, $ts, $nonce, $client_id ), $sig, $row['dev_pk'] ) ) {
			return self::deny( 'bad_signature', 'Signature check failed.' );
		}

		// Replay protection: a nonce can be used once.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (client_id, nonce, expires_at) VALUES (%s, %s, %d)',
				Install::table( 'nonces' ),
				$client_id,
				$nonce,
				time() + self::NONCE_TTL
			)
		);
		if ( 1 !== (int) $inserted ) {
			return self::deny( 'replay', 'This request was already received.' );
		}

		// Simple per-client rate limit.
		$bucket = 'leocore_connector_rl_' . $client_id . '_' . gmdate( 'YmdHi' );
		$count  = (int) get_transient( $bucket );
		if ( $count >= self::RATE_PER_MIN ) {
			return new \WP_Error( 'leocore_rate_limited', 'Too many requests; slow down.', array( 'status' => 429 ) );
		}
		set_transient( $bucket, $count + 1, 2 * MINUTE_IN_SECONDS );

		if ( empty( $row['last_seen_at'] ) || strtotime( $row['last_seen_at'] . ' UTC' ) < time() - 300 ) {
			$wpdb->update( Install::table( 'clients' ), array( 'last_seen_at' => Util::now() ), array( 'client_id' => $client_id ) );
		}

		// The app sends its version with each request; the list of paired devices shows the one now in use, not the
		// one it was paired with. Only a version-like value is kept.
		$app_version = substr( (string) $r->get_header( 'x_leocore_app_version' ), 0, 40 );
		if ( '' !== $app_version && preg_match( '/^[0-9A-Za-z.+-]+$/', $app_version ) && $app_version !== $row['app_version'] ) {
			$wpdb->update( Install::table( 'clients' ), array( 'app_version' => $app_version ), array( 'client_id' => $client_id ) );
			$row['app_version'] = $app_version;
		}

		self::$client = $row;
		return true;
	}

	private static function deny( $code, $message, array $extra = array() ) {
		return new \WP_Error( 'leocore_' . $code, $message, array_merge( array( 'status' => 401 ), $extra ) );
	}
}
