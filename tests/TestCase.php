<?php
/**
 * Base test case.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests;

use LinkKeeper\Database\Migrator;
use LinkKeeper\Plugin;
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
		delete_option( Migrator::VERSION_OPTION );
		Migrator::migrate();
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
