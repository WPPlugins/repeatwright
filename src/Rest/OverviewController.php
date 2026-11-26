<?php
/**
 * Overview + recalc REST.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rest;

use Repeatwright\Aggregation\OrderReader;
use Repeatwright\Jobs\RecalcManager;
use Repeatwright\Reports\Cohorts;
use Repeatwright\Reports\Overview;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GET /overview, GET /cohorts, POST /recalc, GET /recalc/status, DELETE /recalc, GET /meta.
 */
class OverviewController extends BaseController {

	/**
	 * Overview.
	 *
	 * @var Overview
	 */
	private $overview;

	/**
	 * Cohorts.
	 *
	 * @var Cohorts
	 */
	private $cohorts;

	/**
	 * Manager.
	 *
	 * @var RecalcManager
	 */
	private $manager;

	/**
	 * Reader.
	 *
	 * @var OrderReader
	 */
	private $reader;

	/**
	 * Constructor.
	 *
	 * @param Overview      $overview Overview.
	 * @param Cohorts       $cohorts Cohorts.
	 * @param RecalcManager $manager Manager.
	 * @param OrderReader   $reader Reader.
	 */
	public function __construct( Overview $overview, Cohorts $cohorts, RecalcManager $manager, OrderReader $reader ) {
		$this->overview = $overview;
		$this->cohorts  = $cohorts;
		$this->manager  = $manager;
		$this->reader   = $reader;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/overview',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'overview' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					// Lenient: an unparseable date falls back to the last 12 months in overview().
					'from' => self::string_arg( 'sanitize_text_field' ),
					'to'   => self::string_arg( 'sanitize_text_field' ),
				),
			)
		);
		$this->route(
			'/cohorts',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'cohorts' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/recalc',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'recalc' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'cancel' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
		$this->route(
			'/recalc/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'status' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/recalc/run-batch',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'run_batch' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/meta',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'meta' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
	}

	/**
	 * Overview.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function overview( \WP_REST_Request $request ): \WP_REST_Response {
		$to   = (string) $request->get_param( 'to' );
		$from = (string) $request->get_param( 'from' );
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to : gmdate( 'Y-m-d' );
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from : gmdate( 'Y-m-d', strtotime( $to . ' -12 months' ) );
		return new \WP_REST_Response( $this->overview->report( $from, $to ) );
	}

	/**
	 * Cohorts.
	 */
	public function cohorts(): \WP_REST_Response {
		return new \WP_REST_Response( $this->cohorts->matrix() );
	}

	/**
	 * Start recalculation.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function recalc() {
		$r = $this->manager->start();
		if ( is_wp_error( $r ) ) {
			$r->add_data( array( 'status' => 409 ) );
			return $r;
		}
		return new \WP_REST_Response( array_merge( array( 'queued' => $r ), $this->manager->status() ), 202 );
	}

	/**
	 * Status.
	 */
	public function status(): \WP_REST_Response {
		return new \WP_REST_Response( $this->manager->status() );
	}

	/**
	 * Run a batch inline (progress UI fallback when the queue is slow).
	 */
	public function run_batch(): \WP_REST_Response {
		$n = $this->manager->run_batch();
		return new \WP_REST_Response( array_merge( array( 'processed_now' => $n ), $this->manager->status() ) );
	}

	/**
	 * Cancel.
	 */
	public function cancel(): \WP_REST_Response {
		return new \WP_REST_Response( array_merge( array( 'cancelled' => $this->manager->cancel() ), $this->manager->status() ) );
	}

	/**
	 * Static metadata for the UI.
	 */
	public function meta(): \WP_REST_Response {
		$statuses = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$statuses[] = array(
				'slug'  => str_replace( 'wc-', '', $key ),
				'label' => $label,
			);
		}
		$roles = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			$roles[] = array(
				'slug'  => $slug,
				'label' => $role['name'],
			);
		}
		$cats = array();
		foreach ( (array) get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 500,
			)
		) as $t ) {
			if ( $t instanceof \WP_Term ) {
				$cats[] = array(
					'id'   => $t->term_id,
					'name' => $t->name,
				);
			}
		}
		return new \WP_REST_Response(
			array(
				'segments'          => Settings::segment_labels(),
				'statuses'          => $statuses,
				'roles'             => $roles,
				'categories'        => $cats,
				'fields'            => \Repeatwright\Segments\Compiler::ui_fields(),
				'merge_tags'        => \Repeatwright\Email\MergeTags::available(),
				'operators'         => \Repeatwright\Segments\Compiler::operator_labels(),
				'emails_per_minute' => (int) ( Settings::get_all()['emails_per_minute'] ?? 50 ),
				'next_nightly'      => wp_next_scheduled( \Repeatwright\Jobs\NightlyJob::HOOK ) ? wp_date( 'Y-m-d H:i', (int) wp_next_scheduled( \Repeatwright\Jobs\NightlyJob::HOOK ) ) : '',
				'queue_ok'          => function_exists( 'as_enqueue_async_action' ),
				'queue_stale'       => \Repeatwright\Jobs\Queue::stale(),
				'currency'          => get_woocommerce_currency(),
				'symbol'            => html_entity_decode( get_woocommerce_currency_symbol() ),
				'orders'            => $this->reader->count(),
				'subscriptions'     => function_exists( 'wcs_get_subscriptions' ),
				'countries'         => WC()->countries->get_countries(),
			)
		);
	}
}
