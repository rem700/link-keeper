<?php
/**
 * Atomic lock with expiry, stored in wp_options.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Uses INSERT IGNORE / compare-and-swap UPDATE, so two requests can never both
 * get the lock. A lock left by a crashed request expires after its TTL.
 */
final class Lock {

	/**
	 * Option name.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Value written by this instance, used to release only our own lock.
	 *
	 * @var string|null
	 */
	private ?string $token = null;

	/**
	 * Constructor.
	 *
	 * @param string $name Option name used for the lock.
	 */
	public function __construct( string $name ) {
		$this->name = $name;
	}

	/**
	 * Tries to take the lock.
	 *
	 * @param int $ttl Seconds until the lock expires on its own.
	 */
	public function acquire( int $ttl ): bool {
		global $wpdb;

		$token = ( time() + $ttl ) . ':' . wp_generate_password( 12, false );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic lock, cache is cleared below.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				$this->name,
				$token
			)
		);
		$this->flush_cache();

		if ( 1 === (int) $inserted ) {
			$this->token = $token;
			return true;
		}

		// Lock exists: take it over only if it has expired (compare-and-swap on the old value).
		$current = $this->current_value();
		if ( null === $current || $this->expiry( $current ) >= time() ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic compare-and-swap.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$token,
				$this->name,
				$current
			)
		);
		$this->flush_cache();

		if ( 1 === (int) $updated ) {
			$this->token = $token;
			return true;
		}
		return false;
	}

	/**
	 * Releases the lock if we hold it.
	 */
	public function release(): void {
		global $wpdb;
		if ( null === $this->token ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- delete only our own token.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$this->name,
				$this->token
			)
		);
		$this->token = null;
		$this->flush_cache();
	}

	/**
	 * Whether this instance holds the lock.
	 */
	public function is_held(): bool {
		return null !== $this->token;
	}

	/**
	 * Reads the raw lock value, bypassing the object cache.
	 */
	private function current_value(): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- must bypass cache.
		$value = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->name )
		);
		return null === $value ? null : (string) $value;
	}

	/**
	 * Expiry timestamp from a stored value.
	 *
	 * @param string $value Stored value "expiry:random".
	 */
	private function expiry( string $value ): int {
		return (int) strtok( $value, ':' );
	}

	/**
	 * Clears option caches so get_option() sees the real state.
	 */
	private function flush_cache(): void {
		wp_cache_delete( $this->name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}
}
