<?php
/**
 * Runs: receive (in parts), commit, apply in background batches, report, undo.
 *
 * Safety properties:
 *  - Re-sending a run or a part is harmless (idempotent on run_id + part).
 *  - Each item states what the app saw ("expect"); if the live product differs,
 *    the item is skipped as a conflict instead of overwriting a manual edit.
 *  - Before-values of every changed field are stored; undo is a new run that
 *    restores them only where the live value still equals the run's after-value.
 *  - Items are claimed atomically, so two workers can never apply the same item.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Runs {

	const MAX_ITEMS_PER_PART = 1000;
	const MAX_PARTS          = 200;
	const BATCH              = 50;
	const HOOK               = 'leocore_connector_process_run';
	const GROUP              = 'leocore-connector';
	const OPS                = array( 'update', 'link', 'unlink', 'create_product', 'create_variable', 'merge_option', 'delete_option', 'create_category', 'create_attribute', 'create_option', 'create_brand', 'add_variations', 'fill_alt' );
	/** Fields each variation of a create_variable item may set. */
	const VARIATION_FIELDS   = array( 'code', 'value', 'sku', 'regular_price', 'manage_stock', 'stock_quantity', 'barcode', 'image_id' );
	/** Fields a create_product item may set. The product is always created as a draft. */
	const CREATE_FIELDS      = array( 'name', 'sku', 'regular_price', 'manage_stock', 'stock_quantity', 'barcode', 'category_ids', 'brand_ids', 'status', 'image_id', 'gallery_ids' );
	/** A new product is created as a draft (hidden) unless the app asks for it to go live. */
	const CREATE_STATUSES    = array( 'draft', 'publish' );
	const DONE               = array( 'completed', 'completed_with_errors', 'failed' );

	/** Apply order: status and stock flags before quantities, regular before sale price. */
	const FIELD_ORDER = array( 'name', 'category_ids', 'brand_ids', 'status', 'manage_stock', 'stock_quantity', 'backorders', 'low_stock_amount', 'stock_status', 'regular_price', 'sale_from', 'sale_to', 'sale_price', 'barcode', 'image_id', 'gallery_ids', 'seo_title', 'seo_description', 'focus_keyword' );

	/** Items waiting to be applied, over all unfinished runs, above which a new run is refused. */
	const MAX_PENDING = 20000;

	// ------------------------------------------------------------------ receive

	/** REST: POST /runs */
	public static function rest_receive( \WP_REST_Request $r ) {
		global $wpdb;
		$b = $r->get_json_params();
		if ( ! is_array( $b ) ) {
			return self::bad( 'Body must be JSON.' );
		}

		$run_id = isset( $b['run_id'] ) ? (string) $b['run_id'] : '';
		if ( ! self::valid_run_id( $run_id ) ) {
			return self::bad( 'run_id must be 10–56 characters: letters, digits, - or _.' );
		}
		$parts = isset( $b['parts'] ) ? (int) $b['parts'] : 1;
		$part  = isset( $b['part'] ) ? (int) $b['part'] : 1;
		if ( $parts < 1 || $parts > self::MAX_PARTS || $part < 1 || $part > $parts ) {
			return self::bad( 'Invalid part / parts.' );
		}
		$items_hash = isset( $b['items_hash'] ) ? (string) $b['items_hash'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9+\/=_\-]{16,128}$/', $items_hash ) ) {
			return self::bad( 'items_hash is required.' );
		}
		$source_id = isset( $b['source_id'] ) ? (string) $b['source_id'] : '';
		if ( '' !== $source_id && ! Links::valid_source( $source_id ) ) {
			return self::bad( 'Invalid source_id.' );
		}
		$items = isset( $b['items'] ) && is_array( $b['items'] ) ? $b['items'] : array();
		if ( count( $items ) > self::MAX_ITEMS_PER_PART ) {
			return self::bad( 'Too many items in one part (max ' . self::MAX_ITEMS_PER_PART . ').' );
		}

		$clean = array();
		$seen  = array();
		foreach ( $items as $i => $it ) {
			$v = self::validate_item( $it, $source_id );
			if ( is_string( $v ) ) {
				return self::bad( 'Item ' . $i . ': ' . $v );
			}
			if ( isset( $seen[ $v['op_id'] ] ) ) {
				return self::bad( 'Duplicate op_id ' . $v['op_id'] . '.' );
			}
			$seen[ $v['op_id'] ] = true;
			$clean[]             = $v;
		}

		$t_runs  = Install::table( 'runs' );
		$t_parts = Install::table( 'run_parts' );
		$client  = Auth::client();

		$run = self::get_run( $run_id );
		if ( $run ) {
			if ( ! hash_equals( $run['items_hash'], $items_hash ) || (int) $run['parts'] !== $parts ) {
				return new \WP_Error( 'leocore_run_conflict', 'A different run with this run_id already exists.', array( 'status' => 409 ) );
			}
			if ( $run['client_id'] !== $client['client_id'] ) {
				return self::other_device();
			}
		} else {
			if ( self::pending_items() + count( $clean ) > self::MAX_PENDING ) {
				return new \WP_Error( 'leocore_too_many_pending', 'Too many changes are still waiting on the store. Let the open runs finish first.', array( 'status' => 429 ) );
			}
			$wpdb->insert(
				$t_runs,
				array(
					'run_id'      => $run_id,
					'client_id'   => $client['client_id'],
					'profile_id'  => substr( sanitize_text_field( isset( $b['profile_id'] ) ? (string) $b['profile_id'] : '' ), 0, 100 ),
					'source_id'   => $source_id,
					'type'        => 'sync',
					'source_file' => Util::json( isset( $b['source_file'] ) && is_array( $b['source_file'] ) ? self::clean_source_file( $b['source_file'] ) : null ),
					'items_hash'  => $items_hash,
					'parts'       => $parts,
					'status'      => 'received',
					'created_at'  => Util::now(),
				)
			);
		}

		$dup = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %s AND part = %d', Install::table( 'run_parts' ), $run_id, $part ) );
		if ( ! $dup ) {
			if ( $run && ! in_array( $run['status'], array( 'received' ), true ) ) {
				return new \WP_Error( 'leocore_run_closed', 'This run is already complete and cannot take more parts.', array( 'status' => 409 ) );
			}
			self::insert_items( $run_id, $clean );
			$wpdb->insert(
				$t_parts,
				array(
					'run_id'      => $run_id,
					'part'        => $part,
					'item_count'  => count( $clean ),
					'received_at' => Util::now(),
				)
			);
			$received = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %s', Install::table( 'run_parts' ), $run_id ) );
			$wpdb->update(
				$t_runs,
				array(
					'parts_received' => $received,
					'status'         => $received >= $parts ? 'ready' : 'received',
				),
				array( 'run_id' => $run_id )
			);
		}

		$run = self::get_run( $run_id );
		return rest_ensure_response(
			array(
				'run_id'         => $run_id,
				'status'         => $run['status'],
				'parts'          => (int) $run['parts'],
				'parts_received' => (int) $run['parts_received'],
				'duplicate'      => (bool) $dup,
			)
		);
	}

	/** Items waiting in runs that are being applied, or were sent in the last day and not committed yet. */
	private static function pending_items() {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i r JOIN %i i ON i.run_id = r.run_id AND i.status = 'pending' WHERE r.status IN ('queued','applying') OR ( r.status IN ('received','ready') AND r.created_at >= %s )",
				Install::table( 'runs' ),
				Install::table( 'run_items' ),
				gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
			)
		);
	}

	private static function other_device() {
		return new \WP_Error( 'leocore_run_other_device', 'This run was sent by another device; only that device can add to it or apply it.', array( 'status' => 403 ) );
	}

	private static function clean_source_file( array $f ) {
		return array(
			'name'     => isset( $f['name'] ) ? substr( sanitize_file_name( (string) $f['name'] ), 0, 190 ) : '',
			'modified' => isset( $f['modified'] ) ? substr( sanitize_text_field( (string) $f['modified'] ), 0, 40 ) : '',
			'sha256'   => isset( $f['sha256'] ) && preg_match( '/^[a-f0-9]{64}$/', (string) $f['sha256'] ) ? (string) $f['sha256'] : '',
			'rows'     => isset( $f['rows'] ) ? (int) $f['rows'] : 0,
		);
	}

	public static function valid_run_id( $id ) {
		return is_string( $id ) && preg_match( '/^[A-Za-z0-9_\-]{10,56}$/', $id );
	}

	/**
	 * @return array|string normalised item or an error message
	 */
	private static function validate_item( $it, $source_id ) {
		if ( ! is_array( $it ) ) {
			return 'not an object';
		}
		$op = isset( $it['op'] ) ? (string) $it['op'] : '';
		if ( ! in_array( $op, self::OPS, true ) ) {
			return 'unsupported op "' . $op . '"';
		}
		$op_id = isset( $it['op_id'] ) ? $it['op_id'] : null;
		if ( ! is_int( $op_id ) || $op_id < 1 ) {
			return 'op_id must be a positive integer';
		}
		if ( 'create_product' === $op ) {
			return self::validate_create( $it, $op_id, $source_id );
		}
		if ( 'create_variable' === $op ) {
			return self::validate_variable( $it, $op_id, $source_id );
		}
		if ( 'add_variations' === $op ) {
			return self::validate_add_variations( $it, $op_id, $source_id );
		}
		if ( in_array( $op, array( 'merge_option', 'delete_option' ), true ) ) {
			return self::validate_merge( $it, $op_id, $op );
		}
		if ( in_array( $op, array( 'create_category', 'create_attribute', 'create_option', 'create_brand' ), true ) ) {
			return self::validate_store_term( $it, $op_id, $op );
		}
		$pid = isset( $it['product_id'] ) ? $it['product_id'] : null;
		if ( ! is_int( $pid ) || $pid < 1 ) {
			return 'product_id must be a positive integer';
		}
		if ( 'fill_alt' === $op ) {
			$text = isset( $it['set']['text'] ) && is_string( $it['set']['text'] ) ? mb_substr( Util::clean_text( $it['set']['text'] ), 0, Media::ALT_MAX ) : '';
			if ( '' === $text ) {
				return 'fill_alt needs set.text';
			}
			return array(
				'op_id'      => $op_id,
				'op'         => $op,
				'product_id' => $pid,
				'expect'     => array(),
				'set'        => array( 'text' => $text ),
				'link'       => null,
			);
		}

		$expect = isset( $it['expect'] ) ? $it['expect'] : array();
		$set    = isset( $it['set'] ) ? $it['set'] : array();
		if ( ! is_array( $expect ) || ! is_array( $set ) ) {
			return 'expect and set must be objects';
		}
		$readable = array_merge( Fields::WRITABLE, array( '_link' ) );
		$ok_value = function ( $k, $v ) {
			return in_array( $k, Fields::LISTS, true ) ? is_array( $v ) : ( is_scalar( $v ) || null === $v );
		};
		foreach ( $expect as $k => $v ) {
			if ( ! in_array( $k, $readable, true ) || ! $ok_value( $k, $v ) ) {
				return 'expect.' . $k . ' is not allowed';
			}
		}
		foreach ( $set as $k => $v ) {
			if ( ! in_array( $k, Fields::WRITABLE, true ) || ! $ok_value( $k, $v ) ) {
				return 'set.' . $k . ' is not allowed';
			}
		}
		foreach ( array_merge( array( 'name' ), Seo::FIELDS ) as $k ) {
			if ( isset( $set[ $k ] ) && is_string( $set[ $k ] ) ) {
				$set[ $k ] = Util::clean_text( $set[ $k ] );
			}
		}

		$link = null;
		if ( isset( $it['link'] ) ) {
			if ( ! is_array( $it['link'] ) ) {
				return 'link must be an object';
			}
			$ls = isset( $it['link']['source_id'] ) ? (string) $it['link']['source_id'] : $source_id;
			if ( ! Links::valid_source( $ls ) ) {
				return 'link.source_id is invalid';
			}
			$code = array_key_exists( 'code', $it['link'] ) ? $it['link']['code'] : null;
			if ( null !== $code && ( ! is_scalar( $code ) || '' === trim( (string) $code ) || strlen( (string) $code ) > 190 ) ) {
				return 'link.code is invalid';
			}
			$link = array(
				'source_id' => $ls,
				'code'      => null === $code ? null : trim( (string) $code ),
			);
		}

		if ( 'update' === $op && ! $set && ! $link ) {
			return 'update has nothing to set';
		}
		if ( 'link' === $op && ( ! $link || null === $link['code'] ) ) {
			return 'link needs link.code';
		}
		if ( 'unlink' === $op ) {
			if ( ! $link ) {
				return 'unlink needs link.source_id';
			}
			$link['code'] = null;
		}
		if ( in_array( $op, array( 'link', 'unlink' ), true ) ) {
			$set = array();
		}

		return array(
			'op_id'      => $op_id,
			'op'         => $op,
			'product_id' => $pid,
			'expect'     => $expect,
			'set'        => $set,
			'link'       => $link,
		);
	}

	/** create_product: a new draft with a limited set of fields, always linked to its source code. */
	private static function validate_create( array $it, $op_id, $source_id ) {
		if ( ! empty( $it['product_id'] ) || ! empty( $it['expect'] ) ) {
			return 'create_product takes no product_id or expect';
		}
		$set = isset( $it['set'] ) && is_array( $it['set'] ) ? $it['set'] : array();
		foreach ( $set as $k => $v ) {
			if ( ! in_array( $k, self::CREATE_FIELDS, true ) ) {
				return 'set.' . $k . ' is not allowed for create_product';
			}
			if ( 'image_id' === $k || 'gallery_ids' === $k ) {
				$bad = self::bad_images( $k, $v );
				if ( $bad ) {
					return $bad;
				}
			} elseif ( 'category_ids' === $k || 'brand_ids' === $k ) {
				$tax = 'category_ids' === $k ? 'product_cat' : Fields::brand_taxonomy();
				if ( '' === $tax || ! is_array( $v ) || count( $v ) > 20 ) {
					return 'set.' . $k . ' must be a list';
				}
				foreach ( $v as $cid ) {
					if ( ! is_int( $cid ) || $cid < 1 || ! term_exists( $cid, $tax ) ) {
						return 'set.' . $k . ' has an unknown term';
					}
				}
			} elseif ( ! is_scalar( $v ) && null !== $v ) {
				return 'set.' . $k . ' must be a single value';
			}
		}
		$name = isset( $set['name'] ) ? Util::clean_text( $set['name'] ) : '';
		if ( '' === $name || strlen( $name ) > 200 ) {
			return 'create_product needs a name (up to 200 characters)';
		}
		if ( isset( $set['status'] ) && ! in_array( $set['status'], self::CREATE_STATUSES, true ) ) {
			return 'set.status must be draft or publish';
		}
		$set['name'] = $name;
		if ( isset( $set['sku'] ) && strlen( (string) $set['sku'] ) > 100 ) {
			return 'set.sku is too long';
		}
		$link = isset( $it['link'] ) && is_array( $it['link'] ) ? $it['link'] : array();
		$ls   = isset( $link['source_id'] ) ? (string) $link['source_id'] : $source_id;
		$code = isset( $link['code'] ) && is_scalar( $link['code'] ) ? trim( (string) $link['code'] ) : '';
		if ( ! Links::valid_source( $ls ) || '' === $code || strlen( $code ) > 190 ) {
			return 'create_product needs link.code';
		}
		return array(
			'op_id'      => $op_id,
			'op'         => 'create_product',
			'product_id' => 0,
			'expect'     => array(),
			'set'        => $set,
			'link'       => array(
				'source_id' => $ls,
				'code'      => $code,
			),
		);
	}

	/**
	 * create_variable: one new draft product with one attribute (e.g. Size) and 2-50 variations,
	 * each variation linked to its own source code.
	 */
	private static function validate_variable( array $it, $op_id, $source_id ) {
		if ( ! empty( $it['product_id'] ) || ! empty( $it['expect'] ) ) {
			return 'create_variable takes no product_id or expect';
		}
		$set = isset( $it['set'] ) && is_array( $it['set'] ) ? $it['set'] : array();
		foreach ( array_keys( $set ) as $k ) {
			if ( ! in_array( $k, array( 'name', 'sku', 'category_ids', 'brand_ids', 'attribute', 'attribute_id', 'variations', 'status', 'image_id', 'gallery_ids' ), true ) ) {
				return 'set.' . $k . ' is not allowed for create_variable';
			}
		}
		foreach ( array( 'image_id', 'gallery_ids' ) as $ik ) {
			if ( array_key_exists( $ik, $set ) ) {
				$bad = self::bad_images( $ik, $set[ $ik ] );
				if ( $bad ) {
					return $bad;
				}
			}
		}
		$name = isset( $set['name'] ) && is_scalar( $set['name'] ) ? Util::clean_text( $set['name'] ) : '';
		if ( '' === $name || strlen( $name ) > 200 ) {
			return 'create_variable needs a name (up to 200 characters)';
		}
		$set['name'] = $name;
		if ( isset( $set['sku'] ) && ( ! is_scalar( $set['sku'] ) || strlen( (string) $set['sku'] ) > 100 ) ) {
			return 'set.sku is invalid';
		}
		$attr = isset( $set['attribute'] ) && is_scalar( $set['attribute'] ) ? Util::clean_text( $set['attribute'] ) : '';
		if ( '' === $attr || strlen( $attr ) > 50 ) {
			return 'create_variable needs an attribute name (up to 50 characters)';
		}
		$set['attribute'] = $attr;
		if ( isset( $set['status'] ) && ! in_array( $set['status'], self::CREATE_STATUSES, true ) ) {
			return 'set.status must be draft or publish';
		}
		// attribute_id: one of the store's global attributes (Products > Attributes); 0 or absent = only for this product.
		if ( isset( $set['attribute_id'] ) ) {
			if ( ! is_int( $set['attribute_id'] ) || $set['attribute_id'] < 0 || ( $set['attribute_id'] > 0 && ! wc_get_attribute( $set['attribute_id'] ) ) ) {
				return 'set.attribute_id is not an attribute of this store';
			}
		}
		foreach ( array( 'category_ids' => 'product_cat', 'brand_ids' => Fields::brand_taxonomy() ) as $lk => $ltax ) {
			if ( ! isset( $set[ $lk ] ) ) {
				continue;
			}
			if ( '' === $ltax || ! is_array( $set[ $lk ] ) || count( $set[ $lk ] ) > 20 ) {
				return 'set.' . $lk . ' must be a list';
			}
			foreach ( $set[ $lk ] as $cid ) {
				if ( ! is_int( $cid ) || $cid < 1 || ! term_exists( $cid, $ltax ) ) {
					return 'set.' . $lk . ' has an unknown term';
				}
			}
		}
		$vars = self::clean_variations( isset( $set['variations'] ) ? $set['variations'] : null, 2 );
		if ( is_string( $vars ) ) {
			return 'create_variable: ' . $vars;
		}
		$set['variations'] = $vars;
		$link = isset( $it['link'] ) && is_array( $it['link'] ) ? $it['link'] : array();
		$ls   = isset( $link['source_id'] ) ? (string) $link['source_id'] : $source_id;
		if ( ! Links::valid_source( $ls ) ) {
			return 'link.source_id is invalid';
		}
		return array(
			'op_id'      => $op_id,
			'op'         => 'create_variable',
			'product_id' => 0,
			'expect'     => array(),
			'set'        => $set,
			'link'       => array(
				'source_id' => $ls,
				'code'      => null,
			),
		);
	}

	/**
	 * Variations sent with create_variable / add_variations: each with its own code and value, none repeated.
	 *
	 * @return array|string the cleaned list or an error message
	 */
	private static function clean_variations( $vars, $min, array $taken = array() ) {
		$vars = is_array( $vars ) ? array_values( $vars ) : array();
		if ( count( $vars ) < $min || count( $vars ) > 50 ) {
			return 'needs ' . $min . ' to 50 variations';
		}
		$values = $taken;
		$codes  = array();
		foreach ( $vars as $i => $v ) {
			if ( ! is_array( $v ) ) {
				return 'variation ' . $i . ' is not an object';
			}
			foreach ( $v as $k => $x ) {
				if ( ! in_array( $k, self::VARIATION_FIELDS, true ) ) {
					return 'variation ' . $i . ': ' . $k . ' is not allowed';
				}
				if ( ! is_scalar( $x ) && null !== $x ) {
					return 'variation ' . $i . ': ' . $k . ' must be a single value';
				}
			}
			if ( isset( $v['image_id'] ) && self::bad_images( 'image_id', $v['image_id'] ) ) {
				return 'variation ' . $i . ': image_id is not an image of this store';
			}
			$code  = isset( $v['code'] ) ? trim( (string) $v['code'] ) : '';
			$value = isset( $v['value'] ) ? Util::clean_text( $v['value'] ) : '';
			if ( '' === $code || strlen( $code ) > 190 ) {
				return 'variation ' . $i . ' needs a code';
			}
			if ( '' === $value || strlen( $value ) > 100 ) {
				return 'variation ' . $i . ' needs a value (up to 100 characters)';
			}
			if ( isset( $values[ strtolower( $value ) ] ) || isset( $codes[ strtolower( $code ) ] ) ) {
				return 'variation ' . $i . ' repeats a value or code';
			}
			$values[ strtolower( $value ) ] = true;
			$codes[ strtolower( $code ) ]   = true;
			$vars[ $i ]['code']             = $code;
			$vars[ $i ]['value']            = $value;
		}
		return $vars;
	}

	/** image_id / gallery_ids: images of this store's Media Library. Returns an error message or ''. */
	private static function bad_images( $k, $v ) {
		$ids = 'image_id' === $k ? array( $v ) : $v;
		if ( ! is_array( $ids ) || count( $ids ) > 20 ) {
			return 'set.' . $k . ' must be a list of up to 20 images';
		}
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || ! Media::is_image( $id ) ) {
				return 'set.' . $k . ' is not an image of this store';
			}
		}
		return '';
	}

	/**
	 * add_variations: new variations (1-50) on an existing product with variants, each linked to its own
	 * code. With convert {value, attribute, attribute_id}, the product is a simple product that first
	 * becomes a product with variants: its own SKU, price, stock, barcode and link move to a first
	 * variation with that value.
	 */
	private static function validate_add_variations( array $it, $op_id, $source_id ) {
		$pid = isset( $it['product_id'] ) ? $it['product_id'] : null;
		if ( ! is_int( $pid ) || $pid < 1 ) {
			return 'add_variations needs a product_id';
		}
		$set = isset( $it['set'] ) && is_array( $it['set'] ) ? $it['set'] : array();
		foreach ( array_keys( $set ) as $k ) {
			if ( ! in_array( $k, array( 'variations', 'convert' ), true ) ) {
				return 'set.' . $k . ' is not allowed for add_variations';
			}
		}
		$taken   = array();
		$convert = null;
		if ( isset( $set['convert'] ) ) {
			$c = $set['convert'];
			if ( ! is_array( $c ) ) {
				return 'set.convert must be an object';
			}
			$value = isset( $c['value'] ) && is_scalar( $c['value'] ) ? Util::clean_text( $c['value'] ) : '';
			$attr  = isset( $c['attribute'] ) && is_scalar( $c['attribute'] ) ? Util::clean_text( $c['attribute'] ) : '';
			$aid   = isset( $c['attribute_id'] ) ? $c['attribute_id'] : 0;
			if ( '' === $value || strlen( $value ) > 100 || '' === $attr || strlen( $attr ) > 50 ) {
				return 'set.convert needs the product\'s own value and an attribute name';
			}
			if ( ! is_int( $aid ) || $aid < 0 || ( $aid > 0 && ! wc_get_attribute( $aid ) ) ) {
				return 'set.convert.attribute_id is not an attribute of this store';
			}
			$convert                   = array(
				'value'        => $value,
				'attribute'    => $attr,
				'attribute_id' => $aid,
			);
			$taken[ strtolower( $value ) ] = true;
		}
		$vars = self::clean_variations( isset( $set['variations'] ) ? $set['variations'] : null, 1, $taken );
		if ( is_string( $vars ) ) {
			return 'add_variations: ' . $vars;
		}
		$link = isset( $it['link'] ) && is_array( $it['link'] ) ? $it['link'] : array();
		$ls   = isset( $link['source_id'] ) ? (string) $link['source_id'] : $source_id;
		if ( ! Links::valid_source( $ls ) ) {
			return 'link.source_id is invalid';
		}
		$clean = array( 'variations' => $vars );
		if ( $convert ) {
			$clean['convert'] = $convert;
		}
		return array(
			'op_id'      => $op_id,
			'op'         => 'add_variations',
			'product_id' => $pid,
			'expect'     => array(),
			'set'        => $clean,
			'link'       => array(
				'source_id' => $ls,
				'code'      => null,
			),
		);
	}

	/**
	 * merge_option: on one product, replace options of a store attribute (e.g. "5 Litres") with another
	 * option of the same attribute ("5 Liters"), on the product and on its variations.
	 * delete_option: afterwards, remove options of that attribute that no product uses any more.
	 */
	private static function validate_merge( array $it, $op_id, $op ) {
		$set = isset( $it['set'] ) && is_array( $it['set'] ) ? $it['set'] : array();
		$aid = isset( $set['attribute_id'] ) ? $set['attribute_id'] : null;
		if ( ! is_int( $aid ) || $aid < 1 || ! wc_get_attribute( $aid ) ) {
			return $op . ' needs a store attribute_id';
		}
		$ids = function ( $v ) {
			if ( ! is_array( $v ) || ! $v || count( $v ) > 50 ) {
				return null;
			}
			foreach ( $v as $x ) {
				if ( ! is_int( $x ) || $x < 1 ) {
					return null;
				}
			}
			return array_values( array_unique( $v ) );
		};
		if ( 'merge_option' === $op ) {
			$pid  = isset( $it['product_id'] ) ? $it['product_id'] : null;
			$from = $ids( isset( $set['from'] ) ? $set['from'] : null );
			$to   = isset( $set['to'] ) ? $set['to'] : null;
			if ( ! is_int( $pid ) || $pid < 1 ) {
				return 'merge_option needs a product_id';
			}
			if ( null === $from || ! is_int( $to ) || $to < 1 || in_array( $to, $from, true ) ) {
				return 'merge_option needs from (a list of option ids) and a different to';
			}
			$clean = array(
				'attribute_id' => $aid,
				'from'         => $from,
				'to'           => $to,
			);
		} else {
			$pid   = 0;
			$terms = $ids( isset( $set['term_ids'] ) ? $set['term_ids'] : null );
			if ( null === $terms ) {
				return 'delete_option needs term_ids';
			}
			$clean = array(
				'attribute_id' => $aid,
				'term_ids'     => $terms,
			);
		}
		return array(
			'op_id'      => $op_id,
			'op'         => $op,
			'product_id' => $pid,
			'expect'     => array(),
			'set'        => $clean,
			'link'       => null,
		);
	}

	/**
	 * create_category (name, parent_id), create_attribute (name), create_option (attribute_id, name):
	 * new categories, attributes and attribute options on the store. Nothing is created twice.
	 */
	private static function validate_store_term( array $it, $op_id, $op ) {
		$set  = isset( $it['set'] ) && is_array( $it['set'] ) ? $it['set'] : array();
		$name = isset( $set['name'] ) && is_scalar( $set['name'] ) ? Util::clean_text( $set['name'] ) : '';
		$max  = 'create_attribute' === $op ? 50 : 200;
		if ( '' === $name || strlen( $name ) > $max ) {
			return $op . ' needs a name (up to ' . $max . ' characters)';
		}
		$clean = array( 'name' => $name );
		if ( 'create_brand' === $op && '' === Fields::brand_taxonomy() ) {
			return 'this store has no brands';
		}
		if ( 'create_category' === $op ) {
			$parent = isset( $set['parent_id'] ) ? $set['parent_id'] : 0;
			if ( ! is_int( $parent ) || $parent < 0 || ( $parent > 0 && ! term_exists( $parent, 'product_cat' ) ) ) {
				return 'set.parent_id is not a category of this store';
			}
			$clean['parent_id'] = $parent;
		}
		if ( 'create_option' === $op ) {
			$aid = isset( $set['attribute_id'] ) ? $set['attribute_id'] : null;
			if ( ! is_int( $aid ) || $aid < 1 || ! wc_get_attribute( $aid ) ) {
				return 'create_option needs a store attribute_id';
			}
			$clean['attribute_id'] = $aid;
		}
		return array(
			'op_id'      => $op_id,
			'op'         => $op,
			'product_id' => 0,
			'expect'     => array(),
			'set'        => $clean,
			'link'       => null,
		);
	}

	private static function insert_items( $run_id, array $items ) {
		global $wpdb;
		foreach ( array_chunk( $items, 200 ) as $chunk ) {
			$args = array( Install::table( 'run_items' ) );
			foreach ( $chunk as $it ) {
				array_push(
					$args,
					$run_id,
					$it['op_id'],
					$it['op'],
					$it['product_id'],
					null === $it['link'] ? '' : Util::json( $it['link'] ),
					Util::json( (object) $it['expect'] ),
					Util::json( (object) $it['set'] ),
					'pending',
					isset( $it['undo_op'] ) ? (int) $it['undo_op'] : 0
				);
			}
			// INSERT IGNORE: a re-sent part can never duplicate an op_id.
			$row_placeholders = implode( ',', array_fill( 0, count( $chunk ), '(%s,%d,%s,%d,%s,%s,%s,%s,%d)' ) );
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (run_id, op_id, op, product_id, link_json, expect_json, set_json, status, undo_op) VALUES $row_placeholders", ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $row_placeholders is one placeholder group per item.
		}
	}

	// ------------------------------------------------------------------ commit

	/** REST: POST /runs/{run_id}/commit */
	public static function rest_commit( \WP_REST_Request $r ) {
		$run = self::get_run( (string) $r['run_id'] );
		if ( ! $run ) {
			return self::not_found();
		}
		// Only the device that sent a run can start it (asking about a run that has started is harmless).
		$client = Auth::client();
		if ( $client && in_array( $run['status'], array( 'received', 'ready' ), true ) && $run['client_id'] !== $client['client_id'] ) {
			return self::other_device();
		}
		if ( 'received' === $run['status'] ) {
			return new \WP_Error( 'leocore_run_incomplete', 'Not all parts of this run have arrived yet.', array( 'status' => 409 ) );
		}
		if ( 'ready' === $run['status'] ) {
			// The check for another run and the commit happen under one lock, so two commits arriving at
			// the same moment can never both start.
			if ( ! self::lock() ) {
				return self::busy_response( '' );
			}
			try {
				$busy = self::busy_error( $run['run_id'] );
				if ( $busy ) {
					return $busy;
				}
				self::commit( $run['run_id'] );
			} finally {
				self::unlock();
			}
		}
		// Answer straight away: applying happens in status checks and background jobs.
		return rest_ensure_response( self::run_out( self::get_run( $run['run_id'] ) ) );
	}

	/** Minutes without progress after which an unfinished run no longer blocks new runs. */
	const STALE_MINUTES = 15;

	const LOCK = 'leocore_connector_run_lock';

	/**
	 * A short store-wide lock around "is another run busy?" and starting a run: one row in the options
	 * table, inserted atomically (INSERT IGNORE), taken over when older than a minute.
	 */
	private static function lock() {
		global $wpdb;
		$until = microtime( true ) + 3;
		do {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, self::LOCK, time() - 60 ) );
			$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, self::LOCK, (string) time() ) );
			if ( 1 === (int) $got ) {
				return true;
			}
			usleep( 150000 );
		} while ( microtime( true ) < $until );
		return false;
	}

	private static function unlock() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK ) );
	}

	private static function busy_response( $other ) {
		return new \WP_Error( 'leocore_run_busy', 'Another run is still being applied on this store. Wait for it to finish, then try again.', array( 'status' => 409, 'run_id' => $other ) );
	}

	/**
	 * One run at a time per store: another run that is still queued or applying (and not stale)
	 * blocks new commits and undos, so two runs never write the same products at once. A stale run
	 * (no progress for STALE_MINUTES) is stopped here: its remaining items are marked as interrupted and
	 * it finishes "with errors", so it can never be picked up again while the new run applies.
	 * Call while holding lock().
	 *
	 * @return \WP_Error|null
	 */
	public static function busy_error( $except_run_id ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - self::STALE_MINUTES * MINUTE_IN_SECONDS );
		$other = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT run_id FROM %i WHERE status IN ('queued','applying') AND run_id <> %s AND COALESCE(last_progress_at, committed_at, created_at) >= %s ORDER BY created_at LIMIT 1",
				Install::table( 'runs' ),
				$except_run_id,
				$since
			)
		);
		if ( $other ) {
			return self::busy_response( $other );
		}
		$stale = $wpdb->get_col( $wpdb->prepare( "SELECT run_id FROM %i WHERE status IN ('queued','applying') AND run_id <> %s", Install::table( 'runs' ), $except_run_id ) );
		foreach ( $stale as $id ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'failed:interrupted', message = 'Not applied: the run made no progress for 15 minutes and a newer run was started.' WHERE run_id = %s AND status IN ('pending','applying')",
					Install::table( 'run_items' ),
					$id
				)
			);
			self::finish( $id );
		}
		return null;
	}

	public static function commit( $run_id ) {
		global $wpdb;
		$wpdb->update(
			Install::table( 'runs' ),
			array(
				'status'           => 'queued',
				'committed_at'     => Util::now(),
				'last_progress_at' => Util::now(),
			),
			array(
				'run_id' => $run_id,
				'status' => 'ready',
			)
		);
		self::schedule( $run_id );
	}

	/**
	 * Make sure a background job will process the run. Action Scheduler's "unique" option also refuses
	 * while the job that is running right now has the same arguments, so a job re-scheduling itself would
	 * be refused; instead a new job is added unless one is already waiting. A duplicate job is harmless:
	 * items are claimed one by one.
	 */
	private static function schedule( $run_id, $delay = 0 ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( function_exists( 'as_get_scheduled_actions' ) ) {
				$waiting = as_get_scheduled_actions(
					array(
						'hook'     => self::HOOK,
						'args'     => array( $run_id ),
						'group'    => self::GROUP,
						'status'   => 'pending',
						'per_page' => 1,
					),
					'ids'
				);
				if ( $waiting ) {
					return;
				}
			}
			as_schedule_single_action( time() + $delay, self::HOOK, array( $run_id ), self::GROUP );
		} elseif ( ! wp_next_scheduled( self::HOOK, array( $run_id ) ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK, array( $run_id ) );
		}
	}

	// ------------------------------------------------------------------ apply

	/**
	 * Apply up to one batch; re-schedule if more remain.
	 *
	 * @param string $run_id
	 * @param float  $budget seconds
	 */
	public static function process( $run_id, $budget = 20.0 ) {
		global $wpdb;
		$run = self::get_run( $run_id );
		if ( ! $run || ! in_array( $run['status'], array( 'queued', 'applying' ), true ) ) {
			return;
		}
		$t_items = Install::table( 'run_items' );
		$t_runs  = Install::table( 'runs' );
		$start   = microtime( true );

		self::release_stuck( $run_id );

		// A run from a device that was removed meanwhile (e.g. a lost or stolen PC) is not applied any further.
		if ( self::client_removed( $run['client_id'] ) ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'failed:device_removed', message = 'Not applied: the device that sent this run was removed from the store before the run finished.' WHERE run_id = %s AND status = 'pending'",
					Install::table( 'run_items' ),
					$run_id
				)
			);
			// Items being applied right now by another worker finish normally; this run ends once they have.
			if ( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE run_id = %s AND status = 'applying'", Install::table( 'run_items' ), $run_id ) ) ) {
				self::finish( $run_id );
			} else {
				self::schedule( $run_id, 30 );
			}
			return;
		}

		// Only a run that is still open: one stopped as stale meanwhile stays finished.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'applying' WHERE run_id = %s AND status IN ('queued','applying')", Install::table( 'runs' ), $run_id ) );

		$ids = array();
		while ( microtime( true ) - $start < $budget ) {
			if ( ! $ids ) {
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE run_id = %s AND status = 'pending' ORDER BY op_id LIMIT %d", Install::table( 'run_items' ), $run_id, self::BATCH ) );
				if ( ! $ids ) {
					break;
				}
			}
			$id = array_shift( $ids );
			// Atomic claim.
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'applying', claimed_at = UTC_TIMESTAMP(), attempts = attempts + 1 WHERE id = %d AND status = 'pending'", Install::table( 'run_items' ), $id ) );
			if ( 1 !== (int) $claimed ) {
				continue;
			}
			$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Install::table( 'run_items' ), $id ), ARRAY_A );
			$result = Applier::apply( $row, $run );
			$data   = array(
				'status'      => $result['status'],
				'message'     => substr( (string) $result['message'], 0, 255 ),
				'before_json' => null === $result['before'] ? null : Util::json( (object) $result['before'] ),
				'after_json'  => null === $result['after'] ? null : Util::json( (object) $result['after'] ),
			);
			// A created product gets its id only now.
			if ( in_array( $row['op'], array( 'create_product', 'create_variable' ), true ) && is_array( $result['after'] ) && ! empty( $result['after']['product_id'] ) ) {
				$data['product_id'] = (int) $result['after']['product_id'];
			}
			$wpdb->update( $t_items, $data, array( 'id' => $id ) );
			$wpdb->update( $t_runs, array( 'last_progress_at' => Util::now() ), array( 'run_id' => $run_id ) );
		}

		$pending = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE run_id = %s AND status = 'pending'", Install::table( 'run_items' ), $run_id ) );
		$busy    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE run_id = %s AND status = 'applying'", Install::table( 'run_items' ), $run_id ) );
		if ( $pending > 0 ) {
			self::schedule( $run_id, 2 );
			return;
		}
		if ( $busy > 0 ) {
			// Only items another worker is applying (or one that stopped): look again later, so the run
			// also finishes while the app is closed.
			self::schedule( $run_id, 30 );
			return;
		}
		self::finish( $run_id );
	}

	/** Seconds after which an item still "applying" is taken to have been left by a worker that stopped. */
	const STUCK_SECONDS        = 120;
	const STUCK_SECONDS_CREATE = 600; // creating products and options may download images

	/**
	 * Items left "applying" by a worker that stopped (a PHP fatal error or time limit; Applier catches
	 * everything else). Never re-applied blindly: a product update whose values are on the product
	 * already is recorded as applied; one that is not is tried once more (the conflict check still
	 * runs); anything else, or a second stop, is marked as interrupted for a person to check.
	 */
	private static function release_stuck( $run_id ) {
		global $wpdb;
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE run_id = %s AND status = 'applying' AND COALESCE(claimed_at, '2000-01-01') < DATE_SUB(UTC_TIMESTAMP(), INTERVAL IF(op IN ('update','link','unlink'), %d, %d) SECOND)",
				Install::table( 'run_items' ),
				$run_id,
				self::STUCK_SECONDS,
				self::STUCK_SECONDS_CREATE
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$data = array(
				'status'  => 'failed:interrupted',
				'message' => 'Worker stopped while applying; check this product.',
			);
			if ( 'update' === $row['op'] ) {
				$done = self::already_saved( $row );
				if ( null !== $done ) {
					$data = array(
						'status'      => 'applied',
						'message'     => 'Saved; confirmed after the store\'s worker stopped.',
						'before_json' => Util::json( (object) $done['before'] ),
						'after_json'  => Util::json( (object) $done['after'] ),
					);
				} elseif ( (int) $row['attempts'] < 2 ) {
					$data = array(
						'status'  => 'pending',
						'message' => '',
					);
				}
			}
			// Only while still "applying": the worker may have finished it after all.
			if ( isset( $data['before_json'] ) ) {
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, message = %s, before_json = %s, after_json = %s WHERE id = %d AND status = 'applying'", Install::table( 'run_items' ), $data['status'], $data['message'], $data['before_json'], $data['after_json'], (int) $row['id'] ) );
			} else {
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, message = %s WHERE id = %d AND status = 'applying'", Install::table( 'run_items' ), $data['status'], $data['message'], (int) $row['id'] ) );
			}
		}
		if ( $rows ) {
			$wpdb->update( Install::table( 'runs' ), array( 'last_progress_at' => Util::now() ), array( 'run_id' => $run_id ) );
		}
	}

	/**
	 * A product update whose values (and code link) are all on the product already: what it was before
	 * (the values the app saw, which the conflict check had accepted) and what it is now. Null otherwise.
	 */
	private static function already_saved( array $row ) {
		$product = wc_get_product( (int) $row['product_id'] );
		if ( ! $product ) {
			return null;
		}
		$set    = (array) Util::decode( $row['set_json'] );
		$expect = (array) Util::decode( $row['expect_json'] );
		$link   = Util::decode( $row['link_json'] );
		$before = array();
		$after  = array();
		foreach ( $set as $k => $v ) {
			$live = Fields::get( $product, $k );
			if ( ! Fields::same( $k, $live, $v ) ) {
				return null;
			}
			if ( array_key_exists( $k, $expect ) ) {
				$before[ $k ] = $expect[ $k ];
			}
			$after[ $k ] = $live;
		}
		if ( $link ) {
			$live = Links::code_for( $link['source_id'], (int) $row['product_id'] );
			if ( $live !== $link['code'] ) {
				return null;
			}
			if ( array_key_exists( '_link', $expect ) ) {
				$before['_link'] = $expect['_link'];
			}
			$after['_link'] = $live;
		}
		return ( $set || $link ) ? array( 'before' => $before, 'after' => $after ) : null;
	}

	/** The device that sent the run has been removed. Runs started in WordPress itself (an admin's undo) have no device. */
	private static function client_removed( $client_id ) {
		global $wpdb;
		if ( '' === (string) $client_id ) {
			return false;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT revoked_at FROM %i WHERE client_id = %s', Install::table( 'clients' ), (string) $client_id ), ARRAY_A );
		return $row && ! empty( $row['revoked_at'] );
	}

	private static function finish( $run_id ) {
		global $wpdb;
		$counts = self::counts( $run_id );
		$bad    = 0;
		foreach ( $counts as $status => $n ) {
			if ( 0 === strpos( $status, 'failed' ) ) {
				$bad += $n;
			}
		}
		$wpdb->update(
			Install::table( 'runs' ),
			array(
				'status'      => $bad ? 'completed_with_errors' : 'completed',
				'counts'      => Util::json( $counts ),
				'finished_at' => Util::now(),
			),
			array( 'run_id' => $run_id )
		);
		/**
		 * Fires when a run has been fully applied, e.g. to purge page caches.
		 *
		 * @param string $run_id
		 * @param array  $counts status => number of items
		 */
		do_action( 'leocore_connector_run_completed', $run_id, $counts );
	}

	public static function counts( $run_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) n FROM %i WHERE run_id = %s GROUP BY status', Install::table( 'run_items' ), $run_id ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	// ------------------------------------------------------------------ read

	public static function get_run( $run_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %s', Install::table( 'runs' ), $run_id ), ARRAY_A );
	}

	/** REST: GET /runs/{run_id}?items=none|failed|all&page=1 */
	public static function rest_get_run( \WP_REST_Request $r ) {
		global $wpdb;
		$run_id = (string) $r['run_id'];
		$run    = self::get_run( $run_id );
		if ( ! $run ) {
			return self::not_found();
		}

		// Cooperative progress: while the app is watching, each status check applies a slice of the
		// run itself. Background jobs (Action Scheduler) still finish the run if the app goes away,
		// and items are claimed atomically, so both can work at once safely.
		if ( in_array( $run['status'], array( 'queued', 'applying' ), true ) ) {
			self::process( $run_id, 5.0 );
			$run = self::get_run( $run_id );
		}

		$out = self::run_out( $run );

		$mode = (string) $r->get_param( 'items' );
		if ( in_array( $mode, array( 'failed', 'all', 'changed' ), true ) ) {
			$page  = max( 1, (int) $r->get_param( 'page' ) );
			$per   = 500;
			$items_table = Install::table( 'run_items' );
			$offset      = ( $page - 1 ) * $per;
			if ( 'failed' === $mode ) {
				$failed   = $wpdb->esc_like( 'failed' ) . '%';
				$conflict = $wpdb->esc_like( 'skipped:conflict' ) . '%';
				$total    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE run_id = %s AND (status LIKE %s OR status LIKE %s OR status = 'applied_with_warning')", $items_table, $run_id, $failed, $conflict ) );
				$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE run_id = %s AND (status LIKE %s OR status LIKE %s OR status = 'applied_with_warning') ORDER BY op_id LIMIT %d OFFSET %d", $items_table, $run_id, $failed, $conflict, $per, $offset ), ARRAY_A );
			} elseif ( 'changed' === $mode ) {
				$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE run_id = %s AND status IN ('applied','applied_with_warning')", $items_table, $run_id ) );
				$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE run_id = %s AND status IN ('applied','applied_with_warning') ORDER BY op_id LIMIT %d OFFSET %d", $items_table, $run_id, $per, $offset ), ARRAY_A );
			} else {
				$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %s', $items_table, $run_id ) );
				$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %s ORDER BY op_id LIMIT %d OFFSET %d', $items_table, $run_id, $per, $offset ), ARRAY_A );
			}
			$items = array();
			foreach ( $rows as $row ) {
				$items[] = array(
					'op_id'      => (int) $row['op_id'],
					'op'         => $row['op'],
					'product_id' => (int) $row['product_id'],
					'link'       => Util::decode( $row['link_json'] ),
					'set'        => Util::decode( $row['set_json'] ),
					'before'     => Util::decode( $row['before_json'] ),
					'after'      => Util::decode( $row['after_json'] ),
					'status'     => $row['status'],
					'message'    => $row['message'],
				);
			}
			$out['items']       = $items;
			$out['items_page']  = $page;
			$out['items_pages'] = (int) ceil( $total / $per );
			$out['items_total'] = $total;
		}
		return rest_ensure_response( $out );
	}

	public static function run_out( array $run ) {
		$counts = in_array( $run['status'], self::DONE, true ) && $run['counts'] ? Util::decode( $run['counts'] ) : self::counts( $run['run_id'] );
		$total  = array_sum( $counts );
		$done   = $total - ( isset( $counts['pending'] ) ? $counts['pending'] : 0 ) - ( isset( $counts['applying'] ) ? $counts['applying'] : 0 );
		$out    = array(
			'run_id'         => $run['run_id'],
			'type'           => $run['type'],
			'undo_of'        => $run['undo_of'],
			'status'         => $run['status'],
			'client_id'      => $run['client_id'],
			'profile_id'     => $run['profile_id'],
			'source_id'      => $run['source_id'],
			'source_file'    => Util::decode( $run['source_file'] ),
			'parts'          => (int) $run['parts'],
			'parts_received' => (int) $run['parts_received'],
			'counts'         => (object) $counts,
			'total'          => $total,
			'done'           => $done,
			'created_at'     => Util::iso( $run['created_at'] ),
			'committed_at'   => Util::iso( $run['committed_at'] ),
			'finished_at'    => Util::iso( $run['finished_at'] ),
		);
		// While open: the items being applied right now and for how long, so the app can say which
		// products the store is still working on (e.g. one a stopped worker left behind).
		if ( ! in_array( $run['status'], self::DONE, true ) && ! empty( $counts['applying'] ) ) {
			global $wpdb;
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT op_id, product_id, TIMESTAMPDIFF(SECOND, claimed_at, UTC_TIMESTAMP()) AS seconds FROM %i WHERE run_id = %s AND status = 'applying' ORDER BY op_id LIMIT 10",
					Install::table( 'run_items' ),
					$run['run_id']
				),
				ARRAY_A
			);
			$out['applying'] = array_map(
				static function ( $row ) {
					return array(
						'op_id'      => (int) $row['op_id'],
						'product_id' => (int) $row['product_id'],
						'seconds'    => null === $row['seconds'] ? 0 : max( 0, (int) $row['seconds'] ),
					);
				},
				$rows
			);
		}
		return $out;
	}

	/** REST: GET /runs?page=1 */
	public static function rest_list( \WP_REST_Request $r ) {
		global $wpdb;
		$page  = max( 1, (int) $r->get_param( 'page' ) );
		$per   = 25;
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Install::table( 'runs' ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC LIMIT %d OFFSET %d', Install::table( 'runs' ), $per, ( $page - 1 ) * $per ), ARRAY_A );
		return rest_ensure_response(
			array(
				'page'  => $page,
				'pages' => (int) ceil( $total / $per ),
				'total' => $total,
				'runs'  => array_map( array( __CLASS__, 'run_out' ), $rows ),
			)
		);
	}

	// ------------------------------------------------------------------ undo

	/** Statuses of an undo item that count as undone. */
	const UNDONE = array( 'applied', 'applied_with_warning', 'skipped:unchanged' );

	/**
	 * REST: POST /runs/{run_id}/undo
	 *
	 * Undo is a new run that puts back the before-values where the website still shows the run's
	 * after-values. Asking again returns that undo run; only when it finished with errors does a new
	 * undo run try once more, for the items that were not undone yet.
	 */
	public static function rest_undo( \WP_REST_Request $r ) {
		$run = self::get_run( (string) $r['run_id'] );
		if ( ! $run ) {
			return self::not_found();
		}
		if ( ! in_array( $run['status'], array( 'completed', 'completed_with_errors' ), true ) ) {
			return new \WP_Error( 'leocore_run_not_finished', 'Only a finished run can be undone.', array( 'status' => 409 ) );
		}
		if ( ! self::lock() ) {
			return self::busy_response( '' );
		}
		try {
			$undo = self::start_undo( $run );
		} finally {
			self::unlock();
		}
		if ( is_wp_error( $undo ) ) {
			return $undo;
		}
		$r2 = new \WP_REST_Request( 'GET' );
		$r2->set_url_params( array( 'run_id' => $undo ) );
		return self::rest_get_run( $r2 );
	}

	/**
	 * Op ids of the run that earlier undo runs have undone (every undo item made for it succeeded),
	 * or null when an earlier undo run does not say which op each of its items undid (plugin 1.0.8).
	 */
	private static function undone_ops( $run_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.run_id, i.undo_op, i.status FROM %i i JOIN %i r ON r.run_id = i.run_id WHERE r.undo_of = %s AND r.status <> 'failed'",
				Install::table( 'run_items' ),
				Install::table( 'runs' ),
				$run_id
			),
			ARRAY_A
		);
		$ok = array();
		foreach ( $rows as $row ) {
			$op = (int) $row['undo_op'];
			if ( 0 === $op ) {
				return null;
			}
			$k        = $row['run_id'] . '#' . $op;
			$ok[ $k ] = ( ! isset( $ok[ $k ] ) || $ok[ $k ] ) && in_array( $row['status'], self::UNDONE, true );
		}
		$done = array();
		foreach ( $ok as $k => $good ) {
			if ( $good ) {
				$done[ (int) substr( $k, strrpos( $k, '#' ) + 1 ) ] = true;
			}
		}
		return $done;
	}

	/** True when the run's sale dates were recorded by plugin 1.0.8 or older (local time marked as UTC). */
	private static function legacy_dates( array $run ) {
		$since = (int) get_option( 'leocore_connector_utc_dates_since', 0 );
		$when  = ! empty( $run['finished_at'] ) ? $run['finished_at'] : $run['created_at'];
		return $since > 0 && strtotime( $when . ' UTC' ) < $since;
	}

	private static function fix_legacy_dates( array $v ) {
		foreach ( array( 'sale_from', 'sale_to' ) as $k ) {
			if ( isset( $v[ $k ] ) ) {
				$v[ $k ] = Fields::legacy_date( $v[ $k ] );
			}
		}
		return $v;
	}

	/** Creates (and commits) the undo run, or returns the undo run there is already. Call while holding lock(). */
	private static function start_undo( array $run ) {
		global $wpdb;
		$t_runs = Install::table( 'runs' );
		$done   = array();
		$latest = $wpdb->get_row( $wpdb->prepare( "SELECT run_id, status FROM %i WHERE undo_of = %s AND status <> 'failed' ORDER BY created_at DESC, committed_at DESC LIMIT 1", Install::table( 'runs' ), $run['run_id'] ), ARRAY_A );
		if ( $latest ) {
			if ( 'completed_with_errors' !== $latest['status'] ) {
				return $latest['run_id']; // still applying, or done: asking again is harmless
			}
			$done = self::undone_ops( $run['run_id'] );
			if ( null === $done ) {
				return $latest['run_id'];
			}
		}
		$busy = self::busy_error( $run['run_id'] );
		if ( $busy ) {
			return $busy;
		}

		$legacy = self::legacy_dates( $run );
		// Newest change first: two items for the same product (e.g. stock, then its picture) are put back in
		// reverse order, and a product merged twice (e.g. 5.5 and 6.5) is put back step by step.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE run_id = %s AND status IN ('applied','applied_with_warning') ORDER BY op_id DESC", Install::table( 'run_items' ), $run['run_id'] ), ARRAY_A );
		$items = array();
		$later = array();
		foreach ( $rows as $row ) {
			$op = (int) $row['op_id'];
			if ( isset( $done[ $op ] ) ) {
				continue; // undone by an earlier undo run
			}
			if ( in_array( $row['op'], array( 'trash_created', 'recreate_option', 'restore_option', 'remove_created', 'remove_variations', 'clear_alt' ), true ) ) {
				continue; // Restoring from Trash is done in WordPress; an undo is not undone again.
			}
			if ( 'fill_alt' === $row['op'] ) {
				$after   = (array) Util::decode( $row['after_json'] );
				$items[] = array(
					'op'         => 'clear_alt',
					'product_id' => (int) $row['product_id'],
					'expect'     => array( 'image_alt' => isset( $after['image_alt'] ) ? (string) $after['image_alt'] : '' ),
					'set'        => array( '_pictures' => isset( $after['_pictures'] ) ? array_values( array_map( 'intval', (array) $after['_pictures'] ) ) : array() ),
					'link'       => null,
					'undo_op'    => $op,
				);
				continue;
			}
			if ( 'delete_option' === $row['op'] ) {
				$set     = (array) Util::decode( $row['set_json'] );
				$before  = (array) Util::decode( $row['before_json'] );
				$items[] = array(
					'op'         => 'recreate_option',
					'product_id' => 0,
					'expect'     => array(),
					'set'        => array(
						'attribute_id' => (int) $set['attribute_id'],
						'terms'        => isset( $before['deleted'] ) ? $before['deleted'] : array(),
					),
					'link'       => null,
					'undo_op'    => $op,
				);
				continue;
			}
			if ( in_array( $row['op'], array( 'create_category', 'create_attribute', 'create_option', 'create_brand' ), true ) ) {
				$after = (array) Util::decode( $row['after_json'] );
				if ( empty( $after['created'] ) ) {
					continue; // It existed already; undo leaves it.
				}
				$later[] = array(
					'op'         => 'remove_created',
					'product_id' => 0,
					'expect'     => array(),
					'set'        => array(
						'kind' => $row['op'],
						'id'   => (int) $after['id'],
						'tax'  => isset( $after['tax'] ) ? (string) $after['tax'] : '',
					),
					'link'       => null,
					'undo_op'    => $op,
				);
				continue;
			}
			if ( 'merge_option' === $row['op'] ) {
				$set     = (array) Util::decode( $row['set_json'] );
				$before  = (array) Util::decode( $row['before_json'] );
				$after   = (array) Util::decode( $row['after_json'] );
				$later[] = array(
					'op'         => 'restore_option',
					'product_id' => (int) $row['product_id'],
					'expect'     => array( 'options' => isset( $after['options'] ) ? $after['options'] : array() ),
					'set'        => array(
						'attribute_id' => (int) $set['attribute_id'],
						'options'      => isset( $before['options'] ) ? $before['options'] : array(),
						'variations'   => isset( $before['variations'] ) ? $before['variations'] : array(),
					),
					'link'       => null,
					'undo_op'    => $op,
				);
				continue;
			}
			if ( 'add_variations' === $row['op'] ) {
				$before = (array) Util::decode( $row['before_json'] );
				$after  = (array) Util::decode( $row['after_json'] );
				if ( $legacy ) {
					$before = self::fix_legacy_dates( $before );
				}
				$items[] = array(
					'op'         => 'remove_variations',
					'product_id' => (int) $row['product_id'],
					'expect'     => array(),
					'set'        => array(
						'variations'    => isset( $after['variations'] ) ? $after['variations'] : array(),
						'added_options' => isset( $after['added_options'] ) ? $after['added_options'] : array(),
						'converted'     => ! empty( $before['converted'] ) ? $before : null,
					),
					'link'       => Util::decode( $row['link_json'] ),
					'undo_op'    => $op,
				);
				continue;
			}
			if ( in_array( $row['op'], array( 'create_product', 'create_variable' ), true ) ) {
				// What the creation wrote; the product is trashed only while it still has these values.
				$after = (array) Util::decode( $row['after_json'] );
				unset( $after['product_id'], $after['_link'], $after['_modified'], $after['new_options'], $after['stock_quantity'] );
				if ( ! isset( $after['status'] ) ) {
					$after['status'] = 'draft';
				}
				$items[] = array(
					'op'         => 'trash_created',
					'product_id' => (int) $row['product_id'],
					'expect'     => $after,
					'set'        => array(),
					'link'       => Util::decode( $row['link_json'] ),
					'undo_op'    => $op,
				);
				continue;
			}
			$before = (array) Util::decode( $row['before_json'] );
			$after  = (array) Util::decode( $row['after_json'] );
			if ( $legacy ) {
				$before = self::fix_legacy_dates( $before );
				$after  = self::fix_legacy_dates( $after );
			}
			$set    = array();
			$expect = array();
			foreach ( $before as $k => $v ) {
				if ( '_link' === $k || '_link_from' === $k ) {
					continue;
				}
				if ( array_key_exists( $k, $after ) && ! Fields::same( $k, $v, $after[ $k ] ) ) {
					$set[ $k ]    = $v;
					$expect[ $k ] = $after[ $k ];
				}
			}
			$orig = Util::decode( $row['link_json'] );
			$link = null;
			if ( array_key_exists( '_link', $before ) && array_key_exists( '_link', $after ) && $before['_link'] !== $after['_link'] ) {
				$link            = array(
					'source_id' => $orig['source_id'],
					'code'      => $before['_link'],
				);
				$expect['_link'] = $after['_link'];
			}
			// A quantity cannot be put back to "not tracked"; turning manage_stock off does that. The
			// quantity stays expected, so a sale since then is a conflict rather than lost.
			if ( array_key_exists( 'stock_quantity', $set ) && null === $set['stock_quantity'] ) {
				unset( $set['stock_quantity'] );
			}
			if ( $set || $link ) {
				$items[] = array(
					'op'         => 'update',
					'product_id' => (int) $row['product_id'],
					'expect'     => $expect,
					'set'        => $set,
					'link'       => $link,
					'undo_op'    => $op,
				);
			}
			// The product that lost this code to the run's product gets it back, while no product holds it.
			if ( ! empty( $before['_link_from'] ) && $link && isset( $after['_link'] ) && null !== $after['_link'] ) {
				$items[] = array(
					'op'         => 'link',
					'product_id' => (int) $before['_link_from'],
					'expect'     => array( '_link' => null ),
					'set'        => array(),
					'link'       => array(
						'source_id'    => $orig['source_id'],
						'code'         => (string) $after['_link'],
						'only_if_free' => true,
					),
					'undo_op'    => $op,
				);
			}
		}
		$items = array_merge( $items, $later );
		if ( $latest && ! $items ) {
			return $latest['run_id']; // nothing left that an undo could still do
		}
		foreach ( $items as $i => $it ) {
			$items[ $i ]['op_id'] = $i + 1;
		}

		$n      = 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE undo_of = %s', Install::table( 'runs' ), $run['run_id'] ) );
		$undo   = substr( $run['run_id'], 0, 56 ) . '.u' . $n;
		$client = Auth::client();
		$wpdb->insert(
			$t_runs,
			array(
				'run_id'         => $undo,
				'client_id'      => $client ? $client['client_id'] : '',
				'profile_id'     => $run['profile_id'],
				'source_id'      => $run['source_id'],
				'type'           => 'undo',
				'undo_of'        => $run['run_id'],
				'source_file'    => null,
				'items_hash'     => hash( 'sha256', $undo ),
				'parts'          => 1,
				'parts_received' => 1,
				'status'         => 'ready',
				'created_at'     => Util::now(),
			)
		);
		self::insert_items( $undo, $items );
		self::commit( $undo );
		if ( ! $items ) {
			self::finish( $undo );
		}
		return $undo;
	}

	// ------------------------------------------------------------------ errors

	private static function bad( $msg ) {
		return new \WP_Error( 'leocore_bad_request', $msg, array( 'status' => 400 ) );
	}

	private static function not_found() {
		return new \WP_Error( 'leocore_run_not_found', 'Run not found.', array( 'status' => 404 ) );
	}
}
