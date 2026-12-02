<?php
/**
 * Handshake and the lightweight catalogue listing.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Catalogue {

	const STATUSES = array( 'publish', 'private', 'draft', 'pending' );

	public static function capabilities() {
		return array( 'stock', 'price', 'sale_price', 'status', 'barcode', 'link', 'orders', 'undo', 'settings', 'create_draft', 'create_variable', 'global_attributes', 'merge_options', 'create_store_terms', 'edit_products', 'brands', 'create_live', 'catalogue_delta', 'gzip', 'images', 'add_variations', 'convert_to_variable', 'utc_sale_dates', 'undo_retry', 'safe_create', 'device_bound_runs', 'seo_check', 'seo_fields', 'image_alt', 'fill_alt' );
	}

	/** REST: GET /handshake */
	public static function rest_handshake( \WP_REST_Request $r ) {
		global $wp_version;
		$detected = array();
		$watch    = array(
			'woocommerce-multi-currency' => 'woocommerce-multi-currency/woocommerce-multi-currency.php',
			'woocommerce-multilingual'   => 'woocommerce-multilingual/wpml-woocommerce.php',
			'wordpress-seo'              => 'wordpress-seo/wp-seo.php',
			'seo-by-rank-math'           => 'seo-by-rank-math/rank-math.php',
			'ean-for-woocommerce'        => 'ean-for-woocommerce/ean-for-woocommerce.php',
			'swift-performance'          => 'swift-performance/performance.php',
			'wp-rocket'                  => 'wp-rocket/wp-rocket.php',
			'litespeed-cache'            => 'litespeed-cache/litespeed-cache.php',
		);
		$active = (array) get_option( 'active_plugins', array() );
		foreach ( $watch as $slug => $file ) {
			if ( in_array( $file, $active, true ) ) {
				$detected[] = $slug;
			}
		}
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		return rest_ensure_response(
			array(
				'site_id'            => Keys::site_id(),
				'site_url'           => home_url(),
				'site_name'          => get_bloginfo( 'name' ),
				'plugin_version'     => LEOCORE_CONNECTOR_VERSION,
				'wp_version'         => $wp_version,
				'wc_version'         => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'php_version'        => PHP_VERSION,
				'currency'           => get_woocommerce_currency(),
				'price_decimals'     => Util::dp(),
				'prices_include_tax' => wc_prices_include_tax(),
				'calc_taxes'         => wc_tax_enabled(),
				'store_manage_stock' => 'yes' === get_option( 'woocommerce_manage_stock' ),
				'hpos'               => $hpos,
				'barcode_meta_keys'  => array_keys( Fields::barcode_keys_in_use() ),
				'barcode_write_key'  => Fields::barcode_write_key(),
				'detected_plugins'   => $detected,
				'seo_plugin'         => Seo::plugin(),
				'product_count'      => self::count(),
				'server_time'        => time(),
				'limits'             => array(
					'max_body_bytes'     => Auth::MAX_BODY,
					'max_items_per_part' => Runs::MAX_ITEMS_PER_PART,
					'catalogue_page_max' => 500,
					'max_pending_items'  => Runs::MAX_PENDING,
					'max_image_pixels'   => Media::MAX_PIXELS,
					'max_settings_keys'  => Settings_Store::MAX_KEYS,
				),
				'capabilities'       => self::capabilities(),
			)
		);
	}

	public static function count() {
		global $wpdb;
		$status_placeholders = implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type IN ('product','product_variation') AND post_status IN ($status_placeholders)", ...array_merge( array( $wpdb->posts ), self::STATUSES ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is the fixed status list (self::STATUSES).
	}

	/** REST: GET /categories */
	public static function rest_categories( \WP_REST_Request $r ) {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		$out = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $t ) {
				$out[] = array(
					'id'     => (int) $t->term_id,
					'name'   => html_entity_decode( $t->name ),
					'slug'   => $t->slug,
					'parent' => (int) $t->parent,
					'count'  => (int) $t->count,
				);
			}
		}
		return rest_ensure_response( $out );
	}

	/** REST: GET /brands - the store's brands (WooCommerce Brands or a brands plugin). */
	public static function rest_brands( \WP_REST_Request $r ) {
		$tax = Fields::brand_taxonomy();
		$out = array();
		if ( '' !== $tax ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => false,
				)
			);
			foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
				$out[] = array(
					'id'     => (int) $t->term_id,
					'name'   => html_entity_decode( $t->name ),
					'slug'   => $t->slug,
					'parent' => (int) $t->parent,
					'count'  => (int) $t->count,
				);
			}
		}
		return rest_ensure_response(
			array(
				'taxonomy' => $tax,
				'brands'   => $out,
			)
		);
	}

	/** REST: GET /attributes - the store's global product attributes (Products > Attributes) and their options. */
	public static function rest_attributes( \WP_REST_Request $r ) {
		$out = array();
		foreach ( wc_get_attribute_taxonomies() as $a ) {
			$tax   = wc_attribute_taxonomy_name( $a->attribute_name );
			$terms = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => false,
				)
			);
			$opts  = array();
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $t ) {
					$used   = get_objects_in_term( (int) $t->term_id, $tax );
					$opts[] = array(
						'id'       => (int) $t->term_id,
						'name'     => html_entity_decode( $t->name ),
						'slug'     => $t->slug,
						'count'    => (int) $t->count,
						'products' => is_wp_error( $used ) ? array() : array_values( array_map( 'intval', $used ) ),
					);
				}
			}
			$out[] = array(
				'id'    => (int) $a->attribute_id,
				'name'  => html_entity_decode( $a->attribute_label ),
				'slug'  => $tax,
				'terms' => $opts,
			);
		}
		return rest_ensure_response( $out );
	}

	/** REST: GET /catalogue?page=1&per_page=500&modified_after=ISO */
	public static function rest_catalogue( \WP_REST_Request $r ) {
		global $wpdb;

		$per_page = min( 500, max( 1, (int) ( $r->get_param( 'per_page' ) ? $r->get_param( 'per_page' ) : 500 ) ) );
		$page     = max( 1, (int) ( $r->get_param( 'page' ) ? $r->get_param( 'page' ) : 1 ) );
		$after    = (string) $r->get_param( 'modified_after' );

		$status_placeholders = implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) );

		// The time to ask "changed since" next: a few seconds early, so a change saved while this answer was
		// being put together is sent again next time rather than missed.
		$now = time() - 5;
		$ts  = null;
		if ( '' !== $after ) {
			$ts = strtotime( $after );
			if ( false === $ts ) {
				return new \WP_Error( 'leocore_bad_date', 'modified_after is not a valid date.', array( 'status' => 400 ) );
			}
		}
		// ids=1,2,3: just these products (e.g. the ones a run has just changed).
		$want   = array();
		$by_ids = '' !== (string) $r->get_param( 'ids' );
		if ( $by_ids ) {
			$want = array_slice( array_values( array_unique( array_filter( array_map( 'intval', explode( ',', (string) $r->get_param( 'ids' ) ) ) ) ) ), 0, 500 );
		}
		// Each filter is on only when asked for (its flag is 1). No ids asked for that exist: ID 0 matches nothing.
		$by_time         = null !== $ts ? 1 : 0;
		$since           = gmdate( 'Y-m-d H:i:s', null !== $ts ? $ts : 0 ); // a valid date even when unused: strict MySQL rejects ''
		$id_list         = $want ? $want : array( 0 );
		$id_placeholders = implode( ',', array_fill( 0, count( $id_list ), '%d' ) );
		$args            = array_merge( array( $wpdb->posts ), self::STATUSES, array( $by_time, $since, $by_ids ? 1 : 0 ), $id_list );

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type IN ('product','product_variation') AND post_status IN ($status_placeholders) AND ( %d = 0 OR post_modified_gmt > %s ) AND ( %d = 0 OR ID IN ($id_placeholders) )", ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $status_placeholders and $id_placeholders are one placeholder per value; the values are passed in the same order.
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type IN ('product','product_variation') AND post_status IN ($status_placeholders) AND ( %d = 0 OR post_modified_gmt > %s ) AND ( %d = 0 OR ID IN ($id_placeholders) ) ORDER BY ID ASC LIMIT %d OFFSET %d", ...array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $status_placeholders and $id_placeholders are one placeholder per value; the values are passed in the same order.
		$ids   = array_map( 'intval', $ids );

		if ( $ids ) {
			_prime_post_caches( $ids, true, true );
		}
		$links = Links::for_products( $ids );

		$items = array();
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				continue;
			}
			$items[] = self::item( $p, isset( $links[ $id ] ) ? $links[ $id ] : array() );
		}

		// Products gone since modified_after (or asked for by id but no longer there): moved to Trash or to a
		// status the app does not list, or deleted for good. Sent with the first page only.
		$removed = array();
		if ( 1 === $page && ( null !== $ts || $want ) ) {
			// Changed since the time asked for, or else the ids asked for.
			$removed = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type IN ('product','product_variation') AND post_status NOT IN ($status_placeholders) AND ( ( %d = 1 AND post_modified_gmt > %s ) OR ( %d = 0 AND ID IN ($id_placeholders) ) )", ...array_merge( array( $wpdb->posts ), self::STATUSES, array( $by_time, $since, $by_time ), $id_list ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $status_placeholders and $id_placeholders are one placeholder per value; the values are passed in the same order.
			foreach ( (array) get_option( 'leocore_connector_deleted', array() ) as $id => $when ) {
				if ( ( null !== $ts && (int) $when > $ts ) || in_array( (int) $id, $want, true ) ) {
					$removed[] = (int) $id;
				}
			}
			if ( $want ) {
				$found   = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID IN ($id_placeholders)", ...array_merge( array( $wpdb->posts ), $id_list ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $id_placeholders is one %d per id.
				$removed = array_merge( $removed, array_diff( $want, $found ) );
			}
			$removed = array_values( array_unique( $removed ) );
		}

		return rest_ensure_response(
			array(
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => $total,
				'pages'       => (int) ceil( $total / $per_page ),
				'server_time' => $now,
				'removed'     => $removed,
				'items'       => $items,
			)
		);
	}

	/** Remember products deleted for good, so "what changed since" can report them (kept 60 days, at most 5000). */
	public static function log_deleted( $post_id, $post = null ) {
		$type = $post ? $post->post_type : get_post_type( $post_id );
		if ( ! in_array( $type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}
		$log             = (array) get_option( 'leocore_connector_deleted', array() );
		$log[ $post_id ] = time();
		$cut             = time() - 60 * DAY_IN_SECONDS;
		$log             = array_filter(
			$log,
			function ( $t ) use ( $cut ) {
				return (int) $t > $cut;
			}
		);
		if ( count( $log ) > 5000 ) {
			asort( $log );
			$log = array_slice( $log, -5000, null, true );
		}
		update_option( 'leocore_connector_deleted', $log, false );
	}

	/**
	 * The one attribute a product with variants varies by: {key, attribute_id, name, options}. Null when it
	 * varies by more than one attribute (the app then does not add variations to it).
	 */
	public static function var_attribute( \WC_Product $p ) {
		$found = array();
		foreach ( $p->get_attributes( 'edit' ) as $key => $a ) {
			if ( $a instanceof \WC_Product_Attribute && $a->get_variation() ) {
				$found[ $key ] = $a;
			}
		}
		if ( 1 !== count( $found ) ) {
			return null;
		}
		$a       = reset( $found );
		$options = array();
		if ( $a->is_taxonomy() ) {
			foreach ( $a->get_options() as $tid ) {
				$t = get_term( (int) $tid, $a->get_name() );
				if ( $t && ! is_wp_error( $t ) ) {
					$options[] = html_entity_decode( $t->name );
				}
			}
			$tax  = get_taxonomy( $a->get_name() );
			$name = $tax ? $tax->labels->singular_name : $a->get_name();
		} else {
			$options = array_values( array_map( 'strval', $a->get_options() ) );
			$name    = $a->get_name();
		}
		return array(
			'key'          => (string) key( $found ),
			'attribute_id' => (int) $a->get_id(),
			'name'         => html_entity_decode( (string) $name ),
			'options'      => $options,
		);
	}

	public static function item( \WC_Product $p, array $links ) {
		$is_var   = $p->is_type( 'variation' );
		$cat_ids  = $is_var ? wc_get_product_cat_ids( $p->get_parent_id() ) : $p->get_category_ids( 'edit' );
		$attrs    = array();
		if ( $is_var ) {
			foreach ( $p->get_attributes( 'edit' ) as $k => $v ) {
				$attrs[ $k ] = (string) $v;
			}
		}
		$modified = $p->get_date_modified( 'edit' );
		return array(
			'id'             => $p->get_id(),
			'parent_id'      => $p->get_parent_id(),
			'type'           => $p->get_type(),
			'sku'            => (string) $p->get_sku( 'edit' ),
			'barcode'        => Fields::get_barcode( $p ),
			'name'           => html_entity_decode( $p->get_name( 'edit' ) ),
			'attributes'     => (object) $attrs,
			'regular_price'  => Fields::get( $p, 'regular_price' ),
			'sale_price'     => Fields::get( $p, 'sale_price' ),
			'sale_from'      => Fields::get( $p, 'sale_from' ),
			'sale_to'        => Fields::get( $p, 'sale_to' ),
			'manage_stock'   => Fields::get( $p, 'manage_stock' ),
			'stock_quantity' => Fields::get( $p, 'stock_quantity' ),
			'stock_status'   => Fields::get( $p, 'stock_status' ),
			'status'         => Fields::get( $p, 'status' ),
			'category_ids'   => array_map( 'intval', (array) $cat_ids ),
			'brand_ids'      => Fields::brand_ids( $p ),
			'image_id'       => (int) $p->get_image_id( 'edit' ),
			'gallery_ids'    => Fields::get( $p, 'gallery_ids' ),
			'var_attribute'  => $p->is_type( 'variable' ) ? self::var_attribute( $p ) : null,
			'modified_gmt'   => $modified ? gmdate( 'Y-m-d\TH:i:s\Z', $modified->getTimestamp() ) : null,
			'links'          => $links,
		);
	}
}
