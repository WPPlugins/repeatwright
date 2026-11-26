<?php
/**
 * WordPress/WooCommerce privacy tools.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Integrations;

use Repeatwright\Aggregation\CustomerIdentity;
use Repeatwright\Aggregation\IncrementalUpdater;
use Repeatwright\Db\CustomerRepository;
use Repeatwright\Db\EmailRepository;
use Repeatwright\Db\SegmentRepository;
use Repeatwright\Plugin;
use Repeatwright\Rfm\Segmenter;
use Repeatwright\Services\ErasedEmails;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Personal data exporter and eraser. Erased addresses are remembered (hashed) so the next
 * recalculation does not rebuild them from past orders.
 *
 * When WooCommerce removes the personal data from an order (an erasure request, the "Remove
 * personal data" order action or its retention settings) the customer summary built from that
 * order is rebuilt from the customer's remaining orders, and anonymised when none is left.
 */
class PrivacyErasure {

	/**
	 * Repo.
	 *
	 * @var CustomerRepository
	 */
	private $customers;

	/**
	 * Emails.
	 *
	 * @var EmailRepository
	 */
	private $emails;

	/**
	 * Segments.
	 *
	 * @var SegmentRepository
	 */
	private $segments;

	/**
	 * Identities of orders WooCommerce is anonymising, keyed by order id, captured before the
	 * billing email is replaced.
	 *
	 * @var array<int, array{key:string,user_id:int}>
	 */
	private $pending = array();

