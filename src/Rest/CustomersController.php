<?php
/**
 * Customers REST.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Rest;

use Repeatwright\Aggregation\OrderReader;
use Repeatwright\Db\CustomerRepository;
use Repeatwright\Db\SegmentRepository;
use Repeatwright\Integrations\SegmentCoupon;
use Repeatwright\Rfm\Segmenter;

defined( 'ABSPATH' ) || exit;

/**
 * GET /customers, GET|PATCH /customers/{id}, POST /customers/bulk. CSV downloads live in Admin\Exports.
 */
class CustomersController extends BaseController {

	/**
	 * Repo.
	 *
	 * @var CustomerRepository
	 */
	private $customers;

	/**
	 * Segments.
	 *
	 * @var SegmentRepository
	 */
	private $segments;

	/**
	 * Coupon.
	 *
	 * @var SegmentCoupon
	 */
	private $coupon;

	/**
	 * Reader.
	 *
	 * @var OrderReader
	 */
	private $reader;

	/**
	 * Constructor.
	 *
	 * @param CustomerRepository $customers Repo.
	 * @param SegmentRepository  $segments Segments.
	 * @param SegmentCoupon      $coupon Coupon.
	 * @param OrderReader        $reader Reader.
	 */
	public function __construct( CustomerRepository $customers, SegmentRepository $segments, SegmentCoupon $coupon, OrderReader $reader ) {
		$this->customers = $customers;
		$this->segments  = $segments;
		$this->coupon    = $coupon;
		$this->reader    = $reader;
	}

