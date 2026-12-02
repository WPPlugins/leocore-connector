<?php
/**
 * What the app's SEO check needs beyond the catalogue: description lengths, pictures without alt text and
 * each product's web address. Read-only.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads the posts and post meta tables in pages of up to 500 products for one request; nothing to cache between requests.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Seo {

	/** REST: GET /seo?page=1&per_page=500 (products with variants count once; variants are not listed). */
	public static function rest_check( \WP_REST_Request $r ) {
		global $wpdb;

		$per_page = min( 500, max( 1, (int) ( $r->get_param( 'per_page' ) ? $r->get_param( 'per_page' ) : 500 ) ) );
		$page     = max( 1, (int) ( $r->get_param( 'page' ) ? $r->get_param( 'page' ) : 1 ) );
		$status_placeholders = implode( ',', array_fill( 0, count( Catalogue::STATUSES ), '%s' ) );

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = 'product' AND post_status IN ($status_placeholders)", ...array_merge( array( $wpdb->posts ), Catalogue::STATUSES ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $status_placeholders is one %s per status.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_name, post_content, post_excerpt FROM %i WHERE post_type = 'product' AND post_status IN ($status_placeholders) ORDER BY ID ASC LIMIT %d OFFSET %d", ...array_merge( array( $wpdb->posts ), Catalogue::STATUSES, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $status_placeholders is one %s per status; the values are passed in the same order.

		$ids = array_map( 'intval', wp_list_pluck( $rows, 'ID' ) );
		if ( $ids ) {
			update_meta_cache( 'post', $ids );
		}
		$pictures = array();
		$all      = array();
		foreach ( $ids as $id ) {
			$list            = array_merge( array( get_post_meta( $id, '_thumbnail_id', true ) ), explode( ',', (string) get_post_meta( $id, '_product_image_gallery', true ) ) );
			$pictures[ $id ] = array_values( array_unique( array_filter( array_map( 'intval', $list ) ) ) );
			$all             = array_merge( $all, $pictures[ $id ] );
		}
		if ( $all ) {
			update_meta_cache( 'post', array_values( array_unique( $all ) ) );
		}

		$plugin = self::plugin();
		$items  = array();
		foreach ( $rows as $row ) {
			$id      = (int) $row['ID'];
			$no_alt  = 0;
			foreach ( $pictures[ $id ] as $pic ) {
				if ( '' === trim( (string) get_post_meta( $pic, '_wp_attachment_image_alt', true ) ) ) {
					++$no_alt;
				}
			}
			$item = array(
				'id'                      => $id,
				'slug'                    => urldecode( (string) $row['post_name'] ),
				'description_words'       => self::words( $row['post_content'] ),
				'short_description_words' => self::words( $row['post_excerpt'] ),
				'pictures'                => count( $pictures[ $id ] ),
				'pictures_without_alt'    => $no_alt,
				'summary'                 => self::summary( $row ),
			);
			if ( '' !== $plugin ) {
				foreach ( self::FIELDS as $f ) {
					$item[ $f ] = (string) get_post_meta( $id, self::META[ $plugin ][ $f ], true );
				}
			}
			$items[] = $item;
		}

		return rest_ensure_response(
			array(
				'page'                => $page,
				'per_page'            => $per_page,
				'total'               => $total,
				'pages'               => (int) ceil( $total / $per_page ),
				'default_category_id' => (int) get_option( 'default_product_cat', 0 ),
				'seo_plugin'          => $plugin,
				'items'               => $items,
			)
		);
	}

	/** SEO fields an `update` item may set: written into the store's SEO plugin (Yoast SEO or Rank Math). */
	const FIELDS = array( 'seo_title', 'seo_description', 'focus_keyword' );

	/** Longest value kept per field (characters). */
	const MAX = array(
		'seo_title'       => 200,
		'seo_description' => 320,
		'focus_keyword'   => 100,
	);

	/** Where each SEO plugin keeps the fields (product post meta). */
	const META = array(
		'yoast'     => array(
			'seo_title'       => '_yoast_wpseo_title',
			'seo_description' => '_yoast_wpseo_metadesc',
			'focus_keyword'   => '_yoast_wpseo_focuskw',
		),
		'rank_math' => array(
			'seo_title'       => 'rank_math_title',
			'seo_description' => 'rank_math_description',
			'focus_keyword'   => 'rank_math_focus_keyword',
		),
	);

	/** The active SEO plugin LeoCore can write to: 'yoast', 'rank_math' or '' (none). */
	public static function plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( '\RankMath' ) ) {
			return 'rank_math';
		}
		return '';
	}

	/** The meta key of a field in the active SEO plugin, or '' when there is none. */
	public static function meta_key( $field ) {
		$plugin = self::plugin();
		return '' !== $plugin && isset( self::META[ $plugin ][ $field ] ) ? self::META[ $plugin ][ $field ] : '';
	}

	/** A product's value of an SEO field ('' when not set, for a variation or without an SEO plugin). */
	public static function get( \WC_Product $p, $field ) {
		$key = self::meta_key( $field );
		if ( '' === $key || $p->is_type( 'variation' ) ) {
			return '';
		}
		return (string) $p->get_meta( $key, true, 'edit' );
	}

	/** @return true|string error code */
	public static function validate( \WC_Product $p, $field, $v ) {
		if ( '' === self::plugin() ) {
			return 'no_seo_plugin';
		}
		if ( $p->is_type( 'variation' ) ) {
			return 'not_for_variation';
		}
		return ( is_string( $v ) && mb_strlen( $v ) <= self::MAX[ $field ] ) ? true : 'invalid_seo_text';
	}

	/** Sets a field on the product object; the caller saves it. An empty value removes it (the SEO plugin's default applies). */
	public static function set( \WC_Product $p, $field, $v ) {
		$key = self::meta_key( $field );
		if ( '' === $key ) {
			return;
		}
		$v = trim( (string) $v );
		if ( '' === $v ) {
			$p->delete_meta_data( $key );
		} else {
			$p->update_meta_data( $key, $v );
		}
	}

	/** Plain text of a product's short description, else its description, for a meta description (at most 400 characters). */
	private static function summary( array $row ) {
		foreach ( array( 'post_excerpt', 'post_content' ) as $k ) {
			$text = Util::clean_text( html_entity_decode( strip_shortcodes( (string) $row[ $k ] ), ENT_QUOTES, 'UTF-8' ) );
			if ( '' !== $text ) {
				return mb_substr( $text, 0, 400 );
			}
		}
		return '';
	}

	/** Words of text shown to shoppers (HTML and shortcodes left out; works for Arabic too). */
	private static function words( $html ) {
		$text = trim( wp_strip_all_tags( strip_shortcodes( (string) $html ) ) );
		return '' === $text ? 0 : count( preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) );
	}
}
