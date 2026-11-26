<?php
/**
 * Keeps one customer's row fresh between nightly runs.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Aggregation;

use Repeatwright\Db\CustomerRepository;
use Repeatwright\Jobs\Queue;
use Repeatwright\Jobs\RecalcManager;
use Repeatwright\Rfm\Scorer;
use Repeatwright\Rfm\Segmenter;

defined( 'ABSPATH' ) || exit;

/**
 * Recomputes a single customer from all their orders (in place, keeping the row id) and re-scores with cached thresholds.
 *
 * Work is keyed by customer identity (user id + email), not by order, so an order that has been
 * trashed or deleted by the time the update runs is simply left out of the rebuild. While a full
 * recalculation runs, updates are held in a pending list and applied when it completes: rebuilding
 * a customer mid-run would add the orders the full run has not reached yet a second time.
 */
class IncrementalUpdater {

	/**
	 * Background action that processes the pending identities.
	 */
	const HOOK = 'repeatwright_update_identities';

	/**
	 * Option holding identities waiting for a rebuild: email => [user_id, anonymise].
	 */
	const PENDING = 'repeatwright_pending_identities';

	/**
	 * Rebuilds per pending run; the rest are queued for the next run.
	 */
	const BATCH = 200;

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
	 * Identity.
	 *
	 * @var CustomerIdentity
	 */
	private $identity;

	/**
	 * Repo.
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
	 * Constructor.
	 *
	 * @param OrderReader        $reader Reader.
	 * @param StatsBuilder       $builder Builder.
	 * @param CustomerIdentity   $identity Identity.
	 * @param CustomerRepository $customers Repo.
	 * @param Scorer             $scorer Scorer.
	 */
	public function __construct( OrderReader $reader, StatsBuilder $builder, CustomerIdentity $identity, CustomerRepository $customers, Scorer $scorer ) {
		$this->reader    = $reader;
		$this->builder   = $builder;
		$this->identity  = $identity;
		$this->customers = $customers;
		$this->scorer    = $scorer;
	}

	/**
	 * Identity of an order: the resolved customer, or (for an order that is not counted, such as an
	 * excluded role) its billing email so the summary built from earlier orders is still refreshed.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{user_id:int,key:string}|null
	 */
	public function identity_of( \WC_Order $order ): ?array {
		$id = $this->identity->resolve( $order );
		if ( $id ) {
			return array(
				'user_id' => (int) $id['user_id'],
				'key'     => (string) $id['key'],
			);
		}
		$email = CustomerIdentity::normalise( (string) $order->get_billing_email() );
		return '' !== $email ? array(
			'user_id' => 0,
			'key'     => $email,
		) : null;
	}

	/**
	 * Update from an order (any status): finds the identity and rebuilds it.
	 *
	 * @param int $order_id Order.
	 * @return int|null Customer id.
	 */
	public function update_from_order( int $order_id ): ?int {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$id = $this->identity_of( $order );
		return $id ? $this->update_identity( $id['user_id'], $id['key'] ) : null;
	}

	/**
	 * Rebuild one identity now, or hold it until a running full recalculation completes.
	 *
	 * @param int    $user_id User.
	 * @param string $email Email.
	 * @return int|null Customer id (null when no counted orders remain or the update was deferred).
	 */
	public function update_identity( int $user_id, string $email ): ?int {
		if ( RecalcManager::running() ) {
			self::queue( $user_id, $email );
			return null;
		}
		return $this->rebuild( $user_id, $email );
	}

	/**
	 * Rebuild an identity and anonymise its summary when no counted order is left (WooCommerce
	 * removed the personal data from one of its orders). Deferred like update_identity().
	 *
	 * @param int    $user_id User.
	 * @param string $email Email.
	 */
	public function update_or_anonymise( int $user_id, string $email ): void {
		if ( RecalcManager::running() ) {
			self::queue( $user_id, $email, true );
			return;
		}
		$existing = $this->customers->find_by_email( $email );
		if ( ! $existing ) {
			return;
		}
		$this->rebuild( $user_id, $email );
		$row = $this->customers->find( (int) $existing['id'] );
		if ( $row && (int) $row['orders'] < 1 ) {
			$this->customers->anonymise( $email );
		}
	}

