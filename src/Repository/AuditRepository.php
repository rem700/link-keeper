<?php
/**
 * Content audit issues table.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Repository;

use LinkKeeper\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * One row per issue: check type + object + detail (for example an image URL).
 * Rows are replaced per object, so a dismissed issue stays dismissed as long
 * as it still exists.
 */
final class AuditRepository extends Repository {

	protected const TABLE = Schema::AUDIT;


	/**
	 * Unique key of an issue inside one object.
	 *
	 * @param string $check  Check type.
	 * @param string $detail Detail.
	 */
	private static function key( string $check, string $detail ): string {
		return $check . "\n" . $detail;
	}

	/**
	 * Replaces the issues of one object for the given checks.
	 *
	 * @param string                                              $object_type Object type (post).
	 * @param int                                                 $object_id   Object ID.
	 * @param string[]                                            $checks      Checks that were run; other check types are left alone.
	 * @param array<int, array{check_type:string, detail:string}> $issues      Issues found now.
	 */
	public function replace_for_object( string $object_type, int $object_id, array $checks, array $issues ): void {
		global $wpdb;
		if ( array() === $checks ) {
			return;
		}

		$wanted = array();
		foreach ( $issues as $issue ) {
			$detail = self::clip( $issue['detail'] );
			$wanted[ self::key( $issue['check_type'], $detail ) ] = array( $issue['check_type'], $detail );
		}

		$placeholders = implode( ', ', array_fill( 0, count( $checks ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table; values prepared, placeholders built from count.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, check_type, detail FROM {$this->table()} WHERE object_type = %s AND object_id = %d AND check_type IN ({$placeholders})",
				array_merge( array( $object_type, $object_id ), $checks )
			),
			ARRAY_A
		);

		$stale = array();
		foreach ( (array) $rows as $row ) {
			$key = self::key( (string) $row['check_type'], (string) $row['detail'] );
			if ( isset( $wanted[ $key ] ) ) {
				unset( $wanted[ $key ] ); // Already stored; keep it with its dismissed flag.
			} else {
				$stale[] = (int) $row['id'];
			}
		}
		if ( array() !== $stale ) {
			$wpdb->query( "DELETE FROM {$this->table()} WHERE id IN (" . implode( ',', array_map( 'intval', $stale ) ) . ')' );
		}
		// phpcs:enable

		$new = array();
		foreach ( $wanted as $issue ) {
			$new[] = array( $issue[0], $object_id, $issue[1] );
		}
		$this->insert_many( $object_type, $new );
	}

	/**
	 * Replaces all rows of one check type (used for orphans, computed site-wide).
	 * Objects that still have the issue keep their row and dismissed flag.
	 *
	 * @param string $check       Check type.
	 * @param string $object_type Object type.
	 * @param int[]  $object_ids  Objects that have the issue now.
	 */
	public function replace_check( string $check, string $object_type, array $object_ids ): void {
		global $wpdb;
		$wanted = array_fill_keys( array_map( 'intval', $object_ids ), true );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, object_id FROM {$this->table()} WHERE check_type = %s AND object_type = %s", $check, $object_type ), ARRAY_A );
		$stale = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['object_id'];
			if ( isset( $wanted[ $id ] ) ) {
				unset( $wanted[ $id ] );
			} else {
				$stale[] = (int) $row['id'];
			}
		}
		foreach ( array_chunk( $stale, 500 ) as $chunk ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table()} WHERE id IN (" . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d per ID.
		}
		// phpcs:enable

		$new = array();
		foreach ( array_keys( $wanted ) as $id ) {
			$new[] = array( $check, (int) $id, '' );
		}
		$this->insert_many( $object_type, $new );
	}

