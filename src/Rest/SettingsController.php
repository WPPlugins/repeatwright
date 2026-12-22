<?php
/**
 * Settings REST.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rest;

use Repeatwright\Jobs\NightlyJob;
use Repeatwright\Jobs\WeeklyDigestJob;
use Repeatwright\Plugin;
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
	 * Container (the weekly summary job is rebuilt after settings change).
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Scorer   $scorer Scorer.
	 * @param Plugin   $plugin Container.
	 */
	public function __construct( Settings $settings, Scorer $scorer, Plugin $plugin ) {
		$this->settings = $settings;
		$this->scorer   = $scorer;
		$this->plugin   = $plugin;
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
		$this->route(
			'/settings/digest-test',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'digest_test' ),
					'permission_callback' => array( $this, 'digest_permission' ),
				),
			)
		);
	}

	/**
	 * Permission for the test send: the Settings screen's capability and the plugin's own.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function digest_permission( $request ) {
		$ok = $this->permission( $request );
		if ( true !== $ok ) {
			return $ok;
		}
		if ( ! current_user_can( Settings::capability( 'digest' ) ) ) {
			return new \WP_Error( 'repeatwright_forbidden', __( 'You are not allowed to do that.', 'repeatwright' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Send the weekly summary now to the saved recipients (snapshot and weekly guard untouched).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function digest_test() {
		$result = $this->plugin->get( WeeklyDigestJob::class )->send_test();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $result['sent'] < 1 ) {
			return new \WP_Error( 'repeatwright_digest_not_sent', __( 'The site could not send the email. Check its mail settings.', 'repeatwright' ), array( 'status' => 500 ) );
		}
		return new \WP_REST_Response( $result );
	}

	/**
	 * View.
	 */
	private function view(): array {
		$all                             = Settings::get_all();
		$all['thresholds']               = $this->scorer->thresholds();
		$all['unsubscribe_text_default'] = Settings::unsubscribe_text();
		$all['digest_admin_email']       = (string) get_option( 'admin_email', '' );
		$last                            = get_option( WeeklyDigestJob::LAST_RUN );
		$next                            = wp_next_scheduled( WeeklyDigestJob::HOOK );
		$all['digest_last_run']          = is_array( $last ) ? array(
			'status'  => (string) ( $last['status'] ?? '' ),
			'message' => (string) ( $last['message'] ?? '' ),
			'time'    => isset( $last['time'] ) ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ) : '',
		) : null;
		$all['digest_next']              = $next ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $next ) : '';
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
		unset( $params['thresholds'], $params['unsubscribe_text_default'], $params['digest_admin_email'], $params['digest_last_run'], $params['digest_next'] );
		$before = Settings::get_all();
		$this->settings->update( (array) $params );
		$after = Settings::get_all();
		if ( $before['nightly_time'] !== $after['nightly_time'] ) {
			NightlyJob::schedule( (string) $after['nightly_time'] );
		}
		if ( (bool) $before['digest_enabled'] !== (bool) $after['digest_enabled'] || $before['digest_day'] !== $after['digest_day'] || ( $after['digest_enabled'] && ! wp_next_scheduled( WeeklyDigestJob::HOOK ) ) ) {
			WeeklyDigestJob::sync( $after );
		}
		return new \WP_REST_Response( $this->view() );
	}
}
