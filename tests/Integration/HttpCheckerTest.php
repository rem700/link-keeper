<?php
/**
 * HTTP checks with a fake network.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Integration;

use LinkKeeper\Checking\HttpChecker;
use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Extraction\UrlNormalizer;
use LinkKeeper\Settings\Options;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Checking\HttpChecker
 */
final class HttpCheckerTest extends TestCase {

	private function checker(): HttpChecker {
		return new HttpChecker( new Options(), new UrlNormalizer() );
	}

	public function test_head_success_needs_one_request(): void {
		$result = $this->checker()->check( 'https://ok.example/' );
		$this->assertSame( LinkStatus::OK, $result->category );
		$this->assertSame( array( array( 'HEAD', 'https://ok.example/' ) ), $this->http_log );
	}

	public function test_head_refused_then_get_succeeds(): void {
		$this->http_routes['https://nohead.example/'] = function ( $args ) {
			return self::response( 'HEAD' === $args['method'] ? 405 : 200 );
		};
		$result = $this->checker()->check( 'https://nohead.example/' );
		$this->assertSame( LinkStatus::OK, $result->category );
		$this->assertSame( array( 'HEAD', 'GET' ), array_column( $this->http_log, 0 ) );
	}

	public function test_404_is_confirmed_with_get(): void {
		$this->http_routes['https://gone.example/'] = self::response( 404 );
		$result = $this->checker()->check( 'https://gone.example/page' );
		$this->assertSame( LinkStatus::BROKEN, $result->category );
		$this->assertSame( 'http_404', $result->error_code );
		$this->assertCount( 2, $this->http_log );
	}

	public function test_redirect_chain_reports_final_url(): void {
		$this->http_routes['https://old.example/a'] = self::response( 301, array( 'location' => '/b' ) );
		$this->http_routes['https://old.example/b'] = self::response( 302, array( 'location' => 'https://new.example/c' ) );
		$this->http_routes['https://new.example/c'] = self::response( 200 );

		$result = $this->checker()->check( 'https://old.example/a' );
		$this->assertSame( LinkStatus::REDIRECT, $result->category );
		$this->assertSame( 'https://new.example/c', $result->final_url );
		$this->assertSame( 2, $result->hops );
	}

	public function test_redirect_to_404_is_broken(): void {
		$this->http_routes['https://moved.example/a'] = self::response( 301, array( 'location' => 'https://moved.example/b' ) );
		$this->http_routes['https://moved.example/b'] = self::response( 404 );
		$result = $this->checker()->check( 'https://moved.example/a' );
		$this->assertSame( LinkStatus::BROKEN, $result->category );
		$this->assertSame( 'https://moved.example/b', $result->final_url );
	}

	public function test_redirect_loop_needs_manual_review(): void {
		$this->http_routes['https://loop.example/a'] = self::response( 302, array( 'location' => '/b' ) );
		$this->http_routes['https://loop.example/b'] = self::response( 302, array( 'location' => '/a' ) );
		$result = $this->checker()->check( 'https://loop.example/a' );
		$this->assertSame( LinkStatus::MANUAL, $result->category );
		$this->assertSame( 'redirect_loop', $result->error_code );
	}

	public function test_dns_failure_does_not_retry_with_get(): void {
		$this->http_routes['https://nope.invalid/'] = new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: nope.invalid' );
		$result = $this->checker()->check( 'https://nope.invalid/' );
		$this->assertSame( LinkStatus::BROKEN, $result->category );
		$this->assertCount( 1, $this->http_log );
	}

	public function test_youtube_is_checked_via_oembed(): void {
		$this->http_routes['https://www.youtube.com/oembed'] = self::response( 404 );
		$result = $this->checker()->check( 'https://youtu.be/dQw4w9WgXcQ' );
		$this->assertSame( LinkStatus::BROKEN, $result->category );
		$this->assertStringStartsWith( 'https://www.youtube.com/oembed?format=json&url=', $this->http_log[0][1] );
		$this->assertStringContainsString( 'dQw4w9WgXcQ', $this->http_log[0][1] );
	}

