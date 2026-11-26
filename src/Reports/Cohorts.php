<?php
/**
 * Cohort retention report.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Reports;

use Repeatwright\Db\CohortRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Shapes the cohort table into a matrix.
 */
class Cohorts {

	/**
	 * Repo.
	 *
	 * @var CohortRepository
	 */
	private $repo;

	/**
	 * Constructor.
	 *
	 * @param CohortRepository $repo Repo.
	 */
	public function __construct( CohortRepository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * Matrix: rows per cohort month with size and cells by offset.
	 */
	public function matrix(): array {
		$rows = array();
		foreach ( $this->repo->all() as $r ) {
			$ym = (string) $r['cohort_month'];
			if ( ! isset( $rows[ $ym ] ) ) {
				$rows[ $ym ] = array(
					'month' => $ym,
					'size'  => 0,
					'cells' => array(),
				);
			}
			$offset = (int) $r['month_offset'];
			if ( 0 === $offset ) {
				$rows[ $ym ]['size'] = (int) $r['customers'];
			}
			$rows[ $ym ]['cells'][ $offset ] = array(
				'customers' => (int) $r['customers'],
				'revenue'   => round( (float) $r['revenue'], 2 ),
				'percent'   => 0,
			);
		}
		$max = 0;
		foreach ( $rows as $ym => $row ) {
			foreach ( $row['cells'] as $offset => $cell ) {
				$rows[ $ym ]['cells'][ $offset ]['percent'] = $row['size'] > 0 ? round( 100 * $cell['customers'] / $row['size'], 1 ) : 0;
				$max                                        = max( $max, $offset );
			}
			ksort( $rows[ $ym ]['cells'] );
		}
		ksort( $rows );
		return array(
			'rows'    => array_values( $rows ),
			'offsets' => $max,
		);
	}
}
