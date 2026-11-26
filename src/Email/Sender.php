<?php
/**
 * Segment email sending.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Email;

use Repeatwright\Db\CustomerRepository;
use Repeatwright\Db\EmailRepository;
use Repeatwright\Db\SegmentRepository;
use Repeatwright\Segments\Membership;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Builds recipient lists with the consent gate and sends through WooCommerce's mailer.
 * Every outgoing email carries the unsubscribe link (appended when the body lacks the merge tag)
 * and List-Unsubscribe headers.
 */
class Sender {

	/**
	 * Emails.
	 *
	 * @var EmailRepository
	 */
	private $emails;

	/**
	 * Customers.
	 *
	 * @var CustomerRepository
	 */
	private $customers;

	/**
	 * Segments.
	 *
	 * @var SegmentRepository
	 */
	private $segments;

	/**
	 * Membership.
	 *
	 * @var Membership
	 */
	private $membership;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param EmailRepository    $emails Emails.
	 * @param CustomerRepository $customers Customers.
	 * @param SegmentRepository  $segments Segments.
	 * @param Membership         $membership Membership.
	 * @param Settings           $settings Settings.
	 */
	public function __construct( EmailRepository $emails, CustomerRepository $customers, SegmentRepository $segments, Membership $membership, Settings $settings ) {
		$this->emails     = $emails;
		$this->customers  = $customers;
		$this->segments   = $segments;
		$this->membership = $membership;
		$this->settings   = $settings;
	}

	/**
	 * Whether a customer may receive marketing email.
	 *
	 * @param array $customer Row.
	 * @return true|string True or the skip reason.
	 */
	public function allowed( array $customer ) {
		if ( ! empty( $customer['unsubscribed'] ) ) {
			return 'unsubscribed';
		}
		if ( empty( $customer['email'] ) || ! is_email( (string) $customer['email'] ) || false !== strpos( (string) $customer['email'], '@anonymised.invalid' ) ) {
			return 'invalid_email';
		}
		if ( $this->settings->get( 'require_optin', false ) && 1 !== (int) ( $customer['marketing_optin'] ?? 0 ) ) {
			return 'no_optin';
		}
		$allowed = apply_filters( 'repeatwright_email_allowed', true, $customer );
		return true === $allowed ? true : 'filtered';
	}

