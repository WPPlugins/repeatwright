<?php
/**
 * Merge tags.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces {tags} in subject/body for a customer.
 */
class MergeTags {

	/**
	 * Available tags with descriptions.
	 *
	 * @return array<string,string>
	 */
	public static function available(): array {
		return array(
			'first_name'      => __( 'Billing first name (or "there")', 'repeatwright' ),
			'last_name'       => __( 'Billing last name', 'repeatwright' ),
			'email'           => __( 'Email address', 'repeatwright' ),
			'last_order_date' => __( 'Date of the last order', 'repeatwright' ),
			'orders'          => __( 'Number of orders', 'repeatwright' ),
			'total_spent'     => __( 'Lifetime spend (formatted)', 'repeatwright' ),
			'coupon_code'     => __( 'Coupon code attached to this email', 'repeatwright' ),
			'unsubscribe_url' => __( 'Unsubscribe link', 'repeatwright' ),
			'shop_url'        => __( 'Shop URL', 'repeatwright' ),
			'store_name'      => __( 'Store name', 'repeatwright' ),
		);
	}

	/**
	 * Values for a customer.
	 *
	 * @param array  $customer Customer row.
	 * @param string $coupon Coupon code.
	 * @return array<string,string>
	 */
	public static function values( array $customer, string $coupon = '' ): array {
		$last = ! empty( $customer['last_order_at'] ) ? wp_date( get_option( 'date_format' ), strtotime( (string) $customer['last_order_at'] . ' UTC' ) ) : '';
		$vals = array(
			'first_name'      => '' !== trim( (string) ( $customer['first_name'] ?? '' ) ) ? (string) $customer['first_name'] : __( 'there', 'repeatwright' ),
			'last_name'       => (string) ( $customer['last_name'] ?? '' ),
			'email'           => (string) ( $customer['email'] ?? '' ),
			'last_order_date' => (string) $last,
			'orders'          => (string) (int) ( $customer['orders'] ?? 0 ),
			'total_spent'     => function_exists( 'wc_price' ) ? wp_strip_all_tags( html_entity_decode( wc_price( (float) ( $customer['total_spent'] ?? 0 ) ) ) ) : (string) ( $customer['total_spent'] ?? 0 ),
			'coupon_code'     => $coupon,
			'unsubscribe_url' => ! empty( $customer['email'] ) && is_email( (string) $customer['email'] ) ? Unsubscribe::url( (string) $customer['email'] ) : '',
			'shop_url'        => function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : home_url( '/' ),
			'store_name'      => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
		);
		return (array) apply_filters( 'repeatwright_merge_tags', $vals, $customer, $coupon );
	}

	/**
	 * Replace tags in text.
	 *
	 * @param string $text Text.
	 * @param array  $values Values.
	 */
	public static function render( string $text, array $values ): string {
		return (string) preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( $m ) use ( $values ) {
				return array_key_exists( $m[1], $values ) ? (string) $values[ $m[1] ] : $m[0];
			},
			$text
		);
	}
}
