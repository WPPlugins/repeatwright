<?php
/**
 * Weekly summary email job.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Jobs;

use Repeatwright\Email\DigestMailer;
use Repeatwright\Reports\WeeklyDigest;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the weekly summary around 08:00 site time on the chosen weekday. One email per week: a
 * late or repeated cron run in the same week (the seven days starting on the send day) does
 * nothing, and a late run still reports the seven days before the scheduled day.
 *
 * @since 1.1.0
 */
class WeeklyDigestJob {

	const HOOK      = 'repeatwright_weekly_digest';
	const LAST_SENT = 'repeatwright_digest_last_sent';
	const LAST_RUN  = 'repeatwright_digest_last_run';
	const HOUR      = 8;

	/**
	 * Digest data.
	 *
	 * @var WeeklyDigest
	 */
	private $digest;

	/**
	 * Mailer.
	 *
	 * @var DigestMailer
	 */
	private $mailer;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param WeeklyDigest $digest Digest.
	 * @param DigestMailer $mailer Mailer.
	 * @param Settings     $settings Settings.
	 */
	public function __construct( WeeklyDigest $digest, DigestMailer $mailer, Settings $settings ) {
		$this->digest   = $digest;
		$this->mailer   = $mailer;
		$this->settings = $settings;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action(
			self::HOOK,
			function () {
				\Repeatwright\Plugin::instance()->get( self::class )->run();
			}
		);
		add_action( 'init', array( $this, 'maybe_schedule' ) );
	}

