<?php
/**
 * Scan state of posts and comments.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Repository;

use LinkKeeper\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * "dirty" values: 0 = indexed, 1 = needs indexing, 2 = being indexed now.
 * A save during indexing sets 1 again, and mark_parsed() only clears 2,
 * so no edit is ever lost.
 */
final class SourceRepository extends Repository {

	protected const TABLE = Schema::SOURCES;


	public const CLEAN      = 0;
	public const DIRTY      = 1;
	public const PROCESSING = 2;

	/**
	 * Marks one object as needing indexing.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 */
	public function mark_dirty( string $type, int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$this->table()} (source_type, source_id, dirty) VALUES (%s, %d, %d) ON DUPLICATE KEY UPDATE dirty = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$type,
				$id,
				self::DIRTY,
				self::DIRTY
			)
		);
	}

	/**
	 * Marks every known source dirty and adds all eligible posts.
	 *
	 * @param string[] $post_types    Post types.
	 * @param string[] $post_statuses Post statuses.
	 * @return int Number of posts queued.
	 */
	public function enqueue_posts( array $post_types, array $post_statuses ): int {
		global $wpdb;
		if ( array() === $post_types || array() === $post_statuses ) {
			return 0;
		}
		$type_placeholders   = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$status_placeholders = implode( ', ', array_fill( 0, count( $post_statuses ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table, placeholders built above, $sql comes from prepare().
		$sql = $wpdb->prepare(
			"INSERT INTO {$this->table()} (source_type, source_id, dirty)
			SELECT 'post', ID, %d FROM {$wpdb->posts}
			WHERE post_type IN ({$type_placeholders}) AND post_status IN ({$status_placeholders})
			ON DUPLICATE KEY UPDATE dirty = %d",
			array_merge( array( self::DIRTY ), $post_types, $post_statuses, array( self::DIRTY ) )
		);
		$wpdb->query( $sql );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ({$type_placeholders}) AND post_status IN ({$status_placeholders})",
				array_merge( $post_types, $post_statuses )
			)
		);
		// phpcs:enable
		return $count;
	}

	/**
	 * Adds all approved comments.
	 *
	 * @return int Number of comments queued.
	 */
	public function enqueue_comments(): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$this->table()} (source_type, source_id, dirty)
				SELECT 'comment', comment_ID, %d FROM {$wpdb->comments} WHERE comment_approved = '1'
				ON DUPLICATE KEY UPDATE dirty = %d",
				self::DIRTY,
				self::DIRTY
			)
		);
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = '1'" );
		// phpcs:enable
		return $count;
	}

	/**
	 * Marks every known source dirty (used before a full rescan, so removed
	 * posts and changed settings are cleaned up too).
	 */
	public function mark_all_dirty(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET dirty = %d", self::DIRTY ) );
	}

	/**
	 * Takes up to $limit dirty sources and marks them as being processed.
	 * Sources left in "processing" by a crashed run are picked up again.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array{source_type:string, source_id:int, content_hash:string}>
	 */
	public function claim_dirty( int $limit ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source_type, source_id, content_hash FROM {$this->table()} WHERE dirty > %d ORDER BY dirty DESC, source_id ASC LIMIT %d",
				self::CLEAN,
				$limit
			),
			ARRAY_A
		);
		$rows = (array) $rows;
		if ( array() !== $rows ) {
			$params = array( self::PROCESSING );
			foreach ( $rows as $row ) {
				$params[] = $row['source_type'];
				$params[] = $row['source_id'];
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one (%s, %d) pair per row.
			$wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET dirty = %d WHERE (source_type, source_id) IN (" . implode( ', ', array_fill( 0, count( $rows ), '(%s, %d)' ) ) . ')', $params ) );
		}
		// phpcs:enable

		return array_map(
			static function ( array $row ): array {
				return array(
					'source_type'  => (string) $row['source_type'],
					'source_id'    => (int) $row['source_id'],
					'content_hash' => (string) $row['content_hash'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Marks a source as indexed, unless it was changed again meanwhile.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 * @param string $hash Content hash.
	 */
	public function mark_parsed( string $type, int $id, string $hash ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET dirty = CASE WHEN dirty = %d THEN %d ELSE dirty END, content_hash = %s, parsed_at = %s WHERE source_type = %s AND source_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::PROCESSING,
				self::CLEAN,
				$hash,
				self::time(),
				$type,
				$id
			)
		);
	}

	/**
	 * Removes a source row.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 */
	public function delete( string $type, int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->delete(
			$this->table(),
			array(
				'source_type' => $type,
				'source_id'   => $id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Whether a source is known.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 */
	public function exists( string $type, int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$this->table()} WHERE source_type = %s AND source_id = %d", $type, $id ) );
	}

	/**
	 * Dirty state of a source, or null if unknown.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 */
	public function state( string $type, int $id ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT dirty FROM {$this->table()} WHERE source_type = %s AND source_id = %d", $type, $id ) );
		return null === $value ? null : (int) $value;
	}

	/**
	 * Number of sources waiting for indexing.
	 */
	public function count_dirty(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE dirty > %d", self::CLEAN ) );
	}
}
