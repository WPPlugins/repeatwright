<?php
/**
 * Segments REST.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rest;

use Repeatwright\Db\CustomerRepository;
use Repeatwright\Db\SegmentRepository;
use Repeatwright\Integrations\SegmentCoupon;
use Repeatwright\Segments\Compiler;
use Repeatwright\Segments\Membership;

defined( 'ABSPATH' ) || exit;

/**
 * GET|POST /segments, GET|PATCH|DELETE /segments/{id}, POST /segments/preview, POST /segments/{id}/(coupon|emails|tag|refresh). CSV downloads live in Admin\Exports.
 */
class SegmentsController extends BaseController {

	/**
	 * Segments.
	 *
	 * @var SegmentRepository
	 */
	private $segments;

	/**
	 * Membership.
	 *
	 * @var Membership
	 */
	private $membership;

	/**
	 * Compiler.
	 *
	 * @var Compiler
	 */
	private $compiler;

	/**
	 * Customers.
	 *
	 * @var CustomerRepository
	 */
	private $customers;

	/**
	 * Coupon.
	 *
	 * @var SegmentCoupon
	 */
	private $coupon;

	/**
	 * Constructor.
	 *
	 * @param SegmentRepository  $segments Segments.
	 * @param Membership         $membership Membership.
	 * @param Compiler           $compiler Compiler.
	 * @param CustomerRepository $customers Customers.
	 * @param SegmentCoupon      $coupon Coupon.
	 */
	public function __construct( SegmentRepository $segments, Membership $membership, Compiler $compiler, CustomerRepository $customers, SegmentCoupon $coupon ) {
		$this->segments   = $segments;
		$this->membership = $membership;
		$this->compiler   = $compiler;
		$this->customers  = $customers;
		$this->coupon     = $coupon;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$rules = array( 'type' => 'object' );
		$this->route(
			'/segments',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'name'  => self::string_arg( 'sanitize_text_field', '', array( 'required' => true ) ),
						'rules' => $rules,
					),
				),
			)
		);
		$this->route(
			'/segments/preview',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array( 'rules' => $rules ),
			)
		);
		$this->route(
			'/segments/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array( 'id' => self::id_arg() ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'id'    => self::id_arg(),
						'name'  => self::string_arg( 'sanitize_text_field' ),
						'rules' => $rules,
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array( 'id' => self::id_arg() ),
				),
			)
		);
		$this->route(
			'/segments/(?P<id>\d+)/coupon',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'action_coupon' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id'     => self::id_arg(),
					'coupon' => array(
						'type'        => 'object',
						'description' => __( 'Coupon settings: code, type (percent|fixed_cart), amount, expires (Y-m-d), free_shipping, usage_limit_per_user.', 'repeatwright' ),
					),
				),
			)
		);
		foreach ( array( 'emails', 'tag', 'refresh' ) as $action ) {
			$this->route(
				'/segments/(?P<id>\d+)/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'action_' . $action ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => 'tag' === $action ? array(
						'id'  => self::id_arg(),
						'tag' => self::string_arg( 'sanitize_text_field' ),
					) : array( 'id' => self::id_arg() ),
				)
			);
		}
	}

	/**
	 * List with live counts.
	 */
	public function index(): \WP_REST_Response {
		$out = array();
		foreach ( $this->segments->all() as $s ) {
			$count      = $this->membership->count( (array) $s['rules'] );
			$s['count'] = is_wp_error( $count ) ? null : (int) $count;
			$out[]      = $s;
		}
		return new \WP_REST_Response( $out );
	}

	/**
	 * Create.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
		if ( '' === trim( $name ) ) {
			return new \WP_Error( 'repeatwright_invalid', __( 'Give the segment a name.', 'repeatwright' ), array( 'status' => 400 ) );
		}
		$rules = $this->clean_rules( (array) $request->get_param( 'rules' ) );
		$sql   = $this->compiler->compile( $rules );
		if ( is_wp_error( $sql ) ) {
			$sql->add_data( array( 'status' => 400 ) );
			return $sql;
		}
		$id = $this->segments->create( $name, $rules );
		$this->membership->refresh( $id );
		return new \WP_REST_Response( $this->segments->find( $id ), 201 );
	}

	/**
	 * Preview count + sample.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( \WP_REST_Request $request ) {
		$rules = $this->clean_rules( (array) $request->get_param( 'rules' ) );
		$sql   = $this->compiler->compile( $rules );
		if ( is_wp_error( $sql ) ) {
			$sql->add_data( array( 'status' => 400 ) );
			return $sql;
		}
		if ( '' === $sql ) {
			return new \WP_REST_Response(
				array(
					'count'  => 0,
					'sample' => array(),
				)
			);
		}
		$count = $this->compiler->count( $rules );
		$ids   = $this->compiler->sample_ids( $rules, 20 );
		$ids   = is_wp_error( $ids ) ? array() : $ids;
		$rows  = array();
		foreach ( $this->customers->find_many( $ids ) as $row ) {
			$rows[ (int) $row['id'] ] = $row;
		}
		$sample = array();
		foreach ( $ids as $id ) {
			if ( isset( $rows[ $id ] ) ) {
				$sample[] = $rows[ $id ];
			}
		}
		return new \WP_REST_Response(
			array(
				'count'  => is_wp_error( $count ) ? 0 : (int) $count,
				'sample' => $sample,
			)
		);
	}

	/**
	 * Show.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ) {
		$s = $this->segments->find( (int) $request['id'] );
		if ( ! $s ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Segment not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		$count      = $this->membership->count( (array) $s['rules'] );
		$s['count'] = is_wp_error( $count ) ? null : (int) $count;
		return new \WP_REST_Response( $s );
	}

	/**
	 * Update.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		$s = $this->segments->find( (int) $request['id'] );
		if ( ! $s ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Segment not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		if ( 'rfm' === $s['kind'] ) {
			return new \WP_Error( 'repeatwright_rfm_locked', __( 'RFM segments are computed automatically; change thresholds under Settings instead.', 'repeatwright' ), array( 'status' => 400 ) );
		}
		$data = array();
		if ( null !== $request->get_param( 'name' ) ) {
			$data['name'] = sanitize_text_field( (string) $request->get_param( 'name' ) );
		}
		if ( null !== $request->get_param( 'rules' ) ) {
			$rules = $this->clean_rules( (array) $request->get_param( 'rules' ) );
			$sql   = $this->compiler->compile( $rules );
			if ( is_wp_error( $sql ) ) {
				$sql->add_data( array( 'status' => 400 ) );
				return $sql;
			}
			$data['rules'] = $rules;
		}
		if ( $data ) {
			$this->segments->update( (int) $s['id'], $data );
			$this->membership->refresh( (int) $s['id'] );
		}
		return $this->show( $request );
	}

	/**
	 * Delete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ) {
		$s = $this->segments->find( (int) $request['id'] );
		if ( ! $s ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Segment not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		if ( 'rfm' === $s['kind'] ) {
			return new \WP_Error( 'repeatwright_rfm_locked', __( 'RFM segments cannot be deleted.', 'repeatwright' ), array( 'status' => 400 ) );
		}
		return new \WP_REST_Response( array( 'deleted' => $this->segments->delete( (int) $s['id'] ) ) );
	}

	/**
	 * Member ids for a segment.
	 *
	 * @param int $id Segment.
	 * @return int[]|\WP_Error
	 */
	private function ids( int $id ) {
		$s = $this->segments->find( $id );
		if ( ! $s ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Segment not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		$ids = $this->membership->evaluate( $s );
		if ( is_wp_error( $ids ) ) {
			$ids->add_data( array( 'status' => 400 ) );
		}
		return $ids;
	}

	/**
	 * Coupon action.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_coupon( \WP_REST_Request $request ) {
		$ids = $this->ids( (int) $request['id'] );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		// The admin form posts {coupon: {...}}; a flat body with the same keys is accepted too.
		$raw    = null !== $request->get_param( 'coupon' ) ? $request->get_param( 'coupon' ) : $request->get_json_params();
		$coupon = SegmentCoupon::sanitize_args( $raw );
		$r      = $this->coupon->create( $ids, $coupon );
		return is_wp_error( $r ) ? $r : new \WP_REST_Response( $r, 201 );
	}

	/**
	 * Emails action (copy list).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_emails( \WP_REST_Request $request ) {
		$ids = $this->ids( (int) $request['id'] );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$emails = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			foreach ( $this->customers->find_many( $chunk ) as $row ) {
				if ( false === strpos( (string) $row['email'], '@anonymised.invalid' ) ) {
					$emails[] = $row['email'];
				}
			}
		}
		return new \WP_REST_Response(
			array(
				'count'  => count( $emails ),
				'emails' => $emails,
			)
		);
	}

	/**
	 * Tag action.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_tag( \WP_REST_Request $request ) {
		$ids = $this->ids( (int) $request['id'] );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$tag = sanitize_text_field( (string) $request->get_param( 'tag' ) );
		if ( '' === $tag ) {
			return new \WP_Error( 'repeatwright_empty', __( 'Tag is required.', 'repeatwright' ), array( 'status' => 400 ) );
		}
		return new \WP_REST_Response(
			array(
				'tagged' => $this->customers->add_tag( $ids, $tag ),
				'tag'    => $tag,
			)
		);
	}

	/**
	 * Refresh membership.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_refresh( \WP_REST_Request $request ) {
		$r = $this->membership->refresh( (int) $request['id'] );
		if ( is_wp_error( $r ) ) {
			$r->add_data( array( 'status' => 404 ) );
			return $r;
		}
		return new \WP_REST_Response(
			array(
				'count'   => $r['count'],
				'entered' => count( $r['entered'] ),
				'left'    => count( $r['left'] ),
			)
		);
	}

	/**
	 * Normalise a rule tree from JSON input.
	 *
	 * @param array $group Group.
	 */
	private function clean_rules( array $group ): array {
		$out = array(
			'op'    => 'or' === strtolower( (string) ( $group['op'] ?? 'and' ) ) ? 'or' : 'and',
			'rules' => array(),
		);
		foreach ( (array) ( $group['rules'] ?? array() ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			if ( isset( $rule['rules'] ) ) {
				$out['rules'][] = $this->clean_rules( $rule );
				continue;
			}
			$value = $rule['value'] ?? null;
			if ( is_array( $value ) ) {
				$value = array_values( array_map( 'sanitize_text_field', array_map( 'strval', $value ) ) );
			} elseif ( null !== $value ) {
				$value = is_bool( $value ) ? $value : sanitize_text_field( (string) $value );
			}
			$out['rules'][] = array(
				'field'    => sanitize_key( (string) ( $rule['field'] ?? '' ) ),
				'operator' => sanitize_key( (string) ( $rule['operator'] ?? 'eq' ) ),
				'value'    => $value,
			);
		}
		return $out;
	}
}
