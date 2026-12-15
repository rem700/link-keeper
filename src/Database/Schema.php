<?php
/**
 * Table names.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for the plugin's table names.
 */
final class Schema {

	public const LINKS     = 'lkeeper_links';
	public const INSTANCES = 'lkeeper_instances';
	public const SOURCES   = 'lkeeper_sources';
	public const HOSTS     = 'lkeeper_hosts';
	public const AUDIT     = 'lkeeper_audit_issues';

	/**
	 * Full table name with the current site's prefix.
	 *
	 * @param string $table One of the constants above.
	 */
	public static function table( string $table ): string {
		global $wpdb;
		return $wpdb->prefix . $table;
	}

	/**
	 * All plugin tables with prefix.
	 *
	 * @return string[]
	 */
	public static function all_tables(): array {
		return array_map(
			array( self::class, 'table' ),
			array( self::LINKS, self::INSTANCES, self::SOURCES, self::HOSTS, self::AUDIT )
		);
	}

	/**
	 * Whether a table exists and can be queried. Works for temporary tables too (test suite).
	 *
	 * @param string $full_name Table name with prefix.
	 */
	public static function table_exists( string $full_name ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built internally.
		$result = $wpdb->query( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $full_name ) );
		$wpdb->suppress_errors( $suppress );
		return false !== $result;
	}
}