	/**
	 * Remember an identity for a later rebuild (background action or end of a full recalculation).
	 * Kept in an option rather than in the queued action's arguments so no email address is written
	 * to the Action Scheduler tables.
	 *
	 * @param int    $user_id User.
	 * @param string $email Email.
	 * @param bool   $anonymise_if_empty Anonymise the summary when no counted order is left.
	 */
	public static function queue( int $user_id, string $email, bool $anonymise_if_empty = false ): void {
		$email = CustomerIdentity::normalise( $email );
		if ( '' === $email ) {
			return;
		}
		$list           = self::pending();
		$prev           = $list[ $email ] ?? array(
			'user_id'   => 0,
			'anonymise' => false,
		);
		$list[ $email ] = array(
			'user_id'   => $user_id > 0 ? $user_id : $prev['user_id'],
			'anonymise' => $anonymise_if_empty || $prev['anonymise'],
		);
		update_option( self::PENDING, $list, false );
	}

	/**
	 * Identities waiting for a rebuild.
	 *
	 * @return array<string, array{user_id:int, anonymise:bool}>
	 */
	public static function pending(): array {
		$list = get_option( self::PENDING, array() );
		$out  = array();
		foreach ( is_array( $list ) ? $list : array() as $email => $entry ) {
			if ( ! is_string( $email ) || '' === $email || ! is_array( $entry ) ) {
				continue;
			}
			$out[ $email ] = array(
				'user_id'   => (int) ( $entry['user_id'] ?? 0 ),
				'anonymise' => ! empty( $entry['anonymise'] ),
			);
		}
		return $out;
	}

	/**
	 * Rebuild up to BATCH pending identities. Does nothing while a full recalculation runs (it
	 * processes the list when it completes).
	 *
	 * @return int Identities still pending.
	 */
	public function process_pending(): int {
		if ( RecalcManager::running() ) {
			return count( self::pending() );
		}
		$take = array_slice( self::pending(), 0, self::BATCH, true );
		if ( ! $take ) {
			return 0;
		}
		// Re-read before writing so identities queued meanwhile are kept.
		$rest = array_diff_key( self::pending(), $take );
		if ( $rest ) {
			update_option( self::PENDING, $rest, false );
		} else {
			delete_option( self::PENDING );
		}
		foreach ( $take as $email => $entry ) {
			if ( $entry['anonymise'] ) {
				$this->update_or_anonymise( $entry['user_id'], $email );
			} else {
				$this->rebuild( $entry['user_id'], $email );
			}
		}
		return count( $rest );
	}

	/**
	 * Background action: process pending identities, re-queueing itself while some remain.
	 */
	public function run_pending(): void {
		if ( $this->process_pending() > 0 ) {
			Queue::enqueue( self::HOOK, array(), RecalcManager::running() ? 60 : 0 );
		}
	}

	/**
	 * Rebuild one identity from all its counted orders.
	 *
	 * @param int    $user_id User.
	 * @param string $email Email.
	 * @return int|null Customer id (null when no counted orders remain).
	 */
	private function rebuild( int $user_id, string $email ): ?int {
		$existing = $this->customers->find_by_email( $email );
		if ( ! $existing && $user_id ) {
			$existing = $this->customers->find_by_user( $user_id );
		}
		if ( $existing ) {
			// Zero the aggregates in place: the id, tags, notes and unsubscribe state stay.
			$this->customers->reset_aggregates( (int) $existing['id'] );
		}
		$orders = $this->reader->for_customer( $user_id, $email );
		$batch  = $this->builder->accumulate( $orders );
		// Keep only the identity being rebuilt (other identities in the result set stay untouched).
		$batch = array_intersect_key( $batch, array( $email => true ) );
		if ( ! $batch ) {
			return $existing ? (int) $existing['id'] : null;
		}
		$this->customers->accumulate( $batch );
		$row = $this->customers->find_by_email( $email );
		if ( ! $row ) {
			return null;
		}
		$cid = (int) $row['id'];
		$this->customers->finalize( $cid );
		$row = $this->customers->find( $cid );
		if ( $row ) {
			$scores = $this->scorer->score_one( (int) $row['days_since_last'], (int) $row['orders'], (float) $row['total_spent'] );
			if ( $scores ) {
				$this->customers->update(
					$cid,
					array(
						'r_score' => $scores['r'],
						'f_score' => $scores['f'],
						'm_score' => $scores['m'],
						'segment' => Segmenter::segment( $scores['r'], $scores['f'], $scores['m'], (int) $row['orders'], (int) $row['days_since_last'], $this->scorer->window() ),
					)
				);
			}
		}
		do_action( 'repeatwright_customer_updated', $cid, $email );
		return $cid;
	}
}
