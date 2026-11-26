<?php
/**
 * Segments and memberships.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Db;

use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Saved segments (RFM auto segments + custom rule segments) and their members.
 */
class SegmentRepository {

	/**
	 * All segments.
	 *
	 * @return array[]
	 */
	public function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.*, (SELECT COALESCE(SUM(c.total_spent), 0) FROM %i m INNER JOIN %i c ON c.id = m.customer_id WHERE m.segment_id = s.id) AS revenue FROM %i s ORDER BY s.kind ASC, s.id ASC', Schema::table( 'members' ), Schema::table( 'customers' ), Schema::table( 'segments' ) ), ARRAY_A );
		return array_map( array( $this, 'cast' ), (array) $rows );
	}

	/**
	 * One segment.
	 *
	 * @param int $id Id.
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT s.*, (SELECT COALESCE(SUM(c.total_spent), 0) FROM %i m INNER JOIN %i c ON c.id = m.customer_id WHERE m.segment_id = s.id) AS revenue FROM %i s WHERE s.id = %d', Schema::table( 'members' ), Schema::table( 'customers' ), Schema::table( 'segments' ), $id ), ARRAY_A );
		return $row ? $this->cast( $row ) : null;
	}

	/**
	 * RFM segment row by key.
	 *
	 * @param string $key Key.
	 */
	public function find_rfm( string $key ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE kind = 'rfm' AND rules LIKE %s", Schema::table( 'segments' ), '%"value":"' . $wpdb->esc_like( $key ) . '"%' ), ARRAY_A );
		return $row ? $this->cast( $row ) : null;
	}

	/**
	 * Create.
	 *
	 * @param string $name Name.
	 * @param array  $rules Rules.
	 * @param string $kind Kind.
	 */
	public function create( string $name, array $rules, string $kind = 'custom' ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			Schema::table( 'segments' ),
			array(
				'name'       => $name,
				'kind'       => 'rfm' === $kind ? 'rfm' : 'custom',
				'rules'      => wp_json_encode( $rules ),
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update.
	 *
	 * @param int   $id Id.
	 * @param array $data name, rules, last_count.
	 */
	public function update( int $id, array $data ): void {
		global $wpdb;
		if ( isset( $data['rules'] ) && is_array( $data['rules'] ) ) {
			$data['rules'] = wp_json_encode( $data['rules'] );
		}
		$data['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( Schema::table( 'segments' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Delete.
	 *
	 * @param int $id Id.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		$wpdb->delete( Schema::table( 'members' ), array( 'segment_id' => $id ), array( '%d' ) );
		return (bool) $wpdb->delete( Schema::table( 'segments' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Seed the 11 RFM segments when missing.
	 */
	public function seed_rfm(): void {
		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE kind = 'rfm'", Schema::table( 'segments' ) ) );
		if ( $count >= count( Settings::SEGMENTS ) ) {
			return;
		}
		foreach ( Settings::segment_labels() as $key => $label ) {
			if ( ! $this->find_rfm( $key ) ) {
				$this->create(
					$label,
					array(
						'op'    => 'and',
						'rules' => array(
							array(
								'field'    => 'segment',
								'operator' => 'eq',
								'value'    => $key,
							),
						),
					),
					'rfm'
				);
			}
		}
	}

	/**
	 * Member ids.
	 *
	 * @param int $segment_id Segment.
	 * @return int[]
	 */
	public function member_ids( int $segment_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT customer_id FROM %i WHERE segment_id = %d', Schema::table( 'members' ), $segment_id ) ) );
	}

	/**
	 * Replace members; returns entered/left ids.
	 *
	 * @param int   $segment_id Segment.
	 * @param int[] $ids New member ids.
	 * @return array{entered:int[], left:int[]}
	 */
	public function sync_members( int $segment_id, array $ids ): array {
		global $wpdb;
		$ids     = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$current = $this->member_ids( $segment_id );
		$entered = array_values( array_diff( $ids, $current ) );
		$left    = array_values( array_diff( $current, $ids ) );
		$now     = current_time( 'mysql', true );
		foreach ( array_chunk( $left, 500 ) as $chunk ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE segment_id = %d AND customer_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( 'members' ), $segment_id ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		}
		foreach ( array_chunk( $entered, 500 ) as $chunk ) {
			$args = array( Schema::table( 'members' ) );
			foreach ( $chunk as $cid ) {
				array_push( $args, $segment_id, $cid, $now );
			}
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (segment_id, customer_id, entered_at) VALUES ' . implode( ',', array_fill( 0, count( $chunk ), '(%d,%d,%s)' ) ), $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
		}
		$this->update( $segment_id, array( 'last_count' => count( $ids ) ) );
		return array(
			'entered' => $entered,
			'left'    => $left,
		);
	}

	/**
	 * Segments a customer belongs to.
	 *
	 * @param int $customer_id Customer.
	 * @return int[]
	 */
	public function segments_of( int $customer_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT segment_id FROM %i WHERE customer_id = %d', Schema::table( 'members' ), $customer_id ) ) );
	}

	/**
	 * A customer's memberships with the segment name and the date entered (personal data export).
	 *
	 * @param int $customer_id Customer.
	 * @return array<int, array{segment_id:int, name:string, kind:string, entered_at:string}>
	 */
	public function memberships_of( int $customer_id ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT m.segment_id, m.entered_at, s.name, s.kind FROM %i m INNER JOIN %i s ON s.id = m.segment_id WHERE m.customer_id = %d ORDER BY m.entered_at ASC, m.segment_id ASC', Schema::table( 'members' ), Schema::table( 'segments' ), $customer_id ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'segment_id' => (int) $r['segment_id'],
				'name'       => (string) $r['name'],
				'kind'       => (string) $r['kind'],
				'entered_at' => (string) $r['entered_at'],
			);
		}
		return $out;
	}

	/**
	 * Cast.
	 *
	 * @param array $row Row.
	 */
	private function cast( array $row ): array {
		$row['revenue']    = round( (float) ( $row['revenue'] ?? 0 ), 2 );
		$row['id']         = (int) $row['id'];
		$row['last_count'] = null === $row['last_count'] ? null : (int) $row['last_count'];
		$rules             = json_decode( (string) $row['rules'], true );
		$row['rules']      = is_array( $rules ) ? $rules : array(
			'op'    => 'and',
			'rules' => array(),
		);
		$row['rfm_key']    = 'rfm' === $row['kind'] ? (string) ( $row['rules']['rules'][0]['value'] ?? '' ) : '';
		return $row;
	}
}
