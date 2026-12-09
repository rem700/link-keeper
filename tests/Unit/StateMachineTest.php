<?php
/**
 * State transitions.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Unit;

use LinkKeeper\Checking\CheckResult;
use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Checking\StateMachine;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Checking\StateMachine
 */
final class StateMachineTest extends TestCase {

	private const NOW = 1800000000;

	private StateMachine $machine;

	public function set_up(): void {
		parent::set_up();
		$this->machine = new StateMachine( 2, 24, 14, 3 );
	}

	private function fresh(): array {
		return array(
			'status'          => LinkStatus::PENDING,
			'fail_count'      => 0,
			'first_failed_at' => null,
			'check_count'     => 0,
		);
	}

	public function test_first_failure_is_only_suspect(): void {
		$fields = $this->machine->apply( $this->fresh(), new CheckResult( LinkStatus::BROKEN, 404, 'http_404' ), self::NOW );

		$this->assertSame( LinkStatus::SUSPECT, $fields['status'] );
		$this->assertSame( 1, $fields['fail_count'] );
		$this->assertSame( StateMachine::time( self::NOW + DAY_IN_SECONDS ), $fields['next_check_at'] );
		$this->assertSame( StateMachine::time( self::NOW ), $fields['first_failed_at'] );
		$this->assertNull( $fields['claimed_until'] );
	}

	public function test_second_failure_is_final_with_latest_category(): void {
		$first  = $this->machine->apply( $this->fresh(), new CheckResult( LinkStatus::TIMEOUT, null, 'timeout' ), self::NOW );
		$second = $this->machine->apply( $first, new CheckResult( LinkStatus::BROKEN, 404, 'http_404' ), self::NOW + DAY_IN_SECONDS );

		$this->assertSame( LinkStatus::BROKEN, $second['status'] );
		$this->assertSame( 2, $second['fail_count'] );
		$this->assertSame( $first['first_failed_at'], $second['first_failed_at'] );
		$this->assertSame( StateMachine::time( self::NOW + 4 * DAY_IN_SECONDS ), $second['next_check_at'] );
		$this->assertSame( 2, $second['check_count'] );
	}

	public function test_success_resets_failures(): void {
		$suspect = $this->machine->apply( $this->fresh(), new CheckResult( LinkStatus::MANUAL, 503, 'http_503' ), self::NOW );
		$ok      = $this->machine->apply( $suspect, new CheckResult( LinkStatus::OK, 200 ), self::NOW + 10 );

		$this->assertSame( LinkStatus::OK, $ok['status'] );
		$this->assertSame( 0, $ok['fail_count'] );
		$this->assertNull( $ok['first_failed_at'] );
		$this->assertSame( StateMachine::time( self::NOW + 10 + 14 * DAY_IN_SECONDS ), $ok['next_check_at'] );
	}

	public function test_redirect_keeps_final_url(): void {
		$fields = $this->machine->apply( $this->fresh(), new CheckResult( LinkStatus::REDIRECT, 200, null, 'https://new.example/', 1 ), self::NOW );
		$this->assertSame( LinkStatus::REDIRECT, $fields['status'] );
		$this->assertSame( 'https://new.example/', $fields['final_url'] );
	}

	public function test_definitive_failure_is_final_at_once(): void {
		$fields = $this->machine->apply( $this->fresh(), new CheckResult( LinkStatus::BROKEN, null, 'file_missing', null, 0, 0, null, true ), self::NOW );
		$this->assertSame( LinkStatus::BROKEN, $fields['status'] );
	}

	public function test_retry_after_postpones_repeat(): void {
		$fields = $this->machine->apply( $this->fresh(), new CheckResult( LinkStatus::MANUAL, 429, 'http_429', null, 0, 0, 3 * DAY_IN_SECONDS ), self::NOW );
		$this->assertSame( StateMachine::time( self::NOW + 3 * DAY_IN_SECONDS ), $fields['next_check_at'] );
	}

	public function test_broken_link_that_recovers_becomes_ok(): void {
		$broken = array(
			'status'          => LinkStatus::BROKEN,
			'fail_count'      => 2,
			'first_failed_at' => '2027-01-01 00:00:00',
			'check_count'     => 5,
		);
		$this->assertSame( LinkStatus::OK, $this->machine->apply( $broken, new CheckResult( LinkStatus::OK, 200 ), self::NOW )['status'] );
	}

	public function test_attempts_never_below_two(): void {
		$machine = new StateMachine( 1, 24, 14, 3 );
		$fields  = $machine->apply( $this->fresh(), new CheckResult( LinkStatus::BROKEN, 404 ), self::NOW );
		$this->assertSame( LinkStatus::SUSPECT, $fields['status'] );
	}
}
