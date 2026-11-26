<?php
/**
 * CSV export.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Services;

use Repeatwright\Db\CustomerRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Streams customer rows as CSV.
 */
class CsvExporter {

	const COLUMNS = array( 'id', 'email', 'first_name', 'last_name', 'country', 'segment', 'orders', 'total_spent', 'aov', 'first_order_at', 'last_order_at', 'days_since_last', 'avg_days_between', 'refunds', 'r_score', 'f_score', 'm_score', 'source', 'marketing_optin', 'unsubscribed', 'tags' );

	/**
	 * Repo.
	 *
	 * @var CustomerRepository
	 */
	private $customers;

	/**
	 * Constructor.
	 *
	 * @param CustomerRepository $customers Repo.
	 */
	public function __construct( CustomerRepository $customers ) {
		$this->customers = $customers;
	}

	/**
	 * Write CSV to a stream for a query.
	 *
	 * @param resource $handle Stream.
	 * @param array    $args Query args (see CustomerRepository::query); an `ids` list exports exactly those customers in chunks.
	 * @return int Rows.
	 */
	public function write( $handle, array $args ): int {
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fputcsv( $handle, array_merge( array( '# ' . __( 'Contains personal data. Handle according to your privacy policy.', 'repeatwright' ) ), array() ), ',', '"', '\\' );
		fputcsv( $handle, self::COLUMNS, ',', '"', '\\' );
		$rows = 0;
		if ( isset( $args['ids'] ) ) {
			$ids = array_values( array_map( 'intval', (array) $args['ids'] ) );
			unset( $args['ids'], $args['page'] );
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$r     = $this->customers->query(
					array_merge(
						$args,
						array(
							'ids'      => $chunk,
							'per_page' => 500,
						)
					)
				);
				$rows += $this->lines( $handle, $r['items'] );
			}
			return $rows;
		}
		$args['per_page'] = 500;
		$args['page']     = 1;
		do {
			$r     = $this->customers->query( $args );
			$rows += $this->lines( $handle, $r['items'] );
			++$args['page'];
			$got = count( $r['items'] );
		} while ( 500 === $got );
		return $rows;
	}

	/**
	 * Write rows.
	 *
	 * @param resource $handle Stream.
	 * @param array[]  $items Rows.
	 * @return int Rows written.
	 */
	private function lines( $handle, array $items ): int {
		foreach ( $items as $row ) {
			$line = array();
			foreach ( self::COLUMNS as $col ) {
				$v      = $row[ $col ] ?? '';
				$line[] = is_array( $v ) ? implode( '|', $v ) : (string) $v;
			}
			fputcsv( $handle, $line, ',', '"', '\\' );
		}
		return count( $items );
	}
}
