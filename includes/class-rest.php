<?php
/**
 * REST routes under /wp-json/leocore/v1 and signed responses.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

class Rest {

	const NS = 'leocore/v1';

	public static function register() {
		$signed = array( Auth::class, 'check' );

		register_rest_route(
			self::NS,
			'/pair',
			array(
				'methods'             => 'POST',
				'callback'            => array( Pairing::class, 'rest_pair' ),
				'permission_callback' => '__return_true', // Protected by the one-time code.
			)
		);
		register_rest_route( self::NS, '/pairing/self', array( 'methods' => 'DELETE', 'callback' => array( Pairing::class, 'rest_unpair' ), 'permission_callback' => $signed ) );
		register_rest_route( self::NS, '/handshake', array( 'methods' => 'GET', 'callback' => array( Catalogue::class, 'rest_handshake' ), 'permission_callback' => $signed ) );
		register_rest_route( self::NS, '/catalogue', array( 'methods' => 'GET', 'callback' => array( Catalogue::class, 'rest_catalogue' ), 'permission_callback' => $signed ) );
		register_rest_route( self::NS, '/categories', array( 'methods' => 'GET', 'callback' => array( Catalogue::class, 'rest_categories' ), 'permission_callback' => $signed ) );
		register_rest_route( self::NS, '/attributes', array( 'methods' => 'GET', 'callback' => array( Catalogue::class, 'rest_attributes' ), 'permission_callback' => $signed ) );
		register_rest_route( self::NS, '/seo', array( 'methods' => 'GET', 'callback' => array( Seo::class, 'rest_check' ), 'permission_callback' => $signed ) );
		register_rest_route( self::NS, '/brands', array( 'methods' => 'GET', 'callback' => array( Catalogue::class, 'rest_brands' ), 'permission_callback' => $signed ) );
		register_rest_route(
			self::NS,
			'/media',
			array(
				array( 'methods' => 'GET', 'callback' => array( Media::class, 'rest_find' ), 'permission_callback' => $signed ),
				array( 'methods' => 'POST', 'callback' => array( Media::class, 'rest_upload' ), 'permission_callback' => $signed ),
			)
		);
		register_rest_route( self::NS, '/links', array( 'methods' => 'GET', 'callback' => array( Links::class, 'rest_list' ), 'permission_callback' => $signed ) );
		register_rest_route( self::NS, '/orders', array( 'methods' => 'GET', 'callback' => array( Orders::class, 'rest_list' ), 'permission_callback' => $signed ) );

		register_rest_route(
			self::NS,
			'/runs',
			array(
				array( 'methods' => 'GET', 'callback' => array( Runs::class, 'rest_list' ), 'permission_callback' => $signed ),
				array( 'methods' => 'POST', 'callback' => array( Runs::class, 'rest_receive' ), 'permission_callback' => $signed ),
			)
		);
		$run = '/runs/(?P<run_id>[A-Za-z0-9_\-\.]{10,64})';
		register_rest_route( self::NS, $run, array( 'methods' => 'GET', 'callback' => array( Runs::class, 'rest_get_run' ), 'permission_callback' => $signed ) );
		register_rest_route( self::NS, $run . '/commit', array( 'methods' => 'POST', 'callback' => array( Runs::class, 'rest_commit' ), 'permission_callback' => $signed ) );
		register_rest_route( self::NS, $run . '/undo', array( 'methods' => 'POST', 'callback' => array( Runs::class, 'rest_undo' ), 'permission_callback' => $signed ) );

		register_rest_route( self::NS, '/settings', array( 'methods' => 'GET', 'callback' => array( Settings_Store::class, 'rest_list' ), 'permission_callback' => $signed ) );
		register_rest_route(
			self::NS,
			'/settings/(?P<key>[a-z0-9_\-/]{1,190})',
			array(
				array( 'methods' => 'GET', 'callback' => array( Settings_Store::class, 'rest_get' ), 'permission_callback' => $signed ),
				array( 'methods' => 'PUT', 'callback' => array( Settings_Store::class, 'rest_put' ), 'permission_callback' => $signed ),
			)
		);
	}

	/**
	 * Serve our own responses so the exact bytes sent are the bytes signed.
	 * Signature: Ed25519(site_sk, "LCS1R\n" + request_nonce + "\n" + hex(sha256(body))).
	 */
	public static function serve( $served, $result, $request, $server ) {
		if ( $served || ! ( $request instanceof \WP_REST_Request ) ) {
			return $served;
		}
		if ( 0 !== strpos( $request->get_route(), '/' . self::NS . '/' ) ) {
			return $served;
		}
		$data  = $server->response_to_data( $result, false );
		$body  = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$nonce = '';
		if ( '/' . self::NS . '/pair' === $request->get_route() ) {
			// Only a successful pairing is signed: the app cannot check a pairing error (it has no store key yet).
			$nonce = ( ! is_wp_error( $result ) && ! ( $result instanceof \WP_REST_Response && $result->is_error() ) ) ? 'pair' : '';
		} elseif ( null !== Auth::client() || Auth::is_known_client( (string) $request->get_header( 'x_leocore_client' ) ) ) {
			// Signed for paired devices only (also when their request was refused: the app corrects its clock
			// from a signed clock_skew answer and shows the store's own reason, e.g. "this device was removed").
			// A stranger's request is never signed, so the site key never signs for a nonce it chose.
			$nonce = (string) $request->get_header( 'x_leocore_nonce' );
		}
		if ( '' !== $nonce ) {
			header( 'X-LeoCore-Signature: ' . Keys::sign( "LCS1R\n" . $nonce . "\n" . hash( 'sha256', $body ) ) );
		}
		header( 'Cache-Control: no-store' );
		// Compress larger answers when the app accepts it (the signature is over the uncompressed body).
		$accept = isset( $_SERVER['HTTP_ACCEPT_ENCODING'] ) ? (string) $_SERVER['HTTP_ACCEPT_ENCODING'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( strlen( $body ) > 1024 && false !== stripos( $accept, 'gzip' ) && function_exists( 'gzencode' ) && ! headers_sent() && ! ini_get( 'zlib.output_compression' ) ) {
			$gz = gzencode( $body, 6 );
			if ( false !== $gz ) {
				header( 'Content-Encoding: gzip' );
				header( 'Vary: Accept-Encoding' );
				echo $gz; // phpcs:ignore WordPress.Security.EscapeOutput -- gzip of the JSON body.
				return true;
			}
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON body.
		return true;
	}
}
