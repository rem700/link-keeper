<?php
/**
 * Fewer queries for the same result: indexing, link cleanup, status counts, bulk reads and writes.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Admin\CsvExport;
use LinkKeeper\Audit\Auditor;
use LinkKeeper\Plugin;
use LinkKeeper\Repository\AuditRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\SourceRepository;
use LinkKeeper\Extraction\UrlNormalizer;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Extraction\Indexer
 * @covers \LinkKeeper\Repository\LinkRepository
 * @covers \LinkKeeper\Repository\SourceRepository
 * @covers \LinkKeeper\Repository\AuditRepository
 * @covers \LinkKeeper\Admin\CsvExport
 */
final class QueryCostTest extends TestCase {

	/**
	 * Queries run by $callback.
	 *
	 * @param callable $callback Work.
	 */
	private static function queries( callable $callback ): int {
		global $wpdb;
		$before = $wpdb->num_queries;
		$callback();
		return $wpdb->num_queries - $before;
	}

	/**
	 * Post content with $n external links.
	 *
	 * @param int $n Links.
	 */
	private static function links_html( int $n ): string {
		$html = '';
		for ( $i = 1; $i <= $n; $i++ ) {
			$html .= '<p><a href="https://site' . $i . '.example/page">link ' . $i . '</a></p>';
		}
		return $html;
	}

	public function test_reindexing_known_links_does_not_look_up_each_url(): void {
		$id = self::factory()->post->create( array( 'post_content' => self::links_html( 30 ) ) );
		$this->run_queue();

		$indexer = Plugin::instance()->indexer;
		$count   = self::queries(
			static function () use ( $indexer, $id ): void {
				$indexer->index_source( 'post', $id );
			}
		);

		$this->assertLessThan( 15, $count, 'One lookup for all 30 known URLs, not one per URL.' );
		$this->assertCount( 30, ( new \LinkKeeper\Repository\InstanceRepository() )->for_source( 'post', $id ) );
	}

	public function test_link_removed_from_a_post_is_deleted_at_once_unless_used_elsewhere(): void {
		$a = self::factory()->post->create( array( 'post_content' => '<a href="https://only-a.example/">x</a><a href="https://shared.example/">y</a>' ) );
		self::factory()->post->create( array( 'post_content' => '<a href="https://shared.example/">z</a>' ) );
		$this->run_queue();

		$links = new LinkRepository();
		$this->assertNotNull( $links->find_by_url( 'https://only-a.example/' ) );

		wp_update_post(
			array(
				'ID'           => $a,
				'post_content' => 'no links',
			)
		);
		Plugin::instance()->indexer->index_source( 'post', $a );

		$this->assertNull( $links->find_by_url( 'https://only-a.example/' ) );
		$this->assertNotNull( $links->find_by_url( 'https://shared.example/' ) );
	}

	public function test_deleted_post_takes_its_links_with_it(): void {
		$id = self::factory()->post->create( array( 'post_content' => '<a href="https://gone-with-post.example/">x</a>' ) );
		$this->run_queue();
		wp_delete_post( $id, true );

		$this->assertNull( ( new LinkRepository() )->find_by_url( 'https://gone-with-post.example/' ) );
	}

	public function test_claiming_a_batch_is_one_update(): void {
		self::factory()->post->create_many( 5 );
		$sources = new SourceRepository();
		$sources->enqueue_posts( array( 'post' ), array( 'publish' ) );

		$claimed = array();
		$count   = self::queries(
			static function () use ( $sources, &$claimed ): void {
				$claimed = $sources->claim_dirty( 5 );
			}
		);

		$this->assertCount( 5, $claimed );
		$this->assertSame( 2, $count );
		foreach ( $claimed as $row ) {
			$this->assertSame( SourceRepository::PROCESSING, $sources->state( 'post', $row['source_id'] ) );
		}
	}

	public function test_status_counts_are_read_once_per_request_until_a_write(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://count.example/">x</a>' ) );
		$this->run_queue();
		$links = Plugin::instance()->links();
		$id    = (int) $links->find_by_url( 'https://count.example/' )['id'];

		$first = $links->count_by_status();
		$this->assertSame( 0, self::queries( array( $links, 'count_by_status' ) ) );

		$links->ignore( array( $id ) );
		$after = $links->count_by_status();
		$this->assertSame( ( $first['ignored'] ?? 0 ) + 1, $after['ignored'] );
	}

	public function test_find_many_keeps_the_order_and_skips_missing(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://one.example/">1</a><a href="https://two.example/">2</a>' ) );
		$this->run_queue();
		$links = new LinkRepository();
		$one   = (int) $links->find_by_url( 'https://one.example/' )['id'];
		$two   = (int) $links->find_by_url( 'https://two.example/' )['id'];

		$this->assertSame( array( $two, $one ), array_keys( $links->find_many( array( $two, 999999, $one ) ) ) );
		$this->assertSame( array( UrlNormalizer::hash( 'https://one.example/' ) => $one ), $links->ids_by_hash( array( UrlNormalizer::hash( 'https://one.example/' ), 'nope' ) ) );
	}

	public function test_many_issues_are_inserted_in_chunks(): void {
		global $wpdb;
		$table = \LinkKeeper\Database\Schema::table( \LinkKeeper\Database\Schema::AUDIT );
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB
		$ids  = range( 1, 250 );
		$repo = new AuditRepository();
		$count = self::queries(
			static function () use ( $repo, $ids ): void {
				$repo->replace_check( Auditor::ORPHAN, 'post', $ids );
			}
		);

		$this->assertLessThanOrEqual( 4, $count, 'One read and three inserts of up to 100 rows.' );
		$stored = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB
		$this->assertSame( 250, $stored );
	}

	public function test_csv_is_written_from_a_generator(): void {
		$rows = ( static function () {
			yield array(
				'a' => '=1',
				'b' => 'x',
			);
			yield array(
				'a' => '2',
				'b' => 'y',
			);
		} )();
		$stream = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		CsvExport::write( $stream, $rows );
		rewind( $stream );

		$this->assertSame( "\xEF\xBB\xBFa,b\n'=1,x\n2,y\n", stream_get_contents( $stream ) );
	}
}
