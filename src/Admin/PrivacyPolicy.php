<?php
/**
 * Suggested privacy policy text.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Admin;

use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a paragraph to Settings → Privacy → Policy Guide describing what the plugin stores.
 */
class PrivacyPolicy {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'add_content' ) );
	}

	/**
	 * Register the suggested text.
	 */
	public function add_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$days    = (int) Settings::get_all()['log_retention_days'];
		$content = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text for stores that use Repeatwright to analyse customers.', 'repeatwright' ) . '</p>'
			. '<p>' . esc_html__( 'This store keeps a per-customer summary built from its own orders: the billing first and last name, email address and country from the most recent order, the linked account id, the number of orders and refunds, the total spent and the order currency, the dates of the first and last order, the products, top product and category, coupons and months involved, the marketing source recorded by WooCommerce order attribution (such as the UTM source), and the scores and segment derived from them, together with the customer segments each customer belongs to and the date they entered each one. Staff may add tags and notes to a customer record, and the record stores whether the customer has unsubscribed from marketing email and whether the order carried a marketing opt-in. For marketing emails sent to a customer group the store keeps the list of recipients and a per-recipient log of whether each email was sent, failed or skipped.', 'repeatwright' ) . '</p>'
			. '<p>' . esc_html__( 'This data stays in the store database and is not sent to any external service. Marketing emails are sent only to customers the store is allowed to contact; every email contains an unsubscribe link and unsubscribe headers, and an unsubscribed customer is never emailed again.', 'repeatwright' ) . '</p>'
			. '<p>' . sprintf(
				/* translators: %d: number of days */
				esc_html__( 'The summary is kept for as long as the plugin is installed; the per-recipient email log and the recipient lists of sent emails are deleted after %d days. Customer summaries, segment memberships and email log entries are included in personal data exports. Personal data erasure requests anonymise the summary and delete its segment memberships, after which the address is not rebuilt from past orders.', 'repeatwright' ),
				$days
			) . '</p>'
			. '<p>' . esc_html__( 'When the optional weekly summary email is turned on, it is sent through the site\'s own mailer to the addresses the store administrator enters (or the site admin email). It contains aggregate counts and money totals only, such as the number of new and returning customers and of customers in each segment, never customer names, email addresses or order details.', 'repeatwright' ) . '</p>'
			. '<p>' . esc_html__( 'Staff can export customer lists as CSV files. Files created on the server with WP-CLI are stored in the repeatwright folder of the uploads directory, under a name with a random suffix, until staff delete them, or until the plugin is uninstalled without keeping its data.', 'repeatwright' ) . '</p>';

		wp_add_privacy_policy_content( 'Repeatwright', $content );
	}
}
