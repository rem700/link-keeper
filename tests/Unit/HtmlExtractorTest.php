<?php
/**
 * HTML extraction.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Unit;

use LinkKeeper\Extraction\HtmlExtractor;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Extraction\HtmlExtractor
 */
final class HtmlExtractorTest extends TestCase {

	public function test_extracts_links_images_iframes_from_block_markup(): void {
		$html = '<!-- wp:paragraph --><p>See <a href="https://a.com/x">the <strong>archive</strong>  page</a> and <a href="/local">local</a>.</p><!-- /wp:paragraph -->'
			. '<!-- wp:image --><figure class="wp-block-image"><img src="/i.jpg" srcset="/i-300.jpg 300w, /i-600.jpg 600w" alt="dog"></figure><!-- /wp:image -->'
			. '<!-- wp:embed --><iframe src="https://www.youtube.com/embed/xyz"></iframe><!-- /wp:embed -->';

		$items = ( new HtmlExtractor() )->extract( $html );

		$this->assertSame(
			array( 'https://a.com/x', '/local', '/i.jpg', '/i-300.jpg', '/i-600.jpg', 'https://www.youtube.com/embed/xyz' ),
			array_column( $items, 'raw_url' )
		);
		$this->assertSame( array( 'a', 'a', 'img', 'img', 'img', 'iframe' ), array_column( $items, 'element' ) );
		$this->assertSame( array( 'href', 'href', 'src', 'srcset', 'srcset', 'src' ), array_column( $items, 'attr' ) );
		$this->assertSame( 'the archive page', $items[0]['anchor_text'] );
		$this->assertSame( array( 0, 1, 2, 3, 4, 5 ), array_column( $items, 'occurrence' ) );
	}

	public function test_classic_editor_html_and_entities(): void {
		$items = ( new HtmlExtractor() )->extract( "<p>Text <a href='https://a.com/?a=1&amp;b=2'>link</a></p>\n<a href=https://b.com>b</a>" );
		$this->assertSame( array( 'https://a.com/?a=1&b=2', 'https://b.com' ), array_column( $items, 'raw_url' ) );
	}

	public function test_skips_comments_scripts_and_empty_hrefs(): void {
		$html  = '<!-- <a href="https://commented.out/">x</a> -->'
			. '<script>var s = "<a href=\'https://in-script.com\'>";</script>'
			. '<a name="anchor">no href</a><a href="">empty</a><a href="https://kept.com">kept</a>';
		$items = ( new HtmlExtractor() )->extract( $html );
		$this->assertSame( array( 'https://kept.com' ), array_column( $items, 'raw_url' ) );
		$this->assertSame( 'kept', $items[0]['anchor_text'] );
	}

	public function test_image_alt_is_used_as_anchor_for_image_links(): void {
		$items = ( new HtmlExtractor() )->extract( '<a href="https://b.com"><img src="/c.jpg" alt="Card"></a>' );
		$this->assertSame( 'Card', $items[0]['anchor_text'] );
		$this->assertSame( '/c.jpg', $items[1]['raw_url'] );
	}

	public function test_unclosed_link_is_closed_by_next_link(): void {
		$items = ( new HtmlExtractor() )->extract( '<a href="https://one.com">one <a href="https://two.com">two</a>' );
		$this->assertSame( 'one', $items[0]['anchor_text'] );
		$this->assertSame( 'two', $items[1]['anchor_text'] );
	}

	public function test_anchor_text_is_truncated(): void {
		$items = ( new HtmlExtractor() )->extract( '<a href="https://a.com">' . str_repeat( 'я', 400 ) . '</a>' );
		$this->assertSame( 255, mb_strlen( $items[0]['anchor_text'] ) );
	}

	public function test_empty_html(): void {
		$this->assertSame( array(), ( new HtmlExtractor() )->extract( "  \n" ) );
	}

	public function test_srcset_parsing(): void {
		$this->assertSame( array( 'a.jpg', 'b.jpg' ), HtmlExtractor::parse_srcset( 'a.jpg 1x, b.jpg 2x' ) );
		$this->assertSame( array( 'a.jpg', 'b.jpg' ), HtmlExtractor::parse_srcset( 'a.jpg 1x,b.jpg 2x' ) );
		$this->assertSame(
			array( 'data:image/png;base64,AAA,BBB', 'b.jpg' ),
			HtmlExtractor::parse_srcset( 'data:image/png;base64,AAA,BBB 1x, b.jpg 2x' )
		);
	}

	public function test_bare_urls_on_their_own_line_are_embeds(): void {
		$html  = "<p>Intro text https://not-alone.example/x here.</p>\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n\n"
			. '<!-- wp:embed {"url":"https://youtu.be/abcdefghijk"} --><figure class="wp-block-embed"><div class="wp-block-embed__wrapper">' . "\nhttps://youtu.be/abcdefghijk\n" . '</div></figure><!-- /wp:embed -->'
			. '<p><a href="https://linked.example/">https://linked.example/</a></p>';
		$items = ( new HtmlExtractor() )->extract( $html );

		$this->assertSame(
			array( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://youtu.be/abcdefghijk', 'https://linked.example/' ),
			array_column( $items, 'raw_url' )
		);
		$this->assertSame( array( 'embed', 'embed', 'a' ), array_column( $items, 'element' ) );
	}

}
