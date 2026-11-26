<?php
/**
 * Addresses erased through the privacy tools.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers erased addresses as SHA-256 hashes so a later recalculation does not rebuild them.
 */
final class ErasedEmails {

	const OPTION = 'repeatwright_erased_emails';

	/**
	 * Hash of a normalised address.
	 *
	 * @param string $email Email.
	 */
	public static function hash( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	/**
	 * Stored hashes.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}

	/**
	 * Remember an address.
	 *
	 * @param string $email Email.
	 */
	public static function add( string $email ): void {
		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return;
		}
		$list = self::all();
		$hash = self::hash( $email );
		if ( in_array( $hash, $list, true ) ) {
			return;
		}
		$list[] = $hash;
		update_option( self::OPTION, $list, false );
	}

	/**
	 * Whether an address was erased.
	 *
	 * @param string $email Email.
	 */
	public static function contains( string $email ): bool {
		return in_array( self::hash( $email ), self::all(), true );
	}
}
