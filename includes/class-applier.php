<?php
/**
 * Applies one run item to one product through WooCommerce CRUD.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

class Applier {

	/**
	 * @param array $row  run_items row
	 * @param array $run  runs row
	 * @return array{status:string,message:string,before:?array,after:?array}
	 */
	public static function apply( array $row, array $run ) {
		// Pictures put on a product get its name as alt text where they have none (not while undoing).
		Media::$fill_alt = ! ( isset( $run['type'] ) && 'undo' === $run['type'] );
		try {
			return self::apply_inner( $row, $run );
		} catch ( \Throwable $e ) {
			return self::result( 'failed:error', self::error_message( $e, $row['op'] . ' #' . $row['op_id'] ) );
		} finally {
			Media::$fill_alt = false;
		}
	}

	/**
	 * A message for an unexpected error that is safe to send to a device: WooCommerce's own validation
	 * messages (e.g. a duplicated SKU) as they are, anything else only as a short reference that is
	 * logged with its details when WP_DEBUG is on.
	 */
	public static function error_message( \Throwable $e, $context ) {
		if ( $e instanceof \WC_Data_Exception ) {
			return wp_strip_all_tags( $e->getMessage() );
		}
		$ref = Util::error_ref( $context, get_class( $e ) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
		return 'Unexpected error on the store (reference ' . $ref . ').';
	}

	private static function apply_inner( array $row, array $run ) {
		if ( 'create_product' === $row['op'] ) {
			return self::create( $row, $run );
		}
		if ( 'create_variable' === $row['op'] ) {
			return self::create_variable( $row, $run );
		}
		if ( 'merge_option' === $row['op'] ) {
			return Options::merge( $row );
		}
		if ( 'delete_option' === $row['op'] ) {
			return Options::delete_unused( $row );
		}
		if ( 'recreate_option' === $row['op'] ) {
			return Options::recreate( $row );
		}
		if ( 'restore_option' === $row['op'] ) {
			return Options::restore( $row );
		}
		if ( 'create_category' === $row['op'] ) {
			return Options::create_category( $row );
		}
		if ( 'create_brand' === $row['op'] ) {
			return Options::create_brand( $row );
		}
		if ( 'create_attribute' === $row['op'] ) {
			return Options::create_attribute( $row );
		}
		if ( 'create_option' === $row['op'] ) {
			return Options::create_option( $row );
		}
		if ( 'remove_created' === $row['op'] ) {
			return Options::remove_created( $row );
		}
		if ( 'trash_created' === $row['op'] ) {
			return self::trash_created( $row );
		}
		if ( 'add_variations' === $row['op'] ) {
			return Variations::add( $row, $run );
		}
		if ( 'remove_variations' === $row['op'] ) {
			return Variations::remove( $row );
		}
		if ( 'fill_alt' === $row['op'] ) {
			return Media::apply_fill_alt( $row );
		}
		if ( 'clear_alt' === $row['op'] ) {
			return Media::apply_clear_alt( $row );
		}
		$pid     = (int) $row['product_id'];
		$product = wc_get_product( $pid );
		if ( ! $product || 'trash' === $product->get_status() ) {
			return self::result( 'failed:not_found', 'Product no longer exists on the website.' );
		}

		$set    = (array) Util::decode( $row['set_json'] );
		$expect = (array) Util::decode( $row['expect_json'] );
		$link   = Util::decode( $row['link_json'] );
		// An undo writes back the product's own earlier values exactly as they were.
		$undo = isset( $run['type'] ) && 'undo' === $run['type'];

		// 1. Conflict check: the product must still look the way the app saw it.
		// A field that already holds the target value is not a conflict (e.g. another run or a
		// person set the same value); it simply ends up as "unchanged" below.
		$conflicts = array();
		foreach ( $expect as $k => $v ) {
			if ( '_link' === $k ) {
				$live = $link ? Links::code_for( $link['source_id'], $pid ) : null;
				if ( $live !== $v && ! ( $link && $live === $link['code'] ) ) {
					$conflicts[ $k ] = $live;
				}
				continue;
			}
			$live = Fields::get( $product, $k );
			if ( Fields::same( $k, $live, $v ) || ( array_key_exists( $k, $set ) && Fields::same( $k, $live, $set[ $k ] ) ) ) {
				continue;
			}
			// A sale date the app read from plugin 1.0.8 or older (local time marked as UTC).
			if ( in_array( $k, array( 'sale_from', 'sale_to' ), true ) && Fields::same( $k, $live, Fields::legacy_date( $v ) ) ) {
				continue;
			}
			$conflicts[ $k ] = $live;
		}
		if ( $conflicts ) {
			return self::result( 'skipped:conflict', 'Changed on the website since the preview: ' . implode( ', ', array_keys( $conflicts ) ) . '.', null, array( 'live' => $conflicts ) );
		}
		// A code given back (undo) to the product that lost it: only while no other product holds it.
		if ( $link && ! empty( $link['only_if_free'] ) && null !== $link['code'] ) {
			$holder = Links::product_for( $link['source_id'], $link['code'] );
			if ( $holder && $holder !== $pid ) {
				return self::result( 'skipped:conflict', 'Code ' . $link['code'] . ' is linked to product ' . $holder . ' now; left as it is.' );
			}
		}

		// 2. Validate every value before touching anything.
		$notes = array();
		foreach ( $set as $k => $v ) {
			$ok = $undo ? Fields::validate_restore( $product, $k, $v ) : Fields::validate( $product, $k, $v );
			if ( true !== $ok ) {
				return self::result( 'failed:' . $ok, 'Rejected value for ' . $k . '.' );
			}
			if ( $undo ) {
				list( $keep, $note ) = Fields::restorable( $k, $v );
				if ( '' !== $note ) {
					$notes[] = $note;
				}
				if ( null === $keep ) {
					unset( $set[ $k ] );
				} else {
					$set[ $k ] = $keep;
				}
			}
		}

		// 3. Before-values (prices exactly as stored), and what actually changes. A change of stock tracking
		// or quantity also records the stock status and backorder settings, so undo can put them back.
		$keys = array_keys( $set );
		if ( array_key_exists( 'manage_stock', $set ) || array_key_exists( 'stock_quantity', $set ) ) {
			$keys = array_merge( $keys, Fields::STOCK_FIELDS );
		}
		$before  = array();
		$changed = array();
		foreach ( Runs::FIELD_ORDER as $k ) {
			if ( ! in_array( $k, $keys, true ) ) {
				continue;
			}
			$before[ $k ] = Fields::raw( $product, $k );
			if ( array_key_exists( $k, $set ) && ! Fields::same( $k, $before[ $k ], $set[ $k ] ) ) {
				$changed[ $k ] = $set[ $k ];
			}
		}
		$sale_before = array();
		foreach ( array( 'sale_price', 'sale_from', 'sale_to' ) as $k ) {
			$sale_before[ $k ] = Fields::raw( $product, $k );
		}
		$link_changed = false;
		if ( $link ) {
			$before['_link'] = Links::code_for( $link['source_id'], $pid );
			$link_changed    = $before['_link'] !== $link['code'];
			if ( $link_changed && null !== $link['code'] ) {
				$from = Links::product_for( $link['source_id'], $link['code'] ); // a product in Trash gets nothing back
				if ( $from && $from !== $pid ) {
					$before['_link_from'] = $from; // the product that loses the code; undo gives it back
				}
			}
		}

		if ( ! $changed && ! $link_changed ) {
			$same = array_intersect_key( $before, array_flip( array_merge( array_keys( $set ), array( '_link' ) ) ) );
			return self::result( 'skipped:unchanged', '', $same, $same );
		}

		// 4. Apply through CRUD.
		if ( $changed ) {
			foreach ( $changed as $k => $v ) {
				Fields::set( $product, $k, $v, $undo );
			}
			// Never leave a sale price at or above the regular price. What it was is recorded for undo.
			$reg  = $product->get_regular_price( 'edit' );
			$sale = $product->get_sale_price( 'edit' );
			if ( '' !== (string) $sale && '' !== (string) $reg && (float) $sale >= (float) $reg ) {
				$product->set_sale_price( '' );
				foreach ( $sale_before as $k => $v ) {
					if ( ! array_key_exists( $k, $before ) ) {
						$before[ $k ] = $v;
					}
				}
				$notes[] = 'Sale price was not lower than the regular price and was removed.';
			}
			$product->save();
			if ( array_key_exists( 'brand_ids', $changed ) ) {
				try {
					Fields::save_brands( $product, $changed['brand_ids'] );
				} catch ( \Throwable $e ) {
					$notes[] = 'Brands could not be changed: ' . self::error_message( $e, 'brands #' . $pid );
				}
			}
		}
		if ( $link_changed ) {
			Links::set( $link['source_id'], $pid, $link['code'], $run['run_id'] );
		}

		// 5. After-values from a fresh read.
		wc_delete_product_transients( $pid );
		$fresh = wc_get_product( $pid );
		$after = array();
		foreach ( array_keys( $before ) as $k ) {
			if ( '_link' === $k ) {
				$after[ $k ] = Links::code_for( $link['source_id'], $pid );
			} elseif ( '_link_from' === $k ) {
				$after[ $k ] = null;
			} else {
				$after[ $k ] = Fields::get( $fresh, $k );
			}
		}
		// Fields recorded alongside the ones set are kept only where they changed.
		foreach ( array_keys( $before ) as $k ) {
			if ( '_link' !== $k && '_link_from' !== $k && ! array_key_exists( $k, $set ) && Fields::same( $k, $before[ $k ], $after[ $k ] ) ) {
				unset( $before[ $k ], $after[ $k ] );
			}
		}

		// 6. What WooCommerce did not keep (e.g. a quantity on a product without stock tracking).
		$lost = array();
		foreach ( $changed as $k => $v ) {
			if ( array_key_exists( $k, $after ) && ! Fields::same( $k, $after[ $k ], $v ) ) {
				$lost[] = self::lost( $fresh, $k, $after[ $k ] );
			}
		}
		if ( $lost ) {
			$notes[] = 'WooCommerce did not keep ' . implode( '; ', $lost ) . '.';
		}

		return self::result( $notes ? 'applied_with_warning' : 'applied', implode( ' ', $notes ), $before, $after );
	}

	/** Why a written value did not stay as sent. */
	private static function lost( \WC_Product $p, $k, $now ) {
		if ( 'stock_quantity' === $k && ! $p->get_manage_stock( 'edit' ) ) {
			return 'the stock quantity (stock is not tracked for this product)';
		}
		if ( 'stock_status' === $k && $p->get_manage_stock( 'edit' ) ) {
			return 'the stock status (it follows the stock quantity, now ' . $now . ')';
		}
		if ( 'barcode' === $k ) {
			return 'the barcode as sent (stored as "' . $now . '")';
		}
		return $k . ' as sent';
	}

	/** Barcodes for products being created: none twice, none already used by another product. */
	private static function barcode_problem( array $codes ) {
		$codes = array_values( array_filter( array_map( 'trim', array_map( 'strval', $codes ) ), 'strlen' ) );
		if ( count( array_unique( $codes ) ) !== count( $codes ) ) {
			return self::result( 'failed:duplicate_barcode', 'The same barcode is used twice in this product.' );
		}
		foreach ( $codes as $code ) {
			$owner = Fields::barcode_owner( $code );
			if ( $owner ) {
				return self::result( 'skipped:conflict', 'Barcode ' . $code . ' is already used by product ' . $owner . '.', null, array( 'product_id' => $owner ) );
			}
		}
		return null;
	}

	/**
	 * Create one simple product, always as a draft, and link it to its source code.
	 * Never creates a duplicate: an existing link for the code, SKU or barcode is a conflict.
	 * Nothing is left half made: if anything fails once the product exists, it goes to Trash.
	 */
	private static function create( array $row, array $run ) {
		$set  = (array) Util::decode( $row['set_json'] );
		$link = (array) Util::decode( $row['link_json'] );

		$existing = Links::product_for( $link['source_id'], $link['code'] );
		if ( $existing ) {
			return self::result( 'skipped:conflict', 'Already on the website: product ' . $existing . ' is linked to this code.', null, array( 'product_id' => $existing ) );
		}
		$sku = isset( $set['sku'] ) ? (string) $set['sku'] : '';
		if ( '' !== $sku ) {
			$by_sku = (int) wc_get_product_id_by_sku( $sku );
			if ( $by_sku ) {
				return self::result( 'skipped:conflict', 'SKU ' . $sku . ' is already used by product ' . $by_sku . '.', null, array( 'product_id' => $by_sku ) );
			}
		}
		$problem = self::barcode_problem( array( isset( $set['barcode'] ) ? $set['barcode'] : '' ) );
		if ( $problem ) {
			return $problem;
		}

		$fields = array( 'regular_price', 'manage_stock', 'stock_quantity', 'barcode' );
		$p      = new \WC_Product_Simple();
		foreach ( $fields as $k ) {
			if ( ! array_key_exists( $k, $set ) || null === $set[ $k ] || '' === $set[ $k ] ) {
				continue;
			}
			$ok = Fields::validate( $p, $k, $set[ $k ] );
			if ( true !== $ok ) {
				return self::result( 'failed:' . $ok, 'Rejected value for ' . $k . '.' );
			}
		}

		$pid = 0;
		try {
			// Everything is set before the one save, so a rejected value (e.g. a barcode WooCommerce refuses)
			// stops the item before anything exists.
			$p->set_status( isset( $set['status'] ) && 'publish' === $set['status'] ? 'publish' : 'draft' );
			$p->set_name( (string) $set['name'] );
			if ( '' !== $sku ) {
				$p->set_sku( $sku );
			}
			foreach ( $fields as $k ) {
				if ( array_key_exists( $k, $set ) && null !== $set[ $k ] && '' !== $set[ $k ] ) {
					Fields::set( $p, $k, $set[ $k ] );
				}
			}
			if ( ! empty( $set['category_ids'] ) ) {
				$p->set_category_ids( array_map( 'intval', (array) $set['category_ids'] ) );
			}
			self::set_images( $p, $set );
			$pid = (int) $p->save();
			if ( ! $pid ) {
				throw new \RuntimeException( 'The product was not saved.' );
			}
			if ( ! empty( $set['brand_ids'] ) ) {
				Fields::save_brands( $p, $set['brand_ids'] );
			}
			Links::set( $link['source_id'], $pid, $link['code'], $run['run_id'] );
		} catch ( \Throwable $e ) {
			$msg = self::error_message( $e, 'create_product #' . $row['op_id'] );
			if ( $pid ) {
				$msg .= self::roll_back_created( $pid, (string) $link['source_id'] );
			}
			return self::result( 'failed:error', $msg );
		}

		wc_delete_product_transients( $pid );
		$fresh    = wc_get_product( $pid );
		$modified = $fresh->get_date_modified( 'edit' );
		$after    = array(
			'product_id'     => $pid,
			'name'           => $fresh->get_name( 'edit' ),
			'sku'            => $fresh->get_sku( 'edit' ),
			'status'         => $fresh->get_status( 'edit' ),
			'regular_price'  => Fields::get( $fresh, 'regular_price' ),
			'stock_quantity' => Fields::get( $fresh, 'stock_quantity' ),
			'barcode'        => Fields::get( $fresh, 'barcode' ),
			'category_ids'   => Fields::get( $fresh, 'category_ids' ),
			'image_id'       => (int) $fresh->get_image_id( 'edit' ),
			'gallery_ids'    => Fields::get( $fresh, 'gallery_ids' ),
			'_link'          => Links::code_for( $link['source_id'], $pid ),
			'_modified'      => $modified ? $modified->getTimestamp() : 0,
		);
		return self::result( 'applied', '', array( 'created' => true ), $after );
	}

	/**
	 * A product that was being created when something failed: unlinked and moved to Trash with its
	 * variations, and options made for it removed again while nothing else uses them.
	 *
	 * @return string what to add to the item's message
	 */
	public static function roll_back_created( $pid, $source, $tax = '', array $term_ids = array() ) {
		try {
			$p = wc_get_product( $pid );
			if ( '' !== $source ) {
				foreach ( $p ? $p->get_children() : array() as $child ) {
					Links::set( $source, (int) $child, null, '' );
				}
				Links::set( $source, $pid, null, '' );
			}
			$trashed = (bool) wp_trash_post( $pid );
			self::remove_unused_terms( $tax, $term_ids );
			if ( ! $trashed ) {
				return ' The half-made product ' . $pid . ' could not be moved to Trash; please check it.';
			}
			return ' Nothing was kept: the half-made product was moved to Trash.';
		} catch ( \Throwable $e ) {
			return ' Clean-up did not finish (' . self::error_message( $e, 'roll back #' . $pid ) . '); please check product ' . $pid . '.';
		}
	}

	/** Options this item added to a store attribute, deleted again while no product (outside Trash) uses them. */
	public static function remove_unused_terms( $tax, array $term_ids ) {
		if ( '' === $tax ) {
			return;
		}
		foreach ( $term_ids as $tid ) {
			if ( ! Options::used_by( (int) $tid, $tax ) ) {
				wp_delete_term( (int) $tid, $tax );
			}
		}
	}

	/**
	 * Create one variable product (draft) with one custom attribute and its variations.
	 * Each variation is linked to its own source code. Everything is checked before anything is created,
	 * and if anything fails part-way the product goes to Trash and new options are removed again.
	 */
	private static function create_variable( array $row, array $run ) {
		$set    = (array) Util::decode( $row['set_json'] );
		$link   = (array) Util::decode( $row['link_json'] );
		$source = (string) $link['source_id'];
		$vars   = (array) $set['variations'];
		$fields = array( 'regular_price', 'manage_stock', 'stock_quantity', 'barcode' );

		// 1. Nothing may exist already: no linked code, no SKU or barcode in use.
		$skus     = array();
		$barcodes = array();
		if ( ! empty( $set['sku'] ) ) {
			$skus[] = (string) $set['sku'];
		}
		foreach ( $vars as $v ) {
			$existing = Links::product_for( $source, $v['code'] );
			if ( $existing ) {
				return self::result( 'skipped:conflict', 'Already on the website: product ' . $existing . ' is linked to code ' . $v['code'] . '.', null, array( 'product_id' => $existing ) );
			}
			if ( ! empty( $v['sku'] ) ) {
				$skus[] = (string) $v['sku'];
			}
			if ( isset( $v['barcode'] ) ) {
				$barcodes[] = $v['barcode'];
			}
		}
		if ( count( array_unique( array_map( 'strtolower', $skus ) ) ) !== count( $skus ) ) {
			return self::result( 'failed:duplicate_sku', 'The same SKU is used twice in this product.' );
		}
		foreach ( $skus as $sku ) {
			$by_sku = (int) wc_get_product_id_by_sku( $sku );
			if ( $by_sku ) {
				return self::result( 'skipped:conflict', 'SKU ' . $sku . ' is already used by product ' . $by_sku . '.', null, array( 'product_id' => $by_sku ) );
			}
		}
		$problem = self::barcode_problem( $barcodes );
		if ( $problem ) {
			return $problem;
		}

		// 2. Validate every variation value on an unsaved object.
		$probe = new \WC_Product_Variation();
		foreach ( $vars as $v ) {
			foreach ( $fields as $k ) {
				if ( ! array_key_exists( $k, $v ) || null === $v[ $k ] || '' === $v[ $k ] ) {
					continue;
				}
				$ok = Fields::validate( $probe, $k, $v[ $k ] );
				if ( true !== $ok ) {
					return self::result( 'failed:' . $ok, 'Rejected value for ' . $k . ' (code ' . $v['code'] . ').' );
				}
			}
		}

		$attr_name = (string) $set['attribute'];
		$attr_id   = isset( $set['attribute_id'] ) ? (int) $set['attribute_id'] : 0;
		$tax       = '';
		if ( $attr_id > 0 ) {
			$tax = wc_attribute_taxonomy_name_by_id( $attr_id );
			if ( ! $tax || ! taxonomy_exists( $tax ) ) {
				return self::result( 'failed:invalid_attribute', 'The store attribute ' . $attr_id . ' no longer exists.' );
			}
		}

		$pid       = 0;
		$new_terms = array();
		$new_ids   = array();
		$made      = array();
		try {
			// 3. The parent: a draft variable product with one attribute used for variations. With a store
			// attribute (attribute_id), each value uses the store's existing option of that name; only a value
			// the store does not have yet is added as a new option.
			$attr = new \WC_Product_Attribute();
			$attr->set_visible( true );
			$attr->set_variation( true );
			$var_value = array(); // code => value stored on the variation (term slug or plain text)
			if ( $attr_id > 0 ) {
				$term_ids = array();
				foreach ( $vars as $v ) {
					$term = self::find_term( $tax, (string) $v['value'] );
					if ( ! $term ) {
						$made_term = wp_insert_term( (string) $v['value'], $tax );
						if ( is_wp_error( $made_term ) ) {
							self::remove_unused_terms( $tax, $new_ids );
							return self::result( 'failed:invalid_attribute', 'Could not add option ' . $v['value'] . ': ' . $made_term->get_error_message() );
						}
						$term        = get_term( (int) $made_term['term_id'], $tax );
						$new_terms[] = $term->name;
						$new_ids[]   = (int) $term->term_id;
					}
					$term_ids[]                       = (int) $term->term_id;
					$var_value[ (string) $v['code'] ] = $term->slug;
				}
				$attr->set_id( $attr_id );
				$attr->set_name( $tax );
				$attr->set_options( $term_ids );
				$key = $tax;
			} else {
				$values = array();
				foreach ( $vars as $v ) {
					$values[]                         = (string) $v['value'];
					$var_value[ (string) $v['code'] ] = (string) $v['value'];
				}
				$attr->set_id( 0 );
				$attr->set_name( $attr_name );
				$attr->set_options( $values );
				$key = sanitize_title( $attr_name );
			}

			$p = new \WC_Product_Variable();
			$p->set_status( isset( $set['status'] ) && 'publish' === $set['status'] ? 'publish' : 'draft' );
			$p->set_name( (string) $set['name'] );
			if ( ! empty( $set['sku'] ) ) {
				$p->set_sku( (string) $set['sku'] );
			}
			if ( ! empty( $set['category_ids'] ) ) {
				$p->set_category_ids( array_map( 'intval', (array) $set['category_ids'] ) );
			}
			$p->set_attributes( array( $attr ) );
			self::set_images( $p, $set );
			$pid = (int) $p->save();
			if ( ! $pid ) {
				throw new \RuntimeException( 'The product was not saved.' );
			}
			if ( ! empty( $set['brand_ids'] ) ) {
				Fields::save_brands( $p, $set['brand_ids'] );
			}

			// 4. The variations, each saved once with all its values.
			foreach ( $vars as $v ) {
				$var = new \WC_Product_Variation();
				$var->set_parent_id( $pid );
				$var->set_attributes( array( $key => $var_value[ (string) $v['code'] ] ) );
				$var->set_status( 'publish' ); // shown to shoppers only once the product itself is published
				if ( ! empty( $v['sku'] ) ) {
					$var->set_sku( (string) $v['sku'] );
				}
				if ( ! empty( $v['image_id'] ) ) {
					$var->set_image_id( (int) $v['image_id'] );
				}
				foreach ( $fields as $k ) {
					if ( array_key_exists( $k, $v ) && null !== $v[ $k ] && '' !== $v[ $k ] ) {
						Fields::set( $var, $k, $v[ $k ] );
					}
				}
				$vid = (int) $var->save();
				if ( ! $vid ) {
					throw new \RuntimeException( 'A variation was not saved.' );
				}
				Links::set( $source, $vid, (string) $v['code'], $run['run_id'] );
				$made[] = array(
					'id'            => $vid,
					'code'          => (string) $v['code'],
					'value'         => (string) $v['value'],
					'sku'           => $var->get_sku( 'edit' ),
					'regular_price' => Fields::get( $var, 'regular_price' ),
				);
			}
			\WC_Product_Variable::sync( $pid );
			self::synced( $pid );
		} catch ( \Throwable $e ) {
			$msg = self::error_message( $e, 'create_variable #' . $row['op_id'] );
			if ( $pid ) {
				$msg .= self::roll_back_created( $pid, $source, $tax, $new_ids );
			} else {
				self::remove_unused_terms( $tax, $new_ids );
			}
			return self::result( 'failed:error', $msg );
		}

		wc_delete_product_transients( $pid );
		$fresh    = wc_get_product( $pid );
		$modified = $fresh->get_date_modified( 'edit' );
		$after    = array(
			'product_id'   => $pid,
			'name'         => $fresh->get_name( 'edit' ),
			'sku'          => $fresh->get_sku( 'edit' ),
			'status'       => $fresh->get_status( 'edit' ),
			'type'         => $fresh->get_type(),
			'category_ids' => Fields::get( $fresh, 'category_ids' ),
			'image_id'     => (int) $fresh->get_image_id( 'edit' ),
			'gallery_ids'  => Fields::get( $fresh, 'gallery_ids' ),
			'variations'   => $made,
			'new_options'  => $new_terms,
			'_modified'    => $modified ? $modified->getTimestamp() : 0,
		);
		$note = $new_terms ? 'New options added to ' . $attr_name . ': ' . implode( ', ', $new_terms ) . '.' : '';
		return self::result( 'applied', $note, array( 'created' => true ), $after );
	}

	/**
	 * The product was just synced: take it off WooCommerce's end-of-request sync, which would save it again
	 * a moment later and change its "modified" time.
	 */
	public static function synced( $pid ) {
		global $wc_deferred_product_sync; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's own global.
		if ( ! empty( $wc_deferred_product_sync ) ) {
			$wc_deferred_product_sync = array_values( array_diff( array_map( 'absint', (array) $wc_deferred_product_sync ), array( (int) $pid ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's own global.
		}
	}

	/** Main image and gallery of a product being created (ids were checked when the run arrived). */
	private static function set_images( \WC_Product $p, array $set ) {
		if ( ! empty( $set['image_id'] ) ) {
			$p->set_image_id( (int) $set['image_id'] );
		}
		if ( ! empty( $set['gallery_ids'] ) ) {
			$p->set_gallery_image_ids( array_map( 'intval', (array) $set['gallery_ids'] ) );
		}
	}

	/** An attribute option by name (ignoring case) or by slug; null when the store does not have it. */
	public static function find_term( $tax, $value ) {
		$value = trim( $value );
		$terms = get_terms(
			array(
				'taxonomy'   => $tax,
				'hide_empty' => false,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return null;
		}
		foreach ( $terms as $t ) {
			if ( 0 === strcasecmp( html_entity_decode( $t->name ), $value ) ) {
				return $t;
			}
		}
		$slug = sanitize_title( $value );
		foreach ( $terms as $t ) {
			if ( $t->slug === $slug ) {
				return $t;
			}
		}
		return null;
	}

	/**
	 * What a person changed on a created product since it was created, among the things the creation
	 * wrote (name, SKU, price, barcode, categories, images, variants). Stock changes alone (orders, later
	 * stock syncs) do not count. Returns the changed field names.
	 */
	private static function edited_since_created( \WC_Product $p, array $expect ) {
		$changed = array();
		foreach ( array( 'name', 'regular_price', 'barcode', 'category_ids', 'image_id', 'gallery_ids' ) as $k ) {
			if ( array_key_exists( $k, $expect ) && ! Fields::same( $k, Fields::get( $p, $k ), $expect[ $k ] ) ) {
				$changed[] = $k;
			}
		}
		if ( array_key_exists( 'sku', $expect ) && (string) $p->get_sku( 'edit' ) !== (string) $expect['sku'] ) {
			$changed[] = 'sku';
		}
		if ( isset( $expect['type'] ) && $p->get_type() !== $expect['type'] ) {
			$changed[] = 'type';
		}
		if ( isset( $expect['variations'] ) && is_array( $expect['variations'] ) ) {
			$known = array();
			foreach ( $expect['variations'] as $m ) {
				$m                         = (array) $m;
				$known[ (int) $m['id'] ] = true;
				$v                         = wc_get_product( (int) $m['id'] );
				if ( ! $v || 'trash' === $v->get_status() ) {
					continue;
				}
				if ( ( isset( $m['sku'] ) && (string) $v->get_sku( 'edit' ) !== (string) $m['sku'] )
					|| ( array_key_exists( 'regular_price', $m ) && ! Fields::same( 'regular_price', Fields::get( $v, 'regular_price' ), $m['regular_price'] ) ) ) {
					$changed[] = 'variant ' . ( isset( $m['value'] ) ? $m['value'] : $m['id'] );
				}
			}
			foreach ( $p->get_children() as $cid ) {
				if ( ! isset( $known[ (int) $cid ] ) ) {
					$changed[] = 'new variants';
					break;
				}
			}
		}
		return $changed;
	}

	/**
	 * Undo of a created product: move it to Trash, but only while it still has the status, name, prices
	 * and so on it was created with. Trash can be restored in WordPress; nothing is deleted permanently.
	 */
	private static function trash_created( array $row ) {
		$pid    = (int) $row['product_id'];
		$expect = (array) Util::decode( $row['expect_json'] );
		$link   = Util::decode( $row['link_json'] );
		$p      = wc_get_product( $pid );
		if ( ! $p || 'trash' === $p->get_status() ) {
			return self::result( 'skipped:unchanged', 'Already gone from the website.' );
		}
		$created_as = isset( $expect['status'] ) ? (string) $expect['status'] : 'draft';
		if ( $created_as !== $p->get_status( 'edit' ) ) {
			return self::result( 'skipped:conflict', 'Status changed since it was created (now ' . $p->get_status( 'edit' ) . '); left as it is.' );
		}
		$edited = self::edited_since_created( $p, $expect );
		if ( $edited ) {
			return self::result( 'skipped:conflict', 'Edited on the website since it was created (' . implode( ', ', $edited ) . '); left as it is.' );
		}
		$children = $p->get_children();
		if ( ! wp_trash_post( $pid ) ) { // WooCommerce moves the variations to Trash with their product.
			return self::result( 'failed:error', 'WordPress could not move the product to Trash.' );
		}
		if ( $link ) {
			Links::set( $link['source_id'], $pid, null, '' );
			// A product with variants: its variations hold the links.
			foreach ( $children as $child ) {
				Links::set( $link['source_id'], (int) $child, null, '' );
			}
		}
		return self::result( 'applied', '', array( 'status' => $created_as ), array( 'status' => 'trash' ) );
	}

	public static function result( $status, $message, $before = null, $after = null ) {
		return array(
			'status'  => $status,
			'message' => $message,
			'before'  => $before,
			'after'   => $after,
		);
	}
}
