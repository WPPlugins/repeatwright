<?php
/**
 * Admin menu.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Admin;

use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Customer Insights.
 */
class Menu {

	const SLUG = 'repeatwright';

	const TABS = array( 'overview', 'customers', 'segments', 'cohorts', 'emails', 'settings' );

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 60 );
		add_filter( 'plugin_action_links_' . REPEATWRIGHT_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Menu.
	 */
	public function register_menu(): void {
		add_submenu_page( 'woocommerce', __( 'Customer Insights', 'repeatwright' ), __( 'Customer Insights', 'repeatwright' ), Settings::capability( 'menu' ), self::SLUG, array( $this, 'render' ) );
	}

	/**
	 * Current plugin page slug or ''.
	 */
	public static function current_page(): string {
		if ( empty( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
			return '';
		}
		$page = sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		return self::SLUG === $page ? $page : '';
	}

	/**
	 * Current tab.
	 */
	public static function tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		return in_array( $tab, self::TABS, true ) ? $tab : 'overview';
	}

	/**
	 * Action links.
	 *
	 * @param array $links Links.
	 */
	public function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Insights', 'repeatwright' ) . '</a>', '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=settings' ) ) . '">' . esc_html__( 'Settings', 'repeatwright' ) . '</a>' );
		return $links;
	}

	/**
	 * Render mount point.
	 */
	public function render(): void {
		echo '<div class="wrap repeatwright-wrap"><div id="repeatwright-app" data-tab="' . esc_attr( self::tab() ) . '"><p class="repeatwright-loading">' . esc_html__( 'Loading Customer Insights…', 'repeatwright' ) . '</p><noscript>' . esc_html__( 'This screen needs JavaScript.', 'repeatwright' ) . '</noscript></div></div>';
	}
}
