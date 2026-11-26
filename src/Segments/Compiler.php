<?php
/**
 * Rule group to SQL compiler.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Segments;

use Repeatwright\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Compiles a validated rule tree into a parameterised WHERE clause over repeatwright_customers (alias c).
 */
class Compiler {

	/**
	 * Field labels for the UI.
	 *
	 * @return array<string,string>
	 */
	public static function field_labels(): array {
		return array(
			'orders'           => __( 'Orders', 'repeatwright' ),
			'refunds'          => __( 'Refunds', 'repeatwright' ),
			'total_spent'      => __( 'Lifetime spend', 'repeatwright' ),
			'aov'              => __( 'Average order value', 'repeatwright' ),
			'days_since_last'  => __( 'Days since last order', 'repeatwright' ),
			'avg_days_between' => __( 'Average days between orders', 'repeatwright' ),
			'first_order_at'   => __( 'First order date', 'repeatwright' ),
			'last_order_at'    => __( 'Last order date', 'repeatwright' ),
			'country'          => __( 'Country', 'repeatwright' ),
			'segment'          => __( 'RFM segment', 'repeatwright' ),
			'source'           => __( 'Acquisition source', 'repeatwright' ),
			'r_score'          => __( 'Recency score', 'repeatwright' ),
			'f_score'          => __( 'Frequency score', 'repeatwright' ),
			'm_score'          => __( 'Monetary score', 'repeatwright' ),
			'tags'             => __( 'Tags', 'repeatwright' ),
			'marketing_optin'  => __( 'Marketing opt-in', 'repeatwright' ),
			'unsubscribed'     => __( 'Unsubscribed', 'repeatwright' ),
			'email'            => __( 'Email', 'repeatwright' ),
			'product'          => __( 'Bought product', 'repeatwright' ),
			'category'         => __( 'Bought in category', 'repeatwright' ),
			'coupon'           => __( 'Used coupon', 'repeatwright' ),
			'has_subscription' => __( 'Has active subscription', 'repeatwright' ),
		);
	}

	/**
	 * Field definitions for the UI: label, type, operators.
	 *
	 * @return array<string,array{label:string,type:string,operators:string[]}>
	 */
	public static function ui_fields(): array {
		$labels = self::field_labels();
		$out    = array();
		foreach ( self::fields() as $key => $type ) {
			$out[ $key ] = array(
				'label'     => $labels[ $key ] ?? ucwords( str_replace( '_', ' ', (string) $key ) ),
				'type'      => (string) $type,
				'operators' => self::operators( (string) $type ),
			);
		}
		return $out;
	}

	/**
	 * Allowed fields with their type.
	 *
	 * @return array<string,string>
	 */
	public static function fields(): array {
		$fields = array(
			'orders'           => 'int',
			'refunds'          => 'int',
			'total_spent'      => 'float',
			'aov'              => 'float',
			'days_since_last'  => 'int',
			'avg_days_between' => 'float',
			'first_order_at'   => 'date',
			'last_order_at'    => 'date',
			'country'          => 'string',
			'segment'          => 'segment',
			'source'           => 'string',
			'r_score'          => 'int',
			'f_score'          => 'int',
			'm_score'          => 'int',
			'tags'             => 'tags',
			'marketing_optin'  => 'bool',
			'unsubscribed'     => 'bool',
			'email'            => 'string',
			'product'          => 'product',
			'category'         => 'category',
			'coupon'           => 'coupon',
			'has_subscription' => 'subscription',
		);
		return (array) apply_filters( 'repeatwright_segment_fields', $fields );
	}

