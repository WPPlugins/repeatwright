<?php
/**
 * WP-CLI commands.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Cli;

use Repeatwright\Db\SegmentRepository;
use Repeatwright\Jobs\RecalcManager;
use Repeatwright\Jobs\WeeklyDigestJob;
use Repeatwright\Plugin;
use Repeatwright\Segments\Membership;
use Repeatwright\Services\CsvExporter;
use Repeatwright\Segments\Compiler;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI: wp repeatwright recalc|segments|export|digest.
 */
class Commands {

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register.
	 */
	public function register(): void {
		\WP_CLI::add_command(
			'repeatwright recalc',
			array( $this, 'recalc' ),
			array(
				'shortdesc' => 'Rebuild customer stats, RFM scores, segments and cohorts from all orders.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'action',
						'optional' => true,
						'options'  => array( 'run', 'status', 'cancel' ),
					),
				),
			)
		);
		\WP_CLI::add_command(
			'repeatwright segments',
			array( $this, 'segments' ),
			array(
				'shortdesc' => 'List segments with live counts, or refresh memberships.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'action',
						'optional' => true,
						'options'  => array( 'list', 'refresh' ),
					),
					array(
						'type'     => 'assoc',
						'name'     => 'format',
						'optional' => true,
					),
				),
			)
		);
		\WP_CLI::add_command(
			'repeatwright export',
			array( $this, 'export' ),
			array(
				'shortdesc' => 'Export customers (optionally one segment) as CSV.',
				'synopsis'  => array(
					array(
						'type'     => 'assoc',
						'name'     => 'segment',
						'optional' => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'file',
						'optional'    => true,
						'description' => 'File name (.csv) to write inside uploads/repeatwright/. Without it the CSV goes to STDOUT.',
					),
				),
			)
		);
		\WP_CLI::add_command(
			'repeatwright digest',
			array( $this, 'digest' ),
			array(
				'shortdesc' => 'Send the weekly summary email now (does not count as the scheduled weekly send).',
				'synopsis'  => array(
					array(
						'type'    => 'positional',
						'name'    => 'action',
						'options' => array( 'send' ),
					),
					array(
						'type'        => 'assoc',
						'name'        => 'to',
						'optional'    => true,
						'description' => 'Send to this address instead of the saved recipients.',
					),
					array(
						'type'        => 'flag',
						'name'        => 'dry-run',
						'optional'    => true,
						'description' => 'Print the plain-text version instead of sending.',
					),
				),
			)
		);
	}

	/**
	 * Weekly summary: send now, or print it with --dry-run.
	 *
	 * @param array $args Args.
	 * @param array $assoc Assoc.
	 */
	public function digest( array $args, array $assoc ): void {
		if ( 'send' !== ( $args[0] ?? 'send' ) ) {
			\WP_CLI::error( 'Unknown action. Use send.' );
		}
		$job = $this->plugin->get( WeeklyDigestJob::class );
		if ( ! empty( $assoc['dry-run'] ) ) {
			$text = $job->preview_text();
			if ( null === $text ) {
				\WP_CLI::error( 'Nothing to summarise yet: run wp repeatwright recalc run first.' );
			}
			foreach ( explode( "\n", rtrim( (string) $text, "\n" ) ) as $line ) {
				\WP_CLI::line( $line );
			}
			return;
		}
		$to = null;
		if ( isset( $assoc['to'] ) ) {
			$to = strtolower( trim( (string) $assoc['to'] ) );
			if ( ! is_email( $to ) ) {
				\WP_CLI::error( 'Pass a valid email address with --to.' );
			}
		}
		$result = $job->send_test( $to );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		if ( $result['sent'] < 1 ) {
			\WP_CLI::error( 'wp_mail() could not send the email.' );
		}
		\WP_CLI::success( sprintf( 'Weekly summary sent to %s.', implode( ', ', $result['recipients'] ) ) );
	}

	/**
	 * Recalc.
	 *
	 * @param array $args Args.
	 */
	public function recalc( array $args ): void {
		$action  = $args[0] ?? 'run';
		$manager = $this->plugin->get( RecalcManager::class );
		if ( 'status' === $action ) {
			$s = $manager->status();
			\WP_CLI::log( sprintf( 'Recalc: %s — %d/%d orders, %d customers%s', $s['status'], $s['processed'], $s['total'], $s['customers'], $s['finished'] ? ', finished ' . gmdate( 'Y-m-d H:i', $s['finished'] ) : '' ) );
			return;
		}
		if ( 'cancel' === $action ) {
			\WP_CLI::success( $manager->cancel() ? 'Cancelled.' : 'Nothing running.' );
			return;
		}
		if ( 'run' !== $action ) {
			\WP_CLI::error( 'Unknown action. Use run, status or cancel.' );
		}
		if ( $manager->is_running() ) {
			\WP_CLI::warning( 'A recalculation is already running; continuing it.' );
		} else {
			$r = $manager->start( false );
			if ( is_wp_error( $r ) ) {
				\WP_CLI::error( $r->get_error_message() );
			}
			\WP_CLI::log( sprintf( 'Aggregating %d orders…', $r ) );
		}
		$progress = \WP_CLI\Utils\make_progress_bar( 'Orders', max( 1, (int) $manager->status()['total'] ) );
		$last     = 0;
		$manager->run_sync(
			static function ( $done ) use ( $progress, &$last ) {
				$progress->tick( max( 0, $done - $last ) );
				$last = $done;
			}
		);
		$progress->finish();
		\WP_CLI::success( sprintf( 'Done: %d customers.', $manager->status()['customers'] ) );
	}

	/**
	 * Segments.
	 *
	 * @param array $args Args.
	 * @param array $assoc Assoc.
	 */
	public function segments( array $args, array $assoc ): void {
		$action     = $args[0] ?? 'list';
		$repo       = $this->plugin->get( SegmentRepository::class );
		$membership = $this->plugin->get( Membership::class );
		if ( 'refresh' === $action ) {
			\WP_CLI::success( sprintf( 'Refreshed %d segments.', $membership->refresh_all() ) );
			return;
		}
		$rows = array();
		foreach ( $repo->all() as $s ) {
			$count  = $membership->count( (array) $s['rules'] );
			$rows[] = array(
				'id'    => $s['id'],
				'name'  => $s['name'],
				'kind'  => $s['kind'],
				'count' => is_wp_error( $count ) ? 'error' : $count,
			);
		}
		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'name', 'kind', 'count' ) );
	}

	/**
	 * Export.
	 *
	 * @param array $args Args.
	 * @param array $assoc Assoc.
	 */
	public function export( array $args, array $assoc ): void {
		$query = array();
		if ( ! empty( $assoc['segment'] ) ) {
			$segment = $this->plugin->get( SegmentRepository::class )->find( (int) $assoc['segment'] );
			if ( ! $segment ) {
				\WP_CLI::error( 'Segment not found.' );
			}
			$ids = $this->plugin->get( Compiler::class )->ids( (array) $segment['rules'] );
			if ( is_wp_error( $ids ) ) {
				\WP_CLI::error( $ids->get_error_message() );
			}
			$query['ids'] = $ids;
		}
		if ( empty( $assoc['file'] ) ) {
			$handle = fopen( 'php://stdout', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- output stream.
			if ( ! $handle ) {
				\WP_CLI::error( 'Cannot open STDOUT.' );
			}
			$this->plugin->get( CsvExporter::class )->write( $handle, $query );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return;
		}
		// Only the file name is honoured: exports always land in uploads/repeatwright/, never in an arbitrary path.
		$name = sanitize_file_name( basename( (string) $assoc['file'] ) );
		if ( '' === $name || ! preg_match( '/\.csv$/i', $name ) ) {
			\WP_CLI::error( 'Pass a .csv file name; the file is written to the uploads directory.' );
		}
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			\WP_CLI::error( 'The uploads directory is not available: ' . $uploads['error'] );
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'repeatwright';
		if ( ! wp_mkdir_p( $dir ) ) {
			\WP_CLI::error( 'Could not create ' . $dir );
		}
		$handle = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream.
		if ( ! $handle ) {
			\WP_CLI::error( 'Cannot open a temporary stream.' );
		}
		$n = $this->plugin->get( CsvExporter::class )->write( $handle, $query );
		rewind( $handle );
		$csv = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			\WP_CLI::error( 'WordPress cannot write files on this host.' );
		}
		// The folder holds customer personal data: block directory listing and direct access where the server honours it,
		// and give every file an unguessable name so it cannot be fetched by guessing either way.
		if ( ! $wp_filesystem->exists( $dir . '/index.php' ) ) {
			$wp_filesystem->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
		}
		if ( ! $wp_filesystem->exists( $dir . '/.htaccess' ) ) {
			$wp_filesystem->put_contents( $dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n", FS_CHMOD_FILE );
		}
		$name = preg_replace( '/\.csv$/i', '', $name ) . '-' . strtolower( wp_generate_password( 16, false ) ) . '.csv';
		$path = $dir . '/' . $name;
		if ( ! $wp_filesystem->put_contents( $path, $csv, FS_CHMOD_FILE ) ) {
			\WP_CLI::error( 'Could not write ' . $path );
		}
		\WP_CLI::success( sprintf( 'Exported %d customers to %s.', $n, $path ) );
	}
}
