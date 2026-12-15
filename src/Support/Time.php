<?php
/**
 * Database time format.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Support;

defined( 'ABSPATH' ) || exit;

/**
 * All plugin tables store times as UTC DATETIME strings.
 */
final class Time {

	/**
	 * UTC "Y-m-d H:i:s" for a Unix time (now when omitted).
	 *
	 * @param int|null $timestamp Unix time.
	 */
	public static function mysql( ?int $timestamp = null ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp ?? time() );
	}

	/**
	 * Unix time for a stored UTC DATETIME string, 0 when empty.
	 *
	 * @param string|null $value Stored value.
	 */
	public static function from_mysql( ?string $value ): int {
		return empty( $value ) ? 0 : (int) strtotime( $value . ' UTC' );
	}

	/**
	 * Date and time in the site's formats and time zone.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function format( int $timestamp ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
