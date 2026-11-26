<?php
/**
 * CSV downloads through admin-post.php.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Admin;

use Repeatwright\Db\SegmentRepository;
use Repeatwright\Rest\CustomersController;
use Repeatwright\Segments\Compiler;
use Repeatwright\Services\CsvExporter;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Handlers for admin_post_repeatwright_export_customers and admin_post_repeatwright_export_segment: nonce + capability, then stream.
 */
class Exports {

	const NONCE = 'repeatwright_export';

	/**
	 * Most selected rows exported in one request.
	 */
	const MAX_IDS = 10000;

	/**
	 * Exporter.
	 *
	 * @var CsvExporter
	 */
	private $exporter;

	/**
	 * Compiler.
	 *
	 * @var Compiler
	 */
	private $compiler;

	/**
	 * Segments.
	 *
	 * @var SegmentRepository
	 */
	private $segments;

	/**
	 * Constructor.
	 *
	 * @param CsvExporter       $exporter Exporter.
	 * @param Compiler          $compiler Compiler.
	 * @param SegmentRepository $segments Segments.
	 */
	public function __construct( CsvExporter $exporter, Compiler $compiler, SegmentRepository $segments ) {
		$this->exporter = $exporter;
		$this->compiler = $compiler;
		$this->segments = $segments;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_post_repeatwright_export_customers', array( $this, 'customers' ) );
		add_action( 'admin_post_repeatwright_export_segment', array( $this, 'segment' ) );
	}

	/**
	 * Selected customers (POSTed ids) or the filtered customer list (GET filters).
	 */
	public function customers(): void {
		$this->guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- nonce checked in guard(); keys are allow-listed in args_from_request().
		$request = isset( $_POST['ids'] ) ? map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) : map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
		// phpcs:enable
		$this->stream( 'repeatwright-customers-' . gmdate( 'Y-m-d' ) . '.csv', self::args_from_request( (array) $request ) );
	}

	/**
	 * Members of a segment.
	 */
	public function segment(): void {
		$this->guard();
		$segment = $this->segments->find( isset( $_GET['segment'] ) ? absint( wp_unslash( $_GET['segment'] ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in guard().
		if ( ! $segment ) {
			wp_die( esc_html__( 'Segment not found.', 'repeatwright' ), '', array( 'response' => 404 ) );
		}
		$ids = $this->compiler->ids( (array) $segment['rules'] );
		if ( is_wp_error( $ids ) ) {
			wp_die( esc_html( $ids->get_error_message() ), '', array( 'response' => 400 ) );
		}
		$this->stream( 'repeatwright-' . sanitize_title( (string) $segment['name'] ) . '-' . gmdate( 'Y-m-d' ) . '.csv', array( 'ids' => $ids ) );
	}

	/**
	 * Allow-listed query args from a request. `ids` (the rows selected in the list, as a comma
	 * separated string or an array) wins and is reduced to positive integers; otherwise only the
	 * customer list filters are taken. Never raw SQL.
	 *
	 * @param array $get Request vars.
	 */
	public static function args_from_request( array $get ): array {
		if ( isset( $get['ids'] ) && '' !== $get['ids'] && array() !== $get['ids'] ) {
			$raw = is_array( $get['ids'] ) ? $get['ids'] : explode( ',', (string) $get['ids'] );
			$ids = array();
			foreach ( $raw as $value ) {
				$value = is_scalar( $value ) ? trim( (string) $value ) : '';
				if ( 1 === preg_match( '/^\d{1,19}$/', $value ) && (int) $value > 0 ) {
					$ids[ (int) $value ] = (int) $value;
				}
			}
			if ( $ids ) {
				return array( 'ids' => array_slice( array_values( $ids ), 0, self::MAX_IDS ) );
			}
		}
		$out = array();
		foreach ( array_keys( CustomersController::filter_args() ) as $key ) {
			if ( in_array( $key, array( 'page', 'per_page' ), true ) || ! isset( $get[ $key ] ) || '' === $get[ $key ] ) {
				continue;
			}
			$out[ $key ] = is_array( $get[ $key ] ) ? array_map( 'sanitize_text_field', array_map( 'strval', $get[ $key ] ) ) : sanitize_text_field( (string) $get[ $key ] );
		}
		return $out;
	}

	/**
	 * Nonce and capability.
	 */
	private function guard(): void {
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( Settings::capability( 'export' ) ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'repeatwright' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Send the CSV and stop.
	 *
	 * @param string $filename File name.
	 * @param array  $args Exporter args.
	 */
	private function stream( string $filename, array $args ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		$handle = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- output stream.
		$this->exporter->write( $handle, $args );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}
