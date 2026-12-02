<?php
/**
 * Pairing codes and device registration.
 *
 * An admin creates a one-time code (8 Crockford base32 characters, 10 minutes,
 * 3 attempts per address, 20 in all). The app sends the code with its Ed25519
 * public key; the plugin registers the device and returns the site's identity and
 * public key.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Pairing {

	const OPTION       = 'leocore_connector_pairing';
	const ATTEMPTS     = 'leocore_connector_pairing_attempts';
	const TTL          = 600;
	// Attempts on one code from all addresses together. 40 bits of code against 20 guesses is still out of
	// reach (about 1 in 50 billion); the limit per address below is what keeps one sender from using them up.
	const MAX_ATTEMPTS = 20;
	const MAX_PER_IP   = 3;
	const ALPHABET     = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	/** Create a new code (replaces any previous one). Returns the display form. */
	public static function create_code( $user_id ) {
		$raw = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$raw .= self::ALPHABET[ random_int( 0, 31 ) ];
		}
		update_option( self::ATTEMPTS, '0', false );
		update_option(
			self::OPTION,
			array(
				'hash'       => hash_hmac( 'sha256', $raw, wp_salt( 'nonce' ) ),
				'expires'    => time() + self::TTL,
				'attempts'   => 0, // kept for older readers; the count itself is ATTEMPTS
				'created_by' => (int) $user_id,
			),
			false
		);
		return substr( $raw, 0, 4 ) . '-' . substr( $raw, 4 );
	}

	/** Attempts used on the current code, read from the database (never a cached copy). */
	private static function attempts( array $o ) {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::ATTEMPTS ) );
		if ( null === $v ) {
			// A code made by plugin 1.0.8 counted its attempts in the code's own option.
			$v = isset( $o['attempts'] ) ? (int) $o['attempts'] : 0;
			add_option( self::ATTEMPTS, (string) $v, '', 'no' );
		}
		return (int) $v;
	}

	/**
	 * Use up one attempt, atomically: true while fewer than MAX_ATTEMPTS were used, so five attempts
	 * stay five even when many arrive at the same moment.
	 */
	private static function take_attempt() {
		global $wpdb;
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, self::ATTEMPTS, self::MAX_ATTEMPTS ) );
		wp_cache_delete( self::ATTEMPTS, 'options' );
		return 1 === (int) $n;
	}

	public static function active_code_expiry() {
		$o = get_option( self::OPTION );
		if ( is_array( $o ) && $o['expires'] > time() && self::attempts( $o ) < self::MAX_ATTEMPTS ) {
			return (int) $o['expires'];
		}
		return 0;
	}

	public static function cancel_code() {
		delete_option( self::OPTION );
		delete_option( self::ATTEMPTS );
	}

	/** Normalise user input: upper case, drop separators, Crockford look-alikes. */
	public static function normalise( $code ) {
		$c = strtoupper( preg_replace( '/[\s\-]/', '', (string) $code ) );
		return strtr( $c, array( 'O' => '0', 'I' => '1', 'L' => '1', 'U' => 'V' ) );
	}

	/**
	 * Pairing sends the one-time code: only over HTTPS, except on a local test site.
	 *
	 * An https store address is accepted even when is_ssl() says this request came in over plain http:
	 * behind a proxy or CDN that ends the TLS connection (Cloudflare "Flexible", many hosting panels) and
	 * does not pass HTTPS on to PHP, is_ssl() is false for every visitor, and requiring it would make
	 * pairing impossible there. The app is what guarantees the code travels over TLS: it refuses to pair
	 * with an address that does not start with https:// (WooConnector.EnsureSecureUrl), local test sites
	 * excepted. This check only turns away stores that are themselves set up as http.
	 */
	private static function secure_enough() {
		if ( is_ssl() || 0 === strpos( home_url(), 'https://' ) || 'local' === wp_get_environment_type() ) {
			return true;
		}
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return in_array( trim( $host, '[]' ), array( '127.0.0.1', 'localhost', '::1' ), true );
	}

	/** REST: POST /pair. Public route; protected by the code itself + IP rate limit. */
	public static function rest_pair( \WP_REST_Request $r ) {
		global $wpdb;

		if ( ! self::secure_enough() ) {
			return new \WP_Error( 'leocore_https_required', 'Pairing needs a secure connection. Use the store address starting with https://.', array( 'status' => 403 ) );
		}

		// Failed attempts per address per hour. Behind a proxy every visitor may share one address; the
		// code's own limits are what protect it, this only slows down a flood.
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$ip_key = 'leocore_connector_pair_ip_' . md5( $ip );
		$tries  = (int) get_transient( $ip_key );
		if ( $tries >= 20 ) {
			return new \WP_Error( 'leocore_rate_limited', 'Too many pairing attempts. Try again later.', array( 'status' => 429 ) );
		}

		$p           = $r->get_json_params();
		$code        = self::normalise( isset( $p['code'] ) && is_scalar( $p['code'] ) ? $p['code'] : '' );
		$dev_pk      = isset( $p['dev_pk'] ) && is_scalar( $p['dev_pk'] ) ? (string) $p['dev_pk'] : '';
		$device_name = isset( $p['device_name'] ) && is_scalar( $p['device_name'] ) ? sanitize_text_field( (string) $p['device_name'] ) : '';
		$app_version = isset( $p['app_version'] ) && is_scalar( $p['app_version'] ) ? sanitize_text_field( (string) $p['app_version'] ) : '';
		$kind        = isset( $p['client_kind'] ) && in_array( $p['client_kind'], array( 'sync', 'erp' ), true ) ? $p['client_kind'] : 'sync';

		$pk_bin = Util::b64url_decode( $dev_pk );
		if ( ! is_string( $pk_bin ) || strlen( $pk_bin ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ) {
			return new \WP_Error( 'leocore_bad_key', 'Invalid device key.', array( 'status' => 400 ) );
		}

		// One answer for every failure (no code, expired, used up, wrong), so nothing can be learnt from it.
		$o      = get_option( self::OPTION );
		$failed = new \WP_Error( 'leocore_bad_code', 'This pairing code is not valid. Create a new code in WooCommerce → LeoCore Connector and try again.', array( 'status' => 403 ) );
		if ( ! is_array( $o ) || $o['expires'] < time() || self::attempts( $o ) >= self::MAX_ATTEMPTS ) {
			set_transient( $ip_key, $tries + 1, HOUR_IN_SECONDS );
			return $failed;
		}
		// This address's share of the code, counted (and charged) before the code's own count, so one
		// sender can never use up the attempts meant for the shop's own PC.
		$code_ip_key = 'leocore_connector_pair_ipc_' . md5( $ip . '|' . $o['hash'] );
		$code_tries  = (int) get_transient( $code_ip_key );
		if ( $code_tries >= self::MAX_PER_IP ) {
			set_transient( $ip_key, $tries + 1, HOUR_IN_SECONDS );
			return $failed;
		}
		set_transient( $code_ip_key, $code_tries + 1, self::TTL );
		if ( ! self::take_attempt() || strlen( $code ) !== 8 || ! hash_equals( $o['hash'], hash_hmac( 'sha256', $code, wp_salt( 'nonce' ) ) ) ) {
			set_transient( $ip_key, $tries + 1, HOUR_IN_SECONDS );
			return $failed;
		}

		// One use only: of two requests with the right code at the same moment, only the one that removes
		// the code pairs.
		$won = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ) );
		wp_cache_delete( self::OPTION, 'options' );
		self::cancel_code();
		if ( 1 !== (int) $won ) {
			return $failed;
		}

		$client_id = 'c_' . bin2hex( random_bytes( 8 ) );
		$wpdb->insert(
			Install::table( 'clients' ),
			array(
				'client_id'   => $client_id,
				'client_kind' => $kind,
				'device_name' => substr( '' !== $device_name ? $device_name : 'Unnamed device', 0, 190 ),
				'dev_pk'      => $dev_pk,
				'app_version' => substr( $app_version, 0, 40 ),
				'created_by'  => (int) $o['created_by'],
				'created_at'  => Util::now(),
			)
		);

		return rest_ensure_response(
			array(
				'client_id'      => $client_id,
				'site_id'        => Keys::site_id(),
				'site_pk'        => Keys::public_key_b64(),
				'site_name'      => get_bloginfo( 'name' ),
				'site_url'       => home_url(),
				'plugin_version' => LEOCORE_CONNECTOR_VERSION,
				'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			)
		);
	}

	/** REST: DELETE /pairing/self */
	public static function rest_unpair( \WP_REST_Request $r ) {
		$client = Auth::client();
		self::revoke( $client['client_id'] );
		return rest_ensure_response( array( 'revoked' => true ) );
	}

	public static function revoke( $client_id ) {
		global $wpdb;
		$wpdb->update( Install::table( 'clients' ), array( 'revoked_at' => Util::now() ), array( 'client_id' => $client_id ) );
	}

	/** A deleted WordPress user's devices are revoked with them. */
	public static function revoke_user( $user_id ) {
		global $wpdb;
		if ( (int) $user_id < 1 ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE created_by = %d AND revoked_at IS NULL', Install::table( 'clients' ), Util::now(), (int) $user_id ) );
	}

	public static function clients() {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE revoked_at IS NULL ORDER BY created_at DESC', Install::table( 'clients' ) ), ARRAY_A );
	}
}
