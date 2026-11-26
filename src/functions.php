<?php
/**
 * Public helper functions.
 *
 * @package Repeatwright
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'repeatwright_customer_segment' ) ) {
	/**
	 * Segment label key for a customer (user id or email). Empty string when unknown.
	 *
	 * @param int|string $email_or_user_id Email or user id.
	 */
	function repeatwright_customer_segment( $email_or_user_id ): string {
		if ( ! class_exists( 'Repeatwright\\Plugin' ) ) {
			return '';
		}
		$repo = Repeatwright\Plugin::instance()->get( Repeatwright\Db\CustomerRepository::class );
		$row  = is_numeric( $email_or_user_id ) ? $repo->find_by_user( (int) $email_or_user_id ) : $repo->find_by_email( (string) $email_or_user_id );
		return $row ? (string) $row['segment'] : '';
	}
}
