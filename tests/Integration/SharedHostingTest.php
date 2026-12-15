<?php
/**
 * Requests to the own site on shared hosting and on multilingual sites.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Checking\LocalResolver;
use LinkKeeper\Checking\SelfOverload;
use LinkKeeper\Plugin;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Settings\Options;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Checking\LocalResolver
 * @covers \LinkKeeper\Checking\LinkChecker
 * @covers \LinkKeeper\Checking\SelfOverload
 * @covers \LinkKeeper\Queue\Scheduler
 * @covers \LinkKeeper\Settings\Options
 */
final class SharedHostingTest extends TestCase {

	private LinkRepository $links;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->links = new LinkRepository();
		SelfOverload::clear();
	}

	public function tear_down(): void {
		SelfOverload::clear();
		remove_all_filters( 'lkeeper_home_urls' );
		wp_clear_scheduled_hook( Scheduler::HOOK_MORE );
		parent::tear_down();
	}

	private function status( string $url ): ?string {
		$row = $this->links->find_by_url( $url );
		return null === $row ? null : (string) $row['status'];
	}

	/**
	 * Language homes as Polylang or WPML would report them.
	 */
	private function languages(): void {
		add_filter(
			'lkeeper_home_urls',
			static function ( array $homes ): array {
				$homes[] = home_url( '/en/' );
				$homes[] = home_url( '/ua/' );
				return $homes;
			}
		);
	}

	/**
	 * Requests made to the own site.
	 *
	 * @return array<int, array{0:string, 1:string}>
	 */
	private function self_requests(): array {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return array_values(
			array_filter(
				$this->http_log,
				static fn( $entry ) => wp_parse_url( $entry[1], PHP_URL_HOST ) === $host
			)
		);
	}

	public function test_home_pages_of_all_languages_need_no_request(): void {
		$this->languages();
		self::factory()->post->create( array( 'post_content' => '<a href="/">h</a> <a href="/en/">en</a> <a href="' . home_url( '/ua' ) . '">ua</a>' ) );
		$this->run_queue();

		$this->assertSame( LinkStatus::OK, $this->status( home_url( '/' ) ) );
		$this->assertSame( LinkStatus::OK, $this->status( home_url( '/en/' ) ) );
		$this->assertSame( array(), $this->self_requests() );
	}

	public function test_post_url_with_language_prefix_needs_no_request(): void {
		$this->languages();
		self::factory()->post->create( array( 'post_name' => 'knight-tour' ) );
		self::factory()->post->create( array( 'post_content' => '<a href="/ua/knight-tour/">t</a>' ) );
		$this->run_queue();

		$this->assertSame( LinkStatus::OK, $this->status( home_url( '/ua/knight-tour/' ) ) );
		$this->assertSame( array(), $this->self_requests() );
	}

	public function test_unknown_prefix_is_not_stripped(): void {
		$this->languages();
		self::factory()->post->create( array( 'post_name' => 'knight-tour' ) );

		$resolver = new LocalResolver();
		$this->assertNull( $resolver->resolve( home_url( '/xx/knight-tour/' ) ), 'Only real language prefixes are removed.' );
		$this->assertNotNull( $resolver->resolve( home_url( '/en/knight-tour/' ) ) );
	}

	public function test_requests_to_own_site_are_capped_per_run(): void {
		( new Options() )->update( array( 'self_requests' => 2 ) );
		$html = '';
		for ( $i = 1; $i <= 5; $i++ ) {
			$html .= ' <a href="/route-' . $i . '/">r</a>';
		}
		self::factory()->post->create( array( 'post_content' => $html ) );

		Plugin::instance()->scheduler->tick();

		$this->assertCount( 2, $this->self_requests() );
		$this->assertSame( LinkStatus::PENDING, $this->status( home_url( '/route-5/' ) ), 'The rest waits for later runs.' );

		$this->http_log = array();
		Plugin::instance()->scheduler->tick();
		$this->assertCount( 2, $this->self_requests() );
	}

	public function test_own_site_is_not_asked_again_as_a_browser(): void {
		$this->http_routes[ home_url( '/gone/' ) ] = self::response( 404 );
		self::factory()->post->create( array( 'post_content' => '<a href="/gone/">g</a>' ) );
		$this->run_queue();
		$this->time_passes();
		$this->run_queue();

		$this->assertSame( LinkStatus::BROKEN, $this->status( home_url( '/gone/' ) ) );
		foreach ( $this->http_ua as $ua ) {
			$this->assertStringStartsWith( 'LinkKeeper/', $ua );
		}
	}

	public function test_overload_answer_pauses_all_work(): void {
		$this->http_routes[ home_url( '/' ) ] = self::response( 508 );
		self::factory()->post->create( array( 'post_content' => '<a href="/route-a/">a</a> <a href="https://ext.example/">e</a>' ) );

		Plugin::instance()->scheduler->tick();

		$this->assertGreaterThan( time(), SelfOverload::until() );
		$this->assertSame( LinkStatus::PENDING, $this->status( home_url( '/route-a/' ) ), 'An overloaded server is not the link\'s fault.' );
		$this->assertNull( Plugin::instance()->scheduler->tick(), 'No work while the server recovers.' );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK_MORE ) );

		SelfOverload::clear();
		$this->http_routes[ home_url( '/' ) ] = self::response( 200 );
		$this->assertIsArray( Plugin::instance()->scheduler->tick() );
	}

	public function test_timeout_of_own_site_counts_as_overload(): void {
		$this->http_routes[ home_url( '/' ) ] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds' );
		self::factory()->post->create( array( 'post_content' => '<a href="/route-b/">b</a>' ) );

		Plugin::instance()->scheduler->tick();

		$this->assertGreaterThan( 0, SelfOverload::until() );
	}

	public function test_external_errors_do_not_pause_work(): void {
		$this->http_routes['https://down.example/'] = self::response( 503 );
		self::factory()->post->create( array( 'post_content' => '<a href="https://down.example/">d</a>' ) );

		Plugin::instance()->scheduler->tick();

		$this->assertSame( 0, SelfOverload::until() );
	}

	public function test_gentle_mode_caps_each_run(): void {
		$options = new Options();
		$options->update(
			array(
				'gentle_mode'      => true,
				'check_batch_size' => 50,
				'index_batch_size' => 100,
				'time_budget'      => 60,
				'self_requests'    => 5,
			)
		);

		$this->assertSame( Options::GENTLE_CHECK_BATCH, $options->check_batch_size() );
		$this->assertSame( Options::GENTLE_INDEX_BATCH, $options->index_batch_size() );
		$this->assertSame( Options::GENTLE_TIME_BUDGET, $options->time_budget() );
		$this->assertSame( Options::GENTLE_SELF_REQUESTS, $options->self_requests() );

		self::factory()->post->create_many( 8, array( 'post_content' => '<a href="https://g.example/">g</a>' ) );
		$result = Plugin::instance()->scheduler->tick();
		$this->assertSame( Options::GENTLE_INDEX_BATCH, $result['indexed'] );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK_MORE ), 'No extra runs in gentle mode.' );
	}

	public function test_without_gentle_mode_settings_apply_as_set(): void {
		$options = new Options();
		$options->update(
			array(
				'check_batch_size' => 50,
				'self_requests'    => 5,
			)
		);
		$this->assertSame( 50, $options->check_batch_size() );
		$this->assertSame( 5, $options->self_requests() );
		$options->update( array( 'self_requests' => 99 ) );
		$this->assertSame( 10, $options->self_requests() );
	}

	public function test_resume_lifts_the_overload_wait(): void {
		SelfOverload::trip();
		$this->assertGreaterThan( 0, SelfOverload::until() );
		SelfOverload::clear();
		$this->assertSame( 0, SelfOverload::until() );
	}

	/**
	 * Makes every link due now.
	 */
	private function time_passes(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \LinkKeeper\Database\Schema::table( \LinkKeeper\Database\Schema::LINKS ) . ' SET next_check_at = %s', \LinkKeeper\Support\Time::mysql( time() - 1 ) ) ); // phpcs:ignore
		$wpdb->query( 'DELETE FROM ' . \LinkKeeper\Database\Schema::table( \LinkKeeper\Database\Schema::HOSTS ) ); // phpcs:ignore
	}
}
