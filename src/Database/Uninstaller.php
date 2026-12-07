<?php
/**
 * Removes all plugin data.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Database;

use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Settings\Options;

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
			wp_clear_scheduled_hook( Scheduler::HOOK );
			return false;
		}

		global $wpdb;
		foreach ( Schema::all_tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- own tables, removed on uninstall.
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		foreach ( self::option_names() as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( Scheduler::HOOK );
		return true;
	}

	/**
	 * Removes data on every site of a network, or the single site.
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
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
			self::uninstall_site();
			restore_current_blog();
		}
	}
}
