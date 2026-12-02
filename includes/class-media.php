<?php
/**
 * Product images sent by the app over the signed connection.
 *
 * The app resizes each picture on the PC, then asks which ones the store already has (by SHA-256) and
 * uploads only the missing ones. Each upload becomes an ordinary Media Library image, remembered by its
 * SHA-256 so the same picture is never stored twice. Images are attached to products only through runs
 * (image_id / gallery_ids), so every attach is checked, logged and can be undone.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Media {

	const META      = '_leocore_sha256';
	const MIMES     = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
	);
	const MAX_BYTES = 3000000;
	/** Largest picture accepted, in pixels (width x height): bigger ones could exhaust memory when WordPress makes thumbnails. */
	const MAX_PIXELS = 40000000;

	/** GET /media?sha256=a,b,c → { found: { sha: attachment_id } } */
	public static function rest_find( \WP_REST_Request $r ) {
		$want  = array_slice( array_filter( array_map( 'strtolower', explode( ',', (string) $r->get_param( 'sha256' ) ) ), array( self::class, 'valid_sha' ) ), 0, 500 );
		$found = array();
		foreach ( $want as $sha ) {
			$id = self::by_sha( $sha );
			if ( $id ) {
				$found[ $sha ] = $id;
			}
		}
		return rest_ensure_response( array( 'found' => (object) $found ) );
	}

	/** POST /media {sha256, mime, filename, data (base64)} → { id, existing } */
	public static function rest_upload( \WP_REST_Request $r ) {
		$b    = $r->get_json_params();
		$sha  = isset( $b['sha256'] ) ? strtolower( (string) $b['sha256'] ) : '';
		$mime = isset( $b['mime'] ) ? (string) $b['mime'] : '';
		$name = isset( $b['filename'] ) ? sanitize_file_name( (string) $b['filename'] ) : '';
		if ( ! self::valid_sha( $sha ) || ! isset( self::MIMES[ $mime ] ) ) {
			return self::bad( 'sha256 and an image type (jpeg, png or webp) are needed.' );
		}
		$existing = self::by_sha( $sha );
		if ( $existing ) {
			return rest_ensure_response( array( 'id' => $existing, 'existing' => true ) );
		}
		$data = isset( $b['data'] ) ? base64_decode( (string) $b['data'], true ) : false;
		if ( false === $data || '' === $data || strlen( $data ) > self::MAX_BYTES ) {
			return self::bad( 'The image is missing or larger than 3 MB.' );
		}
		if ( hash( 'sha256', $data ) !== $sha ) {
			return self::bad( 'The image does not match its sha256.' );
		}
		$info = function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $data ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $info || ( isset( $info['mime'] ) && $info['mime'] !== $mime ) ) {
			return self::bad( 'The file is not a valid ' . $mime . ' image.' );
		}
		if ( (int) $info[0] < 1 || (int) $info[1] < 1 || (int) $info[0] * (int) $info[1] > self::MAX_PIXELS ) {
			return self::bad( 'The image is too large (at most 40 megapixels).' );
		}

		$base = '' !== $name ? pathinfo( $name, PATHINFO_FILENAME ) : 'leocore-' . substr( $sha, 0, 12 );
		$file = sanitize_file_name( $base . '.' . self::MIMES[ $mime ] );
		$up   = wp_upload_bits( $file, null, $data );
		if ( ! empty( $up['error'] ) ) {
			return self::failed( (string) $up['error'] );
		}
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime,
				'post_title'     => $base,
				'post_status'    => 'inherit',
			),
			$up['file'],
			0,
			true
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $up['file'] );
			return self::failed( $id->get_error_message() );
		}
		update_post_meta( $id, self::META, $sha );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $up['file'] ) );
		return rest_ensure_response( array( 'id' => (int) $id, 'existing' => false ) );
	}

	/** True while LeoCore applies a run item (not an undo): pictures it puts on a product get alt text. */
	public static $fill_alt = false;

	/**
	 * A product's main picture or gallery was just saved (added_post_meta / updated_post_meta). While LeoCore
	 * applies a change, each of those pictures without alt text gets the product's name as its alt text, for
	 * search engines and screen readers. Alt text someone already wrote is never changed.
	 */
	public static function on_image_meta( $meta_id, $object_id, $meta_key, $value ) {
		if ( ! self::$fill_alt || ( '_thumbnail_id' !== $meta_key && '_product_image_gallery' !== $meta_key ) ) {
			return;
		}
		if ( ! in_array( get_post_type( $object_id ), array( 'product', 'product_variation' ), true ) ) {
			return;
		}
		$name = trim( wp_strip_all_tags( html_entity_decode( (string) get_post_field( 'post_title', $object_id ) ) ) );
		if ( '' === $name ) {
			return;
		}
		$ids = is_array( $value ) ? $value : explode( ',', (string) $value );
		foreach ( array_filter( array_map( 'intval', $ids ) ) as $id ) {
			self::fill_alt( $id, $name );
		}
	}

	/** Gives a picture alt text when it has none. Returns whether it did. */
	public static function fill_alt( $id, $text ) {
		if ( ! self::is_image( $id ) || '' !== trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) ) {
			return false;
		}
		return (bool) update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( mb_substr( $text, 0, self::ALT_MAX ) ) );
	}

	/** Longest alt text kept: screen readers and search engines use about this much. */
	const ALT_MAX = 125;

	/** A product's own pictures: its main picture and gallery (variants' pictures are not included). */
	public static function product_pictures( \WC_Product $p ) {
		$ids = array_merge( array( (int) $p->get_image_id( 'edit' ) ), array_map( 'intval', (array) $p->get_gallery_image_ids( 'edit' ) ) );
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * fill_alt: each of the product's pictures without alt text gets the text the app sent (the product's
	 * name). Alt text that is there already stays. Undo (clear_alt) removes only what this wrote.
	 */
	public static function apply_fill_alt( array $row ) {
		$p = wc_get_product( (int) $row['product_id'] );
		if ( ! $p || 'trash' === $p->get_status() ) {
			return Applier::result( 'failed:not_found', 'Product no longer exists on the website.' );
		}
		$set  = (array) Util::decode( $row['set_json'] );
		$text = mb_substr( Util::clean_text( isset( $set['text'] ) ? $set['text'] : '' ), 0, self::ALT_MAX );
		if ( '' === $text ) {
			return Applier::result( 'failed:invalid', 'No alt text to give.' );
		}
		$filled = array();
		foreach ( self::product_pictures( $p ) as $id ) {
			if ( self::fill_alt( $id, $text ) ) {
				$filled[] = $id;
			}
		}
		if ( ! $filled ) {
			return Applier::result( 'skipped:unchanged', 'Every picture has alt text already.' );
		}
		return Applier::result(
			'applied',
			'',
			array( 'image_alt' => '', '_pictures' => $filled ),
			array( 'image_alt' => $text, '_pictures' => $filled )
		);
	}

	/** Undo of fill_alt: the alt text it wrote is removed, from pictures that still have exactly that text. */
	public static function apply_clear_alt( array $row ) {
		$set    = (array) Util::decode( $row['set_json'] );
		$expect = (array) Util::decode( $row['expect_json'] );
		$text   = isset( $expect['image_alt'] ) ? (string) $expect['image_alt'] : '';
		$ids    = isset( $set['_pictures'] ) ? array_filter( array_map( 'intval', (array) $set['_pictures'] ) ) : array();
		$clear  = array();
		$kept   = 0;
		foreach ( $ids as $id ) {
			$now = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
			if ( '' === trim( $now ) ) {
				continue;
			}
			if ( '' !== $text && $now === $text ) {
				delete_post_meta( $id, '_wp_attachment_image_alt' );
				$clear[] = $id;
			} else {
				++$kept;
			}
		}
		if ( ! $clear ) {
			return $kept
				? Applier::result( 'skipped:conflict', 'The alt text was changed on the website since; left as it is.' )
				: Applier::result( 'skipped:unchanged', '' );
		}
		return Applier::result(
			$kept ? 'applied_with_warning' : 'applied',
			$kept ? $kept . ' picture(s) had other alt text by then and kept it.' : '',
			array( 'image_alt' => $text, '_pictures' => $clear ),
			array( 'image_alt' => '', '_pictures' => $clear )
		);
	}

	/** An image attachment that can be put on a product. */
	public static function is_image( $id ) {
		$id = (int) $id;
		return $id > 0 && 'attachment' === get_post_type( $id ) && wp_attachment_is_image( $id );
	}

	private static function by_sha( $sha ) {
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT pm.post_id FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type = 'attachment' LIMIT 1", $wpdb->postmeta, $wpdb->posts, self::META, $sha ) );
		return $id ? $id : 0;
	}

	public static function valid_sha( $s ) {
		return is_string( $s ) && (bool) preg_match( '/^[a-f0-9]{64}$/', $s );
	}

	/** The store could not save an upload. The reason (it may name folders on the server) is only logged. */
	private static function failed( $detail ) {
		$ref = Util::error_ref( 'media upload', $detail );
		return new \WP_Error( 'leocore_upload_failed', 'The store could not save the image (reference ' . $ref . '). Check the uploads folder permissions and free disk space.', array( 'status' => 500 ) );
	}

	private static function bad( $msg ) {
		return new \WP_Error( 'leocore_bad_image', $msg, array( 'status' => 400 ) );
	}
}
