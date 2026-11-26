<?php
/**
 * Segment column in the Users list.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Integrations;

use Repeatwright\Admin\Menu;
use Repeatwright\Db\CustomerRepository;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Segment" column to wp-admin/users.php.
 */
class UsersListColumn {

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
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'manage_users_columns', array( $this, 'columns' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'column' ), 10, 3 );
	}

	/**
	 * Add column.
	 *
	 * @param array $columns Columns.
	 */
	public function columns( array $columns ): array {
		if ( current_user_can( Settings::capability( 'users_column' ) ) ) {
			$columns['repeatwright_segment'] = __( 'Segment', 'repeatwright' );
		}
		return $columns;
	}

	/**
	 * Render.
	 *
	 * @param string $output Output.
	 * @param string $column Column.
	 * @param int    $user_id User.
	 */
	public function column( $output, $column, $user_id ) {
		if ( 'repeatwright_segment' !== $column ) {
			return $output;
		}
		$row = $this->customers->find_by_user( (int) $user_id );
		if ( ! $row || empty( $row['segment'] ) ) {
			return '<span class="repeatwright-muted">—</span>';
		}
		$labels = Settings::segment_labels();
		$url    = admin_url( 'admin.php?page=' . Menu::SLUG . '&tab=customers&customer=' . (int) $row['id'] );
		return '<a class="repeatwright-badge repeatwright-badge--' . esc_attr( (string) $row['segment'] ) . '" href="' . esc_url( $url ) . '">' . esc_html( $labels[ $row['segment'] ] ?? (string) $row['segment'] ) . '</a>';
	}
}
