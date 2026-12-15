<?php
/**
 * Removes all plugin data.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Database;

use LinkKeeper\Audit\Auditor;
use LinkKeeper\Checking\SelfOverload;
use LinkKeeper\Notifications\WeeklyDigest;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Settings\Options;
use LinkKeeper\Support\Sites;

defined( 'ABSPATH' ) || exit;

/**
 * Called from uninstall.php only. Post content is never touched.
 */
final class Uninstaller {

	/**
	 * Options owned by the plugin.
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array(
			Options::OPTION,
			Migrator::VERSION_OPTION,
			Migrator::ERROR_OPTION,
			Migrator::LOCK_OPTION,
			Scheduler::LOCK_OPTION,
			Scheduler::LAST_OPTION,
			Auditor::ORPHANS_DIRTY,
			WeeklyDigest::LAST_OPTION,
			SelfOverload::OPTION,
		);
	}

	/**
	 * Removes data of the current site, unless the user asked to keep it.
	 *
	 * @return bool True when data was removed.
	 */
	public static function uninstall_site(): bool {
		$settings = get_option( Options::OPTION, array() );
		if ( is_array( $settings ) && ! empty( $settings['keep_data_on_uninstall'] ) ) {
			Scheduler::unschedule();
			return false;
		}

		global $wpdb;
		foreach ( Schema::all_tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- own tables, removed on uninstall.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
		foreach ( self::option_names() as $option ) {
			delete_option( $option );
		}
		Scheduler::unschedule();
		return true;
	}

	/**
	 * Removes data on every site of a network, or the single site.
	 */
	public static function uninstall(): void {
		Sites::each( array( self::class, 'uninstall_site' ) );
	}
}
