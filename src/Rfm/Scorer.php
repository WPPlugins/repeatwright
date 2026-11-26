<?php
/**
 * RFM scorer.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rfm;

use Repeatwright\Db\CustomerRepository;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Computes thresholds over the customer base and assigns scores + segments.
 */
class Scorer {

	/**
	 * Repo.
	 *
	 * @var CustomerRepository
	 */
	private $customers;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param CustomerRepository $customers Repo.
	 * @param Settings           $settings Settings.
	 */
	public function __construct( CustomerRepository $customers, Settings $settings ) {
		$this->customers = $customers;
		$this->settings  = $settings;
	}

	/**
	 * Recency window in days.
	 */
	public function window(): int {
		return (int) $this->settings->get( 'recency_window', 730 );
	}

	/**
	 * Current thresholds (computed or fixed).
	 *
	 * @param bool $recompute Recompute quintiles from data.
	 * @return array{r:float[], f:float[], m:float[], method:string}
	 */
	public function thresholds( bool $recompute = false ): array {
		if ( 'fixed' === $this->settings->get( 'rfm_method', 'quintile' ) ) {
			return array(
				'r'      => array_map( 'floatval', (array) $this->settings->get( 'fixed_recency' ) ),
				'f'      => array_map( 'floatval', (array) $this->settings->get( 'fixed_frequency' ) ),
				'm'      => array_map( 'floatval', (array) $this->settings->get( 'fixed_monetary' ) ),
				'method' => 'fixed',
			);
		}
		$cached = get_option( Thresholds::OPTION );
		if ( ! $recompute && is_array( $cached ) && isset( $cached['r'] ) ) {
			return $cached;
		}
		$values = $this->customers->rfm_values( $this->window() );
		$t      = array(
			'r'      => Thresholds::quintiles( $values['recency'] ),
			'f'      => Thresholds::quintiles( $values['frequency'] ),
			'm'      => Thresholds::quintiles( $values['monetary'] ),
			'method' => 'quintile',
			'n'      => count( $values['recency'] ),
		);
		update_option( Thresholds::OPTION, $t, false );
		return $t;
	}

	/**
	 * Score one customer with current thresholds.
	 *
	 * @param int   $days_since_last Recency.
	 * @param int   $orders Frequency.
	 * @param float $spent Monetary.
	 * @return array{r:int,f:int,m:int}|null
	 */
	public function score_one( int $days_since_last, int $orders, float $spent ): ?array {
		$t = $this->thresholds();
		if ( 4 !== count( $t['r'] ) ) {
			return null;
		}
		return array(
			'r' => Thresholds::score( (float) $days_since_last, $t['r'], false ),
			'f' => Thresholds::score( (float) $orders, $t['f'], true ),
			'm' => Thresholds::score( $spent, $t['m'], true ),
		);
	}

	/**
	 * Score and segment everyone.
	 *
	 * @return int Customers scored.
	 */
	public function score_all(): int {
		$t = $this->thresholds( true );
		if ( 4 !== count( $t['r'] ) || 4 !== count( $t['f'] ) || 4 !== count( $t['m'] ) ) {
			$this->customers->clear_scores();
			return 0;
		}
		$n     = $this->customers->set_scores( $t['r'], $t['f'], $t['m'] );
		$after = 0;
		$win   = $this->window();
		$count = 1000;
		while ( 1000 === $count ) {
			$rows  = $this->customers->chunk_scores( $after, 1000 );
			$count = count( $rows );
			$map   = array();
			foreach ( $rows as $r ) {
				$after         = (int) $r['id'];
				$map[ $after ] = Segmenter::segment( (int) $r['r_score'], (int) $r['f_score'], (int) $r['m_score'], (int) $r['orders'], (int) $r['days_since_last'], $win );
			}
			$this->customers->set_segments( $map );
		}
		return (int) $n;
	}
}