	/**
	 * Operator labels for the UI.
	 *
	 * @return array<string,string>
	 */
	public static function operator_labels(): array {
		return array(
			'eq'           => __( 'is', 'repeatwright' ),
			'neq'          => __( 'is not', 'repeatwright' ),
			'gt'           => __( 'greater than', 'repeatwright' ),
			'gte'          => __( 'at least', 'repeatwright' ),
			'lt'           => __( 'less than', 'repeatwright' ),
			'lte'          => __( 'at most', 'repeatwright' ),
			'between'      => __( 'between', 'repeatwright' ),
			'in'           => __( 'is any of', 'repeatwright' ),
			'nin'          => __( 'is none of', 'repeatwright' ),
			'contains'     => __( 'contains', 'repeatwright' ),
			'not_contains' => __( 'does not contain', 'repeatwright' ),
			'is_null'      => __( 'is empty', 'repeatwright' ),
			'not_null'     => __( 'is set', 'repeatwright' ),
		);
	}

	/**
	 * Operators per type.
	 *
	 * @param string $type Type.
	 * @return string[]
	 */
	public static function operators( string $type ): array {
		switch ( $type ) {
			case 'int':
			case 'float':
			case 'date':
				return array( 'eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'is_null', 'not_null' );
			case 'string':
				return array( 'eq', 'neq', 'in', 'nin', 'contains', 'is_null', 'not_null' );
			case 'segment':
				return array( 'eq', 'neq', 'in', 'nin', 'is_null', 'not_null' );
			case 'tags':
				return array( 'contains', 'not_contains' );
			case 'bool':
				return array( 'eq' );
			case 'product':
			case 'category':
			case 'coupon':
				return array( 'in', 'nin' );
			case 'subscription':
				return array( 'eq' );
		}
		return array();
	}

	/**
	 * Compile a rule group into a prepared WHERE clause over repeatwright_customers (alias c).
	 * Returns '' when the group has no rules.
	 *
	 * @param array $group {op: and|or, rules: [rule|group]}.
	 * @return string|\WP_Error
	 */
	public function compile( array $group ) {
		$out = $this->run( $group, 'clause' );
		return is_wp_error( $out ) ? $out : (string) $out;
	}

	/**
	 * Ids of customers with orders matching a rule group.
	 *
	 * @param array $group Rules.
	 * @return int[]|\WP_Error
	 */
	public function ids( array $group ) {
		$out = $this->run( $group, 'ids' );
		return is_wp_error( $out ) ? $out : (array) $out;
	}

	/**
	 * Number of customers with orders matching a rule group.
	 *
	 * @param array $group Rules.
	 * @return int|\WP_Error
	 */
	public function count( array $group ) {
		$out = $this->run( $group, 'count' );
		return is_wp_error( $out ) ? $out : (int) $out;
	}

	/**
	 * Ids of the top spenders matching a rule group.
	 *
	 * @param array $group Rules.
	 * @param int   $limit Limit.
	 * @return int[]|\WP_Error
	 */
	public function sample_ids( array $group, int $limit = 20 ) {
		$out = $this->run( $group, 'sample', $limit );
		return is_wp_error( $out ) ? $out : (array) $out;
	}

	/**
	 * Validate a group and flatten it into a linear program of open/close markers and
	 * normalised leaves, so the SQL can be built without recursion.
	 *
	 * @param array $group Group.
	 * @return array|\WP_Error
	 */
	private function flatten( array $group ) {
		$group = (array) apply_filters( 'repeatwright_segment_rules', $group );
		$out   = array( array( 'open', 'or' === strtolower( (string) ( $group['op'] ?? 'and' ) ) ? 'or' : 'and' ) );
		foreach ( (array) ( $group['rules'] ?? array() ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			if ( isset( $rule['rules'] ) ) {
				$sub = $this->flatten( $rule );
				if ( is_wp_error( $sub ) ) {
					return $sub;
				}
				$out = array_merge( $out, $sub );
				continue;
			}
			$leaf = $this->leaf( $rule );
			if ( is_wp_error( $leaf ) ) {
				return $leaf;
			}
			$out[] = $leaf;
		}
		$out[] = array( 'close' );
		return $out;
	}

	/**
	 * Validate one rule against the allow-list and normalise its value.
	 *
	 * @param array $rule field, operator, value.
	 * @return array{0:string,1:string,2:string,3:string,4:mixed}|\WP_Error
	 */
	private function leaf( array $rule ) {
		$field    = (string) ( $rule['field'] ?? '' );
		$operator = (string) ( $rule['operator'] ?? 'eq' );
		$value    = $rule['value'] ?? null;
		$fields   = self::fields();
		if ( ! isset( $fields[ $field ] ) ) {
			return new \WP_Error( 'repeatwright_bad_field', sprintf( /* translators: %s: field name. */ __( 'Unknown segment field "%s".', 'repeatwright' ), $field ) );
		}
		$type = (string) $fields[ $field ];
		if ( ! in_array( $operator, self::operators( $type ), true ) ) {
			return new \WP_Error( 'repeatwright_bad_operator', sprintf( /* translators: 1: operator, 2: field. */ __( 'Operator "%1$s" cannot be used with "%2$s".', 'repeatwright' ), $operator, $field ) );
		}
		switch ( $type ) {
			case 'int':
			case 'float':
			case 'date':
				if ( 'between' === $operator ) {
					$v     = (array) $value;
					$value = array( self::scalar( $type, $v[0] ?? 0 ), self::scalar( $type, $v[1] ?? 0 ) );
				} elseif ( in_array( $operator, array( 'is_null', 'not_null' ), true ) ) {
					$value = null;
				} else {
					$value = self::scalar( $type, is_array( $value ) ? reset( $value ) : $value );
				}
				break;
			case 'string':
				$value = in_array( $operator, array( 'in', 'nin' ), true ) ? array_values( array_map( 'strval', (array) $value ) ) : (string) ( is_array( $value ) ? reset( $value ) : $value );
				break;
			case 'segment':
				// RFM segment keys (Settings::segment_labels(), or a key added through repeatwright_segment_key).
				$value = in_array( $operator, array( 'in', 'nin' ), true ) ? array_values( array_map( 'sanitize_key', array_map( 'strval', (array) $value ) ) ) : sanitize_key( (string) ( is_array( $value ) ? reset( $value ) : $value ) );
				break;
			case 'tags':
				$value = (string) $value;
				break;
			case 'bool':
				$value = (bool) $value;
				break;
			case 'product':
			case 'category':
				$value = array_values( array_map( 'intval', (array) $value ) );
				break;
			case 'coupon':
				$value = array_values( array_map( 'strtolower', array_map( 'strval', (array) $value ) ) );
				break;
			case 'subscription':
				$value = array(
					'want' => (bool) $value,
					'ids'  => function_exists( 'wcs_get_users_subscriptions' ) ? $this->subscriber_user_ids() : array(),
				);
				break;
			default:
				return new \WP_Error( 'repeatwright_bad_field', __( 'Unsupported field.', 'repeatwright' ) );
		}
		return array( 'leaf', $field, $type, $operator, $value );
	}

	/**
	 * Cast a scalar rule value; dates accept Y-m-d, Y-m-d H:i:s or a relative day count ("-90").
	 *
	 * @param string $type Type.
	 * @param mixed  $v Value.
	 * @return int|float|string
	 */
	private static function scalar( string $type, $v ) {
		if ( 'int' === $type ) {
			return (int) $v;
		}
		if ( 'float' === $type ) {
			return (float) $v;
		}
		$v = (string) $v;
		if ( preg_match( '/^-?\d+$/', $v ) ) {
			return gmdate( 'Y-m-d H:i:s', time() + (int) $v * DAY_IN_SECONDS );
		}
		return strlen( $v ) === 10 ? $v . ' 00:00:00' : $v;
	}

	/**
	 * Build the clause and run it. Every fragment is a literal or the output of $wpdb->prepare()
	 * with %i for identifiers, so no rule data ever reaches the query as text.
	 *
	 * @param array  $group Rules.
	 * @param string $mode clause|ids|count|sample.
	 * @param int    $limit Sample size.
	 * @return string|int|int[]|\WP_Error
	 */
	private function run( array $group, string $mode, int $limit = 20 ) {
		global $wpdb;
		$program = $this->flatten( $group );
		if ( is_wp_error( $program ) ) {
			return $program;
		}
		$parts = array( array() );
		$glue  = array( ' AND ' );
		$depth = 0;
		foreach ( $program as $item ) {
			$kind = (string) $item[0];
			if ( 'open' === $kind ) {
				++$depth;
				$parts[ $depth ] = array();
				$glue[ $depth ]  = 'or' === $item[1] ? ' OR ' : ' AND ';
				continue;
			}
			if ( 'close' === $kind ) {
				if ( $parts[ $depth ] ) {
					$inner                 = implode( $glue[ $depth ], $parts[ $depth ] );
					$parts[ $depth - 1 ][] = $depth > 1 ? '(' . $inner . ')' : $inner;
				}
				$parts[ $depth ] = array();
				--$depth;
				continue;
			}
			$field    = (string) $item[1];
			$type     = (string) $item[2];
			$operator = (string) $item[3];
			$value    = $item[4];
			switch ( $type ) {
				case 'int':
				case 'float':
				case 'date':
					$ph = 'int' === $type ? '%d' : ( 'float' === $type ? '%f' : '%s' );
					if ( 'is_null' === $operator ) {
						$parts[ $depth ][] = $wpdb->prepare( '%i IS NULL', $field );
						break;
					}
					if ( 'not_null' === $operator ) {
						$parts[ $depth ][] = $wpdb->prepare( '%i IS NOT NULL', $field );
						break;
					}
					if ( 'between' === $operator ) {
						$parts[ $depth ][] = $wpdb->prepare( '%i BETWEEN ' . $ph . ' AND ' . $ph, $field, $value[0], $value[1] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder chosen from literals.
						break;
					}
					switch ( $operator ) {
						case 'neq':
							$cmp = '<>';
							break;
						case 'gt':
							$cmp = '>';
							break;
						case 'gte':
							$cmp = '>=';
							break;
						case 'lt':
							$cmp = '<';
							break;
						case 'lte':
							$cmp = '<=';
							break;
						default:
							$cmp = '=';
					}
					$parts[ $depth ][] = $wpdb->prepare( '%i ' . $cmp . ' ' . $ph, $field, $value ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- operator and placeholder chosen from literals.
					break;
				case 'string':
				case 'segment':
					if ( 'is_null' === $operator ) {
						$parts[ $depth ][] = $wpdb->prepare( "(%i IS NULL OR %i = '')", $field, $field );
						break;
					}
					if ( 'not_null' === $operator ) {
						$parts[ $depth ][] = $wpdb->prepare( "(%i IS NOT NULL AND %i <> '')", $field, $field );
						break;
					}
					if ( 'contains' === $operator ) {
						$parts[ $depth ][] = $wpdb->prepare( '%i LIKE %s', $field, '%' . $wpdb->esc_like( (string) $value ) . '%' );
						break;
					}
					if ( 'in' === $operator || 'nin' === $operator ) {
						$vals = array_values( (array) $value );
						if ( ! $vals ) {
							$parts[ $depth ][] = 'in' === $operator ? '1=0' : '1=1';
							break;
						}
						$parts[ $depth ][] = $wpdb->prepare( '%i ' . ( 'in' === $operator ? 'IN' : 'NOT IN' ) . ' (' . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')', array_merge( array( $field ), $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
						break;
					}
					if ( 'neq' === $operator ) {
						$parts[ $depth ][] = $wpdb->prepare( '(%i IS NULL OR %i <> %s)', $field, $field, (string) $value );
						break;
					}
					$parts[ $depth ][] = $wpdb->prepare( '%i = %s', $field, (string) $value );
					break;
				case 'tags':
					// Whole tag in the comma-separated list. COALESCE keeps untagged customers in "does
					// not contain"; CONCAT/LIKE instead of FIND_IN_SET(), which SQLite lacks.
					$parts[ $depth ][] = $wpdb->prepare( ( 'not_contains' === $operator ? 'NOT ' : '' ) . "(CONCAT(',', COALESCE(c.tags, ''), ',') LIKE %s)", '%,' . $wpdb->esc_like( (string) $value ) . ',%' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literal branch.
					break;
				case 'bool':
					$parts[ $depth ][] = $wpdb->prepare( '%i = %d', $field, $value ? 1 : 0 );
					break;
				case 'product':
				case 'category':
				case 'coupon':
					$vals = array_values( (array) $value );
					if ( ! $vals ) {
						$parts[ $depth ][] = 'in' === $operator ? '1=0' : '1=1';
						break;
					}
					$list   = implode( ',', array_fill( 0, count( $vals ), 'coupon' === $type ? '%s' : '%d' ) );
					$prefix = 'in' === $operator ? 'EXISTS (SELECT 1 FROM %i x ' : 'NOT EXISTS (SELECT 1 FROM %i x ';
					if ( 'product' === $type ) {
						$parts[ $depth ][] = $wpdb->prepare( $prefix . 'WHERE x.customer_id = c.id AND x.product_id IN (' . $list . '))', array_merge( array( Schema::table( 'products' ) ), $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
					} elseif ( 'category' === $type ) {
						$parts[ $depth ][] = $wpdb->prepare( $prefix . "INNER JOIN %i tr ON tr.object_id = x.product_id INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat' WHERE x.customer_id = c.id AND tt.term_id IN (" . $list . '))', array_merge( array( Schema::table( 'products' ), $wpdb->term_relationships, $wpdb->term_taxonomy ), $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
					} else {
						$parts[ $depth ][] = $wpdb->prepare( $prefix . 'WHERE x.customer_id = c.id AND x.coupon_code IN (' . $list . '))', array_merge( array( Schema::table( 'coupons' ) ), $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
					}
					break;
				case 'subscription':
					$want = ! empty( $value['want'] );
					$subs = array_values( array_map( 'intval', (array) ( $value['ids'] ?? array() ) ) );
					if ( ! $subs ) {
						$parts[ $depth ][] = $want ? '1=0' : '1=1';
						break;
					}
					$parts[ $depth ][] = $wpdb->prepare( ( $want ? '' : 'NOT ' ) . '(c.user_id IN (' . implode( ',', array_fill( 0, count( $subs ), '%d' ) ) . '))', $subs ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
					break;
			}
		}
		$clause = implode( ' AND ', $parts[0] );
		if ( 'clause' === $mode ) {
			return $clause;
		}
		if ( '' === $clause ) {
			return 'count' === $mode ? 0 : array();
		}
		if ( 'count' === $mode ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i c WHERE c.orders > 0 AND (' . $clause . ')', Schema::table( 'customers' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- clause assembled from prepared fragments above.
		}
		if ( 'sample' === $mode ) {
			return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT c.id FROM %i c WHERE c.orders > 0 AND (' . $clause . ') ORDER BY c.total_spent DESC, c.id ASC LIMIT %d', Schema::table( 'customers' ), $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- clause assembled from prepared fragments above.
		}
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT c.id FROM %i c WHERE c.orders > 0 AND (' . $clause . ')', Schema::table( 'customers' ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- clause assembled from prepared fragments above.
	}

	/**
	 * User ids with active subscriptions (WooCommerce Subscriptions).
	 *
	 * @return int[]
	 */
	private function subscriber_user_ids(): array {
		if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
			return array();
		}
		$subs = wcs_get_subscriptions(
			array(
				'subscription_status'    => array( 'active' ),
				'subscriptions_per_page' => 5000,
			)
		);
		$ids  = array();
		foreach ( (array) $subs as $s ) {
			if ( is_object( $s ) && method_exists( $s, 'get_user_id' ) ) {
				$ids[ (int) $s->get_user_id() ] = true;
			}
		}
		return array_keys( $ids );
	}
}
