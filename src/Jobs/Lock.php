<?php
/**
 * Option-backed mutex for batch jobs.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Because add_option() is an INSERT, only one caller can create the lock row; a lock older than
 * STALE seconds is treated as abandoned (a fatal or timeout mid-batch) and taken over.
 */
final class Lock {

	const STALE = 120;

	/**
	 * Run $body while holding the lock. Returns $when_locked without running when another
	 * process holds a fresh lock.
	 *
	 * @param string   $option Option name.
	 * @param string   $what Label stored with the timestamp.
	 * @param callable $body Work.
	 * @param mixed    $when_locked Value returned when the lock is held elsewhere.
	 * @return mixed
	 */
	public static function with( string $option, string $what, callable $body, $when_locked = null ) {
		if ( ! self::acquire( $option, $what ) ) {
			return $when_locked;
		}
		try {
			return $body();
		} finally {
			self::release( $option );
		}
	}

	/**
	 * Take the lock.
	 *
	 * @param string $option Option name.
	 * @param string $what Label.
	 */
	public static function acquire( string $option, string $what ): bool {
		if ( ! add_option( $option, $what . ':' . time(), '', false ) ) {
			if ( self::held( $option ) ) {
				return false;
			}
			update_option( $option, $what . ':' . time(), false );
		}
		return true;
	}

	/**
	 * Whether a fresh lock exists.
	 *
	 * @param string $option Option name.
	 */
	public static function held( string $option ): bool {
		$value = (string) get_option( $option, '' );
		if ( '' === $value ) {
			return false;
		}
		$held = (int) substr( (string) strrchr( $value, ':' ), 1 );
		return time() - $held < self::STALE;
	}

	/**
	 * Release.
	 *
	 * @param string $option Option name.
	 */
	public static function release( string $option ): void {
		delete_option( $option );
	}

	/**
	 * Delete every lock option starting with a prefix (deactivation, uninstall).
	 *
	 * @param string $prefix Option name prefix.
	 */
	public static function release_all( string $prefix ): void {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ) );
		foreach ( (array) $names as $name ) {
			delete_option( (string) $name );
		}
	}
}
