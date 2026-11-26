<?php
/**
 * Customer segment box on the order edit screen.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Integrations;

use Repeatwright\Admin\Menu;
use Repeatwright\Db\CustomerRepository;
use Repeatwright\Rfm\Segmenter;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Meta box for both HPOS and legacy order screens.
 */
class OrderEditBox {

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
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ), 20, 2 );
	}

	/**
	 * Register the box.
	 *
	 * @param string $screen        Screen id.
	 * @param mixed  $post_or_order Post or order (unused, passed by the hook).
	 */
	public function add( $screen, $post_or_order ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- hook signature.
		$hpos         = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$order_screen = $hpos && function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		if ( $screen !== $order_screen && 'shop_order' !== $screen ) {
			return;
		}
		if ( ! current_user_can( Settings::capability( 'order_box' ) ) ) {
			return;
		}
		add_meta_box( 'repeatwright-customer', __( 'Customer insight', 'repeatwright' ), array( $this, 'render' ), $screen, 'side', 'default' );
	}

	/**
	 * Render.
	 *
	 * @param mixed $post_or_order Post or order.
	 */
	public function render( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : ( $post_or_order instanceof \WP_Post ? wc_get_order( $post_or_order->ID ) : null );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		echo wp_kses_post( $this->html( $order ) );
	}

	/**
	 * Box HTML.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function html( \WC_Order $order ): string {
		$row = null;
		if ( $order->get_billing_email() ) {
			$row = $this->customers->find_by_email( (string) $order->get_billing_email() );
		}
		if ( ! $row && $order->get_customer_id() ) {
			$row = $this->customers->find_by_user( (int) $order->get_customer_id() );
		}
		if ( ! $row ) {
			return '<p class="repeatwright-muted">' . esc_html__( 'No stats yet for this customer. Run a recalculation under WooCommerce → Customer Insights.', 'repeatwright' ) . '</p>';
		}
		$labels = Settings::segment_labels();
		$seg    = (string) $row['segment'];
		$html   = '<p><span class="repeatwright-badge repeatwright-badge--' . esc_attr( $seg ) . '">' . esc_html( $labels[ $seg ] ?? __( 'Unscored', 'repeatwright' ) ) . '</span></p>';
		$html  .= '<ul class="repeatwright-order-box">';
		$html  .= '<li>' . esc_html__( 'Orders', 'repeatwright' ) . ': <strong>' . (int) $row['orders'] . '</strong></li>';
		$html  .= '<li>' . esc_html__( 'Lifetime spend', 'repeatwright' ) . ': <strong>' . wp_kses_post( wc_price( (float) $row['total_spent'] ) ) . '</strong></li>';
		$html  .= '<li>' . esc_html__( 'Average order', 'repeatwright' ) . ': <strong>' . wp_kses_post( wc_price( (float) $row['aov'] ) ) . '</strong></li>';
		if ( null !== $row['days_since_last'] ) {
			$html .= '<li>' . esc_html__( 'Days since last order', 'repeatwright' ) . ': <strong>' . (int) $row['days_since_last'] . '</strong></li>';
		}
		if ( $row['r_score'] ) {
			$html .= '<li class="repeatwright-muted">RFM ' . (int) $row['r_score'] . '-' . (int) $row['f_score'] . '-' . (int) $row['m_score'] . ' · ' . esc_html( Segmenter::explain( (int) $row['r_score'], (int) $row['f_score'], (int) $row['m_score'] ) ) . '</li>';
		}
		if ( $row['tags'] ) {
			$html .= '<li>' . esc_html__( 'Tags', 'repeatwright' ) . ': ' . esc_html( implode( ', ', (array) $row['tags'] ) ) . '</li>';
		}
		$html .= '</ul><p><a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::SLUG . '&tab=customers&customer=' . (int) $row['id'] ) ) . '">' . esc_html__( 'Open customer profile', 'repeatwright' ) . '</a></p>';
		return $html;
	}
}
