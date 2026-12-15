<?php
/**
 * Where each URL occurs.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Repository;

use LinkKeeper\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Occurrences of links in posts and comments.
 */
final class InstanceRepository extends Repository {

	protected const TABLE = Schema::INSTANCES;


	private const INSERT_CHUNK = 100;

	/**
	 * Replaces all occurrences for one source.
	 *
	 * @param string                           $type Source type.
	 * @param int                              $id   Object ID.
	 * @param array<int, array<string, mixed>> $rows Rows with link_id, element, attr, raw_url, anchor_text, occurrence.
	 */
	public function replace_for_source( string $type, int $id, array $rows ): void {
		global $wpdb;
		$this->delete_for_source( $type, $id );

		foreach ( array_chunk( $rows, self::INSERT_CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $row ) {
				array_push(
					$values,
					(int) $row['link_id'],
					$type,
					$id,
					(string) $row['element'],
					(string) $row['attr'],
					(string) $row['raw_url'],
					mb_substr( (string) $row['anchor_text'], 0, 255 ),
					min( 65535, (int) $row['occurrence'] )
				);
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table, one placeholder group per row.
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$this->table()} (link_id, source_type, source_id, element, attr, raw_url, anchor_text, occurrence) VALUES " . implode( ', ', array_fill( 0, count( $chunk ), '(%d, %s, %d, %s, %s, %s, %s, %d)' ) ),
					$values
				)
			);
			// phpcs:enable
		}
	}

	/**
	 * IDs of the links used by one post or comment.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 * @return int[]
	 */
	public function link_ids_for_source( string $type, int $id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT link_id FROM {$this->table()} WHERE source_type = %s AND source_id = %d", $type, $id ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Removes all occurrences for one source.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 */
	public function delete_for_source( string $type, int $id ): void {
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
	 * Occurrences for one source joined with their URLs.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_source( string $type, int $id ): array {
		global $wpdb;
		$links = Schema::table( Schema::LINKS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.*, l.url, l.is_internal, l.target_post_id FROM {$this->table()} i INNER JOIN %i l ON l.id = i.link_id WHERE i.source_type = %s AND i.source_id = %d ORDER BY i.occurrence ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$links,
				$type,
				$id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Total number of occurrences.
	 */
	public function count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table()}" );
	}

	/**
	 * Distinct posts/comments that contain a link.
	 *
	 * @param int $link_id Link ID.
	 * @return array<int, array{source_type:string, source_id:int}>
	 */
	public function sources_for_link( int $link_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT source_type, source_id FROM {$this->table()} WHERE link_id = %d ORDER BY source_type, source_id", $link_id ), ARRAY_A );
		return array_map(
			static function ( array $row ): array {
				return array(
					'source_type' => (string) $row['source_type'],
					'source_id'   => (int) $row['source_id'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Occurrences of several links, grouped by link ID.
	 *
	 * @param int[] $link_ids Link IDs.
	 * @return array<int, array<int, array<string, mixed>>>
	 */
	public function for_links( array $link_ids ): array {
		global $wpdb;
		$link_ids = self::ids( $link_ids );
		if ( array() === $link_ids ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $link_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table, placeholders built above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT link_id, source_type, source_id, element, anchor_text FROM {$this->table()} WHERE link_id IN ({$placeholders}) ORDER BY source_id, occurrence",
				$link_ids
			),
			ARRAY_A
		);
		// phpcs:enable
		$grouped = array();
		foreach ( (array) $rows as $row ) {
			$grouped[ (int) $row['link_id'] ][] = $row;
		}
		return $grouped;
	}
}
