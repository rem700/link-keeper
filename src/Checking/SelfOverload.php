<?php
/**
 * Back-off when the own site shows signs of overload.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

defined( 'ABSPATH' ) || exit;

/**
 * On shared hosting a request to the own site can be the one that exhausts the
 * account's CPU or process limit. When the own site answers 503, 508 or 429, or
 * does not answer in time, all background work stops for a while instead of
 * piling more requests on a struggling server.
 */
final class SelfOverload {

	public const OPTION   = 'lkeeper_overload_until';
	public const DURATION = 30 * MINUTE_IN_SECONDS;

	private const CODES  = array( 429, 503, 508 );
	private const ERRORS = array( 'timeout', 'connect' );

	/**
	 * Whether a check of the own site says the server is overloaded.
	 *
	 * @param CheckResult $result Result of an HTTP request to the own site.
	 */
	public static function is_overload( CheckResult $result ): bool {
		if ( null !== $result->http_code ) {
			return in_array( $result->http_code, self::CODES, true );
		}
		return in_array( (string) $result->error_code, self::ERRORS, true );
	}

	/**
	 * Stops background work for DURATION seconds.
	 */
	public static function trip(): void {
		update_option( self::OPTION, time() + self::DURATION, false );
	}

	/**
	 * Lifts the pause (the "Resume" action).
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Unix time until which work is paused, or 0.
	 */
	public static function until(): int {
		$until = (int) get_option( self::OPTION, 0 );
		return $until > time() ? $until : 0;
	}
}
