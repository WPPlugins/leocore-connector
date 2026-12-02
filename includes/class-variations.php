<?php
/**
 * New variations on products that are already on the website, and their undo.
 *
 * add_variations adds 1-50 variations to a product with variants (one variation attribute), each linked
 * to its own code. With "convert", a simple product first becomes a product with variants: its own SKU,
 * prices, stock, barcode and link move to a first variation, so stock sync carries on for that code.
 * Undo moves the new variations to Trash (only while untouched) and, for a converted product, turns it
 * back into the simple product it was. If anything fails part-way, everything done so far is undone at
 * once, so a product is never left half changed.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

class Variations {

	const FIELDS         = array( 'regular_price', 'manage_stock', 'stock_quantity', 'barcode' );
	const CONVERT_FIELDS = array( 'regular_price', 'sale_price', 'sale_from', 'sale_to', 'manage_stock', 'stock_quantity', 'backorders', 'low_stock_amount', 'stock_status', 'barcode' );

	public static function add( array $row, array $run ) {
		$pid     = (int) $row['product_id'];
		$set     = (array) Util::decode( $row['set_json'] );
		$link    = (array) Util::decode( $row['link_json'] );
		$source  = (string) $link['source_id'];
		$vars    = (array) $set['variations'];
		$convert = isset( $set['convert'] ) ? (array) $set['convert'] : null;

		$p = wc_get_product( $pid );
		if ( ! $p || 'trash' === $p->get_status() ) {
			return Applier::result( 'failed:not_found', 'Product no longer exists on the website.' );
		}
		if ( $convert && ! $p->is_type( 'simple' ) ) {
			return Applier::result( 'skipped:conflict', 'The product is no longer a simple product (now ' . $p->get_type() . ').' );
		}
		if ( ! $convert && ! $p->is_type( 'variable' ) ) {
			return Applier::result( 'skipped:conflict', 'The product has no variants (it is ' . $p->get_type() . ').' );
		}

		// 1. Nothing may exist already: no linked code, no SKU or barcode in use.
		$skus     = array();
		$barcodes = array();
		foreach ( $vars as $v ) {
			$existing = Links::product_for( $source, $v['code'] );
			if ( $existing ) {
				return Applier::result( 'skipped:conflict', 'Already on the website: product ' . $existing . ' is linked to code ' . $v['code'] . '.', null, array( 'product_id' => $existing ) );
			}
			if ( ! empty( $v['sku'] ) ) {
				$skus[] = (string) $v['sku'];
			}
			if ( isset( $v['barcode'] ) && '' !== trim( (string) $v['barcode'] ) ) {
				$barcodes[] = trim( (string) $v['barcode'] );
			}
		}
		if ( count( array_unique( array_map( 'strtolower', $skus ) ) ) !== count( $skus ) ) {
			return Applier::result( 'failed:duplicate_sku', 'The same SKU is used twice in these variants.' );
		}
		foreach ( $skus as $sku ) {
			$by_sku = (int) wc_get_product_id_by_sku( $sku );
			if ( $by_sku ) {
				return Applier::result( 'skipped:conflict', 'SKU ' . $sku . ' is already used by product ' . $by_sku . '.', null, array( 'product_id' => $by_sku ) );
			}
		}
		if ( count( array_unique( $barcodes ) ) !== count( $barcodes ) ) {
			return Applier::result( 'failed:duplicate_barcode', 'The same barcode is used twice in these variants.' );
		}
		foreach ( $barcodes as $code ) {
			// The product being converted gives its own barcode to its first variant: that one is no conflict.
			$owner = Fields::barcode_owner( $code, $convert ? array( $pid ) : array() );
			if ( $owner ) {
				return Applier::result( 'skipped:conflict', 'Barcode ' . $code . ' is already used by product ' . $owner . '.', null, array( 'product_id' => $owner ) );
			}
		}

		// 2. Validate every variation value on an unsaved object.
		$probe = new \WC_Product_Variation();
		foreach ( $vars as $v ) {
			foreach ( self::FIELDS as $k ) {
				if ( array_key_exists( $k, $v ) && null !== $v[ $k ] && '' !== $v[ $k ] ) {
					$ok = Fields::validate( $probe, $k, $v[ $k ] );
					if ( true !== $ok ) {
						return Applier::result( 'failed:' . $ok, 'Rejected value for ' . $k . ' (code ' . $v['code'] . ').' );
					}
				}
			}
		}

		// 3. The attribute the product varies by.
		if ( $convert ) {
			$attr_id = (int) $convert['attribute_id'];
			$tax     = $attr_id > 0 ? wc_attribute_taxonomy_name_by_id( $attr_id ) : '';
			if ( $attr_id > 0 && ( ! $tax || ! taxonomy_exists( $tax ) ) ) {
				return Applier::result( 'failed:invalid_attribute', 'The store attribute ' . $attr_id . ' no longer exists.' );
			}
			$attr = new \WC_Product_Attribute();
			$attr->set_visible( true );
			$attr->set_variation( true );
			$attr->set_id( $attr_id );
			$attr->set_name( $attr_id > 0 ? $tax : (string) $convert['attribute'] );
			$key        = $attr_id > 0 ? $tax : sanitize_title( (string) $convert['attribute'] );
			$attr_label = (string) $convert['attribute'];
			$old_opts   = array();
			$orig_attr  = null;
			$values     = array_merge( array( (string) $convert['value'] ), array_map( 'strval', array_column( $vars, 'value' ) ) );
		} else {
			$found = self::variation_attribute( $p );
			if ( ! $found ) {
				return Applier::result( 'failed:unsupported', 'The product varies by more than one attribute; add these variants on the website.' );
			}
			list( $key, $attr ) = $found;
			$orig_attr  = clone $attr;
			$attr       = clone $attr;
			$tax        = $attr->is_taxonomy() ? $attr->get_name() : '';
			$attr_label = $tax ? wc_attribute_label( $tax ) : $attr->get_name();
			$old_opts   = $attr->get_options();
			$values     = array_map( 'strval', array_column( $vars, 'value' ) );
		}

		// Existing options first (nothing is added before every check has passed).
		$stored = array(); // lower(value) => slug or text stored on the variation
		$terms  = array(); // lower(value) => term id
		foreach ( $values as $val ) {
			if ( $tax ) {
				$t = Applier::find_term( $tax, $val );
				if ( $t ) {
					$stored[ strtolower( $val ) ] = $t->slug;
					$terms[ strtolower( $val ) ]  = (int) $t->term_id;
				}
			} else {
				$stored[ strtolower( $val ) ] = $val;
			}
		}
		if ( ! $convert ) {
			$used = array();
			foreach ( $p->get_children() as $cid ) {
				$c = wc_get_product( $cid );
				if ( $c ) {
					$a = $c->get_attributes( 'edit' );
					if ( isset( $a[ $key ] ) && '' !== (string) $a[ $key ] ) {
						$used[ strtolower( (string) $a[ $key ] ) ] = true;
					}
				}
			}
			foreach ( $values as $val ) {
				$s = isset( $stored[ strtolower( $val ) ] ) ? strtolower( $stored[ strtolower( $val ) ] ) : null;
				if ( null !== $s && isset( $used[ $s ] ) ) {
					return Applier::result( 'skipped:conflict', 'The product already has a variant ' . $val . '.' );
				}
			}
		}

		// 4. Apply. Whatever fails from here on is rolled back before the item reports the error.
		$made      = array();
		$new_terms = array();
		$new_ids   = array();
		$added     = array();
		$before    = array( 'options' => $old_opts );
		$changed   = false; // the product itself has been changed
		try {
			if ( $tax ) {
				foreach ( $values as $val ) {
					if ( isset( $terms[ strtolower( $val ) ] ) ) {
						continue;
					}
					$made_term = wp_insert_term( $val, $tax );
					if ( is_wp_error( $made_term ) ) {
						Applier::remove_unused_terms( $tax, $new_ids );
						return Applier::result( 'failed:invalid_attribute', 'Could not add option ' . $val . ': ' . $made_term->get_error_message() );
					}
					$t                            = get_term( (int) $made_term['term_id'], $tax );
					$stored[ strtolower( $val ) ] = $t->slug;
					$terms[ strtolower( $val ) ]  = (int) $t->term_id;
					$new_terms[]                  = $t->name;
					$new_ids[]                    = (int) $t->term_id;
				}
			}
			// Options the product does not have yet (term ids compared as numbers, plain values exactly).
			$want_opts = $tax ? array_values( $terms ) : $values;
			$have      = $tax ? array_map( 'intval', $old_opts ) : array_map( 'strval', $old_opts );
			foreach ( $want_opts as $o ) {
				$o = $tax ? (int) $o : (string) $o;
				if ( ! in_array( $o, $have, true ) ) {
					$added[] = $o;
					$have[]  = $o;
				}
			}
			$attr->set_options( array_merge( $old_opts, $added ) );

			if ( $convert ) {
				$attrs  = $p->get_attributes( 'edit' );
				$before = array(
					'converted'   => true,
					'key'         => $key,
					'sku'         => (string) $p->get_sku( 'edit' ),
					'_link'       => Links::code_for( $source, $pid ),
					// An attribute of the same name the simple product had (e.g. only for display), put back on undo.
					'attr_before' => isset( $attrs[ $key ] ) && $attrs[ $key ] instanceof \WC_Product_Attribute ? self::attribute_data( $attrs[ $key ] ) : null,
				);
				foreach ( self::CONVERT_FIELDS as $k ) {
					$before[ $k ] = Fields::raw( $p, $k );
				}
				// Free the SKU and barcode for the first variation, then change the product's type.
				$changed = true;
				$p->set_sku( '' );
				Fields::set( $p, 'barcode', '' );
				$p->save();
				wp_set_object_terms( $pid, 'variable', 'product_type' );
				wc_delete_product_transients( $pid );
				clean_post_cache( $pid );
				$vp    = new \WC_Product_Variable( $pid );
				$attrs = $vp->get_attributes( 'edit' );
				unset( $attrs[ $key ] );
				$attrs[ $key ] = $attr;
				$vp->set_attributes( $attrs );
				$vp->set_manage_stock( false );
				$vp->save();
				if ( null !== $before['_link'] ) {
					Links::set( $source, $pid, null, '' );
				}

				$first = new \WC_Product_Variation();
				$first->set_parent_id( $pid );
				$first->set_attributes( array( $key => $stored[ strtolower( (string) $convert['value'] ) ] ) );
				$first->set_status( 'publish' );
				if ( '' !== $before['sku'] ) {
					$first->set_sku( $before['sku'] );
				}
				foreach ( self::CONVERT_FIELDS as $k ) {
					if ( null !== $before[ $k ] && '' !== $before[ $k ] ) {
						Fields::set( $first, $k, $before[ $k ], true );
					}
				}
				$fid = (int) $first->save();
				if ( ! $fid ) {
					throw new \RuntimeException( 'The first variation was not saved.' );
				}
				$made[] = array(
					'id'            => $fid,
					'code'          => (string) $before['_link'],
					'value'         => (string) $convert['value'],
					'sku'           => $first->get_sku( 'edit' ),
					'regular_price' => Fields::get( $first, 'regular_price' ),
					'first'         => true,
				);
				if ( null !== $before['_link'] ) {
					Links::set( $source, $fid, $before['_link'], $run['run_id'] );
				}
			} else {
				$changed       = true;
				$attrs         = $p->get_attributes( 'edit' );
				$attrs[ $key ] = $attr;
				$p->set_attributes( $attrs );
				$p->save();
			}

			foreach ( $vars as $v ) {
				$var = new \WC_Product_Variation();
				$var->set_parent_id( $pid );
				$var->set_attributes( array( $key => $stored[ strtolower( (string) $v['value'] ) ] ) );
				$var->set_status( 'publish' );
				if ( ! empty( $v['sku'] ) ) {
					$var->set_sku( (string) $v['sku'] );
				}
				if ( ! empty( $v['image_id'] ) ) {
					$var->set_image_id( (int) $v['image_id'] );
				}
				foreach ( self::FIELDS as $k ) {
					if ( array_key_exists( $k, $v ) && null !== $v[ $k ] && '' !== $v[ $k ] ) {
						Fields::set( $var, $k, $v[ $k ] );
					}
				}
				$vid = (int) $var->save();
				if ( ! $vid ) {
					throw new \RuntimeException( 'A variation was not saved.' );
				}
				$made[] = array(
					'id'            => $vid,
					'code'          => (string) $v['code'],
					'value'         => (string) $v['value'],
					'sku'           => $var->get_sku( 'edit' ),
					'regular_price' => Fields::get( $var, 'regular_price' ),
				);
				Links::set( $source, $vid, (string) $v['code'], $run['run_id'] );
			}
			\WC_Product_Variable::sync( $pid );
			Applier::synced( $pid );
			wc_delete_product_transients( $pid );
		} catch ( \Throwable $e ) {
			$msg = Applier::error_message( $e, 'add_variations #' . $row['op_id'] );
			$msg .= self::roll_back( $pid, $source, $made, $changed ? ( $convert ? $before : $orig_attr ) : null, $key, $tax, $new_ids );
			return Applier::result( 'failed:error', $msg );
		}

		foreach ( $made as $i => $m ) {
			$fresh                   = wc_get_product( $m['id'] );
			$mod                     = $fresh ? $fresh->get_date_modified( 'edit' ) : null;
			$made[ $i ]['_modified'] = $mod ? $mod->getTimestamp() : 0;
		}
		$after = array(
			'type'          => 'variable',
			'variations'    => $made,
			'added_options' => $added,
			'new_options'   => $new_terms,
		);
		$note = $new_terms ? 'New options added to ' . $attr_label . ': ' . implode( ', ', $new_terms ) . '.' : '';
		return Applier::result( 'applied', $note, $before, $after );
	}

	/**
	 * Puts a product back as it was when add_variations failed part-way: the new variations to Trash,
	 * a converted product back to a simple product, the product's options as they were, new store options
	 * removed again while unused.
	 *
	 * @param array|\WC_Product_Attribute|null $restore before-values of a conversion, the original attribute, or null (product not changed yet)
	 * @return string what to add to the item's message
	 */
	private static function roll_back( $pid, $source, array $made, $restore, $key, $tax, array $new_ids ) {
		try {
			foreach ( $made as $m ) {
				Links::set( $source, (int) $m['id'], null, '' );
				$v = wc_get_product( (int) $m['id'] );
				if ( $v && ! empty( $m['first'] ) ) {
					$v->set_sku( '' );
					Fields::set( $v, 'barcode', '' );
					$v->save();
				}
				wp_trash_post( (int) $m['id'] );
			}
			if ( is_array( $restore ) ) {
				self::restore_simple( $pid, $restore, $source );
			} elseif ( $restore instanceof \WC_Product_Attribute ) {
				$p             = wc_get_product( $pid );
				$attrs         = $p->get_attributes( 'edit' );
				$attrs[ $key ] = $restore;
				$p->set_attributes( $attrs );
				$p->save();
			}
			if ( $made || $restore ) {
				\WC_Product_Variable::sync( $pid );
				wc_delete_product_transients( $pid );
			}
			Applier::remove_unused_terms( $tax, $new_ids );
			return $made || $restore ? ' Nothing was kept: the product was put back as it was.' : '';
		} catch ( \Throwable $e ) {
			return ' Putting the product back did not finish (' . Applier::error_message( $e, 'roll back #' . $pid ) . '); please check product ' . $pid . '.';
		}
	}

	/** A product attribute as plain data (kept in the run's history), and back. */
	private static function attribute_data( \WC_Product_Attribute $a ) {
		return array(
			'id'        => (int) $a->get_id(),
			'name'      => (string) $a->get_name(),
			'options'   => array_values( (array) $a->get_options() ),
			'position'  => (int) $a->get_position(),
			'visible'   => (bool) $a->get_visible(),
			'variation' => (bool) $a->get_variation(),
		);
	}

	private static function attribute_from( array $d ) {
		$a = new \WC_Product_Attribute();
		$a->set_id( (int) $d['id'] );
		$a->set_name( (string) $d['name'] );
		$a->set_options( (array) $d['options'] );
		$a->set_position( (int) $d['position'] );
		$a->set_visible( ! empty( $d['visible'] ) );
		$a->set_variation( ! empty( $d['variation'] ) );
		return $a;
	}

	/**
	 * Turn a converted product back into the simple product it was: its type, attribute, SKU, prices,
	 * stock, barcode and link. Returns a warning, or ''.
	 */
	private static function restore_simple( $pid, array $c, $source ) {
		wp_set_object_terms( $pid, 'simple', 'product_type' );
		wc_delete_product_transients( $pid );
		clean_post_cache( $pid );
		$sp    = new \WC_Product_Simple( $pid );
		$attrs = $sp->get_attributes( 'edit' );
		unset( $attrs[ (string) $c['key'] ] );
		if ( ! empty( $c['attr_before'] ) && is_array( $c['attr_before'] ) ) {
			$attrs[ (string) $c['key'] ] = self::attribute_from( $c['attr_before'] );
		}
		$sp->set_attributes( $attrs );
		$warning = '';
		try {
			$sp->set_sku( (string) $c['sku'] );
		} catch ( \WC_Data_Exception $e ) {
			$warning = 'The SKU could not be put back: ' . $e->getMessage();
		}
		foreach ( self::CONVERT_FIELDS as $k ) {
			if ( ! array_key_exists( $k, $c ) || ( 'stock_quantity' === $k && null === $c[ $k ] ) ) {
				continue;
			}
			try {
				Fields::set( $sp, $k, $c[ $k ], true );
			} catch ( \WC_Data_Exception $e ) {
				$warning .= ( $warning ? ' ' : '' ) . 'The ' . $k . ' could not be put back: ' . $e->getMessage();
			}
		}
		$sp->save();
		if ( ! empty( $c['_link'] ) && '' !== $source ) {
			Links::set( $source, $pid, (string) $c['_link'], '' );
		}
		wc_delete_product_transients( $pid );
		return $warning;
	}

	/** Undo of add_variations. */
	public static function remove( array $row ) {
		$pid       = (int) $row['product_id'];
		$set       = (array) Util::decode( $row['set_json'] );
		$link      = (array) Util::decode( $row['link_json'] );
		$source    = isset( $link['source_id'] ) ? (string) $link['source_id'] : '';
		$vars      = isset( $set['variations'] ) ? (array) $set['variations'] : array();
		$converted = ! empty( $set['converted'] ) ? (array) $set['converted'] : null;

		$p = wc_get_product( $pid );
		if ( ! $p || 'trash' === $p->get_status() ) {
			return Applier::result( 'skipped:unchanged', 'Already gone from the website.' );
		}

		// Everything is checked first: nothing is undone halfway. A variant counts as changed when its SKU
		// or price differs from what was added; stock changes (orders, later stock syncs) do not count.
		$ids = array();
		foreach ( $vars as $m ) {
			$m = (array) $m;
			$v = wc_get_product( (int) $m['id'] );
			if ( ! $v || 'trash' === $v->get_status() ) {
				continue;
			}
			if ( ( isset( $m['sku'] ) && (string) $v->get_sku( 'edit' ) !== (string) $m['sku'] )
				|| ( array_key_exists( 'regular_price', $m ) && ! Fields::same( 'regular_price', Fields::get( $v, 'regular_price' ), $m['regular_price'] ) ) ) {
				return Applier::result( 'skipped:conflict', 'Variant ' . $m['value'] . ' was changed on the website since it was added; left as it is.' );
			}
			$ids[ (int) $m['id'] ] = $m;
		}
		if ( $converted ) {
			if ( ! $p->is_type( 'variable' ) ) {
				return Applier::result( 'skipped:conflict', 'The product is no longer a product with variants; left as it is.' );
			}
			foreach ( $p->get_children() as $cid ) {
				if ( ! isset( $ids[ (int) $cid ] ) ) {
					return Applier::result( 'skipped:conflict', 'The product has other variants now; left as it is.' );
				}
			}
		}

		foreach ( $ids as $vid => $m ) {
			if ( $converted && ! empty( $m['first'] ) ) {
				// The product gets its own SKU and barcode back.
				$v = wc_get_product( $vid );
				$v->set_sku( '' );
				Fields::set( $v, 'barcode', '' );
				$v->save();
			}
			if ( ! wp_trash_post( $vid ) ) {
				return Applier::result( 'failed:error', 'WordPress could not move variant ' . $m['value'] . ' to Trash.' );
			}
			if ( '' !== $source ) {
				Links::set( $source, $vid, null, '' );
			}
		}

		if ( $converted ) {
			$warning = self::restore_simple( $pid, $converted, $source );
			return Applier::result( $warning ? 'applied_with_warning' : 'applied', $warning, array( 'type' => 'variable' ), array( 'type' => 'simple' ) );
		}

		// Options added for these variants are taken off the product again (the store keeps the options
		// themselves), unless a variant still on the product uses one, e.g. one added by hand since.
		$added = isset( $set['added_options'] ) ? (array) $set['added_options'] : array();
		$found = self::variation_attribute( $p );
		if ( $found && $added ) {
			list( $key, $attr ) = $found;
			$attr   = clone $attr;
			$is_tax = $attr->is_taxonomy();
			$in_use = array();
			foreach ( $p->get_children() as $cid ) {
				if ( isset( $ids[ (int) $cid ] ) ) {
					continue;
				}
				$c = wc_get_product( $cid );
				if ( ! $c || 'trash' === $c->get_status() ) {
					continue;
				}
				$a   = $c->get_attributes( 'edit' );
				$val = isset( $a[ $key ] ) ? (string) $a[ $key ] : '';
				if ( '' === $val ) {
					continue;
				}
				if ( $is_tax ) {
					$t = get_term_by( 'slug', $val, $attr->get_name() );
					if ( $t ) {
						$in_use[] = (int) $t->term_id;
					}
				} else {
					$in_use[] = strtolower( $val );
				}
			}
			$drop = $is_tax ? array_map( 'intval', $added ) : array_map( 'strval', $added );
			$keep = array();
			foreach ( $attr->get_options() as $o ) {
				$cmp = $is_tax ? (int) $o : (string) $o;
				if ( ! in_array( $cmp, $drop, true ) || in_array( $is_tax ? $cmp : strtolower( $cmp ), $in_use, true ) ) {
					$keep[] = $o;
				}
			}
			$attr->set_options( $keep );
			$attrs         = $p->get_attributes( 'edit' );
			$attrs[ $key ] = $attr;
			$p->set_attributes( $attrs );
			$p->save();
		}
		\WC_Product_Variable::sync( $pid );
		wc_delete_product_transients( $pid );
		return Applier::result( 'applied', '', array( 'variations' => count( $ids ) ), array( 'variations' => 0 ) );
	}

	/** [key, WC_Product_Attribute] of the one attribute the product varies by; null when there is not exactly one. */
	public static function variation_attribute( \WC_Product $p ) {
		$found = array();
		foreach ( $p->get_attributes( 'edit' ) as $key => $a ) {
			if ( $a instanceof \WC_Product_Attribute && $a->get_variation() ) {
				$found[ $key ] = $a;
			}
		}
		if ( 1 !== count( $found ) ) {
			return null;
		}
		return array( (string) key( $found ), reset( $found ) );
	}
}
