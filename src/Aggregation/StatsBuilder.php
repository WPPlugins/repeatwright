<?php
/**
 * Turns orders into per-customer accumulations.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Aggregation;

use Repeatwright\Db\CustomerRepository;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Aggregates a set of orders into the customers table.
 */
class StatsBuilder {

	/**
	 * Identity.
	 *
	 * @var CustomerIdentity
	 */
	private $identity;

	/**
	 * Repo.
	 *
	 * @var CustomerRepository
	 */
	private $customers;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param CustomerIdentity   $identity Identity.
	 * @param CustomerRepository $customers Repo.
	 * @param Settings           $settings Settings.
	 */
	public function __construct( CustomerIdentity $identity, CustomerRepository $customers, Settings $settings ) {
		$this->identity  = $identity;
		$this->customers = $customers;
		$this->settings  = $settings;
	}

	/**
	 * Fresh accumulator row.
	 *
	 * @param string $when First order timestamp.
	 * @return array<string, mixed>
	 */
	private static function empty_row( string $when ): array {
		return array(
			'user_id'    => 0,
			'first_name' => null,
			'last_name'  => null,
			'country'    => null,
			'first'      => $when,
			'last'       => $when,
			'orders'     => 0,
			'refunds'    => 0,
			'spent'      => 0.0,
			'source'     => null,
			'currency'   => null,
			'mixed'      => 0,
			'optin'      => null,
			'products'   => array(),
			'coupons'    => array(),
			'months'     => array(),
		);
	}

