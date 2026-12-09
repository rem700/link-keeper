<?php
/**
 * Exclusion rules.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Unit;

use LinkKeeper\Checking\Exclusions;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Checking\Exclusions
 */
final class ExclusionsTest extends TestCase {

	public function test_domain_rule_covers_subdomains_only(): void {
		$rules = new Exclusions( array( 'www.Facebook.com', '' ) );
		$this->assertTrue( $rules->matches( 'https://facebook.com/x', 'facebook.com' ) );
		$this->assertTrue( $rules->matches( 'https://m.facebook.com/x', 'm.facebook.com' ) );
		$this->assertFalse( $rules->matches( 'https://notfacebook.com/x', 'notfacebook.com' ) );
	}

	public function test_pattern_rule(): void {
		$rules = new Exclusions( array( 'https://archive.org/details/*', '*.example.com/private*' ) );
		$this->assertTrue( $rules->matches( 'http://archive.org/details/abc', 'archive.org' ) );
		$this->assertFalse( $rules->matches( 'https://archive.org/web/abc', 'archive.org' ) );
		$this->assertTrue( $rules->matches( 'https://cdn.example.com/private/a.pdf', 'cdn.example.com' ) );
	}
}
