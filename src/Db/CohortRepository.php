<?php
/**
 * Cohort table.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Repository for repeatwright_cohorts.
 */
class CohortRepository {

	/**
	 * Rebuild the cohort table from customer months.
	 *
	 * @param int $months How many cohort months back.
	 * @param int $offsets Max month offset.
	 */
	public function rebuild( int $months = 12, int $offsets = 12 ): void {
		global $wpdb;
		$co    = Schema::table( 'cohorts' );
		$c     = Schema::table( 'customers' );
		$m     = Schema::table( 'months' );
		$start = gmdate( 'Y-m', strtotime( 'first day of -' . ( $months - 1 ) . ' months' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $co ) );
		// Customers and revenue per first-order month and order month. The month offset is worked
		// out here rather than with MySQL's PERIOD_DIFF(), which the SQLite database of WordPress
		// Playground does not have. Within one cohort each order month is exactly one offset.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE_FORMAT(c.first_order_at, '%%Y-%%m') AS cohort_month, m.ym AS ym, COUNT(DISTINCT c.id) AS customers, SUM(m.revenue) AS revenue
				FROM %i c INNER JOIN %i m ON m.customer_id = c.id
				WHERE c.orders > 0 AND c.first_order_at >= %s
				GROUP BY cohort_month, m.ym",
				$c,
				$m,
				$start . '-01 00:00:00'
			),
			ARRAY_A
		);
		$now  = current_time( 'mysql', true );
		$args = array( $co );
		$n    = 0;
		foreach ( $rows as $r ) {
			$offset = self::month_number( (string) $r['ym'] ) - self::month_number( (string) $r['cohort_month'] );
			if ( $offset < 0 || $offset > $offsets ) {
				continue;
			}
			array_push( $args, (string) $r['cohort_month'], $offset, (int) $r['customers'], (float) $r['revenue'], $now );
			++$n;
		}
		if ( $n ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (cohort_month, month_offset, customers, revenue, created_at) VALUES ' . implode( ',', array_fill( 0, $n, '(%s,%d,%d,%f,%s)' ) ), $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		}
	}

	/**
	 * Months since year 0 for a "YYYY-MM" value (0 when it is not one).
	 *
	 * @param string $ym Year and month.
	 */
	private static function month_number( string $ym ): int {
		return 1 === preg_match( '/^(\d{4})-(\d{2})$/', $ym, $m ) ? (int) $m[1] * 12 + (int) $m[2] : 0;
	}

	/**
	 * Matrix rows.
	 *
	 * @return array[] cohort_month, month_offset, customers, revenue
	 */
	public function all(): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT cohort_month, month_offset, customers, revenue FROM %i ORDER BY cohort_month ASC, month_offset ASC', Schema::table( 'cohorts' ) ), ARRAY_A );
	}
}
