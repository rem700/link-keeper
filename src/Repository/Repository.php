<?php
/**
 * Shared helpers for the plugin's table classes.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Repository;

use LinkKeeper\Database\Schema;
use LinkKeeper\Support\Time;

defined( 'ABSPATH' ) || exit;

/**
 * Base class: the table name, IN() placeholders, time format and optional prepare().
 * Queries keep using the global $wpdb so that the WordPress database sniffs still see them.
 */
abstract class Repository {

	/**
	 * Table name without the site prefix (a Schema constant).
	 */
	protected const TABLE = '';

	/**
	 * This repository's table with the current site's prefix.
	 */
	protected function table(): string {
		return Schema::table( static::TABLE );
	}

	/**
	 * "%s, %s, %s" for an IN () list.
	 *
	 * @param array<int|string, mixed> $values Values the list will hold.
	 * @param string                   $format Placeholder.
	 */
	protected static function placeholders( array $values, string $format = '%s' ): string {
		return implode( ', ', array_fill( 0, count( $values ), $format ) );
	}

	/**
	 * Positive, unique integer IDs.
	 *
	 * @param array<int|string, mixed> $ids Raw IDs.
	 * @return int[]
	 */
	protected static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Stored time for a Unix time (now when omitted).
	 *
	 * @param int|null $timestamp Unix time.
	 */
	protected static function time( ?int $timestamp = null ): string {
		return Time::mysql( $timestamp );
	}

	/**
	 * Runs $wpdb->prepare() only when there are values (it warns on none).
	 *
	 * @param string             $sql    Query with placeholders.
	 * @param array<int, scalar> $params Values.
	 */
	protected static function prepare( string $sql, array $params ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- this is the prepare() call.
		return array() === $params ? $sql : (string) $wpdb->prepare( $sql, $params );
	}
}
