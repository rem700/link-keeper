<?php
/**
 * Runs per-site work on single sites and networks alike.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Multisite helper.
 */
final class Sites {

	/**
	 * Calls $callback for every site of the network, or once for the current site.
	 *
	 * @param callable $callback     Work for one site; runs while that site is switched to.
	 * @param bool     $network_wide Loop over every site (multisite only).
	 */
	public static function each( callable $callback, bool $network_wide = true ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			$callback();
			return;
		}
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				$callback();
			} finally {
				restore_current_blog();
			}
		}
	}
}
