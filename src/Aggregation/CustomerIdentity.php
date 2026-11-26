<?php
/**
 * Customer identity resolution.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Aggregation;

use Repeatwright\Services\ErasedEmails;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Maps an order to a customer identity key (normalised email) and user id.
 *
 * Guest merging on (default): orders are keyed by billing email, so guest checkouts and the orders
 * of a registered account that use the same address are one customer.
 * Guest merging off: a registered customer's orders are keyed by the account email, and a guest
 * checkout made with the email address of a registered account is not counted at all, because
 * each address can only be one customer and it already belongs to that account.
 */
class CustomerIdentity {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Per-request cache: email => whether a WordPress account uses it.
	 *
	 * @var array<string,bool>
	 */
	private $accounts = array();

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Normalise an email: lowercase, trimmed. Plus-addressing is kept.
	 *
	 * @param string $email Email.
	 */
	public static function normalise( string $email ): string {
		return strtolower( trim( $email ) );
	}

	/**
	 * Identity for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{key:string,user_id:int}|null Null when the order should be ignored.
	 */
	public function resolve( \WC_Order $order ): ?array {
		$user_id = (int) $order->get_customer_id();
		$email   = self::normalise( (string) $order->get_billing_email() );
		$merge   = (bool) $this->settings->get( 'merge_guests', true );
		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );
			if ( $user ) {
				if ( array_intersect( (array) $this->settings->get( 'exclude_roles', array() ), (array) $user->roles ) ) {
					return null;
				}
				if ( '' === $email || ! $merge ) {
					$email = self::normalise( (string) $user->user_email );
				}
			} else {
				$user_id = 0;
			}
		}
		if ( '' === $email || ! is_email( $email ) || self::is_placeholder( $email ) ) {
			return null;
		}
		if ( 0 === $user_id && ! $merge && $this->has_account( $email ) ) {
			return null;
		}
		if ( $this->settings->is_excluded_email( $email ) || ErasedEmails::contains( $email ) ) {
			return null;
		}
		return array(
			'key'     => $email,
			'user_id' => $user_id,
		);
	}

	/**
	 * Whether a WordPress account uses this email address.
	 *
	 * @param string $email Normalised email.
	 */
	public function has_account( string $email ): bool {
		if ( ! isset( $this->accounts[ $email ] ) ) {
			if ( count( $this->accounts ) > 5000 ) {
				$this->accounts = array();
			}
			$this->accounts[ $email ] = false !== email_exists( $email );
		}
		return $this->accounts[ $email ];
	}

	/**
	 * Addresses on the reserved .invalid domain are placeholders (WooCommerce writes
	 * deleted@site.invalid when it anonymises an order), never a customer.
	 *
	 * @param string $email Normalised email.
	 */
	public static function is_placeholder( string $email ): bool {
		return '.invalid' === substr( $email, -8 );
	}
}
