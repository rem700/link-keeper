<?php
/**
 * URL normalization.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Unit;

use LinkKeeper\Extraction\UrlNormalizer;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Extraction\UrlNormalizer
 */
final class UrlNormalizerTest extends TestCase {

	private const BASE = 'https://wardog.test/blog/post-1/';

	/**
	 * Cases: raw => expected.
	 *
	 * @return array<string, array{0:string, 1:string|null}>
	 */
	public function provide_urls(): array {
		return array(
			'parent relative'      => array( '../about/', 'https://wardog.test/blog/about/' ),
			'root relative'        => array( '/x?a=1#frag', 'https://wardog.test/x?a=1' ),
			'case and default port' => array( 'HTTPS://Archive.ORG:443/a b', 'https://archive.org/a%20b' ),
			'protocol relative'    => array( '//cdn.example.com/i.png', 'https://cdn.example.com/i.png' ),
			'query only'           => array( '?p=2', 'https://wardog.test/blog/post-1/?p=2' ),
			'file relative'        => array( 'img.jpg', 'https://wardog.test/blog/post-1/img.jpg' ),
			'dot segments'         => array( './a/./b/../c', 'https://wardog.test/blog/post-1/a/c' ),
			'empty path'           => array( 'http://example.com', 'http://example.com/' ),
			'custom port kept'     => array( 'http://Ex.com:8080/', 'http://ex.com:8080/' ),
			'whitespace trimmed'   => array( "  https://a.com/x \n", 'https://a.com/x' ),
			'mailto skipped'       => array( 'mailto:a@b.c', null ),
			'tel skipped'          => array( 'tel:+361234', null ),
			'javascript skipped'   => array( 'javascript:void(0)', null ),
			'data skipped'         => array( 'data:image/png;base64,AAA', null ),
			'fragment only'        => array( '#top', null ),
			'empty'                => array( '', null ),
		);
	}

	/**
	 * @dataProvider provide_urls
	 *
	 * @param string      $raw      Input.
	 * @param string|null $expected Output.
	 */
	public function test_normalize( string $raw, ?string $expected ): void {
		$normalizer = new UrlNormalizer( 'https://wardog.test/' );
		$this->assertSame( $expected, $normalizer->normalize( $raw, self::BASE ) );
	}

	public function test_internal_detection_ignores_www(): void {
		$normalizer = new UrlNormalizer( 'https://wardog.test/' );
		$this->assertTrue( $normalizer->is_internal( 'https://wardog.test/a' ) );
		$this->assertTrue( $normalizer->is_internal( 'http://www.wardog.test/a' ) );
		$this->assertFalse( $normalizer->is_internal( 'https://archive.org/a' ) );
		$this->assertFalse( $normalizer->is_internal( 'https://notwardog.test/a' ) );
	}

	public function test_hash_is_stable_sha1(): void {
		$this->assertSame( sha1( 'https://a.com/' ), UrlNormalizer::hash( 'https://a.com/' ) );
	}
}
