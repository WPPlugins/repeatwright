<?php
/**
 * Overview report.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Reports;

use Repeatwright\Db\Schema;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * KPIs, RFM grid, LTV histogram, new vs returning revenue, top customers. Reads only repeatwright_* tables.
 */
class Overview {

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
	 * Report for a first-order date window.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to Y-m-d.
	 */
	public function report( string $from, string $to ): array {
		global $wpdb;
		$c        = Schema::table( 'customers' );
		$from_dt  = $from . ' 00:00:00';
		$to_dt    = $to . ' 23:59:59';
		$windowed = (bool) $this->settings->get( 'repeat_rate_window', true );
		$k        = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS customers, SUM(orders >= 2) AS repeaters, AVG(total_spent) AS avg_ltv, AVG(orders) AS avg_orders, SUM(total_spent) AS revenue, SUM(orders) AS orders FROM %i WHERE orders > 0 AND ( %d = 0 OR first_order_at BETWEEN %s AND %s )', $c, (int) $windowed, $from_dt, $to_dt ), ARRAY_A );
		$k        = $k ? $k : array();
		$all      = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS customers, SUM(orders >= 2) AS repeaters, AVG(total_spent) AS avg_ltv, AVG(orders) AS avg_orders, SUM(total_spent) AS revenue FROM %i WHERE orders > 0', $c ), ARRAY_A );
		$all      = $all ? $all : array();
		$active   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE orders > 0 AND days_since_last <= 90', $c ) );
		$median   = $this->median_days_between();
		// Repeat rate of the customers whose first order falls in the previous period of the same
		// length (the only KPI with a trend). Not comparable when the rate is not windowed.
		$len      = max( 1, (int) ( ( strtotime( $to_dt ) - strtotime( $from_dt ) ) / DAY_IN_SECONDS ) );
		$prev     = $windowed ? $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS customers, SUM(orders >= 2) AS repeaters FROM %i WHERE orders > 0 AND first_order_at BETWEEN %s AND %s', $c, gmdate( 'Y-m-d H:i:s', strtotime( $from_dt ) - $len * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', strtotime( $from_dt ) - 1 ) ), ARRAY_A ) : null;
		$rate     = (int) $k['customers'] > 0 ? round( 100 * (int) $k['repeaters'] / (int) $k['customers'], 1 ) : 0.0;
		$prevrate = $prev && (int) $prev['customers'] > 0 ? round( 100 * (int) $prev['repeaters'] / (int) $prev['customers'], 1 ) : null;

		$segments = array();
		$labels   = Settings::segment_labels();
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT segment, COUNT(*) AS n, SUM(total_spent) AS revenue FROM %i WHERE orders > 0 GROUP BY segment', $c ), ARRAY_A );
		$by       = array();
		foreach ( (array) $rows as $r ) {
			$by[ (string) $r['segment'] ] = $r;
		}
		$total_rev = (float) ( $all['revenue'] ?? 0 );
		foreach ( $labels as $key => $label ) {
			$segments[] = array(
				'key'     => $key,
				'label'   => $label,
				'count'   => (int) ( $by[ $key ]['n'] ?? 0 ),
				'revenue' => round( (float) ( $by[ $key ]['revenue'] ?? 0 ), 2 ),
				'share'   => $total_rev > 0 ? round( 100 * (float) ( $by[ $key ]['revenue'] ?? 0 ) / $total_rev, 1 ) : 0,
			);
		}
		$unscored = 0;
		foreach ( $by as $seg_key => $seg_row ) {
			if ( '' === (string) $seg_key || '0' === (string) $seg_key ) {
				$unscored += (int) $seg_row['n'];
			}
		}

		return array(
			'range'       => array(
				'from' => $from,
				'to'   => $to,
			),
			'windowed'    => $windowed,
			'kpis'        => array(
				'customers'        => (int) ( $k['customers'] ?? 0 ),
				'customers_all'    => (int) ( $all['customers'] ?? 0 ),
				'repeat_rate'      => $rate,
				'repeat_rate_prev' => $prevrate,
				'avg_ltv'          => round( (float) ( $k['avg_ltv'] ?? 0 ), 2 ),
				'avg_orders'       => round( (float) ( $k['avg_orders'] ?? 0 ), 2 ),
				'median_days'      => $median,
				'active_90'        => $active,
				'revenue'          => round( (float) ( $k['revenue'] ?? 0 ), 2 ),
				'orders'           => (int) ( $k['orders'] ?? 0 ),
			),
			'segments'    => $segments,
			'unscored'    => $unscored,
			'ltv'         => $this->ltv_histogram(),
			'monthly'     => $this->new_vs_returning( $from, $to ),
			'top'         => $this->top_customers( 10 ),
			'currency'    => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
			'mixed'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE mixed_currency = 1', $c ) ),
			'last_recalc' => (int) get_option( 'repeatwright_last_recalc', 0 ),
		);
	}

	/**
	 * Median of avg_days_between across repeat customers.
	 */
	public function median_days_between(): ?float {
		global $wpdb;
		$c = Schema::table( 'customers' );
		$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE orders > 1 AND avg_days_between IS NOT NULL', $c ) );
		if ( ! $n ) {
			return null;
		}
		$offset = (int) floor( ( $n - 1 ) / 2 );
		$limit  = $n % 2 ? 1 : 2;
		$vals   = $wpdb->get_col( $wpdb->prepare( 'SELECT avg_days_between FROM %i WHERE orders > 1 AND avg_days_between IS NOT NULL ORDER BY avg_days_between ASC LIMIT %d OFFSET %d', $c, $limit, $offset ) );
		$vals   = array_map( 'floatval', (array) $vals );
		return $vals ? round( array_sum( $vals ) / count( $vals ), 1 ) : null;
	}

	/**
	 * LTV buckets.
	 */
	public function ltv_histogram(): array {
		global $wpdb;
		$edges = array_values( array_map( 'floatval', (array) apply_filters( 'repeatwright_ltv_buckets', array( 25, 50, 100, 250, 500, 1000, 2500 ) ) ) );
		$out   = array();
		$args  = array();
		$prev  = 0.0;
		foreach ( $edges as $edge ) {
			array_push( $args, $prev, $edge );
			$out[] = array(
				'label' => $prev . '–' . $edge,
				'from'  => $prev,
				'to'    => $edge,
				'count' => 0,
			);
			$prev  = $edge;
		}
		$args[] = $prev;
		$args[] = Schema::table( 'customers' );
		$out[]  = array(
			'label' => $prev . '+',
			'from'  => $prev,
			'to'    => null,
			'count' => 0,
		);
		// One SUM() per bucket in edge order, read back positionally.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . implode( ', ', array_fill( 0, count( $edges ), 'SUM(total_spent >= %f AND total_spent < %f)' ) ) . ', SUM(total_spent >= %f) FROM %i WHERE orders > 0', $args ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		foreach ( $out as $i => $b ) {
			$out[ $i ]['count'] = (int) ( $row[ $i ] ?? 0 );
		}
		return $out;
	}

	/**
	 * New vs returning revenue per month within a range.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to Y-m-d.
	 */
	public function new_vs_returning( string $from, string $to ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.ym, SUM(IF(DATE_FORMAT(c.first_order_at, '%%Y-%%m') = m.ym, m.revenue, 0)) AS new_rev, SUM(IF(DATE_FORMAT(c.first_order_at, '%%Y-%%m') = m.ym, 0, m.revenue)) AS ret_rev, SUM(IF(DATE_FORMAT(c.first_order_at, '%%Y-%%m') = m.ym, 1, 0)) AS new_customers, SUM(IF(DATE_FORMAT(c.first_order_at, '%%Y-%%m') = m.ym, 0, 1)) AS ret_customers FROM %i m INNER JOIN %i c ON c.id = m.customer_id WHERE m.ym BETWEEN %s AND %s GROUP BY m.ym ORDER BY m.ym ASC", Schema::table( 'months' ), Schema::table( 'customers' ), substr( $from, 0, 7 ), substr( $to, 0, 7 ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'month'         => $r['ym'],
				'new'           => round( (float) $r['new_rev'], 2 ),
				'returning'     => round( (float) $r['ret_rev'], 2 ),
				'new_customers' => (int) $r['new_customers'],
				'ret_customers' => (int) $r['ret_customers'],
			);
		}
		return $out;
	}

	/**
	 * Top customers by spend.
	 *
	 * @param int $limit Limit.
	 */
	public function top_customers( int $limit = 10 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, email, first_name, last_name, orders, total_spent, segment, last_order_at FROM %i WHERE orders > 0 ORDER BY total_spent DESC, id ASC LIMIT %d', Schema::table( 'customers' ), $limit ), ARRAY_A );
		return array_map(
			static function ( $r ) {
				$r['id']          = (int) $r['id'];
				$r['orders']      = (int) $r['orders'];
				$r['total_spent'] = round( (float) $r['total_spent'], 2 );
				return $r;
			},
			(array) $rows
		);
	}
}
