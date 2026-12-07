<?php
/**
 * Uninstall cleanup.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Database\Migrator;
use LinkKeeper\Database\Schema;
use LinkKeeper\Database\Uninstaller;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Settings\Options;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Database\Uninstaller
 * @group ddl
 */
final class UninstallerTest extends TestCase {

	public function tear_down(): void {
		$this->restore_schema();
		parent::tear_down();
	}

	public function test_removes_tables_options_and_cron(): void {
		$this->allow_real_ddl();
		Scheduler::ensure_scheduled();
		$post_id = self::factory()->post->create( array( 'post_content' => '<a href="https://a.com/">a</a>' ) );

		$this->assertTrue( Uninstaller::uninstall_site() );

		foreach ( Schema::all_tables() as $table ) {
			$this->assertFalse( Schema::table_exists( $table ), $table );
		}
		$this->assertFalse( get_option( Options::OPTION ) );
		$this->assertFalse( get_option( Migrator::VERSION_OPTION ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK ) );
		$this->assertStringContainsString( 'https://a.com/', get_post( $post_id )->post_content, 'Content is never touched.' );
	}

	public function test_keeps_data_when_asked(): void {
		$this->allow_real_ddl();
		( new Options() )->update( array( 'keep_data_on_uninstall' => true ) );

		$this->assertFalse( Uninstaller::uninstall_site() );

		foreach ( Schema::all_tables() as $table ) {
			$this->assertTrue( Schema::table_exists( $table ), $table );
		}
		$this->assertNotFalse( get_option( Migrator::VERSION_OPTION ) );
	}
}
