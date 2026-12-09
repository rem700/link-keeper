<?php
/**
 * HTML changes for link fixes.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Unit;

use LinkKeeper\Extraction\UrlNormalizer;
use LinkKeeper\Fixing\ContentEditor;
use LinkKeeper\Fixing\LinkFixer;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Fixing\ContentEditor
 * @covers \LinkKeeper\Fixing\SpanProcessor
 */
final class ContentEditorTest extends TestCase {

	private const BASE = 'https://wardog.test/post/';
	private const OLD  = 'https://old.example/a';

	private ContentEditor $editor;

	public function set_up(): void {
		parent::set_up();
		$this->editor = new ContentEditor( new UrlNormalizer( 'https://wardog.test/' ) );
	}

	public function test_unlink_keeps_inner_html(): void {
		$html   = '<p>See <a href="https://old.example/a" target="_blank">the <em>old</em> page</a>, and <a href="https://keep.example/">keep</a>.</p>';
		$result = $this->editor->transform( $html, self::BASE, self::OLD, ContentEditor::UNLINK );

		$this->assertSame( '<p>See the <em>old</em> page, and <a href="https://keep.example/">keep</a>.</p>', $result['html'] );
		$this->assertSame( 1, $result['changed'] );
		$this->assertSame( array(), $result['skipped'] );
	}

	public function test_unlink_matches_normalized_url(): void {
		$html   = '<a href="HTTPS://Old.Example/a#part">x</a>';
		$result = $this->editor->transform( $html, self::BASE, self::OLD, ContentEditor::UNLINK );
		$this->assertSame( 'x', $result['html'] );
	}

	public function test_unlink_relative_link(): void {
		$result = $this->editor->transform( '<a href="../gone/">x</a>', self::BASE, 'https://wardog.test/gone/', ContentEditor::UNLINK );
		$this->assertSame( 'x', $result['html'] );
	}

	public function test_unlink_skips_buttons_media_and_embeds(): void {
		$html = '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link" href="https://old.example/a">Btn</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
			. '<img src="https://old.example/a" alt="">';

		$result = $this->editor->transform( $html, self::BASE, self::OLD, ContentEditor::UNLINK );

		$this->assertSame( $html, $result['html'] );
		$this->assertSame( 0, $result['changed'] );
		$this->assertContains( 'block:core/button', $result['skipped'] );
		$this->assertContains( 'media', $result['skipped'] );
	}

	public function test_replace_everywhere_with_escaping(): void {
		$html = '<!-- wp:embed {"url":"https://old.example/a","type":"rich"} --><figure class="wp-block-embed"><div class="wp-block-embed__wrapper">' . "\nhttps://old.example/a\n" . '</div></figure><!-- /wp:embed -->'
			. '<a href="https://old.example/a">link</a><img src="https://old.example/a" srcset="https://old.example/a 1x, https://old.example/b 2x">';

		$result = $this->editor->transform( $html, self::BASE, self::OLD, ContentEditor::REPLACE, 'https://new.example/?x=1&y=2' );

		$this->assertStringNotContainsString( 'old.example/a', $result['html'] );
		$this->assertStringContainsString( 'old.example/b 2x', $result['html'], 'Other srcset candidates stay.' );
		$this->assertStringContainsString( '"url":"https://new.example/?x=1' . chr( 92 ) . 'u0026y=2"', $result['html'], 'Block attributes use block JSON encoding.' );
		$this->assertStringContainsString( "\nhttps://new.example/?x=1&y=2\n", $result['html'] );
		$this->assertSame( 4, $result['changed'], 'Bare URL, href, src and srcset; the block JSON copy is not counted.' );
	}

	public function test_replace_keeps_the_anchor_of_each_spot(): void {
		$html = '<!-- wp:paragraph {"meta":"https://old.example/a#two"} --><p><a href="https://old.example/a#one">1</a> <a href="https://old.example/a#two">2</a> <a href="https://old.example/a">3</a></p><!-- /wp:paragraph -->';

		$result = $this->editor->transform( $html, self::BASE, self::OLD, ContentEditor::REPLACE, 'https://new.example/b' );

		$this->assertStringContainsString( 'href="https://new.example/b#one"', $result['html'] );
		$this->assertStringContainsString( 'href="https://new.example/b#two"', $result['html'] );
		$this->assertStringContainsString( 'href="https://new.example/b">3', $result['html'] );
		$this->assertStringContainsString( '"meta":"https://new.example/b#two"', $result['html'], 'Block attributes keep the anchor too.' );
		$this->assertSame( 3, $result['changed'] );
	}

	public function test_replace_uses_the_anchor_of_the_new_url_when_given(): void {
		$html   = '<a href="https://old.example/a#one">1</a>';
		$result = $this->editor->transform( $html, self::BASE, self::OLD, ContentEditor::REPLACE, 'https://new.example/b#top' );
		$this->assertSame( '<a href="https://new.example/b#top">1</a>', $result['html'] );
	}

	public function test_replace_leaves_other_links_and_text_alone(): void {
		$html   = '<p>https://old.example/a is mentioned in text. <a href="https://old.example/ab">other</a></p>';
		$result = $this->editor->transform( $html, self::BASE, self::OLD, ContentEditor::REPLACE, 'https://new.example/' );
		$this->assertSame( $html, $result['html'] );
		$this->assertSame( 0, $result['changed'] );
	}

	/**
	 * @dataProvider provide_new_urls
	 */
	public function test_sanitize_new_url( string $raw, ?string $expected ): void {
		$this->assertSame( $expected, LinkFixer::sanitize_new_url( $raw ) );
	}

	/**
	 * @return array<string, array{0:string, 1:string|null}>
	 */
	public function provide_new_urls(): array {
		return array(
			'https'      => array( 'https://new.example/a?b=1', 'https://new.example/a?b=1' ),
			'path'       => array( '/about/', '/about/' ),
			'javascript' => array( 'javascript:alert(1)', null ),
			'quote'      => array( 'https://x.example/"onmouseover=1', null ),
			'space'      => array( 'https://x.example/a b', null ),
			'relative'   => array( 'about/', null ),
			'empty'      => array( '  ', null ),
		);
	}
}
