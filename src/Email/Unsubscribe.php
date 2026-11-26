<?php
/**
 * Unsubscribe links.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Email;

use Repeatwright\Db\CustomerRepository;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * HMAC tokens and the public unsubscribe handler at ?repeatwright_unsubscribe=<token>.
 *
 * Tokens are keyed on the email address so they survive a rebuild of the customers table;
 * the previous id-keyed format ("<id>-<hmac>") is still accepted for links already sent.
 */
class Unsubscribe {

	const QUERY_VAR = 'repeatwright_unsubscribe';

	/**
	 * Requests with a token that fails verification, per IP per minute.
	 */
	const RATE_LIMIT = 10;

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
		add_action( 'template_redirect', array( $this, 'maybe_handle' ) );
	}

	/**
	 * Signature over a subject.
	 *
	 * @param string $subject Subject.
	 */
	private static function sign( string $subject ): string {
		return substr( hash_hmac( 'sha256', 'repeatwright-unsubscribe-' . $subject, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Token for an email address: base64url(email).hmac.
	 *
	 * @param string $email Email.
	 */
	public static function token( string $email ): string {
		$email = strtolower( trim( $email ) );
		return rtrim( strtr( base64_encode( $email ), '+/', '-_' ), '=' ) . '.' . self::sign( 'email-' . $email ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe transport of the address, not obfuscation.
	}

	/**
	 * Token in the previous id-keyed format: <id>-<hmac>. Accepted so links already sent keep working.
	 *
	 * @param int $customer_id Customer.
	 */
	public static function legacy_token( int $customer_id ): string {
		return $customer_id . '-' . self::sign( (string) $customer_id );
	}

	/**
	 * Customer id from a token (either format), or 0.
	 *
	 * @param string $token Token.
	 */
	public static function verify( string $token ): int {
		if ( false !== strpos( $token, '.' ) ) {
			$parts = explode( '.', $token, 2 );
			$email = base64_decode( strtr( $parts[0], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see token().
			if ( false === $email || ! is_email( $email ) || ! hash_equals( self::token( $email ), $token ) ) {
				return 0;
			}
			$row = ( new CustomerRepository() )->find_by_email( $email );
			return $row ? (int) $row['id'] : 0;
		}
		$parts = explode( '-', $token, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return 0;
		}
		$id = (int) $parts[0];
		return hash_equals( self::legacy_token( $id ), $token ) ? $id : 0;
	}

	/**
	 * Public URL.
	 *
	 * @param string $email Email.
	 */
	public static function url( string $email ): string {
		return add_query_arg( self::QUERY_VAR, self::token( $email ), home_url( '/' ) );
	}

	/**
	 * Mark a customer unsubscribed. Idempotent: a second visit is still a success.
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	public function process( string $token ): bool {
		$id = self::verify( $token );
		if ( ! $id ) {
			return false;
		}
		$row = $this->customers->find( $id );
		if ( ! $row ) {
			return false;
		}
		if ( empty( $row['unsubscribed'] ) ) {
			$this->customers->update( $id, array( 'unsubscribed' => 1 ) );
			do_action( 'repeatwright_unsubscribed', $id, $row['email'] );
		}
		return true;
	}

	/**
	 * Front-end handler (GET from the link, POST from List-Unsubscribe one-click).
	 */
	public function maybe_handle(): void {
		if ( empty( $_GET[ self::QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- signed token.
			return;
		}
		nocache_headers();
		$token  = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- signed token.
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		$result = $this->handle( $token, $ip );
		if ( 'limited' === $result ) {
			wp_die( esc_html__( 'Too many requests. Please try again in a minute.', 'repeatwright' ), esc_html__( 'Too many requests', 'repeatwright' ), array( 'response' => 429 ) );
		}
		$ok   = 'ok' === $result;
		$text = $ok ? Settings::unsubscribe_text() : __( 'This unsubscribe link is not valid.', 'repeatwright' );
		wp_die(
			'<p>' . esc_html( $text ) . '</p><p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Back to the store', 'repeatwright' ) . '</a></p>',
			esc_html( $ok ? __( 'Unsubscribed', 'repeatwright' ) : __( 'Invalid link', 'repeatwright' ) ),
			array( 'response' => $ok ? 200 : 400 )
		);
	}

	/**
	 * Handle one unsubscribe request. A token that verifies is always processed, whether it comes
	 * from the link (GET) or an RFC 8058 one-click POST: mailbox providers send those from shared
	 * addresses, so a per-IP limit must not drop them. Only requests whose token fails verification
	 * count against the per-IP limit, which slows down token guessing.
	 *
	 * @param string $token Token.
	 * @param string $ip Client address.
	 * @return string "ok", "invalid" or "limited".
	 */
	public function handle( string $token, string $ip ): string {
		if ( $this->process( $token ) ) {
			return 'ok';
		}
		return $this->allow( $ip ) ? 'invalid' : 'limited';
	}

	/**
	 * Per-IP rate limit for failed verifications: RATE_LIMIT a minute.
	 *
	 * @param string $ip Address.
	 */
	public function allow( string $ip ): bool {
		$key = 'repeatwright_unsub_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= self::RATE_LIMIT ) {
			return false;
		}
		set_transient( $key, $n + 1, MINUTE_IN_SECONDS );
		return true;
	}
}
