<?php
/**
 * Unique URLs.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Repository;

use LinkKeeper\Database\Schema;
use LinkKeeper\Extraction\UrlNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * One row per normalized URL; check results are stored here (stage 2).
 */
final class LinkRepository {

	/**
	 * Table name.
	 */
	private function table(): string {
		return Schema::table( Schema::LINKS );
	}

	/**
	 * Returns the ID of a URL, creating the row if needed.
	 *
	 * @param string   $url            Normalized URL.
	 * @param string   $host           Lower-case host.
	 * @param bool     $is_internal    Whether the URL points to this site.
	 * @param callable $target_resolver Returns the target post ID (or 0); called only for new internal URLs.
	 */
	public function find_or_create( string $url, string $host, bool $is_internal, callable $target_resolver ): int {
		global $wpdb;
		$hash = UrlNormalizer::hash( $url );

		$id = $this->find_id( $hash );
		if ( $id > 0 ) {
			return $id;
		}

		$target = $is_internal ? (int) $target_resolver( $url ) : 0;
		$now    = current_time( 'mysql', true );

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$inserted = $wpdb->insert(
			$this->table(),
			array(
				'url_hash'       => $hash,
				'url'            => $url,
				'host'           => substr( $host, 0, 191 ),
				'is_internal'    => $is_internal ? 1 : 0,
				'target_post_id' => $target > 0 ? $target : null,
				'status'         => 'pending',
				'next_check_at'  => $now,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		$wpdb->suppress_errors( $suppress );

		if ( $inserted ) {
			return (int) $wpdb->insert_id;
		}

		// Another request inserted the same URL first (unique key).
		return $this->find_id( $hash );
	}

	/**
	 * ID by URL hash, 0 when missing.
	 *
	 * @param string $hash sha1 of the normalized URL.
	 */
	public function find_id( string $hash ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->table()} WHERE url_hash = %s", $hash ) );
	}

	/**
	 * Full row by URL.
	 *
	 * @param string $url Normalized URL.
	 * @return array<string, mixed>|null
	 */
	public function find_by_url( string $url ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE url_hash = %s", UrlNormalizer::hash( $url ) ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Deletes URLs that no longer appear anywhere.
	 *
	 * @return int Rows deleted.
	 */
	public function delete_orphans(): int {
		global $wpdb;
		$instances = Schema::table( Schema::INSTANCES );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables.
		return (int) $wpdb->query( "DELETE FROM {$this->table()} WHERE NOT EXISTS (SELECT 1 FROM {$instances} i WHERE i.link_id = {$this->table()}.id)" );
	}

	/**
	 * Number of unique URLs.
	 */
	public function count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table()}" );
	}
}
