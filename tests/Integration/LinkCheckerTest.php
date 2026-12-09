<?php
/**
 * Checking queue end to end.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Checking\StateMachine;
use LinkKeeper\Database\Schema;
use LinkKeeper\Plugin;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Repository\HostRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Settings\Options;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Checking\LinkChecker
 * @covers \LinkKeeper\Checking\LocalResolver
 * @covers \LinkKeeper\Queue\Scheduler
 */
final class LinkCheckerTest extends TestCase {

	private LinkRepository $links;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->links = new LinkRepository();
	}

	/**
	 * Creates a post with the given HTML and indexes + checks it.
	 *
	 * @param string $html Content.
	 */
	private function publish( string $html ): int {
		$id = self::factory()->post->create( array( 'post_content' => $html ) );
		$this->run_queue();
		return $id;
	}

	private function status( string $url ): ?string {
		$row = $this->links->find_by_url( $url );
		return null === $row ? null : (string) $row['status'];
	}

	/**
	 * Makes every link due now (simulates time passing).
	 */
	private function time_passes(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( Schema::LINKS ) . ' SET next_check_at = %s', StateMachine::time( time() - 1 ) ) ); // phpcs:ignore
		$wpdb->query( 'DELETE FROM ' . Schema::table( Schema::HOSTS ) ); // phpcs:ignore
	}

	public function test_broken_only_after_repeat_check(): void {
		$this->http_routes['https://gone.example/'] = self::response( 404 );
		$this->publish( '<a href="https://gone.example/page">x</a>' );

		$this->assertSame( LinkStatus::SUSPECT, $this->status( 'https://gone.example/page' ) );

		$this->time_passes();
		$this->run_queue();
		$this->assertSame( LinkStatus::BROKEN, $this->status( 'https://gone.example/page' ) );
	}

	public function test_temporary_failure_recovers(): void {
		$this->http_routes['https://flaky.example/'] = self::response( 503 );
		$this->publish( '<a href="https://flaky.example/">x</a>' );
		$this->assertSame( LinkStatus::SUSPECT, $this->status( 'https://flaky.example/' ) );

		$this->http_routes['https://flaky.example/'] = self::response( 200 );
		$this->time_passes();
		$this->run_queue();
		$this->assertSame( LinkStatus::OK, $this->status( 'https://flaky.example/' ) );
	}

	public function test_working_and_redirect_links(): void {
		$this->http_routes['https://old.example/'] = self::response( 301, array( 'location' => 'https://new.example/' ) );
		$this->publish( '<a href="https://fine.example/">a</a> <a href="https://old.example/">b</a>' );

		$this->assertSame( LinkStatus::OK, $this->status( 'https://fine.example/' ) );
		$this->assertSame( LinkStatus::REDIRECT, $this->status( 'https://old.example/' ) );
		$this->assertSame( 'https://new.example/', $this->links->find_by_url( 'https://old.example/' )['final_url'] );
	}

	public function test_internal_links_are_resolved_without_http(): void {
		$target = self::factory()->post->create( array( 'post_name' => 'alive' ) );
		$draft  = self::factory()->post->create(
			array(
				'post_name'   => 'hidden',
				'post_status' => 'draft',
			)
		);
		$this->publish( '<a href="/alive/">a</a> <a href="/?p=' . $draft . '">d</a>' );

		$this->assertSame( LinkStatus::OK, $this->status( home_url( '/alive/' ) ) );
		$this->assertSame( LinkStatus::BROKEN, $this->status( home_url( '/?p=' . $draft ) ), 'Links to drafts are broken for visitors, no repeat needed.' );
		$this->assertSame( array(), $this->http_log );
		$this->assertGreaterThan( 0, $target );
	}

	public function test_missing_upload_is_broken_existing_is_ok(): void {
		$uploads = wp_get_upload_dir();
		wp_mkdir_p( $uploads['basedir'] . '/lk-test' );
		file_put_contents( $uploads['basedir'] . '/lk-test/here.jpg', 'x' ); // phpcs:ignore

		$this->publish( '<img src="' . $uploads['baseurl'] . '/lk-test/here.jpg"><img src="' . $uploads['baseurl'] . '/lk-test/gone.jpg">' );

		$this->assertSame( LinkStatus::OK, $this->status( $uploads['baseurl'] . '/lk-test/here.jpg' ) );
		$this->assertSame( LinkStatus::BROKEN, $this->status( $uploads['baseurl'] . '/lk-test/gone.jpg' ) );
		$this->assertSame( array(), $this->http_log );
		unlink( $uploads['basedir'] . '/lk-test/here.jpg' ); // phpcs:ignore
	}

	public function test_upload_with_double_dot_in_name_is_checked_locally(): void {
		$uploads = wp_get_upload_dir();
		wp_mkdir_p( $uploads['basedir'] . '/lk-test' );
		file_put_contents( $uploads['basedir'] . '/lk-test/photo..jpg', 'x' ); // phpcs:ignore

		$this->publish( '<img src="' . $uploads['baseurl'] . '/lk-test/photo..jpg"><img src="' . $uploads['baseurl'] . '/lk-test/../wp-config.php">' );

		$this->assertSame( LinkStatus::OK, $this->status( $uploads['baseurl'] . '/lk-test/photo..jpg' ) );
		$this->assertSame( array(), array_filter( array_column( $this->http_log, 1 ), static fn( $u ) => false !== strpos( $u, 'photo' ) ), 'Resolved from disk, no HTTP.' );
		unlink( $uploads['basedir'] . '/lk-test/photo..jpg' ); // phpcs:ignore
	}

	public function test_ignored_links_are_never_requested(): void {
		$this->publish( '<a href="https://ignore.example/">x</a>' );
		$id = (int) $this->links->find_by_url( 'https://ignore.example/' )['id'];
		$this->links->update( $id, array( 'status' => LinkStatus::IGNORED ) );
		$this->http_log = array();

		$this->time_passes();
		$this->run_queue();
		$this->assertSame( array(), $this->http_log );
		$this->assertSame( LinkStatus::IGNORED, $this->status( 'https://ignore.example/' ) );
	}

	public function test_exclusions_skip_requests_and_can_be_lifted(): void {
		( new Options() )->update( array( 'exclusions' => array( 'facebook.com' ) ) );
		$this->publish( '<a href="https://m.facebook.com/page">f</a>' );
		$this->assertSame( LinkStatus::EXCLUDED, $this->status( 'https://m.facebook.com/page' ) );
		$this->assertSame( array(), $this->http_log );

		( new Options() )->update( array( 'exclusions' => array() ) );
		$this->time_passes();
		$this->run_queue();
		$this->assertSame( LinkStatus::OK, $this->status( 'https://m.facebook.com/page' ) );
	}

	public function test_disabled_image_checks_skip_image_urls(): void {
		( new Options() )->update( array( 'check_images' => false ) );
		$this->publish( '<img src="https://img.example/a.jpg"><a href="https://page.example/">p</a>' );
		$this->assertSame( LinkStatus::PENDING, $this->status( 'https://img.example/a.jpg' ) );
		$this->assertSame( LinkStatus::OK, $this->status( 'https://page.example/' ) );
	}

	public function test_rate_limited_domain_backs_off(): void {
		$this->http_routes['https://busy.example/'] = self::response( 429, array( 'retry-after' => '600' ) );
		$this->publish( '<a href="https://busy.example/1">1</a> <a href="https://busy.example/2">2</a>' );

		// Only the first link was requested; the domain is paused for 10 minutes.
		$requested = array_unique( array_column( $this->http_log, 1 ) );
		$this->assertSame( array( 'https://busy.example/1' ), array_values( $requested ) );
		$this->assertSame( LinkStatus::PENDING, $this->status( 'https://busy.example/2' ) );
		$this->assertGreaterThanOrEqual( time() + 590, ( new HostRepository() )->get( 'busy.example' )['next_allowed'] );
	}

	public function test_crashed_claim_is_picked_up_again(): void {
		$this->publish( '<a href="https://crash.example/">c</a>' );
		$id = (int) $this->links->find_by_url( 'https://crash.example/' )['id'];

		// A run claimed the link and died: claim already expired, link still due.
		$this->links->update(
			$id,
			array(
				'status'        => LinkStatus::PENDING,
				'next_check_at' => StateMachine::time( time() - 10 ),
				'claimed_until' => StateMachine::time( time() - 5 ),
			)
		);
		$this->run_queue();
		$this->assertSame( LinkStatus::OK, $this->status( 'https://crash.example/' ) );
		$this->assertNull( $this->links->find( $id )['claimed_until'] );
	}

	public function test_live_claim_is_respected(): void {
		$this->publish( '<a href="https://busy-claim.example/">c</a>' );
		$id = (int) $this->links->find_by_url( 'https://busy-claim.example/' )['id'];
		$this->links->update(
			$id,
			array(
				'status'        => LinkStatus::PENDING,
				'next_check_at' => StateMachine::time( time() - 10 ),
				'claimed_until' => StateMachine::time( time() + 60 ),
			)
		);
		$this->http_log = array();
		Plugin::instance()->checker->process_batch( 10, microtime( true ) + 5 );
		$this->assertSame( array(), $this->http_log );
	}

	public function test_backlog_schedules_extra_tick(): void {
		wp_clear_scheduled_hook( Scheduler::HOOK_MORE );
		( new Options() )->update( array( 'check_batch_size' => 1 ) );
		self::factory()->post->create( array( 'post_content' => '<a href="https://b1.example/">1</a> <a href="https://b2.example/">2</a>' ) );

		$result = Plugin::instance()->scheduler->tick();
		$this->assertSame( 1, $result['checked'] );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::HOOK_MORE ) );
		wp_clear_scheduled_hook( Scheduler::HOOK_MORE );
	}

	public function test_bot_only_404_is_confirmed_as_browser_before_broken(): void {
		$this->http_routes['https://picky.example/'] = static function ( $args ) {
			return self::response( 0 === strpos( (string) $args['user-agent'], 'LinkKeeper/' ) ? 404 : 200 );
		};
		$this->publish( '<a href="https://picky.example/page">p</a>' );
		$this->assertSame( LinkStatus::SUSPECT, $this->status( 'https://picky.example/page' ) );
		$this->assertNotContains( true, array_map( static fn( $ua ) => 0 === strpos( $ua, 'Mozilla' ), $this->http_ua ), 'No browser request on the first failure.' );

		$this->time_passes();
		$this->run_queue();
		$row = $this->links->find_by_url( 'https://picky.example/page' );
		$this->assertSame( LinkStatus::OK, $row['status'] );
		$this->assertSame( 'bot_blocked', $row['error_code'] );
	}

	public function test_real_404_stays_broken_after_browser_check(): void {
		$this->http_routes['https://dead.example/'] = self::response( 404 );
		$this->publish( '<a href="https://dead.example/page">p</a>' );
		$this->time_passes();
		$this->run_queue();
		$this->assertSame( LinkStatus::BROKEN, $this->status( 'https://dead.example/page' ) );
	}

	public function test_internal_links_do_not_use_the_http_budget(): void {
		( new Options() )->update( array( 'check_batch_size' => 1 ) );
		$ids  = self::factory()->post->create_many( 5 );
		$html = '<a href="https://ext1.example/">1</a> <a href="https://ext2.example/">2</a>';
		foreach ( $ids as $id ) {
			$html .= ' <a href="/?p=' . $id . '">i</a>';
		}
		self::factory()->post->create( array( 'post_content' => $html ) );

		$result = Plugin::instance()->scheduler->tick();

		$this->assertSame( 6, $result['checked'] ); // 5 local + 1 HTTP.
		$this->assertCount( 1, $this->http_log );
		foreach ( $ids as $id ) {
			$this->assertSame( LinkStatus::OK, $this->status( home_url( '/?p=' . $id ) ) );
		}
		wp_clear_scheduled_hook( Scheduler::HOOK_MORE );
	}


	public function test_link_deferred_for_lack_of_time_is_left_untouched(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://slow.example/">s</a>' ) );
		Plugin::instance()->indexer->process_batch( 10, microtime( true ) + 5 );
		$this->http_routes['https://slow.example/'] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );

		Plugin::instance()->checker->process_batch( 10, microtime( true ) + 4 );

		$row = $this->links->find_by_url( 'https://slow.example/' );
		$this->assertSame( LinkStatus::PENDING, $row['status'] );
		$this->assertSame( '0', (string) $row['check_count'] );
		$this->assertNull( $row['claimed_until'] );
	}

	public function test_deferred_link_goes_behind_other_due_links(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://slow.example/">s</a> <a href="https://fast.example/">f</a>' ) );
		Plugin::instance()->indexer->process_batch( 10, microtime( true ) + 5 );
		$slow = (int) $this->links->find_by_url( 'https://slow.example/' )['id'];
		$fast = (int) $this->links->find_by_url( 'https://fast.example/' )['id'];
		$this->links->update( $slow, array( 'next_check_at' => StateMachine::time( time() - 3600 ) ) );
		$this->links->update( $fast, array( 'next_check_at' => StateMachine::time( time() - 60 ) ) );
		$this->http_routes['https://slow.example/'] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );

		Plugin::instance()->checker->process_batch( 10, microtime( true ) + 4 ); // Slow one is first and gets deferred.
		$this->http_log = array();
		Plugin::instance()->checker->process_batch( 1, microtime( true ) + 60 );

		$this->assertSame( 'https://fast.example/', $this->http_log[0][1] ?? null, 'The fast link is not starved by the slow one.' );
	}

}
