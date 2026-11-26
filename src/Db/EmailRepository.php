<?php
/**
 * Segment emails and send log.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Repository for repeatwright_emails and repeatwright_email_log.
 */
class EmailRepository {

	/**
	 * Create an email.
	 *
	 * @param array $data segment_id, subject, body, coupon_code, status, scheduled_at, created_by.
	 */
	public function create( array $data ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			Schema::table( 'emails' ),
			array(
				'segment_id'   => isset( $data['segment_id'] ) ? (int) $data['segment_id'] : null,
				'subject'      => (string) ( $data['subject'] ?? '' ),
				'body'         => (string) ( $data['body'] ?? '' ),
				'coupon_code'  => (string) ( $data['coupon_code'] ?? '' ),
				'status'       => (string) ( $data['status'] ?? 'draft' ),
				'scheduled_at' => $data['scheduled_at'] ?? null,
				'created_by'   => get_current_user_id(),
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Find.
	 *
	 * @param int $id Id.
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'emails' ), $id ), ARRAY_A );
		return $row ? $this->cast( $row ) : null;
	}

	/**
	 * Recent emails.
	 *
	 * @param int $limit Limit.
	 */
	public function recent( int $limit = 50 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', Schema::table( 'emails' ), $limit ), ARRAY_A );
		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * Update.
	 *
	 * @param int   $id Id.
	 * @param array $data Data.
	 */
	public function update( int $id, array $data ): void {
		global $wpdb;
		if ( isset( $data['recipients'] ) && is_array( $data['recipients'] ) ) {
			$data['recipients'] = wp_json_encode( array_values( array_map( 'intval', $data['recipients'] ) ) );
		}
		$data['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( Schema::table( 'emails' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Delete.
	 *
	 * @param int $id Id.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		$wpdb->delete( Schema::table( 'email_log' ), array( 'email_id' => $id ), array( '%d' ) );
		return (bool) $wpdb->delete( Schema::table( 'emails' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Log a send.
	 *
	 * @param int    $email_id Email.
	 * @param int    $customer_id Customer.
	 * @param string $status sent|failed|skipped.
	 * @param string $reason Reason.
	 */
	public function log( int $email_id, int $customer_id, string $status, string $reason = '' ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'email_log' ),
			array(
				'email_id'    => $email_id,
				'customer_id' => $customer_id,
				'status'      => $status,
				'reason'      => $reason,
				'created_at'  => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Log rows for an email.
	 *
	 * @param int $email_id Email.
	 * @param int $limit Limit.
	 */
	public function log_for( int $email_id, int $limit = 200 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT l.*, c.email AS customer_email FROM %i l LEFT JOIN %i c ON c.id = l.customer_id WHERE l.email_id = %d ORDER BY l.id DESC LIMIT %d', Schema::table( 'email_log' ), Schema::table( 'customers' ), $email_id, $limit ), ARRAY_A );
	}

	/**
	 * Log rows for one customer with the email subject (personal data export).
	 *
	 * @param int $customer_id Customer.
	 */
	public function log_for_customer( int $customer_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT l.id, l.email_id, l.status, l.reason, l.created_at, e.subject FROM %i l LEFT JOIN %i e ON e.id = l.email_id WHERE l.customer_id = %d ORDER BY l.id ASC', Schema::table( 'email_log' ), Schema::table( 'emails' ), $customer_id ), ARRAY_A );
	}

	/**
	 * Customers already logged for an email.
	 *
	 * @param int $email_id Email.
	 * @return int[]
	 */
	public function logged_customer_ids( int $email_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT customer_id FROM %i WHERE email_id = %d', Schema::table( 'email_log' ), $email_id ) ) );
	}

	/**
	 * Apply the log retention period: delete older log rows, and clear the frozen recipient list
	 * (customer ids) of sent or cancelled emails last updated before the cutoff. The subject, body
	 * and the sent/failed/skipped counts are kept.
	 *
	 * @param int $days Days.
	 * @return int Log rows deleted.
	 */
	public function prune( int $days ): int {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET recipients = NULL WHERE status IN ('sent', 'cancelled') AND recipients IS NOT NULL AND updated_at < %s", Schema::table( 'emails' ), $cutoff ) );
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', Schema::table( 'email_log' ), $cutoff ) );
	}

	/**
	 * Cast.
	 *
	 * @param array $row Row.
	 */
	private function cast( array $row ): array {
		foreach ( array( 'id', 'segment_id', 'total', 'sent', 'failed', 'skipped', 'created_by' ) as $k ) {
			$row[ $k ] = null === $row[ $k ] ? null : (int) $row[ $k ];
		}
		$rec               = json_decode( (string) $row['recipients'], true );
		$row['recipients'] = is_array( $rec ) ? array_map( 'intval', $rec ) : array();
		return $row;
	}
}
