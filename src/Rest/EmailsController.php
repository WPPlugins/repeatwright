<?php
/**
 * Emails REST.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rest;

use Repeatwright\Db\EmailRepository;
use Repeatwright\Db\SegmentRepository;
use Repeatwright\Email\Sender;
use Repeatwright\Jobs\EmailBatchJob;

defined( 'ABSPATH' ) || exit;

/**
 * GET|POST /emails, GET|PATCH|DELETE /emails/{id}, POST /emails/{id}/(test|send|cancel|run|preview), GET /emails/{id}/log, GET /emails/recipients/{segment}.
 * Unsubscribing happens on the front end (Email\Unsubscribe), not through REST.
 */
class EmailsController extends BaseController {

	/**
	 * Emails.
	 *
	 * @var EmailRepository
	 */
	private $emails;

	/**
	 * Sender.
	 *
	 * @var Sender
	 */
	private $sender;

	/**
	 * Job.
	 *
	 * @var EmailBatchJob
	 */
	private $job;

	/**
	 * Segments.
	 *
	 * @var SegmentRepository
	 */
	private $segments;

	/**
	 * Constructor.
	 *
	 * @param EmailRepository   $emails Emails.
	 * @param Sender            $sender Sender.
	 * @param EmailBatchJob     $job Job.
	 * @param SegmentRepository $segments Segments.
	 */
	public function __construct( EmailRepository $emails, Sender $sender, EmailBatchJob $job, SegmentRepository $segments ) {
		$this->segments = $segments;
		$this->emails   = $emails;
		$this->sender   = $sender;
		$this->job      = $job;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$fields = array(
			'segment_id'   => array( 'type' => 'integer' ),
			'subject'      => self::string_arg( 'sanitize_text_field' ),
			'body'         => self::string_arg( 'wp_kses_post' ),
			'coupon_code'  => self::string_arg( 'sanitize_text_field' ),
			'scheduled_at' => self::string_arg( 'sanitize_text_field' ),
		);
		$this->route(
			'/emails',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => $fields,
				),
			)
		);
		$this->route(
			'/emails/recipients/(?P<segment>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'recipients' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array( 'segment' => self::id_arg() ),
			)
		);
		$this->route(
			'/emails/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array( 'id' => self::id_arg() ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array_merge( array( 'id' => self::id_arg() ), $fields ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array( 'id' => self::id_arg() ),
				),
			)
		);
		foreach ( array( 'test', 'cancel', 'run', 'preview' ) as $action ) {
			$this->route(
				'/emails/(?P<id>\d+)/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'action_' . $action ),
					'permission_callback' => array( $this, 'permission' ),
					// Checked with is_email() in action_test(); sanitize_email() here would turn a bad address into "" (= send to me).
					'args'                => 'test' === $action ? array(
						'id' => self::id_arg(),
						'to' => self::string_arg( 'sanitize_text_field' ),
					) : array( 'id' => self::id_arg() ),
				)
			);
		}
		$this->route(
			'/emails/(?P<id>\d+)/send',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'action_send' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id'           => self::id_arg(),
					'scheduled_at' => self::string_arg(
						'sanitize_text_field',
						'',
						array( 'description' => __( 'Send time in the site timezone (YYYY-MM-DDTHH:MM). Omit to send now.', 'repeatwright' ) )
					),
				),
			)
		);
		$this->route(
			'/emails/(?P<id>\d+)/log',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'log' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array( 'id' => self::id_arg() ),
			)
		);
	}

	/**
	 * Attach the segment name.
	 *
	 * @param array $e Email row.
	 */
	private function format( array $e ): array {
		$s                 = isset( $e['segment_id'] ) ? $this->segments->find( (int) $e['segment_id'] ) : null;
		$e['segment_name'] = $s ? (string) $s['name'] : '';
		$when              = ! empty( $e['scheduled_at'] ) ? (string) $e['scheduled_at'] : (string) ( $e['updated_at'] ?? '' );
		$e['when_local']   = '' !== $when ? get_date_from_gmt( $when, 'Y-m-d H:i' ) : '';
		return $e;
	}

	/**
	 * Parse a send time entered in the site timezone (the admin's datetime-local field) into a
	 * UTC timestamp.
	 *
	 * @param string $value YYYY-MM-DDTHH:MM (seconds and a space instead of T are accepted too).
	 * @return int|\WP_Error
	 */
	public static function parse_local_datetime( string $value ) {
		$value = trim( $value );
		foreach ( array( 'Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s' ) as $format ) {
			$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value, wp_timezone() );
			if ( $date && $date->format( $format ) === $value ) {
				return $date->getTimestamp();
			}
		}
		return new \WP_Error( 'repeatwright_bad_schedule', __( 'Enter the send time as a date and time.', 'repeatwright' ), array( 'status' => 400 ) );
	}

	/**
	 * List.
	 */
	public function index(): \WP_REST_Response {
		return new \WP_REST_Response( array_map( array( $this, 'format' ), $this->emails->recent( 50 ) ) );
	}

	/**
	 * Sanitised fields from a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function fields( \WP_REST_Request $request ): array {
		$data = array();
		if ( null !== $request->get_param( 'segment_id' ) ) {
			$data['segment_id'] = (int) $request->get_param( 'segment_id' );
		}
		if ( null !== $request->get_param( 'subject' ) ) {
			$data['subject'] = sanitize_text_field( (string) $request->get_param( 'subject' ) );
		}
		if ( null !== $request->get_param( 'body' ) ) {
			$data['body'] = wp_kses_post( (string) $request->get_param( 'body' ) );
		}
		if ( null !== $request->get_param( 'coupon_code' ) ) {
			$data['coupon_code'] = sanitize_text_field( (string) $request->get_param( 'coupon_code' ) );
		}
		if ( null !== $request->get_param( 'scheduled_at' ) ) {
			$ts                   = self::parse_local_datetime( sanitize_text_field( (string) $request->get_param( 'scheduled_at' ) ) );
			$data['scheduled_at'] = is_int( $ts ) ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
		}
		return $data;
	}

	/**
	 * Create draft.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$data = $this->fields( $request );
		if ( empty( $data['subject'] ) ) {
			return new \WP_Error( 'repeatwright_empty', __( 'Subject is required.', 'repeatwright' ), array( 'status' => 400 ) );
		}
		if ( empty( $data['segment_id'] ) || ! $this->segments->find( (int) $data['segment_id'] ) ) {
			return new \WP_Error( 'repeatwright_invalid', __( 'Pick a segment.', 'repeatwright' ), array( 'status' => 400 ) );
		}
		$id = $this->emails->create( $data );
		return new \WP_REST_Response( $this->format( (array) $this->emails->find( $id ) ), 201 );
	}

	/**
	 * Show.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ) {
		$e = $this->emails->find( (int) $request['id'] );
		if ( ! $e ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Email not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( $this->format( $e ) );
	}

	/**
	 * Update draft.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		$e = $this->emails->find( (int) $request['id'] );
		if ( ! $e ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Email not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $e['status'], array( 'draft', 'cancelled', 'scheduled' ), true ) ) {
			return new \WP_Error( 'repeatwright_email_state', __( 'Only drafts can be edited.', 'repeatwright' ), array( 'status' => 409 ) );
		}
		$data = $this->fields( $request );
		if ( 'scheduled' === $e['status'] ) {
			$data['status'] = 'draft';
			$this->emails->update( (int) $e['id'], array( 'recipients' => array() ) );
		}
		if ( $data ) {
			$this->emails->update( (int) $e['id'], $data );
		}
		return $this->show( $request );
	}

	/**
	 * Delete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ) {
		$e = $this->emails->find( (int) $request['id'] );
		if ( ! $e ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Email not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		if ( 'sending' === $e['status'] ) {
			return new \WP_Error( 'repeatwright_email_state', __( 'Cancel the email before deleting it.', 'repeatwright' ), array( 'status' => 409 ) );
		}
		return new \WP_REST_Response( array( 'deleted' => $this->emails->delete( (int) $e['id'] ) ) );
	}

	/**
	 * Recipient summary for a segment.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function recipients( \WP_REST_Request $request ) {
		if ( ! $this->segments->find( (int) $request['segment'] ) ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Segment not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		$r = $this->sender->recipients( (int) $request['segment'] );
		return new \WP_REST_Response(
			array(
				'total'   => $r['total'],
				'allowed' => count( $r['allowed'] ),
				'skipped' => $r['skipped'],
			)
		);
	}

	/**
	 * Test send to the current user.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_test( \WP_REST_Request $request ) {
		$to = sanitize_email( (string) ( $request->get_param( 'to' ) ? $request->get_param( 'to' ) : wp_get_current_user()->user_email ) );
		if ( ! is_email( $to ) ) {
			return new \WP_Error( 'repeatwright_bad_email', __( 'Invalid address.', 'repeatwright' ), array( 'status' => 400 ) );
		}
		return new \WP_REST_Response(
			array(
				'sent' => $this->sender->send_test( (int) $request['id'], $to ),
				'to'   => $to,
			)
		);
	}

	/**
	 * Preview HTML for the current user.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_preview( \WP_REST_Request $request ) {
		$e = $this->emails->find( (int) $request['id'] );
		if ( ! $e ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Email not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		$sample = array(
			'id'            => 0,
			'email'         => wp_get_current_user()->user_email,
			'first_name'    => wp_get_current_user()->first_name ? wp_get_current_user()->first_name : 'Alex',
			'last_name'     => wp_get_current_user()->last_name,
			'orders'        => 3,
			'total_spent'   => 249.5,
			'last_order_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ),
		);
		return new \WP_REST_Response( $this->sender->render( $e, $sample ) );
	}

	/**
	 * Send now, or schedule for `scheduled_at` (a future date and time in the site timezone).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_send( \WP_REST_Request $request ) {
		$raw = sanitize_text_field( (string) $request->get_param( 'scheduled_at' ) );
		$at  = null;
		if ( '' !== $raw ) {
			$at = self::parse_local_datetime( $raw );
			if ( is_wp_error( $at ) ) {
				return $at;
			}
			if ( $at <= time() ) {
				return new \WP_Error( 'repeatwright_schedule_past', __( 'Pick a send time in the future, or leave the field empty to send now.', 'repeatwright' ), array( 'status' => 400 ) );
			}
		}
		$r = $this->sender->schedule( (int) $request['id'], $at );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$this->job->queue( (int) $request['id'] );
		return new \WP_REST_Response( $this->format( (array) $this->emails->find( (int) $request['id'] ) ), 202 );
	}

	/**
	 * Cancel.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function action_cancel( \WP_REST_Request $request ) {
		$ok = $this->sender->cancel( (int) $request['id'] );
		\Repeatwright\Jobs\Queue::cancel_args( EmailBatchJob::HOOK, array( (int) $request['id'] ) );
		if ( ! $ok ) {
			return new \WP_Error( 'repeatwright_email_state', __( 'Only scheduled or sending emails can be cancelled.', 'repeatwright' ), array( 'status' => 409 ) );
		}
		return new \WP_REST_Response( array_merge( array( 'cancelled' => true ), (array) $this->emails->find( (int) $request['id'] ) ) );
	}

	/**
	 * Run one batch now (progress UI fallback).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function action_run( \WP_REST_Request $request ): \WP_REST_Response {
		$n = $this->job->run( (int) $request['id'] );
		return new \WP_REST_Response( array_merge( array( 'attempted' => $n ), (array) $this->emails->find( (int) $request['id'] ) ) );
	}

	/**
	 * Log.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function log( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->emails->log_for( (int) $request['id'] ) );
	}
}
