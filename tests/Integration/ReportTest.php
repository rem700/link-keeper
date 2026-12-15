<?php
/**
 * Report queries and user actions on links.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Plugin;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\ReportQuery;
use LinkKeeper\Repository\SourceRepository;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Repository\ReportQuery
 * @covers \LinkKeeper\Repository\LinkRepository
 * @covers \LinkKeeper\Checking\LinkChecker
 * @covers \LinkKeeper\Plugin
 */
final class ReportTest extends TestCase {

	private LinkRepository $links;

	private int $post;

	private int $page;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->links = new LinkRepository();

		$this->http_routes['https://gone.example/'] = self::response( 404 );
		$this->post = self::factory()->post->create( array( 'post_content' => '<a href="https://gone.example/a">a</a> <a href="https://ok.example/">ok</a> <img src="https://img.example/i.jpg" alt="">' ) );
		$this->page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<a href="https://gone.example/b">b</a>',
			)
		);
		$this->run_queue();
	}

	private function urls( array $args ): array {
		$result = ( new ReportQuery() )->find( $args + array( 'tab' => 'all' ) );
		$urls   = array_column( $result['items'], 'url' );
		sort( $urls );
		return $urls;
	}

	public function test_filters(): void {
		$this->assertSame( array( 'https://gone.example/a', 'https://gone.example/b' ), $this->urls( array( 'tab' => 'suspect' ) ) );
		$this->assertSame( array(), $this->urls( array( 'tab' => 'problems' ) ), 'A single failure is not reported as a problem yet.' );
		$this->assertSame( array( 'https://img.example/i.jpg' ), $this->urls( array( 'element' => 'img' ) ) );
		$this->assertSame( array( 'https://gone.example/b' ), $this->urls( array( 'post_type' => 'page' ) ) );
		$this->assertSame(
			array( 'https://gone.example/a', 'https://img.example/i.jpg', 'https://ok.example/' ),
			$this->urls(
				array(
					'source_type' => 'post',
					'source_id'   => $this->post,
				)
			)
		);
		$this->assertSame( array( 'https://ok.example/' ), $this->urls( array( 'search' => 'ok.ex' ) ) );
		$this->assertSame( array(), $this->urls( array( 'scope' => 'internal' ) ) );
	}

	public function test_language_filter(): void {
		add_filter( 'lkeeper_language_provider', static fn() => 'polylang' );
		register_taxonomy( 'language', array( 'post', 'page' ) );
		$en = (int) self::factory()->term->create( array( 'taxonomy' => 'language', 'slug' => 'en', 'name' => 'English' ) );
		$ua = (int) self::factory()->term->create( array( 'taxonomy' => 'language', 'slug' => 'ua', 'name' => 'Українська' ) );
		wp_set_object_terms( $this->post, array( $en ), 'language' );
		wp_set_object_terms( $this->page, array( $ua ), 'language' );

		$this->assertSame( array( 'en' => 'English', 'ua' => 'Українська' ), \LinkKeeper\Support\Languages::options() );
		$this->assertSame( array( 'https://gone.example/b' ), $this->urls( array( 'language' => 'ua' ) ) );
		$this->assertSame( array( 'https://gone.example/a', 'https://img.example/i.jpg', 'https://ok.example/' ), $this->urls( array( 'language' => 'en' ) ) );
		$this->assertCount( 4, $this->urls( array( 'language' => 'xx' ) ), 'An unknown language does not filter.' );

		remove_all_filters( 'lkeeper_language_provider' );
		unregister_taxonomy( 'language' );
		$this->assertSame( array(), \LinkKeeper\Support\Languages::options(), 'Single-language sites get no filter.' );
	}

	public function test_paging_and_total(): void {
		$result = ( new ReportQuery() )->find(
			array(
				'tab'      => 'all',
				'per_page' => 2,
				'paged'    => 2,
				'orderby'  => 'url',
				'order'    => 'asc',
			)
		);
		$this->assertSame( 4, $result['total'] );
		$this->assertSame( array( 'https://img.example/i.jpg', 'https://ok.example/' ), array_column( $result['items'], 'url' ) );
	}

	public function test_unknown_orderby_is_ignored(): void {
		$result = ( new ReportQuery() )->find(
			array(
				'tab'     => 'all',
				'orderby' => 'url; DROP TABLE x',
			)
		);
		$this->assertSame( 4, $result['total'] );
	}

	public function test_tab_counts(): void {
		$counts = ReportQuery::tab_counts( $this->links->count_by_status() );
		$this->assertSame( 4, $counts['all'] );
		$this->assertSame( 2, $counts['suspect'] );
		$this->assertSame( 0, $counts['problems'] );
	}

	public function test_ignore_and_unignore(): void {
		$id = (int) $this->links->find_by_url( 'https://gone.example/a' )['id'];

		$this->assertSame( 1, $this->links->ignore( array( $id ) ) );
		$this->assertSame( LinkStatus::IGNORED, $this->links->find( $id )['status'] );
		$this->assertNotContains( 'https://gone.example/a', $this->urls( array( 'tab' => 'suspect' ) ) );

		$this->http_log = array();
		Plugin::instance()->checker->check_ids( array( $id ), microtime( true ) + 5 );
		$this->assertSame( array(), $this->http_log, 'Ignored links are never requested.' );

		$this->links->unignore( array( $id ) );
		$row = $this->links->find( $id );
		$this->assertSame( LinkStatus::PENDING, $row['status'] );
		$this->assertSame( 0, (int) $row['fail_count'] );
	}

	public function test_recheck_now_confirms_broken(): void {
		$id = (int) $this->links->find_by_url( 'https://gone.example/a' )['id'];
		$this->assertSame( LinkStatus::SUSPECT, $this->links->find( $id )['status'] );

		$checked = Plugin::instance()->checker->check_ids( array( $id ), microtime( true ) + 5 );

		$this->assertSame( 1, $checked );
		$this->assertSame( LinkStatus::BROKEN, $this->links->find( $id )['status'] );
	}

	public function test_exclusions_apply_to_stored_links(): void {
		Plugin::instance()->options->update( array( 'exclusions' => array( 'gone.example' ) ) );
		$this->assertSame( LinkStatus::EXCLUDED, $this->links->find_by_url( 'https://gone.example/a' )['status'] );
		$this->assertSame( LinkStatus::EXCLUDED, $this->links->find_by_url( 'https://gone.example/b' )['status'] );

		Plugin::instance()->options->update( array( 'exclusions' => array() ) );
		$row = $this->links->find_by_url( 'https://gone.example/a' );
		$this->assertSame( LinkStatus::PENDING, $row['status'] );
		$this->assertLessThanOrEqual( time(), strtotime( $row['next_check_at'] . ' UTC' ) );
	}

	public function test_changing_post_types_queues_rescan(): void {
		$sources = new SourceRepository();
		$this->assertSame( 0, $sources->count_dirty() );

		Plugin::instance()->options->update( array( 'post_types' => array( 'post' ) ) );

		$this->assertGreaterThan( 0, $sources->count_dirty() );
		$this->run_queue();
		$this->assertNull( $this->links->find_by_url( 'https://gone.example/b' ), 'Links only used in pages are gone.' );
	}

	public function test_paused_scanning_does_nothing(): void {
		Plugin::instance()->options->update( array( 'paused' => true ) );
		self::factory()->post->create( array( 'post_content' => '<a href="https://new.example/">n</a>' ) );

		$this->assertNull( Plugin::instance()->scheduler->tick() );
		$this->assertNull( $this->links->find_by_url( 'https://new.example/' ) );

		Plugin::instance()->options->update( array( 'paused' => false ) );
		$this->run_queue();
		$this->assertNotNull( $this->links->find_by_url( 'https://new.example/' ) );
		$this->assertIsArray( get_option( Scheduler::LAST_OPTION ) );
	}

	public function test_recheck_all_makes_links_due(): void {
		$this->assertSame( 0, $this->links->count_due( time() ) );
		$this->links->schedule_all_now();
		$this->assertSame( 4, $this->links->count_due( time() ) );
	}
}
