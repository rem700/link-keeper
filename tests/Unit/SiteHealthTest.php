<?php
/**
 * Site Health verdict.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Unit;

use LinkKeeper\Health\SiteHealth;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Health\SiteHealth
 */
final class SiteHealthTest extends TestCase {

	private const NOW = 1800000000;

	/**
	 * Status figures.
	 *
	 * @param array<string, mixed> $over Overrides.
	 * @return array<string, mixed>
	 */
	private static function status( array $over = array() ): array {
		return array_merge(
			array(
				'paused'       => false,
				'posts_queued' => 0,
				'links_due'    => 0,
				'last_run'     => array( 'time' => self::NOW - 60 ),
				'next_run'     => self::NOW + 240,
			),
			$over
		);
	}

	public function test_empty_queue_is_good_even_without_recent_runs(): void {
		$this->assertSame( 'good', SiteHealth::verdict( self::status( array( 'last_run' => array( 'time' => self::NOW - DAY_IN_SECONDS ) ) ), 0, null, self::NOW ) );
	}

	public function test_backlog_with_recent_run_is_good(): void {
		$this->assertSame( 'good', SiteHealth::verdict( self::status( array( 'links_due' => 5 ) ), 0, null, self::NOW ) );
	}

	public function test_backlog_without_runs_for_long_is_stalled(): void {
		$status = self::status(
			array(
				'posts_queued' => 3,
				'last_run'     => array( 'time' => self::NOW - HOUR_IN_SECONDS ),
			)
		);
		$this->assertSame( 'stalled', SiteHealth::verdict( $status, 0, null, self::NOW ) );
	}

	public function test_never_run_is_stalled_only_when_first_run_is_long_overdue(): void {
		$fresh = self::status(
			array(
				'links_due' => 1,
				'last_run'  => null,
				'next_run'  => self::NOW - 60,
			)
		);
		$this->assertSame( 'good', SiteHealth::verdict( $fresh, 0, null, self::NOW ) );

		$overdue             = $fresh;
		$overdue['next_run'] = self::NOW - HOUR_IN_SECONDS;
		$this->assertSame( 'stalled', SiteHealth::verdict( $overdue, 0, null, self::NOW ) );
	}

	public function test_pause_overload_and_migration_take_priority(): void {
		$stalled = self::status(
			array(
				'links_due' => 1,
				'last_run'  => array( 'time' => self::NOW - DAY_IN_SECONDS ),
			)
		);
		$this->assertSame( 'paused', SiteHealth::verdict( array( 'paused' => true ) + $stalled, 0, null, self::NOW ) );
		$this->assertSame( 'overload', SiteHealth::verdict( array( 'paused' => true ) + $stalled, self::NOW + 60, null, self::NOW ) );
		$this->assertSame( 'migration', SiteHealth::verdict( $stalled, self::NOW + 60, array( 'message' => 'x' ), self::NOW ) );
	}

	public function test_registers_test_and_debug_section(): void {
		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) );
		$this->assertArrayHasKey( SiteHealth::TEST, $tests['direct'] );

		$result = call_user_func( $tests['direct'][ SiteHealth::TEST ]['test'] );
		$this->assertSame( SiteHealth::TEST, $result['test'] );
		$this->assertContains( $result['status'], array( 'good', 'recommended' ) );

		$info = apply_filters( 'debug_information', array() );
		$this->assertArrayHasKey( 'link-keeper', $info );
		$this->assertSame( LKEEPER_VERSION, $info['link-keeper']['fields']['version']['value'] );
	}
}