	/**
	 * Inserts new, not dismissed issues, 100 rows per query.
	 *
	 * @param string                                       $object_type Object type.
	 * @param array<int, array{0:string, 1:int, 2:string}> $issues      [check type, object ID, detail] each.
	 */
	private function insert_many( string $object_type, array $issues ): void {
		global $wpdb;
		$now = self::time();
		foreach ( array_chunk( $issues, 100 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $issue ) {
				array_push( $values, $issue[0], $object_type, $issue[1], $issue[2], $now );
			}
			$rows = implode( ', ', array_fill( 0, count( $chunk ), '(%s, %s, %d, %s, %s, 0)' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table, one placeholder group per row.
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$this->table()} (check_type, object_type, object_id, detail, detected_at, dismissed) VALUES {$rows}", $values ) );
		}
	}

	/**
	 * Removes every issue of an object.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 */
	public function delete_for_object( string $object_type, int $object_id ): void {
		global $wpdb;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Removes all rows of check types that are switched off.
	 *
	 * @param string[] $checks Check types.
	 */
	public function delete_checks( array $checks ): void {
		global $wpdb;
		if ( array() === $checks ) {
			return;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $checks ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table; values prepared, placeholders built from count.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table()} WHERE check_type IN ({$placeholders})", $checks ) );
	}

	/**
	 * Hides or shows issues again.
	 *
	 * @param int[] $ids       Issue IDs.
	 * @param bool  $dismissed New state.
	 * @return int Rows changed.
	 */
	public function set_dismissed( array $ids, bool $dismissed ): int {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( array() === $ids ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- own table; integer IDs.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET dismissed = %d WHERE id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $dismissed ? 1 : 0 ), $ids ) ) );
	}

	/**
	 * Open (not dismissed) issues per check type, plus 'dismissed'.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$rows   = $wpdb->get_results( "SELECT check_type, dismissed, COUNT(*) AS n FROM {$this->table()} GROUP BY check_type, dismissed", ARRAY_A );
		$counts = array( 'dismissed' => 0 );
		foreach ( (array) $rows as $row ) {
			if ( (int) $row['dismissed'] ) {
				$counts['dismissed'] += (int) $row['n'];
				continue;
			}
			$counts[ (string) $row['check_type'] ] = ( $counts[ (string) $row['check_type'] ] ?? 0 ) + (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Lists issues.
	 *
	 * @param array<string, mixed> $args check (type or 'dismissed'), post_type, search, per_page, paged.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function find( array $args ): array {
		global $wpdb;
		$where  = array( "a.object_type = 'post'" );
		$params = array();

		$check = (string) ( $args['check'] ?? '' );
		if ( 'dismissed' === $check ) {
			$where[] = 'a.dismissed = 1';
		} else {
			$where[]  = 'a.dismissed = 0 AND a.check_type = %s';
			$params[] = $check;
		}
		$post_type = sanitize_key( (string) ( $args['post_type'] ?? '' ) );
		if ( '' !== $post_type ) {
			$where[]  = 'p.post_type = %s';
			$params[] = $post_type;
		}
		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '( p.post_title LIKE %s OR a.detail LIKE %s )';
			$params[] = $like;
			$params[] = $like;
		}

		$per_page  = max( 1, min( 200, (int) ( $args['per_page'] ?? 20 ) ) );
		$paged     = max( 1, (int) ( $args['paged'] ?? 1 ) );
		$where_sql = implode( ' AND ', $where );
		$from      = "{$this->table()} a INNER JOIN {$wpdb->posts} p ON p.ID = a.object_id";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- own table; every value goes through prepare().
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- filter conditions are fixed SQL fragments chosen above; every value is a placeholder in $params.
		$total = (int) $wpdb->get_var( self::prepare( "SELECT COUNT(*) FROM {$from} WHERE {$where_sql}", $params ) );
		$items = $wpdb->get_results(
			self::prepare(
				"SELECT a.*, p.post_title, p.post_type, p.post_date FROM {$from} WHERE {$where_sql} ORDER BY p.post_date DESC, a.id ASC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $paged - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Detail limited to the column size.
	 *
	 * @param string $detail Detail.
	 */
	private static function clip( string $detail ): string {
		return mb_substr( $detail, 0, 255 );
	}
}
