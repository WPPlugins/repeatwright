<?php
/**
 * Nightly refresh.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Jobs;

use Repeatwright\Aggregation\IncrementalUpdater;
use Repeatwright\Db\EmailRepository;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Recomputes derived columns, RFM, segments and cohorts every night; prunes logs.
 */
class NightlyJob {

	const HOOK = 'repeatwright_nightly';

	/**
	 * Manager.
	 *
	 * @var RecalcManager
	 */
	private $manager;

	/**
	 * Emails.
	 *
	 * @var EmailRepository
	 */
	private $emails;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param RecalcManager   $manager Manager.
	 * @param EmailRepository $emails Emails.
	 * @param Settings        $settings Settings.
	 */
	public function __construct( RecalcManager $manager, EmailRepository $emails, Settings $settings ) {
		$this->manager  = $manager;
		$this->emails   = $emails;
		$this->settings = $settings;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action(
			self::HOOK,
			function () {
				$this->run();
			}
		);
		add_action( 'init', array( $this, 'maybe_schedule' ) );
	}

	/**
	 * Re-create the daily event when it is missing (cleared by another plugin, a failed
	 * activation, or a site copy). Runs on init, never at plugins_loaded.
	 */
	public function maybe_schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			self::schedule( (string) $this->settings->get( 'nightly_time', '03:00' ) );
		}
	}

	/**
	 * Run. Log retention always applies. Rescoring only runs once a full recalculation has built
	 * the customer table, and never marks the data as built itself: only a completed full
	 * recalculation does (RecalcManager::BUILT).
	 */
	public function run(): void {
		if ( $this->manager->is_running() ) {
			return;
		}
		$this->emails->prune( (int) $this->settings->get( 'log_retention_days', 30 ) );
		if ( ! RecalcManager::is_built() ) {
			return;
		}
		// Safety net for identities whose background update never ran (e.g. deactivated meanwhile).
		$updater = \Repeatwright\Plugin::instance()->get( IncrementalUpdater::class );
		if ( IncrementalUpdater::pending() && $updater->process_pending() > 0 ) {
			Queue::enqueue( IncrementalUpdater::HOOK );
		}
		$this->manager->finalize();
		do_action( 'repeatwright_stats_computed', array( 'nightly' => true ) );
	}

	/**
	 * Schedule daily at the configured time (site timezone).
	 *
	 * @param string $time HH:MM.
	 */
	public static function schedule( string $time = '03:00' ): void {
		wp_unschedule_hook( self::HOOK );
		$tz   = wp_timezone();
		$next = new \DateTime( 'today ' . $time, $tz );
		if ( $next->getTimestamp() <= time() ) {
			$next->modify( '+1 day' );
		}
		wp_schedule_event( $next->getTimestamp(), 'daily', self::HOOK );
	}

	/**
	 * Unschedule.
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::HOOK );
	}
}
