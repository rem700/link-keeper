<?php
/**
 * Background lock.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Queue\Lock;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Queue\Lock
 */
final class LockTest extends TestCase {

	public function test_only_one_holder(): void {
		$first  = new Lock( 'lkeeper_test_lock' );
		$second = new Lock( 'lkeeper_test_lock' );

		$this->assertTrue( $first->acquire( 60 ) );
		$this->assertFalse( $second->acquire( 60 ) );

		$first->release();
		$this->assertTrue( $second->acquire( 60 ) );
		$second->release();
	}

	public function test_expired_lock_can_be_taken_over(): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => 'lkeeper_test_lock',
				'option_value' => ( time() - 10 ) . ':crashed',
				'autoload'     => 'off',
			)
		);

		$lock = new Lock( 'lkeeper_test_lock' );
		$this->assertTrue( $lock->acquire( 60 ) );
		$lock->release();
	}

	public function test_release_does_not_remove_foreign_lock(): void {
		$mine = new Lock( 'lkeeper_test_lock' );
		$mine->release(); // Never acquired: must be a no-op.

		$other = new Lock( 'lkeeper_test_lock' );
		$this->assertTrue( $other->acquire( 60 ) );
		$mine->release();
		$this->assertFalse( ( new Lock( 'lkeeper_test_lock' ) )->acquire( 60 ) );
		$other->release();
	}
}
