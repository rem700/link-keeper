<?php
/**
 * Small shared helpers: time format, site loop, check results.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Unit;

use LinkKeeper\Checking\CheckResult;
use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Support\Sites;
use LinkKeeper\Support\Time;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Support\Time
 * @covers \LinkKeeper\Support\Sites
 * @covers \LinkKeeper\Checking\CheckResult
 */
final class SupportTest extends TestCase {

	public function test_time_round_trip_is_utc(): void {
		$this->assertSame( '2026-12-12 13:00:00', Time::mysql( 1797080400 ) );
		$this->assertSame( 1797080400, Time::from_mysql( '2026-12-12 13:00:00' ) );
		$this->assertSame( 0, Time::from_mysql( null ) );
		$this->assertSame( 0, Time::from_mysql( '' ) );
	}

	public function test_sites_each_runs_once_on_a_single_site(): void {
		$calls = 0;
		Sites::each(
			static function () use ( &$calls ): void {
				++$calls;
			}
		);
		$this->assertSame( 1, $calls );
	}

	public function test_local_result_is_definitive(): void {
		$result = CheckResult::local( LinkStatus::BROKEN, 'file_missing' );
		$this->assertTrue( $result->definitive );
		$this->assertSame( 'file_missing', $result->error_code );
		$this->assertSame( 0, $result->response_ms );
		$this->assertFalse( $result->is_deferred() );
	}

	public function test_deferred_result(): void {
		$result = CheckResult::deferred();
		$this->assertTrue( $result->is_deferred() );
		$this->assertSame( LinkStatus::PENDING, $result->category );
		$this->assertFalse( $result->is_success() );
	}
}
