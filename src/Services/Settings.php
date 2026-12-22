<?php
/**
 * Settings.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings with defaults and sanitisation.
 */
class Settings {

	const OPTION = 'repeatwright_settings';

	const SEGMENTS = array( 'champions', 'loyal', 'potential', 'new', 'promising', 'attention', 'sleep', 'risk', 'cant_lose', 'hibernating', 'lost' );

	const DAYS = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );

	const EU_UK = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'GB', 'IS', 'LI', 'NO', 'CH' );

	/**
	 * Cached values.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Defaults.
	 */
	public static function defaults(): array {
		$base = function_exists( 'wc_get_base_location' ) ? (array) wc_get_base_location() : array( 'country' => '' );
		return array(
			'statuses'              => array( 'completed', 'processing' ),
			'exclude_roles'         => array(),
			'exclude_emails'        => '',
			'merge_guests'          => true,
			'count_refunded_orders' => true,
			'count_renewals'        => true,
			'rfm_method'            => 'quintile',
			'fixed_recency'         => array( 30, 90, 180, 365 ),
			'fixed_frequency'       => array( 1, 2, 3, 5 ),
			'fixed_monetary'        => array( 50, 100, 250, 500 ),
			'recency_window'        => 730,
			'repeat_rate_window'    => true,
			'require_optin'         => in_array( strtoupper( (string) ( $base['country'] ?? '' ) ), self::EU_UK, true ),
			'unsubscribe_text'      => '',
			'nightly_time'          => '03:00',
			'batch_size'            => 500,
			'emails_per_minute'     => 50,
			'log_retention_days'    => 30,
			'keep_data'             => false,
			'digest_enabled'        => false,
			'digest_recipients'     => '',
			'digest_day'            => 'monday',
		);
	}

	/**
	 * All settings merged with defaults.
	 */
	public static function get_all(): array {
		if ( null === self::$cache ) {
			$stored      = (array) get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), $stored );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	public function get( string $key, $fallback = null ) {
		$all = self::get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Forget the cache.
	 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * Seed defaults on activation.
	 */
	public static function ensure_defaults(): void {
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, self::defaults(), '', false );
		}
		self::flush();
	}

	/**
	 * Save a partial update.
	 *
	 * @param array $values Values.
	 */
	public function update( array $values ): array {
		$merged = array_merge( self::get_all(), $this->sanitize( $values ) );
		update_option( self::OPTION, $merged, false );
		self::flush();
		return self::get_all();
	}

	/**
	 * Sanitise input.
	 *
	 * @param array $input Input.
	 */
	public function sanitize( array $input ): array {
		$out = array();
		if ( isset( $input['statuses'] ) ) {
			$valid           = array_map(
				static function ( $s ) {
					return str_replace( 'wc-', '', $s );
				},
				array_keys(
					function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array(
						'wc-completed'  => 1,
						'wc-processing' => 1,
					)
				)
			);
			$out['statuses'] = array_values( array_intersect( array_map( 'sanitize_key', (array) $input['statuses'] ), $valid ) );
			if ( ! $out['statuses'] ) {
				$out['statuses'] = array( 'completed' );
			}
		}
		if ( isset( $input['exclude_roles'] ) ) {
			$known                = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->roles ) : array();
			$out['exclude_roles'] = array_values( array_intersect( array_filter( array_map( 'sanitize_key', (array) $input['exclude_roles'] ) ), $known ) );
		}
		if ( isset( $input['exclude_emails'] ) ) {
			$lines = array();
			foreach ( preg_split( '/[\r\n,;]+/', sanitize_textarea_field( (string) $input['exclude_emails'] ) ) as $line ) {
				$line = strtolower( trim( $line ) );
				if ( '' !== $line && ( is_email( $line ) || ( 0 === strpos( $line, '@' ) && false === strpos( $line, ' ' ) ) ) ) {
					$lines[] = $line;
				}
			}
			$out['exclude_emails'] = implode( "\n", array_unique( $lines ) );
		}
		foreach ( array( 'merge_guests', 'count_refunded_orders', 'count_renewals', 'repeat_rate_window', 'require_optin', 'keep_data', 'digest_enabled' ) as $bool ) {
			if ( isset( $input[ $bool ] ) ) {
				$out[ $bool ] = (bool) $input[ $bool ];
			}
		}
		if ( isset( $input['rfm_method'] ) ) {
			$out['rfm_method'] = 'fixed' === $input['rfm_method'] ? 'fixed' : 'quintile';
		}
		foreach ( array( 'fixed_recency', 'fixed_frequency', 'fixed_monetary' ) as $thr ) {
			if ( isset( $input[ $thr ] ) ) {
				$vals = array_values( array_map( 'floatval', array_filter( (array) $input[ $thr ], 'is_numeric' ) ) );
				sort( $vals );
				if ( 4 === count( $vals ) ) {
					$out[ $thr ] = $vals;
				}
			}
		}
		if ( isset( $input['recency_window'] ) ) {
			$out['recency_window'] = max( 30, min( 3650, (int) $input['recency_window'] ) );
		}
		if ( isset( $input['unsubscribe_text'] ) ) {
			$out['unsubscribe_text'] = sanitize_textarea_field( (string) $input['unsubscribe_text'] );
		}
		if ( isset( $input['nightly_time'] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $input['nightly_time'] ) ) {
			$out['nightly_time'] = (string) $input['nightly_time'];
		}
		if ( isset( $input['batch_size'] ) ) {
			$out['batch_size'] = max( 50, min( 2000, (int) $input['batch_size'] ) );
		}
		if ( isset( $input['emails_per_minute'] ) ) {
			$out['emails_per_minute'] = max( 5, min( 500, (int) $input['emails_per_minute'] ) );
		}
		if ( isset( $input['log_retention_days'] ) ) {
			$out['log_retention_days'] = max( 1, min( 365, (int) $input['log_retention_days'] ) );
		}
		if ( isset( $input['digest_recipients'] ) ) {
			$out['digest_recipients'] = implode( "\n", self::email_list( sanitize_textarea_field( (string) $input['digest_recipients'] ) ) );
		}
		if ( isset( $input['digest_day'] ) ) {
			$day               = strtolower( trim( (string) $input['digest_day'] ) );
			$out['digest_day'] = in_array( $day, self::DAYS, true ) ? $day : 'monday';
		}
		return $out;
	}

	/**
	 * Valid addresses from a comma, semicolon, space or newline separated list (or an array),
	 * lowercased, each once, in their first order.
	 *
	 * @param mixed $value String list or array of addresses (anything else counts as empty).
	 * @return string[]
	 */
	public static function email_list( $value ): array {
		if ( is_array( $value ) ) {
			$items = $value;
		} elseif ( is_string( $value ) ) {
			$items = (array) preg_split( '/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
		} else {
			$items = array();
		}
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$email = strtolower( trim( $item ) );
			if ( '' !== $email && is_email( $email ) && ! in_array( $email, $out, true ) ) {
				$out[] = $email;
			}
		}
		return $out;
	}

	/**
	 * Confirmation shown after unsubscribing: the stored text, or the translated default.
	 */
	public static function unsubscribe_text(): string {
		$text = trim( (string) ( self::get_all()['unsubscribe_text'] ?? '' ) );
		return '' !== $text ? $text : __( 'You have been unsubscribed from marketing emails from this store.', 'repeatwright' );
	}

	/**
	 * Capability for a context.
	 *
	 * @param string $context Context.
	 */
	public static function capability( string $context = 'default' ): string {
		return (string) apply_filters( 'repeatwright_capability', 'manage_woocommerce', $context );
	}

	/**
	 * Excluded emails as a lowercased list (entries starting with @ are whole domains).
	 *
	 * @return string[]
	 */
	public function excluded_emails(): array {
		$list = preg_split( '/[\s,]+/', strtolower( (string) $this->get( 'exclude_emails', '' ) ), -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_unique( (array) $list ) );
	}

	/**
	 * Whether an address is excluded: an exact entry, or an "@domain.com" entry matching the part
	 * after the @ (case-insensitive, exact domain; subdomains need their own entry).
	 *
	 * @param string $email Email.
	 */
	public function is_excluded_email( string $email ): bool {
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return false;
		}
		$at     = strrpos( $email, '@' );
		$domain = false === $at ? '' : substr( $email, $at );
		foreach ( $this->excluded_emails() as $entry ) {
			if ( $entry === $email || ( '@' === $entry[0] && $entry === $domain ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Segment labels.
	 *
	 * @return array<string,string>
	 */
	public static function segment_labels(): array {
		return array(
			'champions'   => __( 'Champions', 'repeatwright' ),
			'loyal'       => __( 'Loyal', 'repeatwright' ),
			'potential'   => __( 'Potential Loyalist', 'repeatwright' ),
			'new'         => __( 'New', 'repeatwright' ),
			'promising'   => __( 'Promising', 'repeatwright' ),
			'attention'   => __( 'Needs Attention', 'repeatwright' ),
			'sleep'       => __( 'About to Sleep', 'repeatwright' ),
			'risk'        => __( 'At Risk', 'repeatwright' ),
			'cant_lose'   => __( "Can't Lose", 'repeatwright' ),
			'hibernating' => __( 'Hibernating', 'repeatwright' ),
			'lost'        => __( 'Lost', 'repeatwright' ),
		);
	}
}
