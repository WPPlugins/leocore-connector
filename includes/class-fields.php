<?php
/**
 * The only product fields LeoCore can read or change, with one normalised
 * representation used for catalogue output, "expect" checks, before/after
 * history and undo. Writes go exclusively through WooCommerce CRUD setters.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Fields {

	/** Fields an `update` item may set. */
	const WRITABLE = array( 'regular_price', 'sale_price', 'sale_from', 'sale_to', 'manage_stock', 'stock_quantity', 'stock_status', 'status', 'barcode', 'name', 'category_ids', 'brand_ids', 'image_id', 'gallery_ids', 'seo_title', 'seo_description', 'focus_keyword' );

	/** Fields holding a list of ids; every other field holds one value. */
	const LISTS = array( 'category_ids', 'brand_ids', 'gallery_ids' );

	/**
	 * Stock fields recorded with every change of stock tracking or quantity, so undo can put back the
	 * stock status, quantity and backorder settings exactly as they were.
	 */
	const STOCK_FIELDS = array( 'stock_quantity', 'backorders', 'low_stock_amount', 'stock_status' );

	/** Fields only an undo writes (put back as they were); the app cannot set them. */
	const RESTORE_ONLY = array( 'backorders', 'low_stock_amount' );

	const BACKORDERS = array( 'no', 'notify', 'yes' );

	/** The brand taxonomy: WooCommerce's own Brands (9.6+), else a known brands plugin, else ''. */
	public static function brand_taxonomy() {
		foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand' ) as $t ) {
			if ( taxonomy_exists( $t ) ) {
				return $t;
			}
		}
		return '';
	}

	/** Brand ids of a product (a variation reads its parent's), sorted. */
	public static function brand_ids( \WC_Product $p ) {
		$tax = self::brand_taxonomy();
		if ( '' === $tax ) {
			return array();
		}
		$id  = $p->is_type( 'variation' ) ? $p->get_parent_id() : $p->get_id();
		$ids = wp_get_object_terms( $id, $tax, array( 'fields' => 'ids' ) );
		$ids = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
		sort( $ids );
		return $ids;
	}

	const STOCK_STATUSES = array( 'instock', 'outofstock', 'onbackorder' );

	/** Meta keys that may hold a barcode, in priority order. */
	public static function barcode_keys() {
		$keys = array( '_alg_ean', '_global_unique_id', '_ean', '_barcode', 'hwp_product_gtin', '_wpm_gtin_code' );
		/** Filter: barcode meta keys LeoCore reads, first non-empty wins. */
		return apply_filters( 'leocore_connector_barcode_keys', $keys );
	}

	/** Barcode keys actually used on this store (for the handshake). */
	public static function barcode_keys_in_use() {
		global $wpdb;
		$found = array();
		foreach ( self::barcode_keys() as $k ) {
			if ( '_global_unique_id' === $k ) {
				$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE global_unique_id IS NOT NULL AND global_unique_id <> ''", $wpdb->prefix . 'wc_product_meta_lookup' ) );
			} else {
				$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value <> ''", $wpdb->postmeta, $k ) );
			}
			if ( $n > 0 ) {
				$found[ $k ] = $n;
			}
		}
		return $found;
	}

	/** Key barcodes are written to: configured, else the first key in use, else WooCommerce's own GTIN field. */
	public static function barcode_write_key() {
		$opt = (string) get_option( 'leocore_connector_barcode_key', '' );
		if ( '' !== $opt ) {
			return $opt;
		}
		$used = array_keys( self::barcode_keys_in_use() );
		return $used ? $used[0] : '_global_unique_id';
	}

	/** Value of one barcode key on a product ('' when empty). */
	private static function barcode_in( \WC_Product $p, $k ) {
		if ( '_global_unique_id' === $k ) {
			return method_exists( $p, 'get_global_unique_id' ) ? trim( (string) $p->get_global_unique_id( 'edit' ) ) : '';
		}
		return trim( (string) $p->get_meta( $k, true, 'edit' ) );
	}

	/** The key the product's visible barcode is read from, or '' when it has none. */
	public static function barcode_read_key( \WC_Product $p ) {
		foreach ( self::barcode_keys() as $k ) {
			if ( '' !== self::barcode_in( $p, $k ) ) {
				return $k;
			}
		}
		return '';
	}

	private static function write_barcode_key( \WC_Product $p, $key, $v ) {
		if ( '_global_unique_id' === $key ) {
			if ( method_exists( $p, 'set_global_unique_id' ) ) {
				$p->set_global_unique_id( (string) $v );
			}
			return;
		}
		if ( '' === (string) $v ) {
			$p->delete_meta_data( $key );
		} else {
			$p->update_meta_data( $key, (string) $v );
		}
	}

	/**
	 * Write a barcode where it is read from: the key holding the product's barcode now, else the store's
	 * write key. Clearing removes the visible barcode from every key that holds that same value.
	 */
	private static function write_barcode( \WC_Product $p, $v ) {
		$v    = trim( (string) $v );
		$read = self::barcode_read_key( $p );
		if ( '' === $v ) {
			$current = self::get_barcode( $p );
			foreach ( self::barcode_keys() as $k ) {
				if ( '' !== $current && self::barcode_in( $p, $k ) === $current ) {
					self::write_barcode_key( $p, $k, '' );
				}
			}
			return;
		}
		self::write_barcode_key( $p, '' !== $read ? $read : self::barcode_write_key(), $v );
	}

	/**
	 * Another product (not in Trash) that already has this barcode, or 0. Checks WooCommerce's own GTIN
	 * field and every barcode meta key LeoCore reads.
	 */
	public static function barcode_owner( $code, array $exclude = array() ) {
		global $wpdb;
		$code    = trim( (string) $code );
		$exclude = array_map( 'intval', $exclude );
		if ( '' === $code ) {
			return 0;
		}
		if ( function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
			$id = (int) wc_get_product_id_by_global_unique_id( $code );
			if ( $id && ! in_array( $id, $exclude, true ) ) {
				return $id;
			}
		}
		foreach ( self::barcode_keys() as $k ) {
			if ( '_global_unique_id' === $k ) {
				continue;
			}
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type IN ('product','product_variation') AND p.post_status <> 'trash' LIMIT 5", $wpdb->postmeta, $wpdb->posts, $k, $code ) );
			foreach ( array_map( 'intval', $ids ) as $id ) {
				if ( ! in_array( $id, $exclude, true ) ) {
					return $id;
				}
			}
		}
		return 0;
	}

	/** A sale date as UTC ISO 8601 (the real moment, whatever the site's time zone). */
	private static function date_out( $d ) {
		return $d ? gmdate( 'Y-m-d\TH:i:s\Z', $d->getTimestamp() ) : null;
	}

	/** Timestamp of a date value: with Z or an offset as given, without one in the site's time zone (as WooCommerce reads it). */
	public static function date_ts( $v ) {
		if ( null === $v || '' === $v || false === $v ) {
			return null;
		}
		if ( is_numeric( $v ) ) {
			return (int) $v;
		}
		$v = (string) $v;
		if ( preg_match( '/(Z|[+\-]\d{2}:?\d{2})$/i', $v ) ) {
			$t = strtotime( $v );
			return false === $t ? null : $t;
		}
		try {
			$d = new \DateTime( $v, wp_timezone() );
			return $d->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Plugin 1.0.8 and older wrote sale dates as the site's local time followed by a "Z". Converts such a
	 * value to the real UTC moment; any other value is returned as it is.
	 */
	public static function legacy_date( $v ) {
		if ( ! is_string( $v ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $v ) ) {
			return $v;
		}
		$d = \DateTime::createFromFormat( 'Y-m-d\TH:i:s', substr( $v, 0, 19 ), wp_timezone() );
		return $d ? gmdate( 'Y-m-d\TH:i:s\Z', $d->getTimestamp() ) : $v;
	}

	/** Like get(), but prices exactly as stored (not rounded): before-values that undo writes back. */
	public static function raw( \WC_Product $p, $field ) {
		if ( 'regular_price' === $field ) {
			return Util::raw_price( $p->get_regular_price( 'edit' ) );
		}
		if ( 'sale_price' === $field ) {
			return Util::raw_price( $p->get_sale_price( 'edit' ) );
		}
		return self::get( $p, $field );
	}

	public static function get( \WC_Product $p, $field ) {
		if ( in_array( $field, Seo::FIELDS, true ) ) {
			return Seo::get( $p, $field );
		}
		switch ( $field ) {
			case 'regular_price':
				return Util::price( $p->get_regular_price( 'edit' ) );
			case 'sale_price':
				return Util::price( $p->get_sale_price( 'edit' ) );
			case 'sale_from':
				return self::date_out( $p->get_date_on_sale_from( 'edit' ) );
			case 'sale_to':
				return self::date_out( $p->get_date_on_sale_to( 'edit' ) );
			case 'manage_stock':
				// 'edit' context = the product's own flag (a variation inheriting from its parent reads false).
				return (bool) $p->get_manage_stock( 'edit' );
			case 'stock_quantity':
				return $p->get_manage_stock( 'edit' ) ? ( null === $p->get_stock_quantity( 'edit' ) ? null : (int) $p->get_stock_quantity( 'edit' ) ) : null;
			case 'backorders':
				return (string) $p->get_backorders( 'edit' );
			case 'low_stock_amount':
				$v = $p->get_low_stock_amount( 'edit' );
				return ( null === $v || '' === $v ) ? null : (int) $v;
			case 'stock_status':
				return (string) $p->get_stock_status( 'edit' );
			case 'status':
				return (string) $p->get_status( 'edit' );
			case 'barcode':
				return self::get_barcode( $p );
			case 'name':
				// As the catalogue shows it ("&" rather than "&amp;"), so an expected name always compares equal.
				return html_entity_decode( (string) $p->get_name( 'edit' ) );
			case 'category_ids':
				$ids = array_map( 'intval', (array) $p->get_category_ids( 'edit' ) );
				sort( $ids );
				return $ids;
			case 'brand_ids':
				return self::brand_ids( $p );
			case 'image_id':
				return (int) $p->get_image_id( 'edit' );
			case 'gallery_ids':
				return $p->is_type( 'variation' ) ? array() : array_values( array_map( 'intval', (array) $p->get_gallery_image_ids( 'edit' ) ) );
		}
		return null;
	}

	public static function get_barcode( \WC_Product $p ) {
		foreach ( self::barcode_keys() as $k ) {
			$v = self::barcode_in( $p, $k );
			if ( '' !== $v ) {
				return $v;
			}
		}
		return '';
	}

	/** Compare a live value with an expected/after value in normalised form. */
	public static function same( $field, $a, $b ) {
		if ( 'gallery_ids' === $field ) { // order matters: it is the order shoppers see
			return array_values( array_map( 'intval', (array) $a ) ) === array_values( array_map( 'intval', (array) $b ) );
		}
		if ( 'image_id' === $field ) {
			return (int) $a === (int) $b;
		}
		if ( in_array( $field, self::LISTS, true ) ) {
			$a = array_map( 'intval', (array) $a );
			$b = array_map( 'intval', (array) $b );
			sort( $a );
			sort( $b );
			return $a === $b;
		}
		if ( in_array( $field, array( 'regular_price', 'sale_price' ), true ) ) {
			return Util::price( $a ) === Util::price( $b );
		}
		if ( 'manage_stock' === $field ) {
			return (bool) $a === (bool) $b;
		}
		if ( 'stock_quantity' === $field || 'low_stock_amount' === $field ) {
			if ( null === $a || null === $b || '' === $a || '' === $b ) {
				return ( null === $a || '' === $a ) && ( null === $b || '' === $b );
			}
			return (int) $a === (int) $b;
		}
		if ( in_array( $field, array( 'sale_from', 'sale_to' ), true ) ) {
			return self::date_ts( $a ) === self::date_ts( $b );
		}
		if ( 'name' === $field ) {
			return html_entity_decode( (string) $a ) === html_entity_decode( (string) $b );
		}
		return (string) $a === (string) $b;
	}

	/**
	 * Validate a value an undo writes back: the product's own earlier value, so any state WooCommerce
	 * itself allows is accepted (no price, a pending status, negative stock ...).
	 *
	 * @return true|string error code
	 */
	public static function validate_restore( \WC_Product $p, $field, $v ) {
		switch ( $field ) {
			case 'regular_price':
			case 'sale_price':
				return ( '' === $v || null === $v || ( is_numeric( $v ) && (float) $v >= 0 ) ) ? true : 'invalid_price';
			case 'stock_quantity':
				return ( null === $v || ( is_numeric( $v ) && (int) $v == $v ) ) ? true : 'invalid_stock'; // phpcs:ignore Universal.Operators.StrictComparisons
			case 'low_stock_amount':
				return ( null === $v || '' === $v || ( is_numeric( $v ) && (int) $v == $v ) ) ? true : 'invalid_stock'; // phpcs:ignore Universal.Operators.StrictComparisons
			case 'backorders':
				return in_array( $v, self::BACKORDERS, true ) ? true : 'invalid_backorders';
			case 'status':
				return ( is_string( $v ) && '' !== $v && 'trash' !== $v && in_array( $v, get_post_stati(), true ) ) ? true : 'invalid_status';
			case 'barcode':
				return is_string( $v ) ? true : 'invalid_barcode';
			case 'name':
				if ( $p->is_type( 'variation' ) ) {
					return 'not_for_variation';
				}
				return ( is_string( $v ) && '' !== trim( $v ) ) ? true : 'invalid_name';
			case 'category_ids':
			case 'brand_ids':
			case 'gallery_ids':
				return is_array( $v ) ? true : 'invalid_terms';
			case 'image_id':
				return ( is_int( $v ) && $v >= 0 ) ? true : 'invalid_image';
		}
		return self::validate( $p, $field, $v );
	}

	/**
	 * What of an earlier value can still be written back: categories, brands and images deleted since are
	 * left out. Returns [value, note]; value null = nothing of it can be put back.
	 */
	public static function restorable( $field, $v ) {
		if ( 'category_ids' === $field || 'brand_ids' === $field ) {
			$tax  = 'category_ids' === $field ? 'product_cat' : self::brand_taxonomy();
			$keep = array();
			foreach ( (array) $v as $id ) {
				if ( '' !== $tax && term_exists( (int) $id, $tax ) ) {
					$keep[] = (int) $id;
				}
			}
			return array( $keep, count( $keep ) < count( (array) $v ) ? $field . ': deleted terms left out' : '' );
		}
		if ( 'gallery_ids' === $field ) {
			$keep = array_values( array_filter( array_map( 'intval', (array) $v ), array( Media::class, 'is_image' ) ) );
			return array( $keep, count( $keep ) < count( (array) $v ) ? 'gallery_ids: deleted images left out' : '' );
		}
		if ( 'image_id' === $field && 0 !== (int) $v && ! Media::is_image( (int) $v ) ) {
			return array( null, 'image_id: the earlier image was deleted' );
		}
		return array( $v, '' );
	}

	/**
	 * Validate a value before it is written.
	 *
	 * @return true|string error code
	 */
	public static function validate( \WC_Product $p, $field, $v ) {
		if ( in_array( $field, Seo::FIELDS, true ) ) {
			return Seo::validate( $p, $field, $v );
		}
		switch ( $field ) {
			case 'regular_price':
				return ( is_numeric( $v ) && (float) $v > 0 ) ? true : 'invalid_price';
			case 'sale_price':
				return ( '' === $v || null === $v || ( is_numeric( $v ) && (float) $v > 0 ) ) ? true : 'invalid_price';
			case 'stock_quantity':
				return ( null === $v || ( is_numeric( $v ) && (int) $v == $v && (int) $v >= 0 ) ) ? true : 'invalid_stock';
			case 'manage_stock':
				return is_bool( $v ) ? true : 'invalid_manage_stock';
			case 'stock_status':
				return in_array( $v, self::STOCK_STATUSES, true ) ? true : 'invalid_stock_status';
			case 'status':
				$allowed = $p->is_type( 'variation' ) ? array( 'publish', 'private' ) : array( 'publish', 'private', 'draft' );
				return in_array( $v, $allowed, true ) ? true : 'invalid_status';
			case 'sale_from':
			case 'sale_to':
				return ( null === $v || '' === $v || false !== strtotime( (string) $v ) ) ? true : 'invalid_date';
			case 'barcode':
				return ( is_string( $v ) && strlen( $v ) <= 64 ) ? true : 'invalid_barcode';
			case 'name':
				if ( $p->is_type( 'variation' ) ) {
					return 'not_for_variation';
				}
				return ( is_string( $v ) && '' !== trim( $v ) && strlen( $v ) <= 200 ) ? true : 'invalid_name';
			case 'category_ids':
			case 'brand_ids':
				if ( $p->is_type( 'variation' ) ) {
					return 'not_for_variation';
				}
				$tax = 'category_ids' === $field ? 'product_cat' : self::brand_taxonomy();
				if ( '' === $tax || ! is_array( $v ) || count( $v ) > 20 ) {
					return 'invalid_terms';
				}
				foreach ( $v as $id ) {
					if ( ! is_int( $id ) || $id < 1 || ! term_exists( $id, $tax ) ) {
						return 'invalid_terms';
					}
				}
				return true;
			case 'image_id':
				return ( is_int( $v ) && ( 0 === $v || Media::is_image( $v ) ) ) ? true : 'invalid_image';
			case 'gallery_ids':
				if ( ! is_array( $v ) || count( $v ) > 20 ) {
					return 'invalid_image';
				}
				if ( $v && $p->is_type( 'variation' ) ) {
					return 'not_for_variation';
				}
				foreach ( $v as $id ) {
					if ( ! is_int( $id ) || ! Media::is_image( $id ) ) {
						return 'invalid_image';
					}
				}
				return true;
		}
		return 'field_not_allowed';
	}

	/**
	 * Write one field through WooCommerce CRUD. Caller calls save(), then save_brands() for brand_ids
	 * (brands are terms, written only once the product has been saved).
	 *
	 * @param bool $exact write prices exactly as given (an undo putting back a before-value), not rounded
	 */
	public static function set( \WC_Product $p, $field, $v, $exact = false ) {
		if ( in_array( $field, Seo::FIELDS, true ) ) {
			Seo::set( $p, $field, $v );
			return;
		}
		switch ( $field ) {
			case 'regular_price':
				$p->set_regular_price( $exact ? Util::raw_price( $v ) : Util::price( $v ) );
				break;
			case 'sale_price':
				$p->set_sale_price( $exact ? Util::raw_price( $v ) : Util::price( $v ) );
				break;
			case 'backorders':
				$p->set_backorders( (string) $v );
				break;
			case 'low_stock_amount':
				$p->set_low_stock_amount( ( null === $v || '' === $v ) ? '' : (int) $v );
				break;
			case 'sale_from':
				$p->set_date_on_sale_from( $v ? (string) $v : '' );
				break;
			case 'sale_to':
				$p->set_date_on_sale_to( $v ? (string) $v : '' );
				break;
			case 'manage_stock':
				$p->set_manage_stock( (bool) $v );
				break;
			case 'stock_quantity':
				if ( null !== $v ) {
					$p->set_stock_quantity( (int) $v );
				}
				break;
			case 'stock_status':
				$p->set_stock_status( (string) $v );
				break;
			case 'status':
				$p->set_status( (string) $v );
				break;
			case 'name':
				$p->set_name( trim( (string) $v ) );
				break;
			case 'category_ids':
				$p->set_category_ids( array_map( 'intval', (array) $v ) );
				break;
			case 'brand_ids':
				break; // save_brands(), after the product has been saved
			case 'image_id':
				$p->set_image_id( (int) $v );
				break;
			case 'gallery_ids':
				$p->set_gallery_image_ids( array_map( 'intval', (array) $v ) );
				break;
			case 'barcode':
				self::write_barcode( $p, $v );
				break;
		}
	}

	/** Brands of a saved product (a variation's brands are its parent's and are not written). */
	public static function save_brands( \WC_Product $p, $v ) {
		$tax = self::brand_taxonomy();
		if ( '' === $tax || ! $p->get_id() || $p->is_type( 'variation' ) ) {
			return;
		}
		$r = wp_set_object_terms( $p->get_id(), array_map( 'intval', (array) $v ), $tax );
		if ( is_wp_error( $r ) ) {
			throw new \RuntimeException( 'brands: ' . esc_html( $r->get_error_message() ) );
		}
	}
}
