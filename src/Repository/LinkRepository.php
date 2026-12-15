<?php
/**
 * Unique URLs.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Repository;

use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Database\Schema;
use LinkKeeper\Extraction\UrlNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * One row per normalized URL; check results are stored here (stage 2).
 */
final class LinkRepository extends Repository {

	protected const TABLE = Schema::LINKS;

	/**
	 * Status counts per site for the current request, cleared by every write.
	 *
	 * @var array<string, array<string, int>>
	 */
	private static array $status_counts = array();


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
		$now    = self::time();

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
				'status'         => LinkStatus::PENDING,
				'next_check_at'  => $now,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		$wpdb->suppress_errors( $suppress );

		if ( $inserted ) {
			self::forget_counts();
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
	 * Known link IDs for many URL hashes in one query.
	 *
	 * @param string[] $hashes URL hashes.
	 * @return array<string, int> Hash => link ID, only for hashes that exist.
	 */
	public function ids_by_hash( array $hashes ): array {
		global $wpdb;
		$hashes = array_values( array_unique( array_map( 'strval', $hashes ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		$in = implode( ', ', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table, placeholders built from count.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, url_hash FROM {$this->table()} WHERE url_hash IN ({$in})", $hashes ),
			ARRAY_A
		);
		// phpcs:enable
		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ (string) $row['url_hash'] ] = (int) $row['id'];
		}
		return $map;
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
		self::forget_counts();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table()} WHERE NOT EXISTS (SELECT 1 FROM %i i WHERE i.link_id = {$this->table()}.id)", $instances ) );
	}

	/**
	 * Deletes those of the given links that are no longer used anywhere.
	 *
	 * @param int[] $ids Link IDs that just lost an occurrence.
	 * @return int Rows deleted.
	 */
	public function delete_unused( array $ids ): int {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( array() === $ids ) {
			return 0;
		}
		$instances = Schema::table( Schema::INSTANCES );
		$in        = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		self::forget_counts();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own tables, placeholders built from count.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table()} WHERE id IN ({$in}) AND NOT EXISTS (SELECT 1 FROM %i i WHERE i.link_id = {$this->table()}.id)", array_merge( $ids, array( $instances ) ) ) );
	}

