<?php
/**
 * Recent order lines, for the optional "subtract online orders since the
 * export" stock adjustment. Returns quantities per product only — never
 * customer names, addresses, emails or phone numbers.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

class Orders {

	/** REST: GET /orders?created_after=ISO&status=processing,on-hold&page=1 */
	public static function rest_list( \WP_REST_Request $r ) {
		$after = strtotime( (string) $r->get_param( 'created_after' ) );
		if ( false === $after ) {
			return new \WP_Error( 'leocore_bad_date', 'created_after is required (ISO 8601).', array( 'status' => 400 ) );
		}
		$allowed  = array( 'pending', 'processing', 'on-hold', 'completed' );
		$statuses = array_values( array_intersect( $allowed, array_map( 'trim', explode( ',', (string) ( $r->get_param( 'status' ) ? $r->get_param( 'status' ) : 'processing,on-hold' ) ) ) ) );
		if ( ! $statuses ) {
			$statuses = array( 'processing', 'on-hold' );
		}
		$page = max( 1, (int) $r->get_param( 'page' ) );

		$result = wc_get_orders(
			array(
				'status'       => $statuses,
				'date_created' => '>' . $after,
				'limit'        => 100,
				'paged'        => $page,
				'paginate'     => true,
				'orderby'      => 'date',
				'order'        => 'ASC',
				'type'         => 'shop_order',
			)
		);

		$orders = array();
		foreach ( $result->orders as $order ) {
			$lines = array();
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				/** @var \WC_Order_Item_Product $item */
				$pid     = (int) $item->get_product_id();
				$vid     = (int) $item->get_variation_id();
				$product = $item->get_product();
				$lines[] = array(
					'product_id'   => $pid,
					'variation_id' => $vid,
					'sku'          => $product ? (string) $product->get_sku() : '',
					'qty'          => (int) $item->get_quantity(),
				);
			}
			$created  = $order->get_date_created();
			$orders[] = array(
				'order_id'    => $order->get_id(),
				'number'      => (string) $order->get_order_number(),
				'status'      => $order->get_status(),
				'created_gmt' => $created ? gmdate( 'Y-m-d\TH:i:s\Z', $created->getTimestamp() ) : null,
				'lines'       => $lines,
			);
		}

		return rest_ensure_response(
			array(
				'page'   => $page,
				'pages'  => (int) $result->max_num_pages,
				'total'  => (int) $result->total,
				'orders' => $orders,
			)
		);
	}
}
