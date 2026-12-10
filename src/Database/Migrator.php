<?php
/**
 * Applies versioned migrations.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Database;

use LinkKeeper\Database\Migrations\M001_Initial;
use LinkKeeper\Database\Migrations\M002_Reindex_Embeds;
use LinkKeeper\Database\Migrations\M003_Content_Audit;
use LinkKeeper\Database\Migrations\Migration;
use LinkKeeper\Queue\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Forward-only migrations. The stored version is raised after every successful
 * step, so an interrupted upgrade resumes from where it stopped.
 */
final class Migrator {

	public const VERSION_OPTION = 'lkeeper_db_version';
	public const ERROR_OPTION   = 'lkeeper_migration_error';
	public const LOCK_OPTION    = 'lkeeper_migration_lock';

	/**
	 * Version => migration class. Never change or remove an entry once released.
	 *
	 * @return array<int, class-string<Migration>>
	 */
	public static function migrations(): array {
		return array(
			1 => M001_Initial::class,
			2 => M002_Reindex_Embeds::class,
			3 => M003_Content_Audit::class,
		);
	}

	/**
	 * Schema version the code expects.
	 */
	public static function target_version(): int {
		return (int) max( array_keys( self::migrations() ) );
	}

	/**
	 * Schema version stored in the database.
	 */
	public static function current_version(): int {
		return (int) get_option( self::VERSION_OPTION, 0 );
	}

	/**
	 * Whether migrations are pending.
	 */
	public static function needs_migration(): bool {
		return self::current_version() < self::target_version();
	}

	/**
	 * Runs pending migrations.
	 *
	 * @return bool True when the schema is up to date, false when locked by another request or failed.
	 */
	public static function migrate(): bool {
		if ( ! self::needs_migration() ) {
			return true;
		}

		$lock = new Lock( self::LOCK_OPTION );
		if ( ! $lock->acquire( 300 ) ) {
			return false;
		}

		try {
			foreach ( self::migrations() as $version => $class ) {
				if ( $version <= self::current_version() ) {
					continue;
				}
				try {
					/**
					 * Migration step.
					 *
					 * @var Migration $migration
					 */
					$migration = new $class();
					$migration->up();
				} catch ( \Throwable $e ) {
					update_option(
						self::ERROR_OPTION,
						array(
							'version' => $version,
							'message' => $e->getMessage(),
							'time'    => time(),
						),
						false
					);
					return false;
				}
				update_option( self::VERSION_OPTION, $version, false );
			}
			delete_option( self::ERROR_OPTION );
			return true;
		} finally {
			$lock->release();
		}
	}

	/**
	 * Last migration error, if any.
	 *
	 * @return array{version:int,message:string,time:int}|null
	 */
	public static function last_error(): ?array {
		$error = get_option( self::ERROR_OPTION, null );
		return is_array( $error ) ? $error : null;
	}
}