	/**
	 * Number of unique URLs.
	 */
	public function count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table()}" );
	}

	/**
	 * Links due for a check, oldest due first. Ignored links are never returned.
	 * Only links that occur in at least one of the given elements are returned,
	 * so disabling image checks in settings simply skips image-only URLs.
	 *
	 * @param int       $now      Unix time.
	 * @param int       $limit    Max rows.
	 * @param string[]  $elements Allowed element names (a, img, iframe, embed).
	 * @param bool|null $internal Only internal (true) or external (false) links; null for both.
	 * @return array<int, array<string, mixed>>
	 */
	public function due( int $now, int $limit, array $elements, ?bool $internal = null ): array {
		global $wpdb;
		if ( array() === $elements ) {
			return array();
		}
		$time         = self::time( $now );
		$instances    = Schema::table( Schema::INSTANCES );
		$placeholders = implode( ', ', array_fill( 0, count( $elements ), '%s' ) );
		$internal_sql = null === $internal ? '' : ( $internal ? 'AND l.is_internal = 1' : 'AND l.is_internal = 0' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own tables, placeholders built above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id, l.url, l.host, l.is_internal, l.status, l.fail_count, l.first_failed_at, l.check_count
				FROM {$this->table()} l
				WHERE l.status <> %s
				AND l.next_check_at <= %s
				{$internal_sql}
				AND ( l.claimed_until IS NULL OR l.claimed_until < %s )
				AND EXISTS ( SELECT 1 FROM %i i WHERE i.link_id = l.id AND i.element IN ({$placeholders}) )
				ORDER BY l.next_check_at ASC, l.id ASC
				LIMIT %d",
				array_merge( array( LinkStatus::IGNORED, $time, $time, $instances ), $elements, array( $limit ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Number of links due for a check.
	 *
	 * @param int $now Unix time.
	 */
	public function count_due( int $now ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE status <> %s AND next_check_at <= %s", LinkStatus::IGNORED, self::time( $now ) ) );
	}

	/**
	 * Due links that wait because their domain is paused (rate limit back-off).
	 *
	 * @param int $now Unix time.
	 */
	public function count_due_paused_host( int $now ): int {
		global $wpdb;
		$hosts = Schema::table( Schema::HOSTS );
		$time  = self::time( $now );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} l INNER JOIN %i h ON h.host = l.host WHERE l.status <> %s AND l.next_check_at <= %s AND h.next_allowed_at > %s", $hosts, LinkStatus::IGNORED, $time, $time ) );
	}

	/**
	 * Claims a link for checking (compare-and-swap on claimed_until).
	 *
	 * @param int $id    Link ID.
	 * @param int $now   Unix time.
	 * @param int $until Unix time the claim expires.
	 * @return bool True when this caller got the link.
	 */
	public function claim( int $id, int $now, int $until ): bool {
		global $wpdb;
		$time = self::time( $now );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, atomic claim.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET claimed_until = %s WHERE id = %d AND ( claimed_until IS NULL OR claimed_until < %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::time( $until ),
				$id,
				$time
			)
		);
		return 1 === (int) $updated;
	}

	/**
	 * Releases a claim without changing anything else.
	 *
	 * @param int $id Link ID.
	 */
	public function release( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET claimed_until = NULL WHERE id = %d", $id ) );
	}

	/**
	 * Updates columns of a link.
	 *
	 * @param int                  $id     Link ID.
	 * @param array<string, mixed> $fields Column => value (null allowed).
	 */
	public function update( int $id, array $fields ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->update( $this->table(), $fields, array( 'id' => $id ) );
		if ( isset( $fields['status'] ) ) {
			self::forget_counts();
		}
	}

	/**
	 * Full row by ID.
	 *
	 * @param int $id Link ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Several links in one query, in the order of $ids; missing IDs are skipped.
	 *
	 * @param int[] $ids Link IDs.
	 * @return array<int, array<string, mixed>> Link ID => row.
	 */
	public function find_many( array $ids ): array {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table, placeholders built from count.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id IN ({$in})", $ids ), ARRAY_A );
		// phpcs:enable
		$by_id = array();
		foreach ( (array) $rows as $row ) {
			$by_id[ (int) $row['id'] ] = $row;
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$out[ $id ] = $by_id[ $id ];
			}
		}
		return $out;
	}

	/**
	 * Number of links per status.
	 *
	 * @return array<string, int>
	 */
	public function count_by_status(): array {
		global $wpdb;
		$key = $this->table();
		if ( isset( self::$status_counts[ $key ] ) ) {
			return self::$status_counts[ $key ];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$rows   = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$this->table()} GROUP BY status", ARRAY_A );
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['n'];
		}
		self::$status_counts[ $key ] = $counts;
		return $counts;
	}

	/**
	 * Makes links due now (user asked for a recheck). Failure counters are kept,
	 * so a broken link that still fails stays broken.
	 *
	 * @param int[] $ids Link IDs.
	 * @return int Rows changed.
	 */
	public function schedule_now( array $ids ): int {
		return $this->update_many( $ids, 'next_check_at = %s, claimed_until = NULL', array( self::time( time() - 1 ) ), "status <> '" . LinkStatus::IGNORED . "'" );
	}

	/**
	 * Marks links as ignored (never checked, hidden from problems).
	 *
	 * @param int[] $ids Link IDs.
	 * @return int Rows changed.
	 */
	public function ignore( array $ids ): int {
		return $this->update_many( $ids, 'status = %s, claimed_until = NULL', array( LinkStatus::IGNORED ) );
	}

	/**
	 * Returns ignored links to the queue as new.
	 *
	 * @param int[] $ids Link IDs.
	 * @return int Rows changed.
	 */
	public function unignore( array $ids ): int {
		return $this->update_many( $ids, 'status = %s, fail_count = 0, first_failed_at = NULL, next_check_at = %s', array( LinkStatus::PENDING, self::time( time() - 1 ) ), "status = '" . LinkStatus::IGNORED . "'" );
	}

	/**
	 * Makes every link of a status due now.
	 *
	 * @param string $status Status.
	 * @return int Rows changed.
	 */
	public function schedule_status_now( string $status ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET next_check_at = %s WHERE status = %s", self::time( time() - 1 ), $status ) );
	}

	/**
	 * Makes all links except ignored ones due now (full recheck).
	 *
	 * @return int Rows changed.
	 */
	public function schedule_all_now(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET next_check_at = %s WHERE status <> %s", self::time( time() - 1 ), LinkStatus::IGNORED ) );
	}

	/**
	 * All links as id => [url, host, status], in chunks (for exclusion updates).
	 *
	 * @param int $after_id Last ID of the previous chunk.
	 * @param int $limit    Chunk size.
	 * @return array<int, array<string, mixed>>
	 */
	public function chunk( int $after_id, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, host, status FROM {$this->table()} WHERE id > %d ORDER BY id ASC LIMIT %d", $after_id, $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Clears the status counts kept for this request (call after writing to the table directly).
	 */
	public static function forget_counts(): void {
		self::$status_counts = array();
	}

	/**
	 * Runs an UPDATE for a list of IDs.
	 *
	 * @param int[]             $ids    IDs.
	 * @param string            $set    SET clause with placeholders.
	 * @param array<int, mixed> $values Values for the SET clause.
	 * @param string            $extra  Extra fixed WHERE condition.
	 */
	private function update_many( array $ids, string $set, array $values, string $extra = '1=1' ): int {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( array() === $ids ) {
			return 0;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.NotPrepared -- own table; SET and extra are fixed strings from this class, $sql comes from prepare().
		self::forget_counts();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $set and $extra are fixed SQL fragments from the three callers in this class; every value is a placeholder.
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET {$set}, updated_at = %s WHERE id IN ({$placeholders}) AND {$extra}",
				array_merge( $values, array( self::time() ), $ids )
			)
		);
		// phpcs:enable
	}

	/**
	 * Published posts of the given types that no other post links to with an <a>.
	 *
	 * @param string[] $post_types Post types.
	 * @param int[]    $skip       Post IDs never reported.
	 * @return int[]
	 */
	public function published_posts_without_inbound_links( array $post_types, array $skip ): array {
		global $wpdb;
		if ( array() === $post_types ) {
			return array();
		}
		$instances = Schema::table( Schema::INSTANCES );
		$type_in   = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$skip      = self::ids( $skip );
		$skip[]    = 0; // No post has ID 0: keeps the NOT IN list valid when nothing is skipped.

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own tables; values prepared, IDs are integers.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				WHERE p.post_status = 'publish' AND p.post_type IN ({$type_in})
				AND p.ID NOT IN (" . implode( ', ', array_fill( 0, count( $skip ), '%d' ) ) . ")
				AND NOT EXISTS (
					SELECT 1 FROM {$this->table()} l
					INNER JOIN %i i ON i.link_id = l.id
					WHERE l.target_post_id = p.ID AND i.element = 'a' AND i.source_type = 'post' AND i.source_id <> p.ID
				)",
				array_merge( $post_types, $skip, array( $instances ) )
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Internal <a> links in posts whose target post is unknown (old slugs, redirects).
	 *
	 * @return array<int, array{url:string, final_url:string, source_id:int}>
	 */
	public function unresolved_internal_post_links(): array {
		global $wpdb;
		$instances = Schema::table( Schema::INSTANCES );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables, no input.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT l.url, l.final_url, i.source_id FROM {$this->table()} l INNER JOIN %i i ON i.link_id = l.id
				WHERE l.is_internal = 1 AND l.target_post_id IS NULL AND i.element = 'a' AND i.source_type = 'post'",
				$instances
			),
			ARRAY_A
		);
		// phpcs:enable
		return array_map(
			static function ( array $row ): array {
				return array(
					'url'       => (string) $row['url'],
					'final_url' => (string) $row['final_url'],
					'source_id' => (int) $row['source_id'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Recently broken links with one post that uses each.
	 *
	 * @param int $since Unix time; links that first failed earlier are left out.
	 * @param int $limit Maximum rows.
	 * @return array<int, array{url:string, post_id:int}>
	 */
	public function broken_since( int $since, int $limit ): array {
		global $wpdb;
		$instances = Schema::table( Schema::INSTANCES );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.url, ( SELECT i.source_id FROM %i i WHERE i.link_id = l.id AND i.source_type = 'post' LIMIT 1 ) AS post_id
				FROM {$this->table()} l WHERE l.status = %s AND ( l.first_failed_at IS NULL OR l.first_failed_at >= %s )
				ORDER BY l.first_failed_at DESC LIMIT %d",
				$instances,
				LinkStatus::BROKEN,
				self::time( $since ),
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable
		return array_map(
			static function ( array $row ): array {
				return array(
					'url'     => (string) $row['url'],
					'post_id' => (int) $row['post_id'],
				);
			},
			(array) $rows
		);
	}
}