	/**
	 * Recipient summary for a segment: total, allowed ids, skipped counts by reason.
	 *
	 * @param int $segment_id Segment.
	 */
	public function recipients( int $segment_id ): array {
		$segment = $this->segments->find( $segment_id );
		if ( ! $segment ) {
			return array(
				'total'   => 0,
				'allowed' => array(),
				'skipped' => array(),
			);
		}
		$ids = $this->membership->evaluate( $segment );
		$ids = is_wp_error( $ids ) ? array() : $ids;
		$out = array(
			'total'   => count( $ids ),
			'allowed' => array(),
			'skipped' => array(),
		);
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			foreach ( $this->customers->find_many( $chunk ) as $row ) {
				$ok = $this->allowed( $row );
				if ( true === $ok ) {
					$out['allowed'][] = (int) $row['id'];
				} else {
					$out['skipped'][ $ok ] = ( $out['skipped'][ $ok ] ?? 0 ) + 1;
				}
			}
		}
		return $out;
	}

	/**
	 * Render subject/body for a customer.
	 *
	 * @param array $email Email row.
	 * @param array $customer Customer row.
	 * @return array{subject:string, html:string}
	 */
	public function render( array $email, array $customer ): array {
		$values  = MergeTags::values( $customer, (string) ( $email['coupon_code'] ?? '' ) );
		$subject = MergeTags::render( (string) $email['subject'], $values );
		$body    = MergeTags::render( (string) $email['body'], $values );
		$body    = wpautop( wp_kses_post( $body ) );
		// Append the link unless the rendered body already shows this recipient's unsubscribe URL
		// (a {unsubscribe_url} tag inside an HTML comment, or one changed by a filter, does not count).
		$address = (string) ( $customer['email'] ?? '' );
		$token   = is_email( $address ) ? Unsubscribe::token( $address ) : '';
		if ( '' !== $token && false === strpos( (string) preg_replace( '/<!--.*?-->/s', '', $body ), $token ) ) {
			$body .= '<p style="font-size:12px;color:#777"><a href="' . esc_url( Unsubscribe::url( $address ) ) . '">' . esc_html__( 'Unsubscribe from marketing emails', 'repeatwright' ) . '</a></p>';
		}
		$html = $this->wrap( $subject, $body );
		return array(
			'subject' => $subject,
			'html'    => $html,
		);
	}

	/**
	 * Wrap in the WooCommerce email template.
	 *
	 * @param string $heading Heading.
	 * @param string $body Body HTML.
	 */
	public function wrap( string $heading, string $body ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- read by the included template.
		$template = REPEATWRIGHT_DIR . 'templates/emails/segment-email.php';
		ob_start();
		include $template;
		$html = (string) ob_get_clean();
		if ( function_exists( 'WC' ) ) {
			$mailer = WC()->mailer();
			$html   = $mailer->wrap_message( $heading, $html );
			$emails = $mailer->get_emails();
			$note   = $emails['WC_Email_Customer_Note'] ?? null;
			$html   = apply_filters( 'woocommerce_mail_content', $note instanceof \WC_Email ? $note->style_inline( $html ) : $html ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hook.
		}
		return $html;
	}

	/**
	 * List-Unsubscribe headers for a recipient (RFC 2369 / RFC 8058 one-click).
	 *
	 * @param string $email Recipient.
	 * @return string[]
	 */
	public static function list_headers( string $email ): array {
		return array(
			'List-Unsubscribe: <' . Unsubscribe::url( $email ) . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);
	}

	/**
	 * Send one rendered email.
	 *
	 * @param string   $to To.
	 * @param string   $subject Subject.
	 * @param string   $html HTML.
	 * @param string[] $extra_headers Additional headers.
	 */
	public function deliver( string $to, string $subject, string $html, array $extra_headers = array() ): bool {
		$headers = array_merge( array( 'Content-Type: text/html; charset=UTF-8' ), $extra_headers );
		if ( function_exists( 'WC' ) ) {
			return (bool) WC()->mailer()->send( $to, $subject, $html, implode( "\r\n", $headers ) );
		}
		return (bool) wp_mail( $to, $subject, $html, $headers );
	}

	/**
	 * Send a test to an address using the first allowed recipient (or a placeholder) for merge tags.
	 *
	 * @param int    $email_id Email.
	 * @param string $to Address.
	 */
	public function send_test( int $email_id, string $to ): bool {
		$email = $this->emails->find( $email_id );
		if ( ! $email ) {
			return false;
		}
		$sample = array(
			'id'            => 0,
			'email'         => $to,
			'first_name'    => wp_get_current_user()->first_name,
			'last_name'     => wp_get_current_user()->last_name,
			'orders'        => 3,
			'total_spent'   => 249.5,
			'last_order_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ),
		);
		$r      = $this->render( $email, $sample );
		return $this->deliver( $to, '[' . __( 'Test', 'repeatwright' ) . '] ' . $r['subject'], $r['html'], self::list_headers( $to ) );
	}

	/**
	 * Queue an email: freeze recipients and mark scheduled.
	 *
	 * @param int      $email_id Email.
	 * @param int|null $at Timestamp or null for now.
	 * @return array|\WP_Error Email row.
	 */
	public function schedule( int $email_id, ?int $at = null ) {
		$email = $this->emails->find( $email_id );
		if ( ! $email ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Email not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		if ( in_array( $email['status'], array( 'sending', 'sent' ), true ) ) {
			return new \WP_Error( 'repeatwright_email_state', __( 'This email has already been sent or is sending.', 'repeatwright' ), array( 'status' => 409 ) );
		}
		$r = $this->recipients( (int) $email['segment_id'] );
		if ( ! $r['allowed'] ) {
			return new \WP_Error( 'repeatwright_no_recipients', __( 'No customers in this segment can receive email (unsubscribed or missing consent).', 'repeatwright' ), array( 'status' => 400 ) );
		}
		$this->emails->update(
			$email_id,
			array(
				'status'       => 'scheduled',
				'total'        => count( $r['allowed'] ),
				'skipped'      => array_sum( $r['skipped'] ),
				'recipients'   => $r['allowed'],
				'scheduled_at' => gmdate( 'Y-m-d H:i:s', $at ? $at : time() ),
			)
		);
		return $this->emails->find( $email_id );
	}

	/**
	 * Send the next batch for an email. Returns the number attempted.
	 *
	 * @param int $email_id Email.
	 * @param int $limit Batch size.
	 */
	public function send_batch( int $email_id, int $limit ): int {
		$email = $this->emails->find( $email_id );
		if ( ! $email || ! in_array( $email['status'], array( 'scheduled', 'sending' ), true ) ) {
			return 0;
		}
		if ( 'scheduled' === $email['status'] && ! empty( $email['scheduled_at'] ) && strtotime( $email['scheduled_at'] . ' UTC' ) > time() ) {
			return 0;
		}
		$this->emails->update( $email_id, array( 'status' => 'sending' ) );
		$done    = $this->emails->logged_customer_ids( $email_id );
		$pending = array_values( array_diff( $email['recipients'], $done ) );
		$batch   = array_slice( $pending, 0, max( 1, $limit ) );
		$sent    = 0;
		$failed  = 0;
		$skipped = 0;
		foreach ( $this->customers->find_many( $batch ) as $row ) {
			$ok = $this->allowed( $row );
			if ( true !== $ok ) {
				$this->emails->log( $email_id, (int) $row['id'], 'skipped', $ok );
				++$skipped;
				continue;
			}
			$r = $this->render( $email, $row );
			if ( $this->deliver( (string) $row['email'], $r['subject'], $r['html'], self::list_headers( (string) $row['email'] ) ) ) {
				$this->emails->log( $email_id, (int) $row['id'], 'sent' );
				++$sent;
			} else {
				$this->emails->log( $email_id, (int) $row['id'], 'failed', 'mailer' );
				++$failed;
			}
		}
		$remaining = count( $pending ) - count( $batch );
		$this->emails->update(
			$email_id,
			array(
				'sent'    => (int) $email['sent'] + $sent,
				'failed'  => (int) $email['failed'] + $failed,
				'skipped' => (int) $email['skipped'] + $skipped,
				'status'  => $remaining > 0 ? 'sending' : 'sent',
			)
		);
		if ( $remaining <= 0 ) {
			do_action( 'repeatwright_email_sent', $email_id );
		}
		return count( $batch );
	}

	/**
	 * Cancel a scheduled/sending email.
	 *
	 * @param int $email_id Email.
	 */
	public function cancel( int $email_id ): bool {
		$email = $this->emails->find( $email_id );
		if ( ! $email || ! in_array( $email['status'], array( 'scheduled', 'sending' ), true ) ) {
			return false;
		}
		$this->emails->update( $email_id, array( 'status' => 'cancelled' ) );
		return true;
	}
}
