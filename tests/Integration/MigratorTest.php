<?php
/**
 * Schema migrations.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Database\Migrator;
use LinkKeeper\Database\Schema;
use LinkKeeper\Queue\Lock;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Database\Migrator
 * @covers \LinkKeeper\Database\Migrations\M001_Initial
 * @group ddl
 */
final class MigratorTest extends TestCase {

	public function tear_down(): void {
		$this->restore_schema();
		parent::tear_down();
	}

	public function test_all_tables_exist_and_version_is_current(): void {
		foreach ( Schema::all_tables() as $table ) {
			$this->assertTrue( Schema::table_exists( $table ), $table );
		}
		$this->assertSame( Migrator::target_version(), Migrator::current_version() );
		$this->assertFalse( Migrator::needs_migration() );
	}

	public function test_fresh_install_creates_tables(): void {
		global $wpdb;
		$this->allow_real_ddl();
		foreach ( Schema::all_tables() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore
		}
		delete_option( Migrator::VERSION_OPTION );

		$this->assertTrue( Migrator::migrate() );
		foreach ( Schema::all_tables() as $table ) {
			$this->assertTrue( Schema::table_exists( $table ), $table );
		}
		$this->assertNull( Migrator::last_error() );
	}

	public function test_running_again_keeps_data(): void {
		global $wpdb;
		$this->allow_real_ddl();
		$links = Schema::table( Schema::LINKS );
		$wpdb->insert(
			$links,
			array(
				'url_hash'   => sha1( 'https://keep.me/' ),
				'url'        => 'https://keep.me/',
				'created_at' => '2026-01-01 00:00:00',
				'updated_at' => '2026-01-01 00:00:00',
			)
		);

		delete_option( Migrator::VERSION_OPTION ); // Pretend an update re-runs all steps.
		$this->assertTrue( Migrator::migrate() );

		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE url = 'https://keep.me/'" ) ); // phpcs:ignore
		$wpdb->query( "DELETE FROM {$links} WHERE url = 'https://keep.me/'" ); // phpcs:ignore
	}

	public function test_does_not_run_while_another_request_migrates(): void {
		delete_option( Migrator::VERSION_OPTION );
		$other = new Lock( Migrator::LOCK_OPTION );
		$this->assertTrue( $other->acquire( 300 ) );

		$this->assertFalse( Migrator::migrate() );
		$this->assertSame( 0, Migrator::current_version() );

		$other->release();
		$this->assertTrue( Migrator::migrate() );
		$this->assertSame( Migrator::target_version(), Migrator::current_version() );
	}

	public function test_extraction_upgrade_marks_content_for_reindex(): void {
		$post_id = self::factory()->post->create( array( 'post_content' => "https://www.youtube.com/watch?v=dQw4w9WgXcQ" ) );
		$sources = new \LinkKeeper\Repository\SourceRepository();
		$this->run_queue();
		$this->assertSame( 0, $sources->state( 'post', $post_id ) );

		( new \LinkKeeper\Database\Migrations\M002_Reindex_Embeds() )->up();
		$this->assertSame( 1, $sources->state( 'post', $post_id ) );
	}

}
