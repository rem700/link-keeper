<?php
/**
 * Base test case.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests;

use LinkKeeper\Database\Migrator;
use LinkKeeper\Plugin;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Settings\Options;

/**
 * Shared helpers.
 */
abstract class TestCase extends \WP_UnitTestCase {

	/**
	 * Resets settings before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->clear_locks();
		delete_option( Options::OPTION );
		Options::install();
	}

	/**
	 * Lets a test run real DDL (CREATE/DROP TABLE) instead of temporary tables.
	 */
	protected function allow_real_ddl(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Recreates plugin tables after a test that dropped them.
	 */
	protected function restore_schema(): void {
		$this->clear_locks();
		delete_option( Migrator::VERSION_OPTION );
		Migrator::migrate();
		// The DDL inside migrate() commits implicitly; commit the option changes
		// too, or the rollback would leave the tables without a schema version.
		self::commit_transaction();
	}

	/**
	 * Removes lock rows left behind by DDL tests.
	 *
	 * CREATE/DROP TABLE commits the test transaction implicitly, so a lock row
	 * inserted before the DDL survives while its DELETE is rolled back at the end
	 * of the test. The next migration would then see a "running" migration and stop.
	 */
	protected function clear_locks(): void {
		global $wpdb;
		foreach ( array( Migrator::LOCK_OPTION, Scheduler::LOCK_OPTION ) as $name ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			wp_cache_delete( $name, 'options' );
		}
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Runs background ticks until nothing is left to index.
	 */
	protected function run_queue(): void {
		$guard = 0;
		do {
			$result = Plugin::instance()->scheduler->tick();
			++$guard;
		} while ( is_array( $result ) && $result['indexed'] > 0 && $guard < 50 );
	}
}
