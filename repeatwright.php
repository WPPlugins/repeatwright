<?php
/**
 * Plugin Name: Repeatwright – Customer Segments, RFM & Retention for WooCommerce
 * Plugin URI: https://emtiazzahid.github.io/plugins/repeatwright/
 * Description: Customer segments, RFM scores, repeat rate, LTV and cohort retention for WooCommerce, with segment export and one-off emails. Your data stays on your server.
 * Version: 1.0.0
 * Requires at least: 6.6
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 9.0
 * WC tested up to: 11.2.1
 * Author: Emtiaz Zahid
 * Author URI: https://github.com/emtiazzahid
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: repeatwright
 * Domain Path: /languages
 *
 * @package Repeatwright
 */

defined( 'ABSPATH' ) || exit;

define( 'REPEATWRIGHT_VERSION', '1.0.0' );
define( 'REPEATWRIGHT_FILE', __FILE__ );
define( 'REPEATWRIGHT_DIR', plugin_dir_path( __FILE__ ) );
define( 'REPEATWRIGHT_URL', plugin_dir_url( __FILE__ ) );
define( 'REPEATWRIGHT_BASENAME', plugin_basename( __FILE__ ) );

require_once REPEATWRIGHT_DIR . 'src/Autoloader.php';
Repeatwright\Autoloader::register();
require_once REPEATWRIGHT_DIR . 'src/functions.php';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'Repeatwright\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Repeatwright\\Plugin', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
					if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
						return; // Only plugin managers, only on the Plugins screen.
					}
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Repeatwright needs WooCommerce to be installed and active.', 'repeatwright' ) . '</p></div>';
				}
			);
			return;
		}
		Repeatwright\Plugin::instance();
	},
	20
);
