<?php
/**
 * Settings REST.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rest;

use Repeatwright\Jobs\NightlyJob;
use Repeatwright\Rfm\Scorer;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GET|POST /settings (manage_options).
 */
class SettingsController extends BaseController {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Scorer.
	 *
	 * @var Scorer
	 */
	private $scorer;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Scorer   $scorer Scorer.
	 */
	public function __construct( Settings $settings, Scorer $scorer ) {
		$this->settings = $settings;
		$this->scorer   = $scorer;
	}

	/**
	 * Permission: manage_options.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function permission( $request ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'repeatwright_forbidden', __( 'You are not allowed to do that.', 'repeatwright' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => 'POST, PATCH',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
	}

	/**
	 * View.
	 */
	private function view(): array {
		$all                             = Settings::get_all();
		$all['thresholds']               = $this->scorer->thresholds();
		$all['unsubscribe_text_default'] = Settings::unsubscribe_text();
		return $all;
	}

	/**
	 * Get.
	 */
	public function get(): \WP_REST_Response {
		return new \WP_REST_Response( $this->view() );
	}

	/**
	 * Save.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function save( \WP_REST_Request $request ): \WP_REST_Response {
		$params = $request->get_json_params();
		$params = $params ? $params : $request->get_body_params();
		unset( $params['thresholds'], $params['unsubscribe_text_default'] );
		$before = Settings::get_all();
		$this->settings->update( (array) $params );
		$after = Settings::get_all();
		if ( $before['nightly_time'] !== $after['nightly_time'] ) {
			NightlyJob::schedule( (string) $after['nightly_time'] );
		}
		return new \WP_REST_Response( $this->view() );
	}
}