	/**
	 * Keep the event in line with the setting: restore it when enabled and missing (cleared by
	 * another plugin or a site copy), put a future event that drifted off 08:00 on the send day
	 * back (a fixed weekly interval drifts across DST changes, and `wp cron event run`
	 * reschedules from the time it ran), and remove it when disabled. An overdue event is left
	 * for WP-Cron to fire.
	 */
	public function maybe_schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( $this->settings->get( 'digest_enabled', false ) ) {
			$day = (string) $this->settings->get( 'digest_day', 'monday' );
			if ( ! $next || ( $next > time() && self::next_run( $day ) !== (int) $next ) ) {
				self::schedule( $day );
			}
		} elseif ( $next ) {
			self::unschedule();
		}
	}

	/**
	 * Apply saved settings: (re)schedule when enabled, unschedule when disabled.
	 *
	 * @param array $settings Settings.
	 */
	public static function sync( array $settings ): void {
		if ( ! empty( $settings['digest_enabled'] ) ) {
			self::schedule( (string) ( $settings['digest_day'] ?? 'monday' ) );
		} else {
			self::unschedule();
		}
	}

	/**
	 * Timestamp of the next 08:00 (site time) on a weekday, today included while still ahead.
	 *
	 * @param string                  $day Weekday (monday…sunday).
	 * @param \DateTimeImmutable|null $now Reference time.
	 */
	public static function next_run( string $day, ?\DateTimeImmutable $now = null ): int {
		$day   = in_array( $day, Settings::DAYS, true ) ? $day : 'monday';
		$tz    = wp_timezone();
		$local = ( $now ? $now : new \DateTimeImmutable( 'now', $tz ) )->setTimezone( $tz );
		$next  = $local->modify( $day . ' this week' )->setTime( self::HOUR, 0, 0 );
		while ( $next <= $local ) {
			$next = $next->modify( '+7 days' );
		}
		while ( $next->modify( '-7 days' ) > $local ) {
			$next = $next->modify( '-7 days' );
		}
		return $next->getTimestamp();
	}

	/**
	 * Schedule weekly from the next send time.
	 *
	 * @param string $day Weekday.
	 */
	public static function schedule( string $day ): void {
		wp_unschedule_hook( self::HOOK );
		wp_schedule_event( self::next_run( $day ), 'weekly', self::HOOK );
	}

	/**
	 * Unschedule.
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * The send day this run belongs to: the latest chosen weekday on or before today (site time).
	 *
	 * @param \DateTimeImmutable $now Reference time.
	 */
	private function slot( \DateTimeImmutable $now ): \DateTimeImmutable {
		$day   = (string) $this->settings->get( 'digest_day', 'monday' );
		$day   = in_array( $day, Settings::DAYS, true ) ? $day : 'monday';
		$local = $now->setTimezone( wp_timezone() )->setTime( 0, 0, 0 );
		$slot  = $local->modify( $day . ' this week' );
		while ( $slot > $local ) {
			$slot = $slot->modify( '-7 days' );
		}
		while ( $slot->modify( '+7 days' ) <= $local ) {
			$slot = $slot->modify( '+7 days' );
		}
		return $slot;
	}

	/**
	 * Scheduled run. Returns disabled, duplicate, skipped, failed or sent.
	 *
	 * @param \DateTimeImmutable|null $now Reference time (tests); defaults to now.
	 */
	public function run( ?\DateTimeImmutable $now = null ): string {
		if ( ! $this->settings->get( 'digest_enabled', false ) ) {
			return 'disabled';
		}
		$slot = $this->slot( $now ? $now : new \DateTimeImmutable( 'now', wp_timezone() ) );
		$key  = $slot->format( 'Y-m-d' );
		if ( get_option( self::LAST_SENT ) === $key ) {
			return 'duplicate';
		}
		$data = $this->digest->data( $slot->setTime( self::HOUR, 0, 0 ) );
		if ( empty( $data['has_data'] ) ) {
			$this->log( 'skipped', __( 'Not sent: customer statistics have not been computed yet, or there are no customers.', 'repeatwright' ) );
			return 'skipped';
		}
		$recipients = $this->mailer->recipients();
		$sent       = $recipients ? $this->mailer->send( $data, $recipients ) : 0;
		if ( $sent < 1 ) {
			$this->log( 'failed', __( 'Not sent: the site could not send the email (check its mail settings) or there is no valid recipient.', 'repeatwright' ) );
			return 'failed';
		}
		update_option( self::LAST_SENT, $key, false );
		$this->digest->store_snapshot( (array) $data['segments'] );
		/* translators: %d: number of recipients */
		$this->log( 'sent', sprintf( _n( 'Sent to %d recipient.', 'Sent to %d recipients.', $sent, 'repeatwright' ), $sent ) );
		return 'sent';
	}

	/**
	 * Send the current summary now to the saved recipients (or one address), leaving the snapshot
	 * and the once-a-week guard alone.
	 *
	 * @param string|null $to Single recipient instead of the saved ones.
	 * @return array{sent:int,recipients:string[]}|\WP_Error
	 */
	public function send_test( ?string $to = null ) {
		$data = $this->digest->data();
		if ( empty( $data['has_data'] ) ) {
			return new \WP_Error( 'repeatwright_digest_no_data', __( 'There is nothing to summarise yet: run a recalculation first.', 'repeatwright' ), array( 'status' => 409 ) );
		}
		$recipients = null === $to ? $this->mailer->recipients() : Settings::email_list( array( $to ) );
		if ( ! $recipients ) {
			return new \WP_Error( 'repeatwright_digest_no_recipient', __( 'No valid recipient.', 'repeatwright' ), array( 'status' => 400 ) );
		}
		return array(
			'sent'       => $this->mailer->send( $data, $recipients ),
			'recipients' => $recipients,
		);
	}

	/**
	 * Plain-text dry run of the current summary.
	 */
	public function preview_text(): ?string {
		$data = $this->digest->data();
		return empty( $data['has_data'] ) ? null : $this->mailer->compose( $data )['text'];
	}

	/**
	 * Record the last run's outcome (shown on the Settings screen).
	 *
	 * @param string $status Status.
	 * @param string $message Message.
	 */
	private function log( string $status, string $message ): void {
		update_option(
			self::LAST_RUN,
			array(
				'status'  => $status,
				'message' => $message,
				'time'    => time(),
			),
			false
		);
	}
}