	/**
	 * Aggregate orders into a keyed batch (no DB writes).
	 *
	 * @param array<int, mixed> $orders Orders (non-order values are skipped).
	 * @return array<string,array>
	 */
	public function accumulate( array $orders ): array {
		$batch      = array();
		$renewals   = (bool) $this->settings->get( 'count_renewals', true );
		$refunded   = (bool) $this->settings->get( 'count_refunded_orders', true );
		$configured = (array) $this->settings->get( 'statuses', array( 'completed', 'processing' ) );
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			if ( ! $renewals && function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
				continue;
			}
			if ( ! apply_filters( 'repeatwright_count_order', true, $order ) ) {
				continue;
			}
			$id = $this->identity->resolve( $order );
			if ( ! $id ) {
				continue;
			}
			$amount = (float) apply_filters( 'repeatwright_order_amount', (float) $order->get_total() - (float) $order->get_total_refunded(), $order );
			$is_ref = ( (float) $order->get_total_refunded() > 0 && $amount <= 0.0001 ) || ( $order->has_status( 'refunded' ) && ! in_array( 'refunded', $configured, true ) );
			if ( $is_ref ) {
				$amount = 0.0;
			}
			if ( $is_ref && ! $refunded ) {
				continue;
			}
			$date = $order->get_date_created();
			$when = $date ? $date->date( 'Y-m-d H:i:s' ) : current_time( 'mysql', true );
			if ( $date ) {
				$date = clone $date;
				$date->setTimezone( new \DateTimeZone( 'UTC' ) );
				$when = $date->format( 'Y-m-d H:i:s' );
			}
			$key = $id['key'];
			if ( ! isset( $batch[ $key ] ) ) {
				$batch[ $key ] = self::empty_row( $when );
			}
			$c = &$batch[ $key ];
			if ( $id['user_id'] ) {
				$c['user_id'] = $id['user_id'];
			}
			$first = trim( (string) $order->get_billing_first_name() );
			$last  = trim( (string) $order->get_billing_last_name() );
			if ( '' !== $first ) {
				$c['first_name'] = mb_substr( $first, 0, 100 );
			}
			if ( '' !== $last ) {
				$c['last_name'] = mb_substr( $last, 0, 100 );
			}
			$country = strtoupper( (string) ( $order->get_billing_country() ? $order->get_billing_country() : $order->get_shipping_country() ) );
			if ( 2 === strlen( $country ) ) {
				$c['country'] = $country;
			}
			$c['first'] = min( $c['first'], $when );
			$c['last']  = max( $c['last'], $when );
			++$c['orders'];
			$c['refunds'] += count( $order->get_refunds() );
			$c['spent']   += max( 0.0, $amount );
			$currency      = strtoupper( (string) $order->get_currency() );
			if ( 3 === strlen( $currency ) ) {
				if ( null !== $c['currency'] && $c['currency'] !== $currency ) {
					$c['mixed'] = 1;
				}
				$c['currency'] = $currency;
			}
			$source = self::source_of( $order );
			if ( '' !== $source ) {
				$c['source'] = $source;
			}
			$optin = self::optin_of( $order );
			if ( null !== $optin ) {
				$c['optin'] = $optin;
			}
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$pid = (int) $item->get_product_id();
				if ( ! $pid ) {
					continue;
				}
				if ( ! isset( $c['products'][ $pid ] ) ) {
					$c['products'][ $pid ] = array(
						'qty'  => 0,
						'last' => $when,
					);
				}
				$c['products'][ $pid ]['qty'] += (int) $item->get_quantity();
				$c['products'][ $pid ]['last'] = max( $c['products'][ $pid ]['last'], $when );
			}
			foreach ( $order->get_coupon_codes() as $code ) {
				$code                  = strtolower( (string) $code );
				$c['coupons'][ $code ] = ( $c['coupons'][ $code ] ?? 0 ) + 1;
			}
			$ym = substr( $when, 0, 7 );
			if ( ! isset( $c['months'][ $ym ] ) ) {
				$c['months'][ $ym ] = array(
					'orders'  => 0,
					'revenue' => 0.0,
				);
			}
			++$c['months'][ $ym ]['orders'];
			$c['months'][ $ym ]['revenue'] += max( 0.0, $amount );
			unset( $c );
		}
		return $batch;
	}

	/**
	 * Aggregate and write a set of orders.
	 *
	 * @param \WC_Order[] $orders Orders.
	 * @return int Customers touched.
	 */
	public function process( array $orders ): int {
		$batch = $this->accumulate( $orders );
		$this->customers->accumulate( $batch );
		return count( $batch );
	}

	/**
	 * Acquisition source from order attribution meta.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function source_of( \WC_Order $order ): string {
		$type   = (string) $order->get_meta( '_wc_order_attribution_source_type' );
		$source = (string) $order->get_meta( '_wc_order_attribution_utm_source' );
		$out    = '' !== $source ? $source : $type;
		$out    = (string) apply_filters( 'repeatwright_order_source', $out, $order );
		return mb_substr( sanitize_text_field( $out ), 0, 60 );
	}

	/**
	 * Order meta keys read for the marketing opt-in, in order of precedence. WooCommerce core
	 * writes none of them: `mailchimp_woocommerce_is_subscribed` is written by Mailchimp for
	 * WooCommerce; `_wc_marketing_optin` and `marketing_optin` are generic keys a checkout-field
	 * plugin or custom code can write. Anything else can be mapped with `repeatwright_order_optin`.
	 */
	const OPTIN_META_KEYS = array( '_wc_marketing_optin', 'marketing_optin', 'mailchimp_woocommerce_is_subscribed' );

	/**
	 * Marketing opt-in from the known meta keys or the repeatwright_order_optin filter; null when unknown.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function optin_of( \WC_Order $order ): ?int {
		foreach ( self::OPTIN_META_KEYS as $key ) {
			$v = $order->get_meta( $key );
			if ( '' !== $v && null !== $v ) {
				return in_array( strtolower( (string) $v ), array( '1', 'yes', 'true', 'on' ), true ) ? 1 : 0;
			}
		}
		$v = apply_filters( 'repeatwright_order_optin', null, $order );
		return null === $v ? null : ( $v ? 1 : 0 );
	}
}
