<?php
/**
 * REST base.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rest;

use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Shared helpers.
 */
abstract class BaseController {

	const NAMESPACE = 'repeatwright/v1';

	/**
	 * Register routes.
	 */
	abstract public function register_routes(): void;

	/**
	 * Permission: manage_options by default.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function permission( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST signature.
		if ( ! current_user_can( Settings::capability( 'rest' ) ) ) {
			return new \WP_Error( 'repeatwright_forbidden', __( 'You are not allowed to do that.', 'repeatwright' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Arg schema for a string parameter: core checks the type (and enum) first, then a non-empty
	 * value must match $format, then $sanitize cleans it. An empty value always passes the format
	 * check because it means "not set".
	 *
	 * @param callable $sanitize Sanitiser applied to the value (sanitize_text_field, sanitize_key…).
	 * @param string   $format   "date" (YYYY-MM-DD, a real calendar date), "country" (two letters, any case) or "".
	 * @param array    $extra    Extra schema keys (required, enum, description…).
	 */
	public static function string_arg( callable $sanitize, string $format = '', array $extra = array() ): array {
		return array_merge(
			array(
				'type'              => 'string',
				'validate_callback' => static function ( $value, $request, $param ) use ( $format ) {
					$valid = rest_validate_request_arg( $value, $request, $param );
					if ( true !== $valid || '' === $format || '' === $value || self::matches_format( (string) $value, $format ) ) {
						return $valid;
					}
					if ( 'date' === $format ) {
						/* translators: %s: parameter name */
						$message = sprintf( __( '%s must be a date in the format YYYY-MM-DD.', 'repeatwright' ), (string) $param );
					} else {
						/* translators: %s: parameter name */
						$message = sprintf( __( '%s must be a two-letter country code.', 'repeatwright' ), (string) $param );
					}
					return new \WP_Error( 'rest_invalid_param', $message, array( 'status' => 400 ) );
				},
				'sanitize_callback' => static function ( $value ) use ( $sanitize ) {
					return is_scalar( $value ) ? (string) call_user_func( $sanitize, (string) $value ) : '';
				},
			),
			$extra
		);
	}

	/**
	 * Arg schema for a numeric id taken from the route, such as {id} in /customers/{id}.
	 */
	public static function id_arg(): array {
		return array(
			'type'              => 'integer',
			'minimum'           => 1,
			'required'          => true,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'absint',
		);
	}

	/**
	 * Format checks used by string_arg().
	 *
	 * @param string $value Value.
	 * @param string $format Format.
	 */
	public static function matches_format( string $value, string $format ): bool {
		if ( 'date' === $format ) {
			return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && wp_checkdate( (int) $m[2], (int) $m[3], (int) $m[1], $value );
		}
		if ( 'country' === $format ) {
			return 1 === preg_match( '/^[A-Z]{2}$/', strtoupper( $value ) );
		}
		return true;
	}

	/**
	 * Sanitiser for a country code parameter.
	 *
	 * @param string $value Value.
	 */
	public static function sanitize_country( string $value ): string {
		return strtoupper( sanitize_text_field( $value ) );
	}

	/**
	 * Route helper.
	 *
	 * @param string $route Route.
	 * @param array  $args Args.
	 */
	protected function route( string $route, array $args ): void {
		register_rest_route( self::NAMESPACE, $route, $args );
	}

	/**
	 * Paged response with total headers.
	 *
	 * @param array $items Items.
	 * @param int   $total Total.
	 * @param array $extra Extra fields.
	 */
	protected function paged( array $items, int $total, array $extra = array() ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array_merge(
				array(
					'items' => $items,
					'total' => $total,
				),
				$extra
			)
		);
		$response->header( 'X-WP-Total', (string) $total );
		return $response;
	}
}
