<?php
/**
 * Customer stats table.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes repeatwright_customers and its child tables.
 */
class CustomerRepository {

	/**
	 * Columns allowed for sorting/filtering.
	 */
	const SORTABLE = array( 'email', 'first_name', 'last_name', 'country', 'first_order_at', 'last_order_at', 'orders', 'refunds', 'total_spent', 'aov', 'days_since_last', 'avg_days_between', 'segment', 'source', 'r_score', 'f_score', 'm_score', 'updated_at' );

	/**
	 * Row by id.
	 *
	 * @param int $id Id.
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'customers' ), $id ), ARRAY_A );
		return $row ? $this->cast( $row ) : null;
	}

	/**
	 * Row by email.
	 *
	 * @param string $email Email.
	 */
	public function find_by_email( string $email ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', Schema::table( 'customers' ), strtolower( trim( $email ) ) ), ARRAY_A );
		return $row ? $this->cast( $row ) : null;
	}

	/**
	 * Row by user id.
	 *
	 * @param int $user_id User.
	 */
	public function find_by_user( int $user_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY total_spent DESC LIMIT 1', Schema::table( 'customers' ), $user_id ), ARRAY_A );
		return $row ? $this->cast( $row ) : null;
	}

	/**
	 * Rows by ids.
	 *
	 * @param int[] $ids Ids.
	 * @return array[]
	 */
	public function find_many( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'customers' ) ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Zero the order-derived columns (every row, or one) and drop the child rows.
	 * Rows are never deleted: ids, unsubscribe state, tags and notes survive a rebuild,
	 * and a customer with no counted orders left simply keeps a zeroed row.
	 *
	 * @param int|null $only_id Limit to one customer.
	 */
	public function reset_aggregates( ?int $only_id = null ): void {
		global $wpdb;
		$id = (int) $only_id;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET first_order_at = NULL, last_order_at = NULL, orders = 0, refunds = 0, total_spent = 0, aov = 0, days_since_last = NULL, avg_days_between = NULL, r_score = NULL, f_score = NULL, m_score = NULL, segment = NULL, top_product_id = NULL, top_category_id = NULL, source = NULL, currency = NULL, mixed_currency = 0, marketing_optin = NULL, updated_at = %s WHERE ( %d = 0 OR id = %d )', Schema::table( 'customers' ), current_time( 'mysql', true ), $id, $id ) );
		foreach ( array( 'products', 'coupons', 'months' ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ( %d = 0 OR customer_id = %d )', Schema::table( $t ), $id, $id ) );
		}
	}

	/**
	 * Delete one customer and child rows.
	 *
	 * @param int $id Id.
	 */
	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'customers' ), array( 'id' => $id ), array( '%d' ) );
		foreach ( array( 'products', 'coupons', 'months', 'members' ) as $t ) {
			$wpdb->delete( Schema::table( $t ), array( 'customer_id' => $id ), array( '%d' ) );
		}
	}

	/**
	 * Merge a batch of per-customer accumulations into the tables. Empty strings and 0/-1
	 * sentinels become NULL through NULLIF so the whole statement stays inside prepare().
	 *
	 * @param array<string,array> $batch Keyed by email: user_id, first_name, last_name, country, first, last, orders, refunds, spent, source, currency, mixed, optin, products[pid=>[qty,last]], coupons[code=>uses], months[ym=>[orders,revenue]].
	 */
	public function accumulate( array $batch ): void {
		global $wpdb;
		if ( ! $batch ) {
			return;
		}
		$now  = current_time( 'mysql', true );
		$args = array( Schema::table( 'customers' ) );
		foreach ( $batch as $email => $c ) {
			array_push(
				$args,
				(string) $email,
				(int) $c['user_id'],
				(string) $c['first_name'],
				(string) $c['last_name'],
				(string) $c['country'],
				(string) $c['first'],
				(string) $c['last'],
				(int) $c['orders'],
				(int) $c['refunds'],
				(float) $c['spent'],
				(string) $c['source'],
				(string) $c['currency'],
				(int) $c['mixed'],
				null === $c['optin'] ? -1 : (int) $c['optin'],
				$now,
				$now
			);
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (email,user_id,first_name,last_name,country,first_order_at,last_order_at,orders,refunds,total_spent,source,currency,mixed_currency,marketing_optin,created_at,updated_at) VALUES ' . implode( ',', array_fill( 0, count( $batch ), "(%s,NULLIF(%d,0),NULLIF(%s,''),NULLIF(%s,''),NULLIF(%s,''),%s,%s,%d,%d,%f,NULLIF(%s,''),NULLIF(%s,''),%d,NULLIF(%d,-1),%s,%s)" ) ) . ' ON DUPLICATE KEY UPDATE user_id = COALESCE(VALUES(user_id), user_id), first_name = COALESCE(VALUES(first_name), first_name), last_name = COALESCE(VALUES(last_name), last_name), country = COALESCE(VALUES(country), country), first_order_at = IF(first_order_at IS NULL OR VALUES(first_order_at) < first_order_at, VALUES(first_order_at), first_order_at), last_order_at = IF(last_order_at IS NULL OR VALUES(last_order_at) > last_order_at, VALUES(last_order_at), last_order_at), orders = orders + VALUES(orders), refunds = refunds + VALUES(refunds), total_spent = total_spent + VALUES(total_spent), source = COALESCE(VALUES(source), source), mixed_currency = mixed_currency OR VALUES(mixed_currency) OR (currency IS NOT NULL AND VALUES(currency) IS NOT NULL AND currency <> VALUES(currency)), currency = COALESCE(currency, VALUES(currency)), marketing_optin = COALESCE(VALUES(marketing_optin), marketing_optin), updated_at = VALUES(updated_at)', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.

		$ids = $this->ids_by_email( array_keys( $batch ) );
		$pa  = array( Schema::table( 'products' ) );
		$ca  = array( Schema::table( 'coupons' ) );
		$ma  = array( Schema::table( 'months' ) );
		foreach ( $batch as $email => $c ) {
			$cid = (int) ( $ids[ $email ] ?? 0 );
			if ( ! $cid ) {
				continue;
			}
			foreach ( $c['products'] as $pid => $p ) {
				array_push( $pa, $cid, (int) $pid, (int) $p['qty'], (string) $p['last'] );
			}
			foreach ( $c['coupons'] as $code => $uses ) {
				array_push( $ca, $cid, (string) $code, (int) $uses );
			}
			foreach ( $c['months'] as $ym => $m ) {
				array_push( $ma, $cid, (string) $ym, (int) $m['orders'], (float) $m['revenue'] );
			}
		}
		if ( count( $pa ) > 1 ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (customer_id,product_id,qty,last_at) VALUES ' . implode( ',', array_fill( 0, intval( ( count( $pa ) - 1 ) / 4 ), '(%d,%d,%d,%s)' ) ) . ' ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty), last_at = IF(VALUES(last_at) > last_at, VALUES(last_at), last_at)', $pa ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		}
		if ( count( $ca ) > 1 ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (customer_id,coupon_code,uses) VALUES ' . implode( ',', array_fill( 0, intval( ( count( $ca ) - 1 ) / 3 ), '(%d,%s,%d)' ) ) . ' ON DUPLICATE KEY UPDATE uses = uses + VALUES(uses)', $ca ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		}
		if ( count( $ma ) > 1 ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (customer_id,ym,orders,revenue) VALUES ' . implode( ',', array_fill( 0, intval( ( count( $ma ) - 1 ) / 4 ), '(%d,%s,%d,%f)' ) ) . ' ON DUPLICATE KEY UPDATE orders = orders + VALUES(orders), revenue = revenue + VALUES(revenue)', $ma ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		}
	}

	/**
	 * Map emails to ids.
	 *
	 * @param string[] $emails Emails.
	 * @return array<string,int>
	 */
	public function ids_by_email( array $emails ): array {
		global $wpdb;
		$emails = array_values( array_unique( array_map( 'strval', $emails ) ) );
		if ( ! $emails ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, email FROM %i WHERE email IN (' . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . ')', array_merge( array( Schema::table( 'customers' ) ), $emails ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['email'] ] = (int) $r['id'];
		}
		return $out;
	}

	/**
	 * Derived columns: aov, days_since_last, avg_days_between, top product/category.
	 *
	 * @param int|null $only_id Limit to one customer.
	 */
	public function finalize( ?int $only_id = null ): void {
		global $wpdb;
		$id = (int) $only_id;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET aov = IF(orders > 0, total_spent / orders, 0), days_since_last = IF(last_order_at IS NULL, NULL, GREATEST(0, DATEDIFF(UTC_TIMESTAMP(), last_order_at))), avg_days_between = IF(orders > 1, DATEDIFF(last_order_at, first_order_at) / (orders - 1), NULL) WHERE ( %d = 0 OR id = %d )', Schema::table( 'customers' ), $id, $id ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT cp.customer_id, cp.product_id FROM %i cp INNER JOIN (SELECT customer_id, MAX(qty) AS q FROM %i WHERE ( %d = 0 OR customer_id = %d ) GROUP BY customer_id) m ON m.customer_id = cp.customer_id AND m.q = cp.qty GROUP BY cp.customer_id', Schema::table( 'products' ), Schema::table( 'products' ), $id, $id ), ARRAY_A );
		$cats = array();
		foreach ( (array) $rows as $r ) {
			$pid = (int) $r['product_id'];
			if ( ! isset( $cats[ $pid ] ) ) {
				$parent       = (int) wp_get_post_parent_id( $pid );
				$terms        = wp_get_post_terms( $parent ? $parent : $pid, 'product_cat', array( 'fields' => 'ids' ) );
				$cats[ $pid ] = is_array( $terms ) && $terms ? (int) $terms[0] : 0;
			}
			$wpdb->update(
				Schema::table( 'customers' ),
				array(
					'top_product_id'  => $pid,
					'top_category_id' => $cats[ $pid ] ? $cats[ $pid ] : null,
				),
				array( 'id' => (int) $r['customer_id'] ),
				array( '%d', '%d' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Score every customer with orders: four ascending boundaries per dimension, ties share the lower score.
	 * Recency counts down (few days since the last order scores 5).
	 *
	 * @param float[] $r Recency boundaries (days).
	 * @param float[] $f Frequency boundaries (orders).
	 * @param float[] $m Monetary boundaries (spend).
	 * @return int Rows updated.
	 */
	public function set_scores( array $r, array $f, array $m ): int {
		global $wpdb;
		$r = array_map( 'floatval', array_values( $r ) );
		$f = array_map( 'floatval', array_values( $f ) );
		$m = array_map( 'floatval', array_values( $m ) );
		if ( 4 !== count( $r ) || 4 !== count( $f ) || 4 !== count( $m ) ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET r_score = CASE WHEN days_since_last > %f THEN 1 WHEN days_since_last > %f THEN 2 WHEN days_since_last > %f THEN 3 WHEN days_since_last > %f THEN 4 ELSE 5 END, f_score = CASE WHEN orders > %f THEN 5 WHEN orders > %f THEN 4 WHEN orders > %f THEN 3 WHEN orders > %f THEN 2 ELSE 1 END, m_score = CASE WHEN total_spent > %f THEN 5 WHEN total_spent > %f THEN 4 WHEN total_spent > %f THEN 3 WHEN total_spent > %f THEN 2 ELSE 1 END WHERE orders > 0', Schema::table( 'customers' ), $r[3], $r[2], $r[1], $r[0], $f[3], $f[2], $f[1], $f[0], $m[3], $m[2], $m[1], $m[0] ) );
	}

	/**
	 * Remove scores and segments (not enough data for thresholds).
	 *
	 * @return int Rows updated.
	 */
	public function clear_scores(): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET r_score = NULL, f_score = NULL, m_score = NULL, segment = NULL WHERE orders >= 0', Schema::table( 'customers' ) ) );
	}

	/**
	 * Update a customer row.
	 *
	 * @param int   $id Id.
	 * @param array $data Data.
	 */
	public function update( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( Schema::table( 'customers' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Values for RFM ranking within the recency window.
	 *
	 * @param int $window_days Window.
	 * @return array{recency:int[], frequency:int[], monetary:float[]}
	 */
	public function rfm_values( int $window_days ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT days_since_last, orders, total_spent FROM %i WHERE orders > 0 AND days_since_last <= %d', Schema::table( 'customers' ), $window_days ), ARRAY_A );
		$out  = array(
			'recency'   => array(),
			'frequency' => array(),
			'monetary'  => array(),
		);
		foreach ( (array) $rows as $r ) {
			$out['recency'][]   = (int) $r['days_since_last'];
			$out['frequency'][] = (int) $r['orders'];
			$out['monetary'][]  = (float) $r['total_spent'];
		}
		return $out;
	}

	/**
	 * Iterate ids in chunks.
	 *
	 * @param int $after Id cursor.
	 * @param int $limit Limit.
	 * @return array[] id, r_score, f_score, m_score, orders
	 */
	public function chunk_scores( int $after, int $limit = 1000 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, r_score, f_score, m_score, orders, days_since_last, segment FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', Schema::table( 'customers' ), $after, $limit ), ARRAY_A );
	}

	/**
	 * Set segment for a set of ids.
	 *
	 * @param array<int,string> $map id => segment.
	 */
	public function set_segments( array $map ): void {
		global $wpdb;
		if ( ! $map ) {
			return;
		}
		$groups = array();
		foreach ( $map as $id => $seg ) {
			$groups[ $seg ][] = (int) $id;
		}
		foreach ( $groups as $seg => $ids ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET segment = %s WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'customers' ), (string) $seg ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		}
	}

	/**
	 * Count of all customers with orders.
	 */
	public function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE orders > 0', Schema::table( 'customers' ) ) );
	}

	/**
	 * Customer list query. Every clause is a literal or a prepared fragment; segment rules
	 * are evaluated by the Compiler and arrive here only as an id list.
	 *
	 * @param array $args segment, spent_min, spent_max, orders_min, orders_max, last_from, last_to, first_from, first_to, country, product_id, category_id, coupon, search, tag, source, orderby, order, page, per_page, ids.
	 * @return array{items:array[], total:int}
	 */
	public function query( array $args ): array {
		global $wpdb;
		$where = array( 'c.orders > 0' );
		if ( ! empty( $args['segment'] ) ) {
			$where[] = $wpdb->prepare( 'c.segment = %s', (string) $args['segment'] );
		}
		if ( isset( $args['spent_min'] ) && '' !== $args['spent_min'] ) {
			$where[] = $wpdb->prepare( 'c.total_spent >= %f', (float) $args['spent_min'] );
		}
		if ( isset( $args['spent_max'] ) && '' !== $args['spent_max'] ) {
			$where[] = $wpdb->prepare( 'c.total_spent <= %f', (float) $args['spent_max'] );
		}
		if ( isset( $args['orders_min'] ) && '' !== $args['orders_min'] ) {
			$where[] = $wpdb->prepare( 'c.orders >= %d', (int) $args['orders_min'] );
		}
		if ( isset( $args['orders_max'] ) && '' !== $args['orders_max'] ) {
			$where[] = $wpdb->prepare( 'c.orders <= %d', (int) $args['orders_max'] );
		}
		if ( ! empty( $args['last_from'] ) ) {
			$where[] = $wpdb->prepare( 'c.last_order_at >= %s', self::day_bound( (string) $args['last_from'], false ) );
		}
		if ( ! empty( $args['last_to'] ) ) {
			$where[] = $wpdb->prepare( 'c.last_order_at <= %s', self::day_bound( (string) $args['last_to'], true ) );
		}
		if ( ! empty( $args['first_from'] ) ) {
			$where[] = $wpdb->prepare( 'c.first_order_at >= %s', self::day_bound( (string) $args['first_from'], false ) );
		}
		if ( ! empty( $args['first_to'] ) ) {
			$where[] = $wpdb->prepare( 'c.first_order_at <= %s', self::day_bound( (string) $args['first_to'], true ) );
		}
		if ( ! empty( $args['country'] ) ) {
			$where[] = $wpdb->prepare( 'c.country = %s', strtoupper( substr( (string) $args['country'], 0, 2 ) ) );
		}
		if ( ! empty( $args['source'] ) ) {
			$where[] = $wpdb->prepare( 'c.source = %s', (string) $args['source'] );
		}
		if ( ! empty( $args['tag'] ) ) {
			// Whole tag in the comma-separated list (CONCAT/LIKE instead of FIND_IN_SET(), which SQLite lacks).
			$where[] = $wpdb->prepare( "CONCAT(',', COALESCE(c.tags, ''), ',') LIKE %s", '%,' . $wpdb->esc_like( (string) $args['tag'] ) . ',%' );
		}
		if ( ! empty( $args['product_id'] ) ) {
			$where[] = $wpdb->prepare( 'EXISTS (SELECT 1 FROM %i cp WHERE cp.customer_id = c.id AND cp.product_id = %d)', Schema::table( 'products' ), (int) $args['product_id'] );
		}
		if ( ! empty( $args['category_id'] ) ) {
			$where[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM %i cp INNER JOIN %i tr ON tr.object_id = cp.product_id INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat' WHERE cp.customer_id = c.id AND tt.term_id = %d)", Schema::table( 'products' ), $wpdb->term_relationships, $wpdb->term_taxonomy, (int) $args['category_id'] );
		}
		if ( ! empty( $args['coupon'] ) ) {
			$where[] = $wpdb->prepare( 'EXISTS (SELECT 1 FROM %i cc WHERE cc.customer_id = c.id AND cc.coupon_code = %s)', Schema::table( 'coupons' ), strtolower( (string) $args['coupon'] ) );
		}
		if ( ! empty( $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[] = $wpdb->prepare( '(c.email LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s)', $like, $like, $like );
		}
		if ( ! empty( $args['ids'] ) ) {
			$ids     = array_map( 'intval', (array) $args['ids'] );
			$where[] = $wpdb->prepare( 'c.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		}
		$orderby = in_array( $args['orderby'] ?? '', self::SORTABLE, true ) ? (string) $args['orderby'] : 'total_spent';
		$asc     = 'ASC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) );
		$per     = max( 1, min( 500, (int) ( $args['per_page'] ?? 25 ) ) );
		$page    = max( 1, (int) ( $args['page'] ?? 1 ) );
		$total   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i c WHERE ' . implode( ' AND ', $where ), Schema::table( 'customers' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fragments prepared above.
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT c.* FROM %i c WHERE ' . implode( ' AND ', $where ) . ' ORDER BY %i ' . ( $asc ? 'ASC' : 'DESC' ) . ', c.id ASC LIMIT %d OFFSET %d', Schema::table( 'customers' ), $orderby, $per, ( $page - 1 ) * $per ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fragments prepared above; direction is a literal branch.
		return array(
			'items' => array_map( array( $this, 'cast' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * A Y-m-d filter value expanded to the start or end of that day.
	 *
	 * @param string $value Date or datetime.
	 * @param bool   $end End of day.
	 */
	private static function day_bound( string $value, bool $end ): string {
		if ( 10 !== strlen( $value ) ) {
			return $value;
		}
		return $value . ( $end ? ' 23:59:59' : ' 00:00:00' );
	}

	/**
	 * Products bought by a customer, most bought first.
	 *
	 * @param int $id Customer.
	 * @param int $limit Maximum rows.
	 */
	public function products( int $id, int $limit = 20 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, qty, last_at FROM %i WHERE customer_id = %d ORDER BY qty DESC, product_id ASC LIMIT %d', Schema::table( 'products' ), $id, max( 1, $limit ) ), ARRAY_A );
	}

	/**
	 * Coupons used by a customer.
	 *
	 * @param int $id Customer.
	 */
	public function coupons( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT coupon_code, uses FROM %i WHERE customer_id = %d ORDER BY uses DESC, coupon_code ASC', Schema::table( 'coupons' ), $id ), ARRAY_A );
	}

	/**
	 * Months with orders for a customer.
	 *
	 * @param int $id Customer.
	 */
	public function months( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ym, orders, revenue FROM %i WHERE customer_id = %d ORDER BY ym ASC', Schema::table( 'months' ), $id ), ARRAY_A );
	}

	/**
	 * Anonymise a customer (privacy erasure): replace identifying columns and drop the segment
	 * memberships, keep aggregates.
	 *
	 * @param string $email Email.
	 */
	public function anonymise( string $email ): bool {
		global $wpdb;
		$row = $this->find_by_email( $email );
		if ( ! $row ) {
			return false;
		}
		$id = (int) $row['id'];
		$this->update(
			$id,
			array(
				'email'        => 'deleted-' . $row['id'] . '@anonymised.invalid',
				'user_id'      => null,
				'first_name'   => null,
				'last_name'    => null,
				'notes'        => null,
				'tags'         => null,
				'unsubscribed' => 1,
			)
		);
		// Spend, scores and segment would put the row back into segments on the next refresh.
		$this->reset_aggregates( $id );
		// Which segments the person was in, and since when, is personal data too.
		$wpdb->delete( Schema::table( 'members' ), array( 'customer_id' => $id ), array( '%d' ) );
		return true;
	}

	/**
	 * Distinct countries and sources for filters.
	 */
	public function facets(): array {
		global $wpdb;
		return array(
			'countries' => array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT country FROM %i WHERE country IS NOT NULL AND country <> '' ORDER BY country", Schema::table( 'customers' ) ) ) ),
			'sources'   => array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT source FROM %i WHERE source IS NOT NULL AND source <> '' ORDER BY source", Schema::table( 'customers' ) ) ) ),
			'tags'      => $this->all_tags(),
		);
	}

	/**
	 * All tags in use.
	 *
	 * @return string[]
	 */
	public function all_tags(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT tags FROM %i WHERE tags IS NOT NULL AND tags <> ''", Schema::table( 'customers' ) ) );
		$tags = array();
		foreach ( $rows as $r ) {
			foreach ( explode( ',', (string) $r ) as $t ) {
				$tags[ $t ] = true;
			}
		}
		ksort( $tags );
		return array_keys( $tags );
	}

	/**
	 * Add a tag to customers.
	 *
	 * @param int[]  $ids Ids.
	 * @param string $tag Tag.
	 */
	public function add_tag( array $ids, string $tag ): int {
		$tag = sanitize_text_field( str_replace( ',', ' ', $tag ) );
		$n   = 0;
		foreach ( $this->find_many( $ids ) as $row ) {
			$tags = is_array( $row['tags'] ) ? $row['tags'] : array_filter( explode( ',', (string) $row['tags'] ) );
			if ( in_array( $tag, $tags, true ) ) {
				continue;
			}
			$tags[] = $tag;
			$this->update( (int) $row['id'], array( 'tags' => implode( ',', $tags ) ) );
			++$n;
		}
		return $n;
	}

	/**
	 * Cast a row.
	 *
	 * @param array $row Row.
	 */
	public function cast( array $row ): array {
		foreach ( array( 'id', 'user_id', 'orders', 'refunds', 'days_since_last', 'r_score', 'f_score', 'm_score', 'top_product_id', 'top_category_id', 'unsubscribed', 'mixed_currency' ) as $k ) {
			if ( array_key_exists( $k, $row ) ) {
				$row[ $k ] = null === $row[ $k ] ? null : (int) $row[ $k ];
			}
		}
		foreach ( array( 'total_spent', 'aov', 'avg_days_between' ) as $k ) {
			if ( array_key_exists( $k, $row ) ) {
				$row[ $k ] = null === $row[ $k ] ? null : round( (float) $row[ $k ], 2 );
			}
		}
		$row['marketing_optin'] = isset( $row['marketing_optin'] ) ? (int) $row['marketing_optin'] : null;
		$row['tags']            = array_values( array_filter( explode( ',', (string) ( $row['tags'] ?? '' ) ) ) );
		return $row;
	}
}
