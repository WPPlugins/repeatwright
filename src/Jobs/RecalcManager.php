<?php
/**
 * Full recalculation in batches.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Jobs;

use Repeatwright\Aggregation\IncrementalUpdater;
use Repeatwright\Aggregation\OrderReader;
use Repeatwright\Aggregation\StatsBuilder;
use Repeatwright\Db\CohortRepository;
use Repeatwright\Db\CustomerRepository;
use Repeatwright\Rfm\Scorer;
use Repeatwright\Segments\Membership;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * State machine: pages through orders, then finalises, scores, segments and builds cohorts.
 */
class RecalcManager {

	const HOOK  = 'repeatwright_recalc_batch';
	const STATE = 'repeatwright_recalc_state';
	const LOCK  = 'repeatwright_batch_lock';

	/**
	 * Set (to a timestamp) only when a full recalculation completes. Until then the customer
	 * table is not built: order changes are not applied (those made while the first run is going
	 * are held back until it completes) and nightly rescoring is skipped.
	 */
	const BUILT = 'repeatwright_data_built';

	/**
	 * A "running" state with no progress for this long is treated as abandoned.
	 */
	const STALE = HOUR_IN_SECONDS;

	/**
	 * Reader.
	 *
	 * @var OrderReader
	 */
	private $reader;

	/**
	 * Builder.
	 *
	 * @var StatsBuilder
	 */
	private $builder;

	/**
	 * Customers.
	 *
	 * @var CustomerRepository
	 */
	private $customers;

	/**
	 * Scorer.
	 *
	 * @var Scorer
	 */
	private $scorer;

	/**
	 * Membership.
	 *
	 * @var Membership
	 */
	private $membership;

	/**
	 * Cohorts.
	 *
	 * @var CohortRepository
	 */
	private $cohorts;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param OrderReader        $reader Reader.
	 * @param StatsBuilder       $builder Builder.
	 * @param CustomerRepository $customers Customers.
	 * @param Scorer             $scorer Scorer.
	 * @param Membership         $membership Membership.
	 * @param CohortRepository   $cohorts Cohorts.
	 * @param Settings           $settings Settings.
	 */
	public function __construct( OrderReader $reader, StatsBuilder $builder, CustomerRepository $customers, Scorer $scorer, Membership $membership, CohortRepository $cohorts, Settings $settings ) {
		$this->reader     = $reader;
		$this->builder    = $builder;
		$this->customers  = $customers;
		$this->scorer     = $scorer;
		$this->membership = $membership;
		$this->cohorts    = $cohorts;
		$this->settings   = $settings;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action(
			self::HOOK,
			function () {
				$this->run_batch();
			}
		);
	}

