<?php
/**
 * Links between a source system's product code and a WooCommerce product.
 * One code maps to one product and one product to one code, per source.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Links {

	const META_KEY = '_leocore_source_code';

	public static function valid_source( $s ) {
		return is_string( $s ) && preg_match( '/^[a-z0-9][a-z0-9_\-]{0,99}$/', $s );
	}

	/** @return array<int, array<int, array{source_id:string, code:string}>> */
	public static function for_products( array $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT source_id, source_code, product_id FROM %i WHERE product_id IN ($placeholders)", ...array_merge( array( Install::table( 'links' ) ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is one %d per id.
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['product_id'] ][] = array(
				'source_id' => $row['source_id'],
				'code'      => $row['source_code'],
			);
		}
		return $out;
	}

	/** Product currently linked to a code for a source, or 0. Ignores products in Trash. */
	public static function product_for( $source_id, $code ) {
		global $wpdb;
		$pid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT product_id FROM %i WHERE source_id = %s AND source_code = %s', Install::table( 'links' ), $source_id, $code ) );
		if ( ! $pid ) {
			return 0;
		}
		$status = get_post_status( $pid );
		if ( false === $status || 'trash' === $status ) {
			return 0;
		}
		// A variation whose product is in Trash counts as gone too.
		$parent = (int) wp_get_post_parent_id( $pid );
		if ( $parent && 'product_variation' === get_post_type( $pid ) ) {
			$ps = get_post_status( $parent );
			if ( false === $ps || 'trash' === $ps ) {
				return 0;
			}
		}
		return $pid;
	}

	/** Current code linked to a product for a source, or null. */
	public static function code_for( $source_id, $product_id ) {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( 'SELECT source_code FROM %i WHERE source_id = %s AND product_id = %d', Install::table( 'links' ), $source_id, $product_id ) );
		return null === $v ? null : (string) $v;
	}

	/** Product holding a code for a source (Trash included), or 0. */
	public static function holder( $source_id, $code ) {
		global $wpdb;
		if ( null === $code || '' === $code ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT product_id FROM %i WHERE source_id = %s AND source_code = %s', Install::table( 'links' ), $source_id, $code ) );
	}

	/**
	 * Point a product at a code (or remove its link when $code is null).
	 * Any other product holding the same code loses it (and its custom field).
	 *
	 * @return int the other product that held the code until now, or 0
	 */
	public static function set( $source_id, $product_id, $code, $run_id ) {
		global $wpdb;
		$t    = Install::table( 'links' );
		$prev = 0;
		$wpdb->delete(
			$t,
			array(
				'source_id'  => $source_id,
				'product_id' => $product_id,
			)
		);
		if ( null !== $code && '' !== $code ) {
			$prev = self::holder( $source_id, $code );
			if ( $prev === (int) $product_id ) {
				$prev = 0;
			}
			if ( $prev ) {
				self::write_meta( $prev, null );
			}
			$wpdb->delete(
				$t,
				array(
					'source_id'   => $source_id,
					'source_code' => $code,
				)
			);
			$wpdb->insert(
				$t,
				array(
					'source_id'   => $source_id,
					'source_code' => $code,
					'product_id'  => $product_id,
					'created_run' => $run_id,
					'created_at'  => Util::now(),
				)
			);
		}
		self::write_meta( $product_id, $code );
		return $prev;
	}

	/** The optional custom field showing the linked code on the product. */
	private static function write_meta( $product_id, $code ) {
		$clear = null === $code || '' === $code;
		if ( ! $clear && 'yes' !== get_option( 'leocore_connector_link_meta', 'yes' ) ) {
			return;
		}
		$p = wc_get_product( $product_id );
		if ( ! $p ) {
			return;
		}
		if ( $clear ) {
			// Removed even when the option is off now (it may date from when it was on); nothing to save if absent.
			if ( ! $p->meta_exists( self::META_KEY ) ) {
				return;
			}
			$p->delete_meta_data( self::META_KEY );
		} else {
			$p->update_meta_data( self::META_KEY, $code );
		}
		$p->save_meta_data();
	}

	/** REST: GET /links?source_id=x&page=1 */
	public static function rest_list( \WP_REST_Request $r ) {
		global $wpdb;
		$source = (string) $r->get_param( 'source_id' );
		if ( ! self::valid_source( $source ) ) {
			return new \WP_Error( 'leocore_bad_source', 'source_id is required.', array( 'status' => 400 ) );
		}
		$page  = max( 1, (int) $r->get_param( 'page' ) );
		$per   = 2000;
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source_id = %s', Install::table( 'links' ), $source ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT source_code AS code, product_id FROM %i WHERE source_id = %s ORDER BY source_code LIMIT %d OFFSET %d', Install::table( 'links' ), $source, $per, ( $page - 1 ) * $per ), ARRAY_A );
		foreach ( $rows as &$row ) {
			$row['product_id'] = (int) $row['product_id'];
		}
		return rest_ensure_response(
			array(
				'page'  => $page,
				'pages' => (int) ceil( $total / $per ),
				'total' => $total,
				'links' => $rows,
			)
		);
	}
}
