<?php
/**
 * Throttled email sending.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Jobs;

use Repeatwright\Db\EmailRepository;
use Repeatwright\Email\Sender;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sends N emails per run, one run per minute, through Action Scheduler.
 */
class EmailBatchJob {

	const HOOK        = 'repeatwright_email_batch';
	const LOCK_PREFIX = 'repeatwright_email_lock_';

	/**
	 * Sender.
	 *
	 * @var Sender
	 */
	private $sender;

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
	 * @param Sender          $sender Sender.
	 * @param EmailRepository $emails Emails.
	 * @param Settings        $settings Settings.
	 */
	public function __construct( Sender $sender, EmailRepository $emails, Settings $settings ) {
		$this->sender   = $sender;
		$this->emails   = $emails;
		$this->settings = $settings;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action(
			self::HOOK,
			function ( $email_id ) {
				$this->run( (int) $email_id );
			}
		);
	}

	/**
	 * Queue sending for an email at its scheduled time.
	 *
	 * @param int $email_id Email.
	 */
	public function queue( int $email_id ): void {
		$email = $this->emails->find( $email_id );
		$at    = $email && ! empty( $email['scheduled_at'] ) ? strtotime( $email['scheduled_at'] . ' UTC' ) : time();
		Queue::cancel_args( self::HOOK, array( $email_id ) );
		Queue::enqueue( self::HOOK, array( $email_id ), max( 0, $at - time() ) );
	}

	/**
	 * Lock option for one email.
	 *
	 * @param int $email_id Email.
	 */
	public static function lock_option( int $email_id ): string {
		return self::LOCK_PREFIX . $email_id;
	}

	/**
	 * Send one batch and requeue if more remain. Returns 0 without sending while another
	 * worker (REST run, CLI, Action Scheduler) holds this email's lock.
	 *
	 * @param int $email_id Email.
	 * @return int Attempted.
	 */
	public function run( int $email_id ): int {
		return (int) Lock::with(
			self::lock_option( $email_id ),
			'run',
			function () use ( $email_id ) {
				$n     = $this->sender->send_batch( $email_id, (int) $this->settings->get( 'emails_per_minute', 50 ) );
				$email = $this->emails->find( $email_id );
				if ( $email && 'sending' === $email['status'] ) {
					Queue::enqueue( self::HOOK, array( $email_id ), 60 );
				}
				return $n;
			},
			0
		);
	}

	/**
	 * Send everything now (CLI/tests).
	 *
	 * @param int $email_id Email.
	 */
	public function run_sync( int $email_id ): int {
		$total = 0;
		$guard = 0;
		do {
			$n      = (int) Lock::with(
				self::lock_option( $email_id ),
				'run_sync',
				function () use ( $email_id ) {
					return $this->sender->send_batch( $email_id, 500 );
				},
				0
			);
			$total += $n;
			Queue::cancel_args( self::HOOK, array( $email_id ) );
		} while ( $n > 0 && $guard++ < 100000 );
		return $total;
	}
}
