<?php
/**
 * Segment membership.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Segments;

use Repeatwright\Db\SegmentRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates rules, syncs member rows and fires entered/left actions.
 */
class Membership {

	/**
	 * Segments.
	 *
	 * @var SegmentRepository
	 */
	private $segments;

	/**
	 * Compiler.
	 *
	 * @var Compiler
	 */
	private $compiler;

	/**
	 * Constructor.
	 *
	 * @param SegmentRepository $segments Segments.
	 * @param Compiler          $compiler Compiler.
	 */
	public function __construct( SegmentRepository $segments, Compiler $compiler ) {
		$this->segments = $segments;
		$this->compiler = $compiler;
	}

	/**
	 * Ids matching a segment's rules right now.
	 *
	 * @param array $segment Segment row.
	 * @return int[]|\WP_Error
	 */
	public function evaluate( array $segment ) {
		return $this->compiler->ids( (array) $segment['rules'] );
	}

	/**
	 * Live count for a rule group.
	 *
	 * @param array $rules Rules.
	 * @return int|\WP_Error
	 */
	public function count( array $rules ) {
		return $this->compiler->count( $rules );
	}

	/**
	 * Refresh one segment.
	 *
	 * @param int $segment_id Segment.
	 * @return array{entered:int[], left:int[], count:int}|\WP_Error
	 */
	public function refresh( int $segment_id ) {
		$segment = $this->segments->find( $segment_id );
		if ( ! $segment ) {
			return new \WP_Error( 'repeatwright_not_found', __( 'Segment not found.', 'repeatwright' ) );
		}
		$ids = $this->evaluate( $segment );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$diff = $this->segments->sync_members( $segment_id, $ids );
		foreach ( $diff['entered'] as $cid ) {
			do_action( 'repeatwright_segment_entered', $segment_id, $cid, $segment );
		}
		foreach ( $diff['left'] as $cid ) {
			do_action( 'repeatwright_segment_left', $segment_id, $cid, $segment );
		}
		return $diff + array( 'count' => count( $ids ) );
	}

	/**
	 * Refresh all segments.
	 *
	 * @return int Segments refreshed.
	 */
	public function refresh_all(): int {
		$n = 0;
		foreach ( $this->segments->all() as $s ) {
			if ( ! is_wp_error( $this->refresh( (int) $s['id'] ) ) ) {
				++$n;
			}
		}
		return $n;
	}
}
