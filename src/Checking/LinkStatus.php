<?php
/**
 * Link states.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

defined( 'ABSPATH' ) || exit;

/**
 * Status values stored in the links table.
 */
final class LinkStatus {

	public const PENDING  = 'pending';
	public const OK       = 'ok';
	public const REDIRECT = 'redirect';
	public const SUSPECT  = 'suspect';  // Failed once, waiting for the repeat check. Never shown as broken.
	public const BROKEN   = 'broken';   // 404/410, DNS, connection refused, redirect loop.
	public const TIMEOUT  = 'timeout';
	public const MANUAL   = 'manual';   // 403/429/5xx, Cloudflare challenge, SSL: needs a human look.
	public const IGNORED  = 'ignored';  // Set by the user; never checked.
	public const EXCLUDED = 'excluded'; // Matches an exclusion rule; not checked while the rule exists.

	/**
	 * Final failure categories.
	 *
	 * @return string[]
	 */
	public static function failures(): array {
		return array( self::BROKEN, self::TIMEOUT, self::MANUAL );
	}
}
