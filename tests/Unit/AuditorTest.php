<?php
/**
 * Alt text detection.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Unit;

use LinkKeeper\Audit\Auditor;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Audit\Auditor::images_without_alt
 */
final class AuditorTest extends TestCase {

	/**
	 * @dataProvider provide_images
	 *
	 * @param string                                    $html     Content.
	 * @param array<int, array{src:string, empty:bool}> $expected Result.
	 */
	public function test_images_without_alt( string $html, array $expected ): void {
		$this->assertSame( $expected, Auditor::images_without_alt( $html ) );
	}

	/**
	 * @return array<string, array{0:string, 1:array}>
	 */
	public function provide_images(): array {
		return array(
			'with alt'                 => array( '<img src="/a.jpg" alt="Dog">', array() ),
			'no alt'                   => array(
				'<img src="/a.jpg">',
				array(
					array(
						'src'   => '/a.jpg',
						'empty' => false,
					),
				),
			),
			'empty alt is decorative'  => array(
				'<p><img src="/d.png" alt=""></p>',
				array(
					array(
						'src'   => '/d.png',
						'empty' => true,
					),
				),
			),
			'boolean alt'              => array(
				'<img src="/d.png" alt>',
				array(
					array(
						'src'   => '/d.png',
						'empty' => true,
					),
				),
			),
			'whitespace alt'           => array(
				'<img src="/d.png" alt="  ">',
				array(
					array(
						'src'   => '/d.png',
						'empty' => true,
					),
				),
			),
			'only content of a link'   => array(
				'<a href="/x"><img src="/i.jpg" alt=""></a>',
				array(
					array(
						'src'   => '/i.jpg',
						'empty' => false,
					),
				),
			),
			'link with text'           => array(
				'<a href="/x"><img src="/i.jpg" alt=""> Read more</a>',
				array(
					array(
						'src'   => '/i.jpg',
						'empty' => true,
					),
				),
			),
			'link with a named image'  => array( '<a href="/x"><img src="/i.jpg" alt=""><img src="/j.jpg" alt="Cat"></a>', array(
				array(
					'src'   => '/i.jpg',
					'empty' => true,
				),
			) ),
			'no src'                   => array( '<img alt="">', array() ),
			'no images'                => array( '<p>Text</p>', array() ),
			'image in a comment'       => array( '<!-- <img src="/c.jpg"> -->', array() ),
		);
	}
}
