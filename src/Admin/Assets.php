<?php
/**
 * Admin assets.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Admin;

use Repeatwright\Integrations\SegmentCoupon;
use Repeatwright\Jobs\RecalcManager;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the React bundle on the plugin page and the badge CSS on users/orders screens.
 */
class Assets {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Manager.
	 *
	 * @var RecalcManager
	 */
	private $manager;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Settings.
	 * @param RecalcManager $manager Manager.
	 */
	public function __construct( Settings $settings, RecalcManager $manager ) {
		$this->settings = $settings;
		$this->manager  = $manager;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Localised data.
	 */
	public function data(): array {
		return array(
			'restUrl'          => esc_url_raw( rest_url( 'repeatwright/v1' ) ),
			'nonce'            => wp_create_nonce( 'wp_rest' ),
			'adminUrl'         => admin_url(),
			'adminPostUrl'     => admin_url( 'admin-post.php' ),
			'exportNonce'      => wp_create_nonce( Exports::NONCE ),
			'pageUrl'          => admin_url( 'admin.php?page=' . Menu::SLUG ),
			'canManage'        => current_user_can( 'manage_options' ),
			'tab'              => Menu::tab(),
			'currency'         => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
			'symbol'           => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol() ) : '$',
			'decimals'         => function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2,
			'recalc'           => $this->manager->status(),
			'requireOptin'     => (bool) $this->settings->get( 'require_optin', false ),
			'userEmail'        => wp_get_current_user()->user_email,
			'timezone'         => wp_timezone_string(),
			'couponEmailLimit' => SegmentCoupon::email_limit(),
			'version'          => REPEATWRIGHT_VERSION,
			'segments'         => Settings::segment_labels(),
		);
	}

	/**
	 * Enqueue.
	 *
	 * @param string $hook Hook.
	 */
	public function enqueue( string $hook ): void {
		wp_register_style( 'repeatwright-admin', REPEATWRIGHT_URL . 'assets/css/admin.css', array(), REPEATWRIGHT_VERSION );
		if ( '' !== Menu::current_page() ) {
			$asset = $this->asset( 'admin' );
			wp_enqueue_script( 'repeatwright-admin', REPEATWRIGHT_URL . 'assets/build/admin.js', $asset['dependencies'], $asset['version'], true );
			wp_set_script_translations( 'repeatwright-admin', 'repeatwright', REPEATWRIGHT_DIR . 'languages' );
			wp_localize_script( 'repeatwright-admin', 'repeatwrightData', $this->data() );
			wp_enqueue_style( 'wp-components' );
			wp_enqueue_style( 'repeatwright-admin' );
			return;
		}
		if ( 'post.php' === $hook || 'post-new.php' === $hook ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && 'shop_order' === $screen->post_type ) {
				wp_enqueue_style( 'repeatwright-admin' );
			}
			return;
		}
		if ( 'users.php' === $hook || 0 === strpos( $hook, 'woocommerce_page_wc-orders' ) ) {
			wp_enqueue_style( 'repeatwright-admin' );
		}
	}

	/**
	 * Read a wp-scripts asset file.
	 *
	 * @param string $name Name.
	 */
	private function asset( string $name ): array {
		$file = REPEATWRIGHT_DIR . 'assets/build/' . $name . '.asset.php';
		$info = file_exists( $file ) ? include $file : array();
		return array(
			'dependencies' => (array) ( $info['dependencies'] ?? array( 'wp-element', 'wp-components', 'wp-i18n', 'wp-api-fetch' ) ),
			'version'      => (string) ( $info['version'] ?? REPEATWRIGHT_VERSION ),
		);
	}
}