	/**
	 * Constructor.
	 *
	 * @param CustomerRepository $customers Repo.
	 * @param EmailRepository    $emails Emails.
	 * @param SegmentRepository  $segments Segments.
	 */
	public function __construct( CustomerRepository $customers, EmailRepository $emails, SegmentRepository $segments ) {
		$this->customers = $customers;
		$this->emails    = $emails;
		$this->segments  = $segments;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		// Erasers run in the order they are registered. WooCommerce registers its order eraser at
		// priority 10; registering at 5 puts this eraser first, so the summary is anonymised while
		// the orders still carry the address.
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ), 5 );
		// WooCommerce fires the "before" action while the order still has its billing email and the
		// "after" action once it has been replaced by an anonymised placeholder.
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( $this, 'before_order_anonymised' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'on_order_anonymised' ) );
	}

	/**
	 * Register exporter.
	 *
	 * @param array $exporters Exporters.
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['repeatwright'] = array(
			'exporter_friendly_name' => __( 'Repeatwright customer stats', 'repeatwright' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register eraser.
	 *
	 * @param array $erasers Erasers.
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['repeatwright'] = array(
			'eraser_friendly_name' => __( 'Repeatwright customer stats', 'repeatwright' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export everything Repeatwright stores about an address: the customer summary, what was bought,
	 * the segments the customer belongs to (with the date entered) and the segment email log.
	 *
	 * @param string $email Email.
	 */
	public function export( string $email ): array {
		$row  = $this->customers->find_by_email( $email );
		$data = array();
		if ( $row ) {
			$data[] = array(
				'group_id'    => 'repeatwright',
				'group_label' => __( 'Repeatwright customer stats', 'repeatwright' ),
				'item_id'     => 'repeatwright-' . $row['id'],
				'data'        => $this->summary_items( $row ),
			);
			$kinds  = array(
				'rfm'    => __( 'RFM segment', 'repeatwright' ),
				'custom' => __( 'Custom segment', 'repeatwright' ),
			);
			foreach ( $this->segments->memberships_of( (int) $row['id'] ) as $m ) {
				$data[] = array(
					'group_id'    => 'repeatwright-segments',
					'group_label' => __( 'Repeatwright segment membership', 'repeatwright' ),
					'item_id'     => 'repeatwright-segment-' . $m['segment_id'] . '-' . (int) $row['id'],
					'data'        => array(
						array(
							'name'  => __( 'Segment', 'repeatwright' ),
							'value' => $m['name'],
						),
						array(
							'name'  => __( 'Type', 'repeatwright' ),
							'value' => (string) ( $kinds[ $m['kind'] ] ?? $m['kind'] ),
						),
						array(
							'name'  => __( 'Entered (UTC)', 'repeatwright' ),
							'value' => $m['entered_at'],
						),
					),
				);
			}
			$log = $this->emails->log_for_customer( (int) $row['id'] );
			foreach ( $log as $entry ) {
				$data[] = array(
					'group_id'    => 'repeatwright-emails',
					'group_label' => __( 'Repeatwright segment emails', 'repeatwright' ),
					'item_id'     => 'repeatwright-email-log-' . (int) $entry['id'],
					'data'        => array(
						array(
							'name'  => __( 'Subject', 'repeatwright' ),
							'value' => (string) ( $entry['subject'] ?? '' ),
						),
						array(
							'name'  => __( 'Status', 'repeatwright' ),
							'value' => (string) $entry['status'],
						),
						array(
							'name'  => __( 'Reason', 'repeatwright' ),
							'value' => (string) ( $entry['reason'] ?? '' ),
						),
						array(
							'name'  => __( 'Date (UTC)', 'repeatwright' ),
							'value' => (string) $entry['created_at'],
						),
					),
				);
			}
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Name/value pairs for the customer summary.
	 *
	 * @param array $row Customer row.
	 * @return array<int, array{name:string, value:string}>
	 */
	private function summary_items( array $row ): array {
		$labels   = Settings::segment_labels();
		$optin    = null === $row['marketing_optin'] ? __( 'Unknown (no consent information on the orders)', 'repeatwright' ) : ( 1 === $row['marketing_optin'] ? __( 'Opted in', 'repeatwright' ) : __( 'Declined', 'repeatwright' ) );
		$products = array();
		$cat_ids  = array();
		foreach ( $this->customers->products( (int) $row['id'], 1000 ) as $p ) {
			$pid        = (int) $p['product_id'];
			$product    = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
			$products[] = sprintf( '%s × %d', $product ? $product->get_name() : '#' . $pid, (int) $p['qty'] );
			$parent     = (int) wp_get_post_parent_id( $pid );
			$terms      = wp_get_post_terms( $parent ? $parent : $pid, 'product_cat', array( 'fields' => 'ids' ) );
			foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
				$cat_ids[ (int) $term_id ] = true;
			}
		}
		$categories = array();
		foreach ( array_keys( $cat_ids ) as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );
			if ( $term instanceof \WP_Term ) {
				$categories[] = $term->name;
			}
		}
		$coupons = array();
		foreach ( $this->customers->coupons( (int) $row['id'] ) as $c ) {
			$coupons[] = sprintf( '%s × %d', (string) $c['coupon_code'], (int) $c['uses'] );
		}
		$months = array();
		foreach ( $this->customers->months( (int) $row['id'] ) as $m ) {
			$months[] = sprintf( '%s: %d / %s', (string) $m['ym'], (int) $m['orders'], wc_format_decimal( (string) $m['revenue'], 2 ) );
		}
		$top_product = $row['top_product_id'] ? get_the_title( (int) $row['top_product_id'] ) : '';
		$top_term    = $row['top_category_id'] ? get_term( (int) $row['top_category_id'], 'product_cat' ) : null;
		$scores      = $row['r_score'] ? sprintf( 'R%d F%d M%d', (int) $row['r_score'], (int) $row['f_score'], (int) $row['m_score'] ) : '';
		$pairs       = array(
			array( __( 'Email', 'repeatwright' ), (string) $row['email'] ),
			array( __( 'First name', 'repeatwright' ), (string) $row['first_name'] ),
			array( __( 'Last name', 'repeatwright' ), (string) $row['last_name'] ),
			array( __( 'Country', 'repeatwright' ), (string) $row['country'] ),
			array( __( 'WordPress user id', 'repeatwright' ), $row['user_id'] ? (string) $row['user_id'] : '' ),
			array( __( 'First order', 'repeatwright' ), (string) $row['first_order_at'] ),
			array( __( 'Last order', 'repeatwright' ), (string) $row['last_order_at'] ),
			array( __( 'Orders', 'repeatwright' ), (string) $row['orders'] ),
			array( __( 'Refunds', 'repeatwright' ), (string) $row['refunds'] ),
			array( __( 'Total spent', 'repeatwright' ), (string) $row['total_spent'] ),
			array( __( 'Average order value', 'repeatwright' ), (string) $row['aov'] ),
			array( __( 'Currency', 'repeatwright' ), (string) $row['currency'] ),
			array( __( 'Acquisition source', 'repeatwright' ), (string) $row['source'] ),
			array( __( 'RFM scores', 'repeatwright' ), $scores ),
			array( __( 'Segment', 'repeatwright' ), (string) ( $labels[ (string) $row['segment'] ] ?? $row['segment'] ) ),
			array( __( 'Explanation', 'repeatwright' ), $row['r_score'] ? Segmenter::explain( (int) $row['r_score'], (int) $row['f_score'], (int) $row['m_score'] ) : '' ),
			array( __( 'Top product', 'repeatwright' ), (string) $top_product ),
			array( __( 'Top category', 'repeatwright' ), $top_term instanceof \WP_Term ? $top_term->name : '' ),
			array( __( 'Products bought', 'repeatwright' ), implode( ', ', $products ) ),
			array( __( 'Categories bought', 'repeatwright' ), implode( ', ', $categories ) ),
			array( __( 'Coupons used', 'repeatwright' ), implode( ', ', $coupons ) ),
			array( __( 'Active months (orders / revenue)', 'repeatwright' ), implode( ', ', $months ) ),
			array( __( 'Marketing opt-in', 'repeatwright' ), $optin ),
			array( __( 'Unsubscribed from marketing email', 'repeatwright' ), $row['unsubscribed'] ? __( 'Yes', 'repeatwright' ) : __( 'No', 'repeatwright' ) ),
			array( __( 'Tags', 'repeatwright' ), implode( ', ', (array) $row['tags'] ) ),
			array( __( 'Staff notes', 'repeatwright' ), (string) $row['notes'] ),
		);
		$items       = array();
		foreach ( $pairs as $pair ) {
			$items[] = array(
				'name'  => (string) $pair[0],
				'value' => (string) $pair[1],
			);
		}
		return $items;
	}

	/**
	 * Erase: anonymise the summary and delete its segment memberships (CustomerRepository::anonymise).
	 *
	 * @param string $email Email.
	 */
	public function erase( string $email ): array {
		$removed = $this->customers->anonymise( $email );
		ErasedEmails::add( $email );
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * WooCommerce is about to anonymise an order: remember whose summary it belongs to while the
	 * billing email is still there.
	 *
	 * @param mixed $order Order.
	 */
	public function before_order_anonymised( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$id = Plugin::instance()->get( CustomerIdentity::class )->resolve( $order );
		if ( $id ) {
			$this->pending[ (int) $order->get_id() ] = $id;
		}
	}

	/**
	 * WooCommerce anonymised the order: rebuild that customer from the orders that still carry
	 * their details, and anonymise the summary when no counted order is left.
	 *
	 * @param mixed $order Order.
	 */
	public function on_order_anonymised( $order ): void {
		if ( ! $order instanceof \WC_Order || ! isset( $this->pending[ (int) $order->get_id() ] ) ) {
			return;
		}
		$id = $this->pending[ (int) $order->get_id() ];
		unset( $this->pending[ (int) $order->get_id() ] );
		Plugin::instance()->get( IncrementalUpdater::class )->update_or_anonymise( (int) $id['user_id'], $id['key'] );
	}
}
