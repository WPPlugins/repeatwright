<?php
/**
 * Weekly summary data.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Reports;

use Repeatwright\Aggregation\OrderReader;
use Repeatwright\Aggregation\StatsBuilder;
use Repeatwright\Db\Schema;
use Repeatwright\Jobs\RecalcManager;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Aggregate numbers for the weekly summary email: new and returning customers for the seven full
 * days ending yesterday (site timezone) and the seven days before, repeat rate, the returning
 * customers' share of the period's revenue, and RFM segment counts compared with last week's
 * stored snapshot. Counts and money totals only, never customer details.
 *
 * @since 1.1.0
 */
class WeeklyDigest {

	const SNAPSHOT = 'repeatwright_digest_snapshot';

	/**
	 * Orders read per page when scanning the period.
	 */
	const PAGE = 200;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Order reader.
	 *
	 * @var OrderReader
	 */
	private $reader;

	/**
	 * Stats builder (applies the same counting rules as the customer table).
	 *
	 * @var StatsBuilder
	 */
	private $stats;

	/**
	 * Constructor.
	 *
	 * @param Settings     $settings Settings.
	 * @param OrderReader  $reader Reader.
	 * @param StatsBuilder $stats Stats builder.
	 */
	public function __construct( Settings $settings, OrderReader $reader, StatsBuilder $stats ) {
		$this->settings = $settings;
		$this->reader   = $reader;
		$this->stats    = $stats;
	}

	/**
	 * The digest numbers.
	 *
	 * @param \DateTimeImmutable|null $now Reference time (defaults to now); the period is the seven full days before its date in the site timezone.
	 * @return array{period:array{from:string,to:string,prev_from:string,prev_to:string},new:int,returning:int,prev_new:int,prev_returning:int,repeat_rate:float|null,returning_revenue_share:float|null,revenue:float,returning_revenue:float,segments:array<int,array{key:string,label:string,count:int,change:int|null}>,has_data:bool}
	 */
	public function data( ?\DateTimeImmutable $now = null ): array {
		$tz        = wp_timezone();
		$local     = ( $now ? $now : new \DateTimeImmutable( 'now', $tz ) )->setTimezone( $tz );
		$to        = $local->setTime( 0, 0, 0 )->modify( '-1 day' );
		$from      = $to->modify( '-6 days' );
		$prev_to   = $from->modify( '-1 day' );
		$prev_from = $prev_to->modify( '-6 days' );

		$cur  = $this->period_numbers( $from, $to );
		$prev = $this->period_numbers( $prev_from, $prev_to );

		return array(
			'period'                  => array(
				'from'      => $from->format( 'Y-m-d' ),
				'to'        => $to->format( 'Y-m-d' ),
				'prev_from' => $prev_from->format( 'Y-m-d' ),
				'prev_to'   => $prev_to->format( 'Y-m-d' ),
			),
			'new'                     => $cur['new'],
			'returning'               => $cur['returning'],
			'prev_new'                => $prev['new'],
			'prev_returning'          => $prev['returning'],
			'repeat_rate'             => $this->repeat_rate( $from, $to ),
			'returning_revenue_share' => $cur['revenue'] > 0 ? round( 100 * $cur['returning_revenue'] / $cur['revenue'], 1 ) : null,
			'revenue'                 => round( $cur['revenue'], 2 ),
			'returning_revenue'       => round( $cur['returning_revenue'], 2 ),
			'segments'                => $this->segments(),
			'has_data'                => RecalcManager::is_built() && $this->customer_count() > 0,
		);
	}

	/**
	 * Last stored segment snapshot: array( 'date' => Y-m-d, 'segments' => key => count ), or an empty array.
	 */
	public function snapshot(): array {
		$snap = get_option( self::SNAPSHOT, array() );
		return is_array( $snap ) && isset( $snap['segments'] ) && is_array( $snap['segments'] ) ? $snap : array();
	}

	/**
	 * Replace the snapshot with these segment counts (not autoloaded).
	 *
	 * @param array $segments Segment rows (key, count) as returned in data()['segments'].
	 */
	public function store_snapshot( array $segments ): void {
		$counts = array();
		foreach ( $segments as $s ) {
			if ( is_array( $s ) && isset( $s['key'] ) ) {
				$counts[ (string) $s['key'] ] = (int) ( $s['count'] ?? 0 );
			}
		}
		delete_option( self::SNAPSHOT );
		add_option(
			self::SNAPSHOT,
			array(
				'date'     => wp_date( 'Y-m-d' ),
				'segments' => $counts,
			),
			'',
			false
		);
	}

