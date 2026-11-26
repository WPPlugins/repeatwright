<?php
/**
 * Reads orders in paged batches through WooCommerce CRUD.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Aggregation;

use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Works on both HPOS and legacy storage via wc_get_orders (plus one id query on the active orders
 * table for keyset paging). Never asks for limit -1.
 */
class OrderReader {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Counted statuses (without wc- prefix).
	 *
	 * @return string[]
	 */
	public function statuses(): array {
		$statuses = (array) $this->settings->get( 'statuses', array( 'completed', 'processing' ) );
		if ( $this->settings->get( 'count_refunded_orders', true ) ) {
			$statuses[] = 'refunded'; // WooCommerce moves fully refunded orders here; they count as orders with zero spend.
		}
		return array_values( array_unique( (array) apply_filters( 'repeatwright_counted_statuses', $statuses ) ) );
	}

	/**
	 * Base query args.
	 */
	private function base(): array {
		return array(
			'status' => $this->statuses(),
			'type'   => 'shop_order',
		);
	}

	/**
	 * Total counted orders.
	 */
	public function count(): int {
		$result = wc_get_orders(
			$this->base() + array(
				'limit'    => 1,
				'paginate' => true,
				'return'   => 'ids',
			)
		);
		return is_object( $result ) && isset( $result->total ) ? (int) $result->total : 0;
	}

	/**
	 * Ids of the next counted orders after an order id, ascending (keyset paging).
	 *
	 * Paging by position (LIMIT/OFFSET) shifts when an order before the current page enters or
	 * leaves the counted statuses, or is trashed or deleted, between two pages, so an unrelated
	 * order would be skipped or read twice. Paging from the last id read does not shift.
	 * wc_get_orders() has no "id greater than" argument on legacy storage, so the ids come from
	 * the table WooCommerce currently reads orders from (wc_orders with HPOS, posts otherwise),
	 * with the same type and status filters as base().
	 *
	 * @param int $after_id Last order id already read (0 to start from the first order).
	 * @param int $limit Page size.
	 * @return int[]
	 */
	public function ids_after( int $after_id, int $limit ): array {
		global $wpdb;
		$statuses = array();
		foreach ( $this->statuses() as $status ) {
			$status     = (string) $status;
			$statuses[] = wc_is_order_status( 'wc-' . $status ) ? 'wc-' . $status : $status; // Same prefixing as wc_get_orders().
		}
		$statuses = array_values( array_unique( $statuses ) );
		if ( ! $statuses ) {
			return array();
		}
		$hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$cols = $hpos ? array( 'id', 'type', 'status' ) : array( 'ID', 'post_type', 'post_status' );
		$args = array_merge(
			array( $cols[0], $hpos ? \Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_orders() : $wpdb->posts, $cols[1], 'shop_order', $cols[2] ),
			$statuses,
			array( $cols[0], max( 0, $after_id ), $cols[0], max( 1, $limit ) )
		);
		$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %s AND %i IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') AND %i > %d ORDER BY %i ASC LIMIT %d', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Load orders by id through WooCommerce CRUD, ascending. An order that has left the counted
	 * statuses or been deleted since its id was read is left out.
	 *
	 * @param int[] $ids Order ids.
	 * @return \WC_Order[]
	 */
	public function orders( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array(); // An empty post__in would match every order.
		}
		$orders = wc_get_orders(
			$this->base() + array(
				'post__in' => $ids,
				'limit'    => count( $ids ),
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'return'   => 'objects',
			)
		);
		$out    = array();
		foreach ( (array) $orders as $o ) {
			if ( $o instanceof \WC_Order ) {
				$out[] = $o;
			}
		}
		return $out;
	}

	/**
	 * All counted orders for one identity (user id and/or billing email).
	 *
	 * With guest merging on, that is every order with the billing email plus every order of the
	 * account. With it off, a registered customer (a user id, or an email that belongs to an
	 * account) gets only the account's own orders, and a guest identity only guest orders.
	 *
	 * @param int    $user_id User.
	 * @param string $email Email.
	 * @return \WC_Order[]
	 */
	public function for_customer( int $user_id, string $email ): array {
		$orders = $this->collect(
			$this->base() + array(
				'limit'  => 2000,
				'return' => 'objects',
			),
			$user_id,
			$email
		);
		ksort( $orders );
		return array_values( $orders );
	}

	/**
	 * The most recent orders of one identity in any status, newest first (customer timeline).
	 * The same identity rules as for_customer() apply, so with guest merging on a registered
	 * customer's timeline includes the guest orders placed with their email address.
	 *
	 * @param int    $user_id User.
	 * @param string $email Email.
	 * @param int    $limit Maximum orders.
	 * @return \WC_Order[]
	 */
	public function timeline( int $user_id, string $email, int $limit = 20 ): array {
		$limit  = max( 1, $limit );
		$orders = $this->collect(
			array(
				'type'    => 'shop_order',
				'limit'   => $limit, // Each query returns its newest $limit, so the merged newest $limit are among them.
				'orderby' => 'date',
				'order'   => 'DESC',
				'return'  => 'objects',
			),
			$user_id,
			$email
		);
		uasort(
			$orders,
			static function ( \WC_Order $a, \WC_Order $b ): int {
				$ta = $a->get_date_created() ? $a->get_date_created()->getTimestamp() : 0;
				$tb = $b->get_date_created() ? $b->get_date_created()->getTimestamp() : 0;
				return $tb <=> $ta ? $tb <=> $ta : $b->get_id() <=> $a->get_id();
			}
		);
		return array_slice( array_values( $orders ), 0, $limit );
	}

	/**
	 * Orders of one identity, keyed by order id.
	 *
	 * @param array  $base Query args (status, type, limit, order…).
	 * @param int    $user_id User.
	 * @param string $email Email.
	 * @return array<int, \WC_Order>
	 */
	private function collect( array $base, int $user_id, string $email ): array {
		$merge  = (bool) $this->settings->get( 'merge_guests', true );
		$orders = array();
		if ( ! $merge && $user_id <= 0 && '' !== $email ) {
			$user    = get_user_by( 'email', $email );
			$user_id = $user ? (int) $user->ID : 0;
		}
		if ( '' !== $email && ( $merge || $user_id <= 0 ) ) {
			foreach ( (array) wc_get_orders( $base + array( 'billing_email' => $email ) ) as $o ) {
				if ( ! $o instanceof \WC_Order ) {
					continue;
				}
				if ( ! $merge && $o->get_customer_id() > 0 && get_userdata( (int) $o->get_customer_id() ) ) {
					continue; // An account's order is not a guest order.
				}
				$orders[ $o->get_id() ] = $o;
			}
		}
		if ( $user_id > 0 ) {
			foreach ( (array) wc_get_orders( $base + array( 'customer_id' => $user_id ) ) as $o ) {
				if ( $o instanceof \WC_Order ) {
					$orders[ $o->get_id() ] = $o;
				}
			}
		}
		return $orders;
	}
}
