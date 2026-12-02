<?php
/**
 * Small helpers.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

class Util {

	public static function b64url_encode( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}

	/** @return string|false */
	public static function b64url_decode( $s ) {
		if ( ! is_string( $s ) || '' === $s || preg_match( '/[^A-Za-z0-9\-_]/', $s ) ) {
			return false;
		}
		$pad = strlen( $s ) % 4;
		if ( $pad ) {
			$s .= str_repeat( '=', 4 - $pad );
		}
		return base64_decode( strtr( $s, '-_', '+/' ), true );
	}

	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	public static function iso( $mysql_gmt ) {
		if ( empty( $mysql_gmt ) ) {
			return null;
		}
		return gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $mysql_gmt . ' UTC' ) );
	}

	/**
	 * Canonical query string: keys sorted, RFC 3986 encoding, rest_route removed.
	 * The app builds exactly the same string.
	 */
	public static function canonical_query( array $params ) {
		unset( $params['rest_route'] );
		ksort( $params, SORT_STRING );
		$pairs = array();
		foreach ( $params as $k => $v ) {
			if ( is_array( $v ) ) {
				$v = implode( ',', $v );
			}
			$pairs[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
		}
		return implode( '&', $pairs );
	}

	/** Store price precision. */
	public static function dp() {
		return (int) wc_get_price_decimals();
	}

	/** Normalise a price for comparison and storage: '' stays '', numbers get store decimals. */
	public static function price( $v ) {
		if ( null === $v || '' === $v ) {
			return '';
		}
		return wc_format_decimal( $v, self::dp(), false );
	}

	/** A price exactly as stored (no rounding), for before-values that undo writes back as they were. */
	public static function raw_price( $v ) {
		if ( null === $v || '' === $v ) {
			return '';
		}
		return wc_format_decimal( $v, false, false );
	}

	/** Plain text for names (products, options, categories, attributes): no tags, one line, trimmed. */
	public static function clean_text( $v ) {
		$v = wp_strip_all_tags( wp_pre_kses_less_than( (string) $v ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', $v ) );
	}

	/** True when a query parameter holds a list (rejected: the canonical string would be ambiguous). */
	public static function has_array_param( array $params ) {
		foreach ( $params as $v ) {
			if ( is_array( $v ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A short reference for an unexpected error. Details go to the PHP error log only when WP_DEBUG is on;
	 * devices get the reference, never file paths or internal messages.
	 */
	public static function error_ref( $context, $detail ) {
		$ref = substr( bin2hex( random_bytes( 4 ) ), 0, 8 );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'LeoCore Connector [' . $ref . '] ' . $context . ': ' . $detail ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		return $ref;
	}

	public static function json( $v ) {
		return wp_json_encode( $v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	public static function decode( $s ) {
		if ( null === $s || '' === $s ) {
			return null;
		}
		return json_decode( $s, true );
	}
}
