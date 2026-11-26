<?php
/**
 * RFM grid to segment label.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rfm;

defined( 'ABSPATH' ) || exit;

/**
 * Standard RFM segment mapping.
 */
class Segmenter {

	/**
	 * Segment key for scores.
	 *
	 * @param int $r Recency score 1-5.
	 * @param int $f Frequency score 1-5.
	 * @param int $m Monetary score 1-5.
	 * @param int $orders Order count.
	 * @param int $days_since_last Days since last order.
	 * @param int $window Recency window (days); beyond it => lost.
	 */
	public static function segment( int $r, int $f, int $m, int $orders, int $days_since_last, int $window = 730 ): string {
		if ( $orders <= 0 ) {
			return '';
		}
		if ( $days_since_last > $window ) {
			return 'lost';
		}
		$fm  = ( $f + $m ) / 2;
		$key = '';
		if ( $r >= 4 && $fm >= 4 ) {
			$key = 'champions';
		} elseif ( $r >= 3 && $fm >= 3 ) {
			$key = 'loyal';
		} elseif ( 5 === $r && 1 === $orders ) {
			$key = 'new';
		} elseif ( 4 === $r && $fm <= 1.5 && $orders <= 1 ) {
			$key = 'promising';
		} elseif ( $r >= 3 && $fm <= 3 ) {
			$key = 'potential';
		} elseif ( 1 === $r && $fm >= 4.5 ) {
			$key = 'cant_lose';
		} elseif ( $r <= 2 && $fm >= 3 ) {
			$key = 'risk';
		} elseif ( $r >= 2 && $r <= 3 && $fm >= 2 ) {
			$key = 'attention';
		} elseif ( $r >= 2 && $r <= 3 ) {
			$key = 'sleep';
		} elseif ( 1 === $r && $fm <= 1 ) {
			$key = 'lost';
		} else {
			$key = 'hibernating';
		}
		return (string) apply_filters( 'repeatwright_segment_key', $key, compact( 'r', 'f', 'm', 'orders', 'days_since_last' ) );
	}

	/**
	 * Human explanation for a score set.
	 *
	 * @param int $r R.
	 * @param int $f F.
	 * @param int $m M.
	 */
	public static function explain( int $r, int $f, int $m ): string {
		$words = array(
			1 => __( 'bottom 20%', 'repeatwright' ),
			2 => __( 'below average', 'repeatwright' ),
			3 => __( 'average', 'repeatwright' ),
			4 => __( 'above average', 'repeatwright' ),
			5 => __( 'top 20%', 'repeatwright' ),
		);
		return sprintf(
			/* translators: 1: recency rank, 2: frequency rank, 3: monetary rank. */
			__( 'Recency %1$s, frequency %2$s, spend %3$s compared with other customers.', 'repeatwright' ),
			$words[ max( 1, min( 5, $r ) ) ],
			$words[ max( 1, min( 5, $f ) ) ],
			$words[ max( 1, min( 5, $m ) ) ]
		);
	}
}
