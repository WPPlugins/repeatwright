<?php
/**
 * RFM thresholds.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rfm;

defined( 'ABSPATH' ) || exit;

/**
 * Quintile boundaries for a numeric series.
 */
class Thresholds {

	const OPTION = 'repeatwright_thresholds_cache';

	/**
	 * Four boundaries at the 20/40/60/80 percentiles (values at those ranks).
	 *
	 * @param array $values Numeric values.
	 * @return float[] Four ascending boundaries (empty when no data).
	 */
	public static function quintiles( array $values ): array {
		$values = array_values( array_map( 'floatval', $values ) );
		if ( ! $values ) {
			return array();
		}
		sort( $values );
		$n   = count( $values );
		$out = array();
		foreach ( array( 0.2, 0.4, 0.6, 0.8 ) as $q ) {
			$idx   = (int) floor( $q * ( $n - 1 ) );
			$out[] = $values[ $idx ];
		}
		return $out;
	}

	/**
	 * Score 1-5 for a value given ascending boundaries (ties share the lower score).
	 * With $higher_is_better false (recency), small values score 5.
	 *
	 * @param float   $value Value.
	 * @param float[] $bounds Four boundaries.
	 * @param bool    $higher_is_better Direction.
	 */
	public static function score( float $value, array $bounds, bool $higher_is_better = true ): int {
		if ( 4 !== count( $bounds ) ) {
			return 3;
		}
		$rank = 1;
		foreach ( $bounds as $b ) {
			if ( $value > (float) $b ) {
				++$rank;
			}
		}
		$rank = max( 1, min( 5, $rank ) );
		return $higher_is_better ? $rank : 6 - $rank;
	}
}