	public function test_external_requests_reject_private_ips_internal_do_not(): void {
		$captured                         = array();
		$this->http_routes['https://'] = function ( $args, $url ) use ( &$captured ) {
			$captured[ $url ] = $args['reject_unsafe_urls'];
			return self::response( 200 );
		};
		$this->checker()->check( 'https://external.example/' );
		$this->checker()->check( 'https://internal.example/', true );
		$this->assertTrue( $captured['https://external.example/'] );
		$this->assertFalse( $captured['https://internal.example/'] );
	}

	public function test_user_agent_is_honest_by_default(): void {
		$this->assertStringStartsWith( 'LinkKeeper/', $this->checker()->user_agent() );
		( new Options() )->update( array( 'browser_user_agent' => true ) );
		$this->assertStringStartsWith( 'Mozilla/5.0', $this->checker()->user_agent() );
	}

	public function test_browser_flag_sends_browser_user_agent(): void {
		$this->checker()->check( 'https://ua.example/', false, true );
		$this->assertCount( 1, $this->http_log );
		$this->assertStringStartsWith( 'Mozilla/5.0', $this->http_ua[0] );
	}


	public function test_request_timeout_is_capped_by_deadline(): void {
		$timeouts                      = array();
		$this->http_routes['https://'] = function ( $args ) use ( &$timeouts ) {
			$timeouts[] = $args['timeout'];
			return self::response( 200 );
		};
		$this->checker()->check( 'https://slow.example/', false, false, microtime( true ) + 5.5 );
		$this->checker()->check( 'https://slow.example/' );
		$this->assertSame( array( 5, 10 ), $timeouts );
	}

	public function test_no_time_left_defers_without_request(): void {
		$result = $this->checker()->check( 'https://late.example/', false, false, microtime( true ) + 1 );
		$this->assertSame( 'deferred', $result->error_code );
		$this->assertSame( array(), $this->http_log );
	}

	public function test_timeout_of_capped_request_defers_instead_of_failing(): void {
		$this->http_routes['https://slow.example/'] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );

		$capped = $this->checker()->check( 'https://slow.example/', false, false, microtime( true ) + 5 );
		$this->assertSame( 'deferred', $capped->error_code );

		$full = $this->checker()->check( 'https://slow.example/', false, false, microtime( true ) + 60 );
		$this->assertSame( LinkStatus::TIMEOUT, $full->category, 'With the full timeout available, a timeout is real.' );
	}

	public function test_full_head_timeout_is_final_when_no_time_is_left_for_get(): void {
		( new Options() )->update( array( 'request_timeout' => 2 ) );
		$this->http_routes['https://hang.example/'] = function ( $args ) {
			if ( 'HEAD' === $args['method'] ) {
				usleep( 2100000 ); // The full timeout passes.
			}
			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};

		$result = $this->checker()->check( 'https://hang.example/', false, false, microtime( true ) + 3.5 );
		$this->assertSame( LinkStatus::TIMEOUT, $result->category, 'Not deferred again and again.' );
	}

	public function test_redirect_from_internal_link_to_other_host_rejects_private_addresses(): void {
		$unsafe = array();
		add_filter(
			'lkeeper_http_args',
			static function ( $args, $url ) use ( &$unsafe ) {
				$unsafe[ $url ] = $args['reject_unsafe_urls'];
				return $args;
			},
			10,
			2
		);
		$home = untrailingslashit( home_url() );
		$this->http_routes[ $home . '/go' ]         = self::response( 302, array( 'location' => $home . '/here' ) );
		$this->http_routes[ $home . '/here' ]       = self::response( 302, array( 'location' => 'http://intranet.example/' ) );
		$this->http_routes['http://intranet.example/'] = self::response( 200 );

		$this->checker()->check( $home . '/go', true );

		$this->assertFalse( $unsafe[ $home . '/go' ], 'Own site: private addresses allowed.' );
		$this->assertFalse( $unsafe[ $home . '/here' ], 'Still the own site after a redirect.' );
		$this->assertTrue( $unsafe['http://intranet.example/'], 'Another host: full check.' );
	}
}