	/**
	 * UTC datetime string of a local day boundary.
	 *
	 * @param \DateTimeImmutable $day Local day.
	 * @param bool               $end End of day.
	 */
	private static function utc( \DateTimeImmutable $day, bool $end ): string {
		$d = $end ? $day->setTime( 23, 59, 59 ) : $day->setTime( 0, 0, 0 );
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * New customers (first order in the period), returning customers (an order in the period, first
	 * order before it) and revenue in one period.
	 *
	 * @param \DateTimeImmutable $from First local day.
	 * @param \DateTimeImmutable $to Last local day.
	 * @return array{new:int,returning:int,revenue:float,returning_revenue:float}
	 */
	private function period_numbers( \DateTimeImmutable $from, \DateTimeImmutable $to ): array {
		global $wpdb;
		$c       = Schema::table( 'customers' );
		$from_dt = self::utc( $from, false );
		$to_dt   = self::utc( $to, true );
		$new     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE orders > 0 AND first_order_at BETWEEN %s AND %s', $c, $from_dt, $to_dt ) );

		// Spend per customer in the period, with the same counting rules as the customer table.
		$spent = array();
		$start = $from->setTime( 0, 0, 0 )->getTimestamp();
		$end   = $to->setTime( 23, 59, 59 )->getTimestamp();
		for ( $page = 1; ; $page++ ) {
			$orders = wc_get_orders(
				array(
					'status'       => $this->reader->statuses(),
					'type'         => 'shop_order',
					'date_created' => $start . '...' . $end,
					'limit'        => self::PAGE,
					'page'         => $page,
					'orderby'      => 'ID',
					'order'        => 'ASC',
					'return'       => 'objects',
				)
			);
			$orders = is_array( $orders ) ? $orders : array();
			foreach ( $this->stats->accumulate( $orders ) as $key => $row ) {
				$spent[ (string) $key ] = ( $spent[ (string) $key ] ?? 0.0 ) + (float) $row['spent'];
			}
			if ( count( $orders ) < self::PAGE ) {
				break;
			}
		}

		$first = array();
		foreach ( array_chunk( array_keys( $spent ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT email, first_order_at FROM %i WHERE email IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( $c ), $chunk ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
			foreach ( (array) $rows as $r ) {
				$first[ (string) $r['email'] ] = (string) $r['first_order_at'];
			}
		}

		$returning         = 0;
		$revenue           = 0.0;
		$returning_revenue = 0.0;
		foreach ( $spent as $key => $amount ) {
			$revenue += $amount;
			if ( isset( $first[ $key ] ) && '' !== $first[ $key ] && $first[ $key ] < $from_dt ) {
				++$returning;
				$returning_revenue += $amount;
			}
		}
		return array(
			'new'               => $new,
			'returning'         => $returning,
			'revenue'           => $revenue,
			'returning_revenue' => $returning_revenue,
		);
	}

	/**
	 * Repeat rate as the dashboard computes it: of the customers whose first order is in the period
	 * when the repeat rate is windowed (the default), otherwise of all customers. Null without customers.
	 *
	 * @param \DateTimeImmutable $from First local day.
	 * @param \DateTimeImmutable $to Last local day.
	 */
	private function repeat_rate( \DateTimeImmutable $from, \DateTimeImmutable $to ): ?float {
		global $wpdb;
		$windowed = (bool) $this->settings->get( 'repeat_rate_window', true );
		$row      = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS customers, SUM(orders >= 2) AS repeaters FROM %i WHERE orders > 0 AND ( %d = 0 OR first_order_at BETWEEN %s AND %s )', Schema::table( 'customers' ), (int) $windowed, self::utc( $from, false ), self::utc( $to, true ) ), ARRAY_A );
		$total    = (int) ( $row['customers'] ?? 0 );
		return $total > 0 ? round( 100 * (int) $row['repeaters'] / $total, 1 ) : null;
	}

	/**
	 * Customers with at least one counted order.
	 */
	private function customer_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE orders > 0', Schema::table( 'customers' ) ) );
	}

	/**
	 * The eleven RFM segments with their counts and the change since the stored snapshot.
	 *
	 * @return array<int,array{key:string,label:string,count:int,change:int|null}>
	 */
	private function segments(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT segment, COUNT(*) AS n FROM %i WHERE orders > 0 GROUP BY segment', Schema::table( 'customers' ) ), ARRAY_A );
		$by   = array();
		foreach ( (array) $rows as $r ) {
			$by[ (string) $r['segment'] ] = (int) $r['n'];
		}
		$snap = $this->snapshot();
		$out  = array();
		foreach ( Settings::segment_labels() as $key => $label ) {
			$count = (int) ( $by[ $key ] ?? 0 );
			$out[] = array(
				'key'    => $key,
				'label'  => $label,
				'count'  => $count,
				'change' => $snap ? $count - (int) ( $snap['segments'][ $key ] ?? 0 ) : null,
			);
		}
		return $out;
	}
}
