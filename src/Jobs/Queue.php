<?php
/**
 * Background queue abstraction.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Action Scheduler when available, WP-Cron single events otherwise.
 */
final class Queue {

	const GROUP = 'repeatwright';

	/**
	 * Enqueue an async action unless the same hook and args are already waiting to run.
	 *
	 * Only actions that have not started count as duplicates: the action that is currently
	 * running (status "in-progress") must be able to queue its own follow-up, otherwise a batched
	 * job (segment emails, recalculation) would stop after its first batch.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 * @param int    $delay Seconds.
	 */
	public static function enqueue( string $hook, array $args = array(), int $delay = 0 ): void {
		if ( self::has_queued( $hook, $args ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			if ( $delay > 0 ) {
				as_schedule_single_action( time() + $delay, $hook, $args, self::GROUP );
			} else {
				as_enqueue_async_action( $hook, $args, self::GROUP );
			}
			return;
		}
		wp_schedule_single_event( time() + max( 0, $delay ), $hook, $args );
	}

	/**
	 * Waiting to run (not started yet)? Used for duplicate protection in enqueue().
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 */
	public static function has_queued( string $hook, array $args = array() ): bool {
		if ( function_exists( 'as_get_scheduled_actions' ) && class_exists( '\ActionScheduler_Store' ) ) {
			$ids = as_get_scheduled_actions(
				array(
					'hook'     => $hook,
					'args'     => $args,
					'group'    => self::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
					'orderby'  => 'none',
				),
				'ids'
			);
			return ! empty( $ids );
		}
		return (bool) wp_next_scheduled( $hook, $args );
	}

	/**
	 * Queued or running? (Status display.)
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 */
	public static function has_pending( string $hook, array $args = array() ): bool {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return (bool) as_has_scheduled_action( $hook, $args, self::GROUP );
		}
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return false !== as_next_scheduled_action( $hook, $args, self::GROUP );
		}
		return (bool) wp_next_scheduled( $hook, $args );
	}

	/**
	 * Whether Repeatwright's background jobs are overdue: a pending action in the Repeatwright group whose
	 * scheduled time is more than $seconds in the past means the queue runner (WP-Cron) is not
	 * running. Without Action Scheduler, Repeatwright's own WP-Cron events are checked instead.
	 *
	 * @param int $seconds Allowed delay.
	 */
	public static function stale( int $seconds = 600 ): bool {
		$before = time() - max( 0, $seconds );
		if ( function_exists( 'as_get_scheduled_actions' ) && class_exists( '\ActionScheduler_Store' ) ) {
			$ids = as_get_scheduled_actions(
				array(
					'group'        => self::GROUP,
					'status'       => \ActionScheduler_Store::STATUS_PENDING,
					'date'         => $before,
					'date_compare' => '<',
					'per_page'     => 1,
					'orderby'      => 'none',
				),
				'ids'
			);
			return ! empty( $ids );
		}
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( (int) $timestamp >= $before ) {
				break; // The cron array is sorted by time.
			}
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( 0 === strpos( (string) $hook, 'repeatwright_' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Cancel actions with specific args.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 */
	public static function cancel_args( string $hook, array $args ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, $args, self::GROUP );
		}
		wp_clear_scheduled_hook( $hook, $args );
	}

	/**
	 * Cancel all events for a hook, whatever their arguments.
	 *
	 * @param string $hook Hook.
	 */
	public static function cancel( string $hook ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook );
		}
		wp_unschedule_hook( $hook );
	}

	/**
	 * Run pending Action Scheduler actions for a hook synchronously (CLI / tests).
	 *
	 * @param string $hook Hook.
	 * @param int    $max Max runs.
	 */
	public static function drain( string $hook, int $max = 1000 ): int {
		$ran = 0;
		if ( ! class_exists( '\ActionScheduler' ) || ! class_exists( '\ActionScheduler_Store' ) ) {
			return 0;
		}
		$store  = \ActionScheduler_Store::instance();
		$runner = \ActionScheduler::runner();
		while ( $ran < $max ) {
			$ids = $store->query_actions(
				array(
					'hook'     => $hook,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
					'orderby'  => 'action_id',
					'order'    => 'ASC',
				)
			);
			if ( ! $ids ) {
				break;
			}
			$runner->process_action( (int) $ids[0], 'Repeatwright drain' );
			++$ran;
		}
		return $ran;
	}
}
