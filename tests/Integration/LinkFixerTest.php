<?php
/**
 * Applying link fixes to posts and comments.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Fixing\LinkFixer;
use LinkKeeper\Plugin;
use LinkKeeper\Repository\InstanceRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Fixing\LinkFixer
 */
final class LinkFixerTest extends TestCase {

	private LinkRepository $links;

	private LinkFixer $fixer;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->links = new LinkRepository();
		$this->fixer = Plugin::instance()->fixer();
		// Revisions are on in the default test config; make sure.
		add_filter( 'wp_revisions_to_keep', static fn() => 10 );
	}

	private function link_id( string $url ): int {
		$row = $this->links->find_by_url( $url );
		$this->assertNotNull( $row, "Link $url is indexed." );
		return (int) $row['id'];
	}

	public function test_preview_changes_nothing(): void {
		$html = '<p><a href="https://gone.example/x">gone</a></p>';
		$id   = self::factory()->post->create( array( 'post_content' => $html ) );
		$this->run_queue();

		$plan = $this->fixer->plan( array( $this->link_id( 'https://gone.example/x' ) ), LinkFixer::OP_UNLINK );

		$this->assertCount( 1, $plan );
		$this->assertSame( 1, $plan[0]['changed'] );
		$this->assertStringContainsString( 'gone.example', $plan[0]['before'] );
		$this->assertStringNotContainsString( 'gone.example', $plan[0]['after'] );
		$this->assertSame( $html, get_post( $id )->post_content );
	}

	public function test_unlink_saves_revision_and_reindexes(): void {
		$id = self::factory()->post->create( array( 'post_content' => '<p><a href="https://gone.example/x">gone</a> <a href="https://ok.example/">ok</a></p>' ) );
		$this->run_queue();
		$link_id = $this->link_id( 'https://gone.example/x' );
		$before  = count( wp_get_post_revisions( $id ) );

		$result = $this->fixer->apply( array( $link_id ), LinkFixer::OP_UNLINK );

		$this->assertTrue( $result[0]['saved'] );
		$this->assertSame( '<p>gone <a href="https://ok.example/">ok</a></p>', get_post( $id )->post_content );
		$this->assertGreaterThan( $before, count( wp_get_post_revisions( $id ) ), 'A revision allows undo.' );
		$this->assertNull( $this->links->find( $link_id ), 'The removed link is no longer stored.' );
		$this->assertCount( 1, ( new InstanceRepository() )->for_source( 'post', $id ) );
	}

	public function test_replace_in_several_posts_and_block_attributes(): void {
		$embed = '<!-- wp:embed {"url":"https://old.example/v","type":"video"} --><figure class="wp-block-embed"><div class="wp-block-embed__wrapper">' . "\nhttps://old.example/v\n" . '</div></figure><!-- /wp:embed -->';
		$one   = self::factory()->post->create( array( 'post_content' => $embed ) );
		$two   = self::factory()->post->create( array( 'post_content' => '<a href="https://old.example/v">v</a>' ) );
		$this->run_queue();

		$result = $this->fixer->apply( array( $this->link_id( 'https://old.example/v' ) ), LinkFixer::OP_REPLACE, 'https://new.example/v' );

		$this->assertCount( 2, $result );
		$this->assertStringNotContainsString( 'old.example', get_post( $one )->post_content );
		$this->assertStringContainsString( '"url":"https://new.example/v"', get_post( $one )->post_content );
		$this->assertSame( '<a href="https://new.example/v">v</a>', get_post( $two )->post_content );
		$this->assertNotNull( $this->links->find_by_url( 'https://new.example/v' ) );
	}

	public function test_final_url_of_redirect(): void {
		$this->http_routes['https://moved.example/'] = self::response( 301, array( 'location' => 'https://elsewhere.example/new' ) );
		$id = self::factory()->post->create( array( 'post_content' => '<a href="https://moved.example/old">m</a>' ) );
		$this->run_queue();
		$row = $this->links->find_by_url( 'https://moved.example/old' );
		$this->assertSame( 'https://elsewhere.example/new', $row['final_url'] );

		$this->fixer->apply( array( (int) $row['id'] ), LinkFixer::OP_FINAL );

		$this->assertSame( '<a href="https://elsewhere.example/new">m</a>', get_post( $id )->post_content );
	}

	public function test_invalid_replacement_is_refused(): void {
		$id = self::factory()->post->create( array( 'post_content' => '<a href="https://old.example/">o</a>' ) );
		$this->run_queue();

		$result = $this->fixer->apply( array( $this->link_id( 'https://old.example/' ) ), LinkFixer::OP_REPLACE, 'javascript:alert(1)' );

		$this->assertSame( 'invalid_url', $result[0]['error'] );
		$this->assertSame( '<a href="https://old.example/">o</a>', get_post( $id )->post_content );
	}

	public function test_button_is_not_unlinked(): void {
		$html = '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://gone.example/b">Buy</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
		$id   = self::factory()->post->create( array( 'post_content' => $html ) );
		$this->run_queue();

		$result = $this->fixer->apply( array( $this->link_id( 'https://gone.example/b' ) ), LinkFixer::OP_UNLINK );

		$this->assertFalse( $result[0]['saved'] );
		$this->assertContains( 'block:core/button', $result[0]['skipped'] );
		$this->assertSame( $html, get_post( $id )->post_content );
	}

	public function test_iframe_kept_for_user_without_unfiltered_html(): void {
		$editor = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $editor );
		if ( current_user_can( 'unfiltered_html' ) ) {
			$this->markTestSkipped( 'Authors have unfiltered_html on this install.' );
		}
		kses_init_filters();
		$html = '<iframe src="https://video.example/e"></iframe><a href="https://gone.example/x">gone</a>';
		$id   = self::factory()->post->create( array( 'post_content' => $html ) );
		// Store the iframe as an admin would have.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => $html ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		Plugin::instance()->indexer->index_source( 'post', $id );

		$this->fixer->apply( array( $this->link_id( 'https://gone.example/x' ) ), LinkFixer::OP_UNLINK );

		$this->assertSame( '<iframe src="https://video.example/e"></iframe>gone', get_post( $id )->post_content );
		kses_remove_filters();
	}

	public function test_comment_link_is_fixed(): void {
		Plugin::instance()->options->update( array( 'scan_comments' => true ) );
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post,
				'comment_content'  => 'My site: <a href="https://spam.example/">here</a>',
				'comment_approved' => 1,
			)
		);
		$this->run_queue();

		$result = $this->fixer->apply( array( $this->link_id( 'https://spam.example/' ) ), LinkFixer::OP_UNLINK );

		$this->assertTrue( $result[0]['saved'] );
		$this->assertSame( 'My site: here', get_comment( $comment )->comment_content );
	}

	public function test_diff_snippet_is_short(): void {
		$before = str_repeat( 'a', 500 ) . '<a href="x">t</a>' . str_repeat( 'b', 500 );
		$after  = str_repeat( 'a', 500 ) . 't' . str_repeat( 'b', 500 );
		list( $b, $a ) = LinkFixer::diff_snippet( $before, $after );
		$this->assertLessThan( 200, strlen( $b ) );
		$this->assertStringContainsString( '<a href="x">t</a>', $b );
		$this->assertStringStartsWith( '…', $a );
	}

	public function test_diff_snippet_does_not_split_cyrillic_letters(): void {
		$tail   = ' и текстом ' . str_repeat( 'ж', 100 );
		$before = 'абзац <a href="https://old.example/">ссылка</a>' . $tail;
		$after  = 'абзац <a href="https://new.example/">ссылка</a>' . $tail;
		foreach ( LinkFixer::diff_snippet( $before, $after ) as $snippet ) {
			$this->assertTrue( mb_check_encoding( $snippet, 'UTF-8' ) );
			$this->assertStringNotContainsString( '?', $snippet );
		}

		$long = str_repeat( 'я', 400 );
		foreach ( LinkFixer::diff_snippet( $long . '<a href="x">t</a>' . $long, $long . 't' . $long ) as $snippet ) {
			$this->assertTrue( mb_check_encoding( $snippet, 'UTF-8' ) );
			$this->assertStringNotContainsString( '?', $snippet );
		}
	}

	public function test_source_refuses_to_save_over_a_newer_edit(): void {
		$id     = self::factory()->post->create( array( 'post_content' => 'one' ) );
		$source = Plugin::instance()->indexer->source( 'post' );
		$loaded = $source->load( $id );

		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2000-01-01 00:00:00' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB

		$this->assertSame( 'changed_meanwhile', $source->save( $id, 'two', $loaded['version'] ) );
		$this->assertSame( 'one', get_post_field( 'post_content', $id, 'raw' ) );
	}

	public function test_comment_source_refuses_to_save_over_a_newer_edit(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post,
				'comment_content' => 'one',
			)
		);
		$source  = Plugin::instance()->indexer->source( 'comment' );
		$loaded  = $source->load( $comment );
		wp_update_comment(
			array(
				'comment_ID'      => $comment,
				'comment_content' => 'changed',
			)
		);

		$this->assertSame( 'changed_meanwhile', $source->save( $comment, 'two', $loaded['version'] ) );
		$this->assertNull( $source->save( $comment, 'three', md5( 'changed' ) ) );
		$this->assertSame( 'three', get_comment( $comment )->comment_content );
	}
}
