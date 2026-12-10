<?php
/**
 * Per-domain politeness state.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Repository;

use LinkKeeper\Database\Schema;
use LinkKeeper\Support\Time;

defined( 'ABSPATH' ) || exit;

/**
 * When the next request to a domain is allowed, and how much it pushed back (429).
 */
final class HostRepository extends Repository {

	protected const TABLE = Schema::HOSTS;


	/**
	 * State of a host.
	 *
	 * @param string $host Host.
	 * @return array{next_allowed:int, backoff_level:int}
	 */
	public function get( string $host ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT next_allowed_at, backoff_level FROM {$this->table()} WHERE host = %s", $host ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return array(
				'next_allowed'  => 0,
				'backoff_level' => 0,
			);
		}
		return array(
			'next_allowed'  => Time::from_mysql( $row['next_allowed_at'] ),
			'backoff_level' => (int) $row['backoff_level'],
		);
	}

	/**
	 * Saves the state of a host.
	 *
	 * @param string $host          Host.
	 * @param int    $next_allowed  Unix time of the next allowed request.
	 * @param int    $backoff_level Backoff level (0 = normal).
	 * @param string $last_status   Last link category.
	 */
	public function save( string $host, int $next_allowed, int $backoff_level, string $last_status ): void {
		global $wpdb;
		$time = self::time( $next_allowed );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$this->table()} (host, next_allowed_at, backoff_level, last_status) VALUES (%s, %s, %d, %s) ON DUPLICATE KEY UPDATE next_allowed_at = %s, backoff_level = %d, last_status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				substr( $host, 0, 191 ),
				$time,
				$backoff_level,
				$last_status,
				$time,
				$backoff_level,
				$last_status
			)
		);
	}
}
