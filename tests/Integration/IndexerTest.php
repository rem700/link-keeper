<?php
/**
 * Indexing of posts and comments.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Plugin;
use LinkKeeper\Queue\Lock;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Repository\InstanceRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\SourceRepository;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Extraction\Indexer
 * @covers \LinkKeeper\Queue\Scheduler
 * @covers \LinkKeeper\Repository\SourceRepository
 * @covers \LinkKeeper\Repository\LinkRepository
 * @covers \LinkKeeper\Repository\InstanceRepository
 */
final class IndexerTest extends TestCase {

	private SourceRepository $sources;
	private InstanceRepository $instances;
	private LinkRepository $links;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->sources   = new SourceRepository();
		$this->instances = new InstanceRepository();
		$this->links     = new LinkRepository();
	}

	public function test_saving_only_marks_dirty_and_tick_indexes(): void {
		$post_id = self::factory()->post->create( array( 'post_content' => '<a href="https://archive.org/old">old</a>' ) );

		$this->assertSame( SourceRepository::DIRTY, $this->sources->state( 'post', $post_id ) );
		$this->assertSame( array(), $this->instances->for_source( 'post', $post_id ), 'Nothing is indexed during save.' );

		$this->run_queue();

		$this->assertSame( SourceRepository::CLEAN, $this->sources->state( 'post', $post_id ) );
		$rows = $this->instances->for_source( 'post', $post_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'https://archive.org/old', $rows[0]['url'] );
		$this->assertSame( 'old', $rows[0]['anchor_text'] );
	}

	public function test_same_url_is_stored_once_and_internal_target_is_resolved(): void {
		$target  = self::factory()->post->create( array( 'post_name' => 'target-post' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<a href="https://a.com/x">1</a> <a href="https://a.com/x#part">2</a> <a href="/target-post/">t</a>',
			)
		);
		$this->run_queue();

		$rows = $this->instances->for_source( 'post', $post_id );
		$this->assertCount( 3, $rows );
		$this->assertCount( 2, array_unique( array_column( $rows, 'link_id' ) ) );

		$internal = $this->links->find_by_url( home_url( '/target-post/' ) );
		$this->assertNotNull( $internal );
		$this->assertSame( '1', (string) $internal['is_internal'] );
		$this->assertSame( (string) $target, (string) $internal['target_post_id'] );
		// Since stage 2 the same tick also checks links; internal ones are resolved locally.
		$this->assertSame( \LinkKeeper\Checking\LinkStatus::OK, $internal['status'] );
	}

	public function test_linked_image_and_its_sized_variant_resolve_to_attachment(): void {
		$attachment = self::factory()->attachment->create_object(
			array(
				'file'           => '2015/02/guard-dog.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$uploads    = wp_get_upload_dir()['baseurl'];
		$post_id    = self::factory()->post->create(
			array(
				'post_content' => '<a href="' . $uploads . '/2015/02/guard-dog.jpg"><img src="' . $uploads . '/2015/02/guard-dog-195x300.jpg" alt="dog"></a>',
			)
		);
		$this->run_queue();

		$this->assertCount( 2, $this->instances->for_source( 'post', $post_id ) );
		foreach ( array( '/2015/02/guard-dog.jpg', '/2015/02/guard-dog-195x300.jpg' ) as $file ) {
			$link = $this->links->find_by_url( $uploads . $file );
			$this->assertNotNull( $link, $file );
			$this->assertSame( (string) $attachment, (string) $link['target_post_id'], $file );
		}
	}

	public function test_update_replaces_instances_and_removes_unused_urls(): void {
		$post_id = self::factory()->post->create( array( 'post_content' => '<a href="https://gone.example/">x</a>' ) );
		$this->run_queue();

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<a href="https://new.example/">y</a>',
			)
		);
		$this->run_queue();

		$rows = $this->instances->for_source( 'post', $post_id );
		$this->assertSame( array( 'https://new.example/' ), array_column( $rows, 'url' ) );
		$this->assertNull( $this->links->find_by_url( 'https://gone.example/' ) );
	}

	public function test_url_used_in_two_posts_survives_removal_from_one(): void {
		$first  = self::factory()->post->create( array( 'post_content' => '<a href="https://shared.example/">a</a>' ) );
		$second = self::factory()->post->create( array( 'post_content' => '<a href="https://shared.example/">b</a>' ) );
		$this->run_queue();

		wp_delete_post( $first, true );
		$this->run_queue();

		$this->assertNotNull( $this->links->find_by_url( 'https://shared.example/' ) );
		$this->assertCount( 1, $this->instances->for_source( 'post', $second ) );
	}

	public function test_drafts_trash_and_unselected_types_are_not_indexed(): void {
		$draft   = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_content' => '<a href="https://draft.example/">d</a>',
			)
		);
		$post_id = self::factory()->post->create( array( 'post_content' => '<a href="https://t.example/">t</a>' ) );
		$menu    = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_content' => '<a href="https://pattern.example/">p</a>',
			)
		);
		$this->run_queue();

		$this->assertSame( array(), $this->instances->for_source( 'post', $draft ) );
		$this->assertNull( $this->sources->state( 'post', $menu ) );

		wp_trash_post( $post_id );
		$this->run_queue();
		$this->assertSame( array(), $this->instances->for_source( 'post', $post_id ) );
		$this->assertNull( $this->sources->state( 'post', $post_id ) );
	}

	public function test_unchanged_content_is_not_parsed_again(): void {
		$post_id = self::factory()->post->create( array( 'post_content' => '<a href="https://same.example/">s</a>' ) );
		$this->run_queue();
		$before = $this->instances->for_source( 'post', $post_id );

		$this->sources->mark_dirty( 'post', $post_id );
		$this->run_queue();

		$this->assertSame( $before[0]['id'], $this->instances->for_source( 'post', $post_id )[0]['id'], 'Rows were not rewritten.' );
	}

	public function test_edit_during_indexing_is_not_lost(): void {
		$post_id = self::factory()->post->create( array( 'post_content' => '<a href="https://v1.example/">1</a>' ) );
		$this->sources->claim_dirty( 10 ); // A run took it...
		$this->sources->mark_dirty( 'post', $post_id ); // ...the editor saved again...
		$this->sources->mark_parsed( 'post', $post_id, 'hash' ); // ...the run finished.

		$this->assertSame( SourceRepository::DIRTY, $this->sources->state( 'post', $post_id ) );
	}

	public function test_comments_are_indexed_only_when_enabled(): void {
		$post_id = self::factory()->post->create();
		$off     = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_content' => '<a href="https://c1.example/">c</a>',
			)
		);
		$this->run_queue();
		$this->assertNull( $this->sources->state( 'comment', $off ) );

		Plugin::instance()->options->update( array( 'scan_comments' => true ) );
		$on      = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_content'  => '<a href="https://c2.example/">c</a>',
				'comment_approved' => 1,
			)
		);
		$pending = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_content'  => '<a href="https://spam.example/">c</a>',
				'comment_approved' => 0,
			)
		);
		$this->run_queue();

		$this->assertCount( 1, $this->instances->for_source( 'comment', $on ) );
		$this->assertSame( array(), $this->instances->for_source( 'comment', $pending ) );
	}

	public function test_enqueue_all_queues_existing_content(): void {
		global $wpdb;
		$post_id = self::factory()->post->create( array( 'post_content' => '<a href="https://old.example/">o</a>' ) );
		$this->sources->delete( 'post', $post_id ); // As if the plugin was installed after the post existed.

		$queued = Plugin::instance()->indexer->enqueue_all();
		$this->assertGreaterThanOrEqual( 1, $queued );
		$this->run_queue();

		$this->assertCount( 1, $this->instances->for_source( 'post', $post_id ) );
	}

	public function test_tick_skips_when_another_tick_is_running(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://x.example/">x</a>' ) );
		$other = new Lock( Scheduler::LOCK_OPTION );
		$this->assertTrue( $other->acquire( 60 ) );

		$this->assertNull( Plugin::instance()->scheduler->tick() );

		$other->release();
		$this->assertIsArray( Plugin::instance()->scheduler->tick() );
	}

	public function test_interrupted_batch_resumes(): void {
		$ids = self::factory()->post->create_many( 3, array( 'post_content' => '<a href="https://r.example/">r</a>' ) );
		Plugin::instance()->indexer->process_batch( 10, microtime( true ) - 1 ); // Deadline already passed: does one, leaves the rest.

		$this->run_queue();
		foreach ( $ids as $id ) {
			$this->assertSame( SourceRepository::CLEAN, $this->sources->state( 'post', $id ) );
			$this->assertCount( 1, $this->instances->for_source( 'post', $id ) );
		}
	}
}