	/**
	 * Filter args accepted by the list.
	 */
	public static function filter_args(): array {
		$args = array(
			'segment' => self::string_arg( 'sanitize_key' ),
			'country' => self::string_arg( array( self::class, 'sanitize_country' ), 'country' ),
			'orderby' => self::string_arg( 'sanitize_key', '', array( 'enum' => CustomerRepository::SORTABLE ) ),
			'order'   => self::string_arg( 'sanitize_key', '', array( 'enum' => array( 'ASC', 'DESC', 'asc', 'desc' ) ) ),
		);
		foreach ( array( 'last_from', 'last_to', 'first_from', 'first_to' ) as $k ) {
			$args[ $k ] = self::string_arg( 'sanitize_text_field', 'date' );
		}
		foreach ( array( 'source', 'tag', 'coupon', 'search' ) as $k ) {
			$args[ $k ] = self::string_arg( 'sanitize_text_field' );
		}
		foreach ( array( 'spent_min', 'spent_max', 'orders_min', 'orders_max' ) as $k ) {
			$args[ $k ] = array( 'type' => array( 'number', 'string' ) );
		}
		$args['product_id']  = array( 'type' => 'integer' );
		$args['category_id'] = array( 'type' => 'integer' );
		$args['page']        = array(
			'type'    => 'integer',
			'default' => 1,
			'minimum' => 1,
		);
		$args['per_page']    = array(
			'type'    => 'integer',
			'default' => 25,
			'minimum' => 1,
			'maximum' => 500,
		);
		return $args;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/customers',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => self::filter_args(),
			)
		);
		$this->route(
			'/customers/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array( 'id' => self::id_arg() ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'patch' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'id'           => self::id_arg(),
						'tags'         => array(
							'type'              => 'array',
							'items'             => array( 'type' => 'string' ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => static function ( $value ) {
								return array_map( 'sanitize_text_field', array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) ) );
							},
						),
						'notes'        => self::string_arg( 'sanitize_textarea_field' ),
						'unsubscribed' => array( 'type' => 'boolean' ),
					),
				),
			)
		);
		$this->route(
			'/customers/bulk',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'bulk' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'action' => self::string_arg(
						'sanitize_key',
						'',
						array(
							'required' => true,
							'enum'     => array( 'emails', 'tag', 'coupon' ),
						)
					),
					'ids'    => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
					'filter' => array( 'type' => 'object' ),
					'tag'    => self::string_arg( 'sanitize_text_field' ),
					'coupon' => array( 'type' => 'object' ),
				),
			)
		);
	}

	/**
	 * Query args from a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function args( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( array_keys( self::filter_args() ) as $k ) {
			$v = $request->get_param( $k );
			if ( null !== $v && '' !== $v ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	/**
	 * List.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		$r = $this->customers->query( $this->args( $request ) );
		return $this->paged( array_map( array( $this, 'decorate' ), $r['items'] ), $r['total'], array( 'facets' => $this->customers->facets() ) );
	}

	/**
	 * Detail.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ) {
		$row = $this->customers->find( (int) $request['id'] );
		if ( ! $row ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Customer not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		$row                = $this->decorate( $row );
		$row['explain']     = $row['r_score'] ? Segmenter::explain( (int) $row['r_score'], (int) $row['f_score'], (int) $row['m_score'] ) : '';
		$row['products']    = array_map(
			static function ( $p ) {
				$product = wc_get_product( (int) $p['product_id'] );
				return array(
					'product_id' => (int) $p['product_id'],
					'name'       => $product ? $product->get_name() : '#' . $p['product_id'],
					'qty'        => (int) $p['qty'],
					'last_at'    => $p['last_at'],
				);
			},
			$this->customers->products( (int) $row['id'] )
		);
		$row['months']      = $this->customers->months( (int) $row['id'] );
		$row['segments']    = $this->segments->segments_of( (int) $row['id'] );
		$row['orders_list'] = $this->orders( $row );
		$hpos               = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$row['orders_url']  = admin_url( ( $hpos ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order' ) . '&s=' . rawurlencode( (string) $row['email'] ) );
		$row['user_url']    = $row['user_id'] ? get_edit_user_link( (int) $row['user_id'] ) : '';
		return new \WP_REST_Response( $row );
	}

	/**
	 * The 20 most recent orders for the timeline, newest first: the same orders the customer's
	 * stats are built from (with guest merging on, guest orders placed with their email too),
	 * in any status.
	 *
	 * @param array $row Customer.
	 */
	private function orders( array $row ): array {
		$out = array();
		foreach ( $this->reader->timeline( (int) $row['user_id'], (string) $row['email'], 20 ) as $o ) {
			$out[] = array(
				'id'     => $o->get_id(),
				'number' => $o->get_order_number(),
				'status' => $o->get_status(),
				'total'  => (float) $o->get_total(),
				'date'   => $o->get_date_created() ? $o->get_date_created()->date( 'Y-m-d' ) : '',
				'items'  => count( $o->get_items() ),
				'edit'   => $o->get_edit_order_url(),
			);
		}
		return $out;
	}

	/**
	 * Patch tags/notes/unsubscribed.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function patch( \WP_REST_Request $request ) {
		$row = $this->customers->find( (int) $request['id'] );
		if ( ! $row ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Customer not found.', 'repeatwright' ), array( 'status' => 404 ) );
		}
		$data = array();
		if ( null !== $request->get_param( 'tags' ) ) {
			$tags         = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) $request->get_param( 'tags' ) ) ) ) ) );
			$data['tags'] = implode( ',', str_replace( ',', ' ', $tags ) );
		}
		if ( null !== $request->get_param( 'notes' ) ) {
			$data['notes'] = sanitize_textarea_field( (string) $request->get_param( 'notes' ) );
		}
		if ( null !== $request->get_param( 'unsubscribed' ) ) {
			$data['unsubscribed'] = $request->get_param( 'unsubscribed' ) ? 1 : 0;
		}
		if ( $data ) {
			$this->customers->update( (int) $row['id'], $data );
		}
		return $this->show( $request );
	}

	/**
	 * Allow-list a bulk filter: only the list filters, never ids, paging or raw SQL.
	 *
	 * @param array $raw Filter from the request.
	 * @return array|\WP_Error
	 */
	public static function clean_filter( array $raw ) {
		$allowed = array_diff( array_keys( self::filter_args() ), array( 'page', 'per_page' ) );
		$unknown = array_diff( array_keys( $raw ), $allowed );
		if ( $unknown ) {
			return new \WP_Error( 'repeatwright_bad_filter', sprintf( /* translators: %s: filter key */ __( 'Unknown filter "%s".', 'repeatwright' ), (string) reset( $unknown ) ), array( 'status' => 400 ) );
		}
		$formats = array(
			'last_from'  => 'date',
			'last_to'    => 'date',
			'first_from' => 'date',
			'first_to'   => 'date',
			'country'    => 'country',
		);
		$out     = array();
		foreach ( $allowed as $key ) {
			if ( ! isset( $raw[ $key ] ) || '' === $raw[ $key ] || is_array( $raw[ $key ] ) ) {
				continue;
			}
			$value = is_numeric( $raw[ $key ] ) ? $raw[ $key ] : sanitize_text_field( (string) $raw[ $key ] );
			if ( isset( $formats[ $key ] ) ) {
				if ( ! self::matches_format( (string) $value, $formats[ $key ] ) ) {
					return new \WP_Error( 'repeatwright_bad_filter', sprintf( /* translators: %s: filter key */ __( 'Invalid value for filter "%s".', 'repeatwright' ), $key ), array( 'status' => 400 ) );
				}
				$value = 'country' === $key ? self::sanitize_country( (string) $value ) : $value;
			}
			$out[ $key ] = 'segment' === $key ? sanitize_key( (string) $value ) : $value;
		}
		return $out;
	}

	/**
	 * Bulk actions on ids or a filter: emails (copy), tag, coupon.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bulk( \WP_REST_Request $request ) {
		$ids = array_map( 'intval', (array) $request->get_param( 'ids' ) );
		if ( ! $ids ) {
			$filter = self::clean_filter( (array) $request->get_param( 'filter' ) );
			if ( is_wp_error( $filter ) ) {
				return $filter;
			}
			$filter['per_page'] = 500;
			$filter['page']     = 1;
			do {
				$r = $this->customers->query( $filter );
				foreach ( $r['items'] as $row ) {
					$ids[] = (int) $row['id'];
				}
				++$filter['page'];
				$got = count( $r['items'] );
				$n   = count( $ids );
			} while ( 500 === $got && $n < 50000 );
		}
		if ( ! $ids ) {
			return new \WP_Error( 'repeatwright_empty', __( 'No customers selected.', 'repeatwright' ), array( 'status' => 400 ) );
		}
		switch ( (string) $request->get_param( 'action' ) ) {
			case 'emails':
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
			case 'tag':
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
			case 'coupon':
				$r = $this->coupon->create( $ids, SegmentCoupon::sanitize_args( $request->get_param( 'coupon' ) ) );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				return new \WP_REST_Response( $r, 201 );
		}
		return new \WP_Error( 'repeatwright_bad_action', __( 'Unknown action.', 'repeatwright' ), array( 'status' => 400 ) );
	}

	/**
	 * Add display fields.
	 *
	 * @param array $row Row.
	 */
	private function decorate( array $row ): array {
		$labels               = \Repeatwright\Services\Settings::segment_labels();
		$row['segment_label'] = $labels[ (string) $row['segment'] ] ?? '';
		$row['name']          = trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] );
		$row['top_product']   = $row['top_product_id'] ? get_the_title( (int) $row['top_product_id'] ) : '';
		$term                 = $row['top_category_id'] ? get_term( (int) $row['top_category_id'] ) : null;
		$row['top_category']  = $term instanceof \WP_Term ? $term->name : '';
		unset( $row['notes_html'] );
		return $row;
	}
}