	/**
	 * State.
	 */
	public function state(): array {
		$s = get_option( self::STATE, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Save state.
	 *
	 * @param array $state State.
	 */
	private function save( array $state ): void {
		$state['touched'] = time();
		update_option( self::STATE, $state, false );
	}

	/**
	 * Running? A state left at "running" by a crash or deactivation expires after STALE seconds.
	 */
	public function is_running(): bool {
		return self::running();
	}

	/**
	 * Whether a full recalculation is in progress (static form for the incremental updater).
	 */
	public static function running(): bool {
		$s = get_option( self::STATE, array() );
		if ( ! is_array( $s ) || 'running' !== ( $s['status'] ?? '' ) ) {
			return false;
		}
		$last = (int) ( $s['touched'] ?? ( $s['started'] ?? 0 ) );
		return $last > 0 && time() - $last < self::STALE;
	}

	/**
	 * Whether a full recalculation has completed at least once.
	 */
	public static function is_built(): bool {
		return (int) get_option( self::BUILT, 0 ) > 0;
	}

	/**
	 * Whether another process currently holds the batch lock.
	 */
	public function locked(): bool {
		return Lock::held( self::LOCK );
	}

	/**
	 * Start a full rebuild.
	 *
	 * @param bool $async Queue batches through Action Scheduler.
	 * @return int|\WP_Error Orders to process.
	 */
	public function start( bool $async = true ) {
		if ( $this->is_running() ) {
			return new \WP_Error( 'repeatwright_running', __( 'A recalculation is already running.', 'repeatwright' ) );
		}
		$total = $this->reader->count();
		$this->customers->reset_aggregates();
		$this->save(
			array(
				'status'    => 'running',
				'phase'     => 'orders',
				'last_id'   => 0,
				'total'     => $total,
				'processed' => 0,
				'started'   => time(),
				'batch'     => (int) $this->settings->get( 'batch_size', 500 ),
			)
		);
		if ( $async ) {
			Queue::enqueue( self::HOOK );
		}
		return $total;
	}

	/**
	 * Process one batch under the batch lock. Returns orders processed (0 when idle, finished,
	 * or while the admin poller and the Action Scheduler worker collide).
	 */
	public function run_batch(): int {
		return (int) Lock::with(
			self::LOCK,
			'run_batch',
			function () {
				return $this->run_batch_locked();
			},
			0
		);
	}

	/**
	 * Body of run_batch(), executed while holding the lock.
	 */
	private function run_batch_locked(): int {
		if ( ! $this->is_running() ) {
			return 0;
		}
		$state = $this->state();
		$start = microtime( true );
		$limit = (float) apply_filters( 'repeatwright_batch_time_budget', 20.0 );
		$n     = 0;
		if ( 'orders' === ( $state['phase'] ?? '' ) && ! isset( $state['last_id'] ) ) {
			// Saved by a version that paged by position: its page number cannot be turned into an
			// order id, so start the run over rather than add the orders already read twice.
			$this->customers->reset_aggregates();
			unset( $state['page'] );
			$state['last_id']   = 0;
			$state['processed'] = 0;
			$state['total']     = $this->reader->count();
		}
		if ( 'orders' === ( $state['phase'] ?? '' ) ) {
			$size = max( 50, (int) ( $state['batch'] ?? 500 ) );
			do {
				// Keyset paging: the next orders after the last id read. Orders that enter or leave
				// the counted statuses meanwhile cannot shift the pages still to come.
				$ids    = $this->reader->ids_after( (int) $state['last_id'], $size );
				$orders = $this->reader->orders( $ids );
				$this->builder->process( $orders );
				$n                 += count( $orders );
				$state['processed'] = (int) ( $state['processed'] ?? 0 ) + count( $orders );
				if ( $ids ) {
					$state['last_id'] = max( $ids );
				}
				$this->save( $state );
				if ( count( $ids ) < $size ) {
					$state['phase'] = 'finalize';
					break;
				}
			} while ( microtime( true ) - $start < $limit );
			if ( microtime( true ) - $start > $limit && 'orders' === $state['phase'] ) {
				$state['batch'] = max( 50, (int) floor( $size / 2 ) );
			}
		}
		if ( 'finalize' === ( $state['phase'] ?? '' ) ) {
			$this->finalize();
			$state['status']   = 'done';
			$state['finished'] = time();
			unset( $state['phase'] );
			update_option( 'repeatwright_last_recalc', time(), false );
			update_option( self::BUILT, time(), false );
			$this->save( $state );
			$this->apply_deferred();
			do_action( 'repeatwright_stats_computed', $state );
			return $n;
		}
		$this->save( $state );
		Queue::enqueue( self::HOOK );
		return $n;
	}

	/**
	 * Order changes that arrived while the rebuild ran were held back (applying them mid-run would
	 * add those customers' orders twice); rebuild those customers now from all their orders.
	 */
	private function apply_deferred(): void {
		if ( ! IncrementalUpdater::pending() ) {
			return;
		}
		$left = \Repeatwright\Plugin::instance()->get( IncrementalUpdater::class )->process_pending();
		if ( $left > 0 ) {
			Queue::enqueue( IncrementalUpdater::HOOK );
		}
	}

	/**
	 * Derived columns, scores, segments, cohorts.
	 */
	public function finalize(): void {
		$this->customers->finalize();
		$this->scorer->score_all();
		$this->membership->refresh_all();
		$this->cohorts->rebuild();
	}

	/**
	 * Run everything synchronously.
	 *
	 * @param callable|null $progress Callback(processed, total).
	 * @return int Orders processed.
	 */
	public function run_sync( ?callable $progress = null ): int {
		$total = 0;
		$guard = 0;
		$idle  = 0;
		while ( $this->is_running() && $guard++ < 1000000 ) {
			$n = $this->run_batch();
			if ( 0 === $n && $this->locked() ) {
				// Another worker holds the lock; wait for it rather than spin.
				if ( ++$idle > Lock::STALE ) {
					break;
				}
				sleep( 1 );
				continue;
			}
			$total += $n;
			Queue::cancel( self::HOOK );
			if ( $progress ) {
				$s = $this->state();
				$progress( (int) ( $s['processed'] ?? 0 ), (int) ( $s['total'] ?? 0 ) );
			}
		}
		return $total;
	}

	/**
	 * Cancel.
	 */
	public function cancel(): bool {
		if ( ! $this->is_running() ) {
			return false;
		}
		$s           = $this->state();
		$s['status'] = 'cancelled';
		$this->save( $s );
		Queue::cancel( self::HOOK );
		if ( IncrementalUpdater::pending() ) {
			Queue::enqueue( IncrementalUpdater::HOOK ); // Order changes held back during the run.
		}
		return true;
	}

	/**
	 * Status for the UI.
	 */
	public function status(): array {
		$s = $this->state();
		return array(
			'status'    => (string) ( $s['status'] ?? 'never' ),
			'total'     => (int) ( $s['total'] ?? 0 ),
			'processed' => (int) ( $s['processed'] ?? 0 ),
			'running'   => $this->is_running(),
			'finished'  => isset( $s['finished'] ) ? (int) $s['finished'] : null,
			'customers' => $this->customers->count(),
			'orders'    => $this->is_running() ? (int) ( $s['total'] ?? 0 ) : $this->reader->count(),
			'pending'   => Queue::has_pending( self::HOOK ),
			'queue_ok'  => function_exists( 'as_enqueue_async_action' ),
			'built'     => self::is_built(),
		);
	}
}
