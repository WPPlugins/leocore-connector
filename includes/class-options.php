<?php
/**
 * Tidying a store attribute's options: one option that means the same as another ("5 Litres" and
 * "5 Liters") is replaced on every product and variation that uses it, and removed once unused.
 * Everything is recorded so the run can be undone: options are recreated with the same name and
 * slug, and each product gets back exactly the options and variation values it had.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

class Options {

	/** Taxonomy (pa_*) of a store attribute id, or ''. */
	private static function tax( $attribute_id ) {
		$tax = wc_attribute_taxonomy_name_by_id( (int) $attribute_id );
		return ( $tax && taxonomy_exists( $tax ) ) ? $tax : '';
	}

	/** Slugs of the given option ids in the order given (unknown ids are left out). */
	private static function slugs( $tax, array $ids ) {
		$out = array();
		foreach ( $ids as $id ) {
			$t = get_term( (int) $id, $tax );
			if ( $t && ! is_wp_error( $t ) ) {
				$out[] = $t->slug;
			}
		}
		return $out;
	}

	/** The variations of a variable product with their attribute values, keyed by variation id. */
	private static function variation_values( \WC_Product $p ) {
		$out = array();
		if ( ! $p->is_type( 'variable' ) ) {
			return $out;
		}
		foreach ( $p->get_children() as $vid ) {
			$v = wc_get_product( $vid );
			if ( $v ) {
				$out[ (int) $vid ] = $v->get_attributes();
			}
		}
		return $out;
	}

	/** True when two variations would end up with the same values (and so be the same choice for shoppers). */
	private static function has_twins( array $values ) {
		$seen = array();
		foreach ( $values as $attrs ) {
			ksort( $attrs );
			if ( in_array( '', $attrs, true ) ) {
				continue; // "Any ..." variations are left out of the comparison.
			}
			$key = wp_json_encode( $attrs );
			if ( isset( $seen[ $key ] ) ) {
				return true;
			}
			$seen[ $key ] = true;
		}
		return false;
	}

	/** Set a product's options of one attribute (term ids), keeping the attribute's other settings. */
	private static function set_product_options( \WC_Product $p, $tax, array $term_ids ) {
		$ids   = array_values( array_unique( array_map( 'intval', $term_ids ) ) );
		$attrs = $p->get_attributes();
		// A copy: changing the attribute object WooCommerce handed out would not count as a change on save.
		$a = clone $attrs[ $tax ];
		$a->set_options( $ids );
		$attrs[ $tax ] = $a;
		$p->set_attributes( $attrs );
		$p->save();
		// The product's links to the options themselves (what shop filters and option counts use).
		wp_set_object_terms( $p->get_id(), $ids, $tax );
	}

	/** merge_option: on one product, options "from" become option "to". */
	public static function merge( array $row ) {
		$set  = (array) Util::decode( $row['set_json'] );
		$tax  = self::tax( $set['attribute_id'] );
		$pid  = (int) $row['product_id'];
		$from = array_map( 'intval', (array) $set['from'] );
		$to   = get_term( (int) $set['to'], $tax );
		if ( '' === $tax || ! $to || is_wp_error( $to ) ) {
			return Applier::result( 'failed:not_found', 'The attribute or the option to keep no longer exists.' );
		}
		$from_slugs = self::slugs( $tax, $from );
		$p          = wc_get_product( $pid );
		if ( ! $p || 'trash' === $p->get_status() ) {
			return Applier::result( 'failed:not_found', 'Product no longer exists on the website.' );
		}
		$attrs = $p->get_attributes();
		if ( ! isset( $attrs[ $tax ] ) || ! $attrs[ $tax ]->is_taxonomy() ) {
			return Applier::result( 'skipped:unchanged', 'The product no longer uses this attribute.' );
		}
		$opts = array_map( 'intval', $attrs[ $tax ]->get_options() );
		if ( ! array_intersect( $opts, $from ) ) {
			return Applier::result( 'skipped:unchanged', 'The product no longer uses these options.' );
		}

		// New option list: each merged option is replaced in place by the one kept.
		$new = array();
		foreach ( $opts as $id ) {
			$new[] = in_array( $id, $from, true ) ? (int) $to->term_id : $id;
		}
		$new = array_values( array_unique( $new ) );

		// Variations that use a merged option, and a check that no two variations become the same.
		$values  = self::variation_values( $p );
		$changed = array();
		foreach ( $values as $vid => $va ) {
			if ( isset( $va[ $tax ] ) && in_array( $va[ $tax ], $from_slugs, true ) ) {
				$changed[ $vid ]       = $va[ $tax ];
				$values[ $vid ][ $tax ] = $to->slug;
			}
		}
		if ( self::has_twins( $values ) ) {
			return Applier::result( 'skipped:conflict', 'Two variants of this product would become the same; left as it is.' );
		}

		$before = array(
			'options'    => self::slugs( $tax, $opts ),
			'variations' => (object) $changed,
		);
		self::set_product_options( $p, $tax, $new );
		foreach ( array_keys( $changed ) as $vid ) {
			$v  = wc_get_product( $vid );
			$va = $v->get_attributes();
			$va[ $tax ] = $to->slug;
			$v->set_attributes( $va );
			$v->save();
		}
		if ( $p->is_type( 'variable' ) ) {
			\WC_Product_Variable::sync( $pid );
		}
		wc_delete_product_transients( $pid );
		$after = array(
			'options'    => self::slugs( $tax, $new ),
			'variations' => count( $changed ),
		);
		return Applier::result( 'applied', '', $before, $after );
	}

	/** delete_option: remove options that no product uses any more; options still in use are kept. */
	public static function delete_unused( array $row ) {
		$set     = (array) Util::decode( $row['set_json'] );
		$tax     = self::tax( $set['attribute_id'] );
		$deleted = array();
		$kept    = array();
		if ( '' === $tax ) {
			return Applier::result( 'failed:not_found', 'The attribute no longer exists.' );
		}
		foreach ( (array) $set['term_ids'] as $id ) {
			$t = get_term( (int) $id, $tax );
			if ( ! $t || is_wp_error( $t ) ) {
				continue;
			}
			$used = get_objects_in_term( (int) $t->term_id, $tax );
			if ( ! is_wp_error( $used ) && count( $used ) > 0 ) {
				$kept[] = $t->name;
				continue;
			}
			$deleted[] = array(
				'name'        => $t->name,
				'slug'        => $t->slug,
				'description' => $t->description,
			);
			wp_delete_term( (int) $t->term_id, $tax );
		}
		$msg = $kept ? 'Still used by some products, so kept: ' . implode( ', ', $kept ) . '.' : '';
		if ( ! $deleted ) {
			return Applier::result( $kept ? 'skipped:conflict' : 'skipped:unchanged', $msg );
		}
		return Applier::result( $kept ? 'applied_with_warning' : 'applied', $msg, array( 'deleted' => $deleted ), array( 'deleted' => count( $deleted ) ) );
	}

	/** Undo of delete_option: bring the options back with the same name and slug. */
	public static function recreate( array $row ) {
		$set  = (array) Util::decode( $row['set_json'] );
		$tax  = self::tax( $set['attribute_id'] );
		$made = 0;
		if ( '' === $tax ) {
			return Applier::result( 'failed:not_found', 'The attribute no longer exists.' );
		}
		foreach ( (array) $set['terms'] as $t ) {
			if ( get_term_by( 'slug', $t['slug'], $tax ) ) {
				continue;
			}
			$r = wp_insert_term(
				$t['name'],
				$tax,
				array(
					'slug'        => $t['slug'],
					'description' => isset( $t['description'] ) ? $t['description'] : '',
				)
			);
			if ( ! is_wp_error( $r ) ) {
				++$made;
			}
		}
		return Applier::result( $made ? 'applied' : 'skipped:unchanged', '', null, array( 'recreated' => $made ) );
	}

	/** Undo of merge_option: the product gets back the options and variation values it had. */
	public static function restore( array $row ) {
		$set    = (array) Util::decode( $row['set_json'] );
		$expect = (array) Util::decode( $row['expect_json'] );
		$tax    = self::tax( $set['attribute_id'] );
		$pid    = (int) $row['product_id'];
		$p      = wc_get_product( $pid );
		if ( '' === $tax || ! $p || 'trash' === $p->get_status() ) {
			return Applier::result( 'failed:not_found', 'Product or attribute no longer exists.' );
		}
		$attrs = $p->get_attributes();
		if ( ! isset( $attrs[ $tax ] ) ) {
			return Applier::result( 'skipped:conflict', 'The product no longer uses this attribute; left as it is.' );
		}
		$live = self::slugs( $tax, array_map( 'intval', $attrs[ $tax ]->get_options() ) );
		// Compared as sets: WooCommerce may list a product's options in a different order than they were saved.
		$want = (array) ( isset( $expect['options'] ) ? $expect['options'] : array() );
		$have = $live;
		sort( $want );
		sort( $have );
		if ( isset( $expect['options'] ) && $have !== $want ) {
			return Applier::result( 'skipped:conflict', 'Changed on the website since; left as it is.' );
		}
		$ids = array();
		foreach ( (array) $set['options'] as $slug ) {
			$t = get_term_by( 'slug', $slug, $tax );
			if ( ! $t ) {
				return Applier::result( 'failed:not_found', 'Option ' . $slug . ' could not be found to put back.' );
			}
			$ids[] = (int) $t->term_id;
		}
		self::set_product_options( $p, $tax, $ids );
		foreach ( (array) $set['variations'] as $vid => $slug ) {
			$v = wc_get_product( (int) $vid );
			if ( ! $v ) {
				continue;
			}
			$va         = $v->get_attributes();
			$va[ $tax ] = (string) $slug;
			$v->set_attributes( $va );
			$v->save();
		}
		if ( $p->is_type( 'variable' ) ) {
			\WC_Product_Variable::sync( $pid );
		}
		wc_delete_product_transients( $pid );
		return Applier::result( 'applied', '', array( 'options' => $live ), array( 'options' => $set['options'] ) );
	}

	// ------------------------------------------------------------ creating categories, attributes, options

	/** create_category: a new product category (under parent_id, 0 = top level), unless one with that name is already there. */
	public static function create_category( array $row ) {
		$set    = (array) Util::decode( $row['set_json'] );
		$name   = (string) $set['name'];
		$parent = (int) $set['parent_id'];
		foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'parent' => $parent ) ) as $t ) {
			if ( 0 === strcasecmp( html_entity_decode( $t->name ), $name ) ) {
				return Applier::result( 'skipped:unchanged', 'Category ' . $t->name . ' is already there.', null, array( 'id' => (int) $t->term_id, 'created' => false ) );
			}
		}
		$r = wp_insert_term( $name, 'product_cat', array( 'parent' => $parent ) );
		if ( is_wp_error( $r ) ) {
			return Applier::result( 'failed:invalid', $r->get_error_message() );
		}
		return Applier::result( 'applied', '', null, array( 'id' => (int) $r['term_id'], 'tax' => 'product_cat', 'created' => true ) );
	}

	/** create_brand: a new brand (WooCommerce Brands), unless one with that name is already there. */
	public static function create_brand( array $row ) {
		$set  = (array) Util::decode( $row['set_json'] );
		$name = (string) $set['name'];
		$tax  = Fields::brand_taxonomy();
		if ( '' === $tax ) {
			return Applier::result( 'failed:not_found', 'This store has no brands.' );
		}
		foreach ( get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) ) as $t ) {
			if ( 0 === strcasecmp( html_entity_decode( $t->name ), $name ) ) {
				return Applier::result( 'skipped:unchanged', 'Brand ' . $t->name . ' is already there.', null, array( 'id' => (int) $t->term_id, 'created' => false ) );
			}
		}
		$r = wp_insert_term( $name, $tax );
		if ( is_wp_error( $r ) ) {
			return Applier::result( 'failed:invalid', $r->get_error_message() );
		}
		return Applier::result( 'applied', '', null, array( 'id' => (int) $r['term_id'], 'tax' => $tax, 'created' => true ) );
	}

	/** create_attribute: a new store attribute (Products > Attributes), unless one with that name or slug exists. */
	public static function create_attribute( array $row ) {
		$set  = (array) Util::decode( $row['set_json'] );
		$name = (string) $set['name'];
		$slug = wc_sanitize_taxonomy_name( $name );
		foreach ( wc_get_attribute_taxonomies() as $a ) {
			if ( 0 === strcasecmp( html_entity_decode( $a->attribute_label ), $name ) || $a->attribute_name === $slug ) {
				return Applier::result( 'skipped:unchanged', 'Attribute ' . $a->attribute_label . ' is already there.', null, array( 'id' => (int) $a->attribute_id, 'created' => false ) );
			}
		}
		if ( strlen( $slug ) > 28 ) {
			$slug = substr( $slug, 0, 28 );
		}
		$id = wc_create_attribute(
			array(
				'name'         => $name,
				'slug'         => $slug,
				'type'         => 'select',
				'order_by'     => 'menu_order',
				'has_archives' => false,
			)
		);
		if ( is_wp_error( $id ) ) {
			return Applier::result( 'failed:invalid', $id->get_error_message() );
		}
		return Applier::result( 'applied', '', null, array( 'id' => (int) $id, 'tax' => wc_attribute_taxonomy_name( $slug ), 'created' => true ) );
	}

	/** create_option: a new option of a store attribute, unless it has one with that name (or slug) already. */
	public static function create_option( array $row ) {
		$set = (array) Util::decode( $row['set_json'] );
		$tax = wc_attribute_taxonomy_name_by_id( (int) $set['attribute_id'] );
		if ( ! $tax ) {
			return Applier::result( 'failed:not_found', 'The attribute no longer exists.' );
		}
		if ( ! taxonomy_exists( $tax ) ) {
			register_taxonomy( $tax, array( 'product' ), array( 'hierarchical' => false, 'show_ui' => false, 'query_var' => false, 'rewrite' => false ) );
		}
		$name = (string) $set['name'];
		foreach ( get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) ) as $t ) {
			if ( 0 === strcasecmp( html_entity_decode( $t->name ), $name ) || $t->slug === sanitize_title( $name ) ) {
				return Applier::result( 'skipped:unchanged', 'Option ' . $t->name . ' is already there.', null, array( 'id' => (int) $t->term_id, 'created' => false ) );
			}
		}
		$r = wp_insert_term( $name, $tax );
		if ( is_wp_error( $r ) ) {
			return Applier::result( 'failed:invalid', $r->get_error_message() );
		}
		return Applier::result( 'applied', '', null, array( 'id' => (int) $r['term_id'], 'tax' => $tax, 'created' => true ) );
	}

	/** Products (not in Trash) that use a term. */
	public static function used_by( $id, $tax ) {
		$ids = get_objects_in_term( (int) $id, $tax );
		if ( is_wp_error( $ids ) ) {
			return array();
		}
		return array_values(
			array_filter(
				$ids,
				function ( $pid ) {
					$st = get_post_status( (int) $pid );
					return $st && 'trash' !== $st;
				}
			)
		);
	}

	/** Undo of a create_*: removed only while nothing uses it (no products, no sub-categories, no options in use). */
	public static function remove_created( array $row ) {
		$set  = (array) Util::decode( $row['set_json'] );
		$kind = (string) $set['kind'];
		$id   = (int) $set['id'];
		if ( 'create_attribute' === $kind ) {
			$a = wc_get_attribute( $id );
			if ( ! $a ) {
				return Applier::result( 'skipped:unchanged', 'Already gone.' );
			}
			$terms = get_terms( array( 'taxonomy' => $a->slug, 'hide_empty' => false ) );
			foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
				if ( self::used_by( (int) $t->term_id, $a->slug ) ) {
					return Applier::result( 'skipped:conflict', 'Attribute ' . $a->name . ' is in use by products now; left as it is.' );
				}
			}
			wc_delete_attribute( $id );
			return Applier::result( 'applied', '', null, array( 'removed' => $a->name ) );
		}
		$tax = (string) $set['tax'];
		$t   = get_term( $id, $tax );
		if ( ! $t || is_wp_error( $t ) ) {
			return Applier::result( 'skipped:unchanged', 'Already gone.' );
		}
		if ( self::used_by( $id, $tax ) ) {
			return Applier::result( 'skipped:conflict', $t->name . ' is in use by products now; left as it is.' );
		}
		if ( 'product_cat' === $tax && get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'parent' => $id, 'fields' => 'ids' ) ) ) {
			return Applier::result( 'skipped:conflict', 'Category ' . $t->name . ' has sub-categories now; left as it is.' );
		}
		wp_delete_term( $id, $tax );
		return Applier::result( 'applied', '', null, array( 'removed' => $t->name ) );
	}
}
