<?php
/**
 * Site identity and Ed25519 keys.
 *
 * The site key pair signs every response so the app can tell it is talking to
 * the store it paired with. The secret key is stored encrypted with a key
 * derived from this site's WordPress salts; if the salts change, a new key pair
 * is generated and paired devices must pair again.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

class Keys {

	const OPTION_KEYS    = 'leocore_connector_keys';
	const OPTION_SITE_ID = 'leocore_connector_site_id';

	/** @var array|null */
	private static $cache = null;

	public static function ensure() {
		if ( ! get_option( self::OPTION_SITE_ID ) ) {
			update_option( self::OPTION_SITE_ID, wp_generate_uuid4(), false );
		}
		if ( null === self::load() ) {
			self::generate();
		}
	}

	public static function site_id() {
		return (string) get_option( self::OPTION_SITE_ID );
	}

	public static function public_key_b64() {
		$k = self::load();
		return $k ? Util::b64url_encode( $k['pk'] ) : '';
	}

	/** Sign arbitrary bytes with the site secret key; returns base64url. */
	public static function sign( $message ) {
		$k = self::load();
		if ( ! $k ) {
			self::generate();
			$k = self::load();
		}
		return Util::b64url_encode( sodium_crypto_sign_detached( $message, $k['sk'] ) );
	}

	/** Verify a device signature (base64url sig, base64url public key). */
	public static function verify( $message, $sig_b64, $pk_b64 ) {
		$sig = Util::b64url_decode( $sig_b64 );
		$pk  = Util::b64url_decode( $pk_b64 );
		if ( ! is_string( $sig ) || ! is_string( $pk ) ) {
			return false;
		}
		if ( strlen( $sig ) !== SODIUM_CRYPTO_SIGN_BYTES || strlen( $pk ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ) {
			return false;
		}
		try {
			return sodium_crypto_sign_verify_detached( $sig, $message, $pk );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function wrap_key() {
		$material = 'leocore-connector-v1|' . ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . '|' . ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' ) . '|' . wp_salt( 'auth' );
		return hash( 'sha256', $material, true );
	}

	private static function generate() {
		$pair  = sodium_crypto_sign_keypair();
		$sk    = sodium_crypto_sign_secretkey( $pair );
		$pk    = sodium_crypto_sign_publickey( $pair );
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $sk, $nonce, self::wrap_key() );
		update_option(
			self::OPTION_KEYS,
			array(
				'v'       => 1,
				'pk'      => base64_encode( $pk ),
				'nonce'   => base64_encode( $nonce ),
				'box'     => base64_encode( $box ),
				'created' => gmdate( 'c' ),
			),
			false
		);
		self::$cache = array(
			'pk' => $pk,
			'sk' => $sk,
		);
	}

	private static function load() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$o = get_option( self::OPTION_KEYS );
		if ( ! is_array( $o ) || empty( $o['box'] ) ) {
			return null;
		}
		$sk = sodium_crypto_secretbox_open( base64_decode( $o['box'] ), base64_decode( $o['nonce'] ), self::wrap_key() );
		if ( false === $sk ) {
			// Salts changed: the old key cannot be recovered. Caller regenerates.
			return null;
		}
		self::$cache = array(
			'pk' => base64_decode( $o['pk'] ),
			'sk' => $sk,
		);
		return self::$cache;
	}
}
