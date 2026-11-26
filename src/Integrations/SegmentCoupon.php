<?php
/**
 * Create a WooCommerce coupon restricted to a segment.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Integrations;

use Repeatwright\Db\CustomerRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Uses the core "allowed emails" restriction. Repeatwright adds at most email_limit() addresses to one
 * coupon: a Repeatwright limit (not a WooCommerce one) that keeps the stored restriction list short,
 * filterable through `repeatwright_coupon_email_limit`.
 */
class SegmentCoupon {

	const MAX_EMAILS = 500;

	const TYPES = array( 'percent', 'fixed_cart' );

	/**
	 * Repo.
	 *
	 * @var CustomerRepository
	 */
	private $customers;

	/**
	 * Constructor.
	 *
	 * @param CustomerRepository $customers Repo.
	 */
	public function __construct( CustomerRepository $customers ) {
		$this->customers = $customers;
	}

	/**
	 * Most email addresses Repeatwright adds to one coupon's email restriction.
	 */
	public static function email_limit(): int {
		return max( 1, (int) apply_filters( 'repeatwright_coupon_email_limit', self::MAX_EMAILS ) );
	}

	/**
	 * Sanitise coupon form input (REST body or its `coupon` object).
	 *
	 * @param mixed $raw Raw input.
	 * @return array{code:string,type:string,amount:float,expires:string,free_shipping:bool,usage_limit_per_user:int}
	 */
	public static function sanitize_args( $raw ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$code = isset( $raw['code'] ) && is_scalar( $raw['code'] ) ? sanitize_text_field( (string) $raw['code'] ) : '';
		if ( '' !== $code && function_exists( 'wc_format_coupon_code' ) ) {
			$code = (string) wc_format_coupon_code( $code );
		}
		$type    = isset( $raw['type'] ) && is_scalar( $raw['type'] ) ? sanitize_key( (string) $raw['type'] ) : '';
		$expires = isset( $raw['expires'] ) && is_scalar( $raw['expires'] ) ? sanitize_text_field( (string) $raw['expires'] ) : '';
		$date    = '' !== $expires ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $expires ) : false;
		return array(
			'code'                 => $code,
			'type'                 => in_array( $type, self::TYPES, true ) ? $type : 'percent',
			'amount'               => isset( $raw['amount'] ) && is_numeric( $raw['amount'] ) ? max( 0.0, (float) $raw['amount'] ) : 10.0,
			'expires'              => $date && $date->format( 'Y-m-d' ) === $expires ? $expires : '',
			'free_shipping'        => isset( $raw['free_shipping'] ) && is_scalar( $raw['free_shipping'] ) ? rest_sanitize_boolean( $raw['free_shipping'] ) : false,
			'usage_limit_per_user' => isset( $raw['usage_limit_per_user'] ) && is_numeric( $raw['usage_limit_per_user'] ) ? max( 1, (int) $raw['usage_limit_per_user'] ) : 1,
		);
	}

	/**
	 * Create.
	 *
	 * @param int[] $customer_ids Customers.
	 * @param array $args code, type (percent|fixed_cart), amount, expires (Y-m-d), free_shipping, usage_limit_per_user.
	 * @return array|\WP_Error coupon_id, code, emails, truncated, limit
	 */
	public function create( array $customer_ids, array $args ) {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new \WP_Error( 'repeatwright_no_wc', __( 'WooCommerce is not available.', 'repeatwright' ) );
		}
		$args = self::sanitize_args( $args );
		$code = $args['code'];
		if ( '' === $code ) {
			$code = strtoupper( 'SEG-' . wp_generate_password( 6, false ) );
		}
		if ( wc_get_coupon_id_by_code( $code ) ) {
			return new \WP_Error( 'repeatwright_coupon_exists', __( 'A coupon with that code already exists.', 'repeatwright' ), array( 'status' => 409 ) );
		}
		$emails = array();
		foreach ( array_chunk( $customer_ids, 500 ) as $chunk ) {
			foreach ( $this->customers->find_many( $chunk ) as $row ) {
				if ( is_email( (string) $row['email'] ) && false === strpos( (string) $row['email'], '@anonymised.invalid' ) ) {
					$emails[] = (string) $row['email'];
				}
			}
		}
		$limit     = self::email_limit();
		$emails    = array_values( array_unique( $emails ) );
		$truncated = count( $emails ) > $limit;
		$emails    = array_slice( $emails, 0, $limit );
		$coupon    = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( $args['type'] );
		$coupon->set_amount( $args['amount'] );
		$coupon->set_email_restrictions( $emails );
		$coupon->set_usage_limit_per_user( $args['usage_limit_per_user'] );
		$coupon->set_free_shipping( $args['free_shipping'] );
		if ( '' !== $args['expires'] ) {
			$coupon->set_date_expires( (int) strtotime( $args['expires'] . ' 23:59:59' ) );
		}
		$coupon->set_description( sprintf( /* translators: %d: customer count. */ __( 'Repeatwright segment coupon for %d customers', 'repeatwright' ), count( $emails ) ) );
		$id = $coupon->save();
		if ( ! $id ) {
			return new \WP_Error( 'repeatwright_coupon_failed', __( 'Could not create the coupon.', 'repeatwright' ) );
		}
		return array(
			'coupon_id' => (int) $id,
			'code'      => (string) $coupon->get_code(),
			'emails'    => count( $emails ),
			'truncated' => $truncated,
			'limit'     => $limit,
			'edit_link' => get_edit_post_link( $id, 'raw' ),
		);
	}
}
