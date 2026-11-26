<?php
/**
 * Admin notices.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Admin;

use Repeatwright\Db\CustomerRepository;
use Repeatwright\Jobs\RecalcManager;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One dismissible notice: first recalculation.
 */
class Notices {

	/**
	 * Notice ids that can be dismissed.
	 */
	const NOTICES = array( 'first_recalc' );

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
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_repeatwright_dismiss_notice', array( $this, 'dismiss' ) );
	}

	/**
	 * Whether the first-run notice should show: only on the Plugins screen, only to users who can use the
	 * plugin, only until the insights have been built once, and never again after it is dismissed.
	 *
	 * @return bool
	 */
	private function should_show(): bool {
		if ( ! current_user_can( Settings::capability( 'notice' ) ) ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return false;
		}
		$dismissed = (array) get_user_meta( get_current_user_id(), 'repeatwright_dismissed_notices', true );
		if ( in_array( 'first_recalc', $dismissed, true ) ) {
			return false;
		}
		return ! RecalcManager::is_built() || 0 === $this->customers->count();
	}

	/**
	 * Dismiss URL for the first-run notice.
	 *
	 * @return string
	 */
	private function dismiss_url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=repeatwright_dismiss_notice&notice=first_recalc' ), 'repeatwright_dismiss_first_recalc' );
	}

	/**
	 * Makes the notice's close (×) button remember the dismissal, like the Dismiss link does.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function enqueue( $hook ): void {
		if ( 'plugins.php' !== $hook || ! $this->should_show() ) {
			return;
		}
		wp_register_script( 'repeatwright-notice', false, array(), REPEATWRIGHT_VERSION, true );
		wp_enqueue_script( 'repeatwright-notice' );
		wp_add_inline_script(
			'repeatwright-notice',
			"document.addEventListener('click',function(e){var b=e.target&&e.target.closest?e.target.closest('.repeatwright-notice .notice-dismiss'):null;if(!b||!window.fetch){return;}var n=b.closest('.repeatwright-notice');var u=n?n.getAttribute('data-dismiss-url'):'';if(u){window.fetch(u,{credentials:'same-origin',redirect:'manual'});}});"
		);
	}

	/**
	 * Render.
	 */
	public function render(): void {
		if ( ! $this->should_show() ) {
			return;
		}
		printf(
			'<div class="notice notice-info is-dismissible repeatwright-notice" data-dismiss-url="%s"><p><strong>%s</strong> %s <a class="button button-primary" href="%s">%s</a> <a href="%s">%s</a></p></div>',
			esc_url( $this->dismiss_url() ),
			esc_html__( 'Repeatwright is ready.', 'repeatwright' ),
			esc_html__( 'Build customer insights from your existing orders to see repeat rate, RFM segments and cohorts.', 'repeatwright' ),
			esc_url( admin_url( 'admin.php?page=' . Menu::SLUG ) ),
			esc_html__( 'Open Customer Insights', 'repeatwright' ),
			esc_url( $this->dismiss_url() ),
			esc_html__( 'Dismiss', 'repeatwright' )
		);
	}

	/**
	 * Dismiss handler: nonce, capability and an allow-listed notice id.
	 */
	public function dismiss(): void {
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		check_admin_referer( 'repeatwright_dismiss_' . $notice );
		if ( ! current_user_can( Settings::capability( 'notice' ) ) || ! $this->record( $notice, get_current_user_id() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'repeatwright' ), '', array( 'response' => 403 ) );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Store a dismissal for a user.
	 *
	 * @param string $notice Notice id.
	 * @param int    $user_id User.
	 * @return bool False for unknown notices.
	 */
	public function record( string $notice, int $user_id ): bool {
		if ( ! $user_id || ! in_array( $notice, self::NOTICES, true ) ) {
			return false;
		}
		$dismissed   = (array) get_user_meta( $user_id, 'repeatwright_dismissed_notices', true );
		$dismissed[] = $notice;
		update_user_meta( $user_id, 'repeatwright_dismissed_notices', array_values( array_unique( array_filter( $dismissed ) ) ) );
		return true;
	}
}
