<?php
/**
 * Result classification.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests\Unit;

use LinkKeeper\Checking\Classifier;
use LinkKeeper\Checking\LinkStatus;
use LinkKeeper\Tests\TestCase;

/**
 * @covers \LinkKeeper\Checking\Classifier
 */
final class ClassifierTest extends TestCase {

	/**
	 * @return array<string, array{0:int, 1:string}>
	 */
	public function provide_codes(): array {
		return array(
			'200 ok'          => array( 200, LinkStatus::OK ),
			'204 ok'          => array( 204, LinkStatus::OK ),
			'404 broken'      => array( 404, LinkStatus::BROKEN ),
			'410 broken'      => array( 410, LinkStatus::BROKEN ),
			'403 manual'      => array( 403, LinkStatus::MANUAL ),
			'401 manual'      => array( 401, LinkStatus::MANUAL ),
			'429 manual'      => array( 429, LinkStatus::MANUAL ),
			'500 manual'      => array( 500, LinkStatus::MANUAL ),
			'503 manual'      => array( 503, LinkStatus::MANUAL ),
			'999 linkedin'    => array( 999, LinkStatus::MANUAL ),
		);
	}

	/**
	 * @dataProvider provide_codes
	 *
	 * @param int    $code     HTTP status.
	 * @param string $expected Category.
	 */
	public function test_http_codes( int $code, string $expected ): void {
		$result = ( new Classifier() )->from_response( $code, array(), 'https://a.com/', 'https://a.com/', 0, 10 );
		$this->assertSame( $expected, $result->category );
		$this->assertSame( $code, $result->http_code );
	}

	public function test_redirect_with_real_target(): void {
		$result = ( new Classifier() )->from_response( 200, array(), 'https://a.com/old', 'https://a.com/new', 1, 10 );
		$this->assertSame( LinkStatus::REDIRECT, $result->category );
		$this->assertSame( 'https://a.com/new', $result->final_url );
	}

	public function test_short_link_redirect_is_ok_and_keeps_target(): void {
		$long   = 'https://www.google.com/maps/place/Studio/@47.47,19.06,21z?authuser=1';
		$result = ( new Classifier() )->from_response( 200, array(), 'https://maps.app.goo.gl/ub7ZqFf74eB5SbbGA', $long, 1, 10 );
		$this->assertSame( LinkStatus::OK, $result->category );
		$this->assertSame( $long, $result->final_url );

		$this->assertSame( LinkStatus::OK, ( new Classifier() )->from_response( 200, array(), 'https://www.bit.ly/x', 'https://a.com/long', 1, 10 )->category );
	}

	public function test_short_link_hosts_can_be_extended(): void {
		$this->assertFalse( Classifier::is_short_link( 'https://go.example/x' ) );
		add_filter( 'lkeeper_short_link_hosts', static fn( $hosts ) => array_merge( $hosts, array( 'go.example' ) ) );
		$this->assertTrue( Classifier::is_short_link( 'https://go.example/x' ) );
		$this->assertSame( LinkStatus::REDIRECT, ( new Classifier() )->from_response( 200, array(), 'https://a.com/old', 'https://a.com/new', 1, 10 )->category, 'Ordinary redirects are still reported.' );
	}

	public function test_short_link_to_a_home_page_is_still_broken(): void {
		$result = ( new Classifier() )->from_response( 200, array(), 'https://bit.ly/gone', 'https://a.com/', 1, 10 );
		$this->assertSame( LinkStatus::BROKEN, $result->category );
	}

	public function test_https_www_and_slash_redirects_are_ok(): void {
		$result = ( new Classifier() )->from_response( 200, array(), 'http://a.com/page', 'https://www.a.com/page/', 2, 10 );
		$this->assertSame( LinkStatus::OK, $result->category );
	}

	public function test_cloudflare_challenge_is_manual(): void {
		$classifier = new Classifier();
		$this->assertSame( 'cf_challenge', $classifier->from_response( 403, array( 'cf-mitigated' => 'challenge' ), 'https://a.com/', 'https://a.com/', 0, 1 )->error_code );
		$this->assertSame( 'cf_challenge', $classifier->from_response( 503, array( 'server' => 'cloudflare' ), 'https://a.com/', 'https://a.com/', 0, 1 )->error_code );
		$this->assertSame( LinkStatus::MANUAL, $classifier->from_response( 403, array( 'server' => 'cloudflare' ), 'https://a.com/', 'https://a.com/', 0, 1 )->category );
	}

	public function test_retry_after(): void {
		$result = ( new Classifier() )->from_response( 429, array( 'retry-after' => '120' ), 'https://a.com/', 'https://a.com/', 0, 1 );
		$this->assertSame( 120, $result->retry_after );
		$this->assertNull( Classifier::parse_retry_after( 'garbage' ) );
		$this->assertGreaterThan( 3000, Classifier::parse_retry_after( gmdate( 'D, d M Y H:i:s', time() + 3600 ) . ' GMT' ) );
	}

	/**
	 * @return array<string, array{0:string, 1:string, 2:string}>
	 */
	public function provide_errors(): array {
		return array(
			'dns'      => array( 'cURL error 6: Could not resolve host: nope.invalid', 'dns', LinkStatus::BROKEN ),
			'refused'  => array( 'cURL error 7: Failed to connect', 'connect', LinkStatus::BROKEN ),
			'timeout'  => array( 'cURL error 28: Operation timed out after 10001 milliseconds', 'timeout', LinkStatus::TIMEOUT ),
			'ssl'      => array( 'cURL error 60: SSL certificate problem', 'ssl', LinkStatus::MANUAL ),
			'loop'     => array( 'cURL error 47: Maximum (5) redirects followed', 'redirect_loop', LinkStatus::MANUAL ),
			'unknown'  => array( 'Something odd', 'error', LinkStatus::MANUAL ),
		);
	}

	/**
	 * @dataProvider provide_errors
	 *
	 * @param string $message  Error message.
	 * @param string $code     Expected code.
	 * @param string $category Expected category.
	 */
	public function test_transport_errors( string $message, string $code, string $category ): void {
		$result = ( new Classifier() )->from_error( new \WP_Error( 'http_request_failed', $message ), 'https://a.com/', 0, 5 );
		$this->assertSame( $code, $result->error_code );
		$this->assertSame( $category, $result->category );
	}

	public function test_blocked_unsafe_url(): void {
		$error = new \WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
		$this->assertSame( 'blocked', Classifier::error_code( $error ) );
	}

	public function test_blocked_is_recognised_in_a_translated_admin(): void {
		$translate = static function ( $translation, $text ) {
			return 'A valid URL was not provided.' === $text ? 'Предоставлен неверный URL.' : $translation;
		};
		add_filter( 'gettext', $translate, 10, 2 );
		$error = new \WP_Error( 'http_request_failed', __( 'A valid URL was not provided.' ) ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
		$code  = Classifier::error_code( $error );
		remove_filter( 'gettext', $translate, 10 );
		$this->assertSame( 'blocked', $code );
	}

	public function test_unresolvable_domain_rejected_by_safe_http_is_broken(): void {
		// wp_http_validate_url() fails for hosts without DNS: that is a dead domain, not a private IP.
		$error  = new \WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
		$result = ( new Classifier() )->from_error( $error, 'http://no-such-host.invalid/page', 0, 5 );
		$this->assertSame( 'dns', $result->error_code );
		$this->assertSame( LinkStatus::BROKEN, $result->category );

		$private = ( new Classifier() )->from_error( $error, 'http://10.0.0.1/', 0, 5 );
		$this->assertSame( 'blocked', $private->error_code );
	}

	public function test_deep_link_redirected_to_home_is_broken(): void {
		$classifier = new Classifier();
		foreach ( array( 'https://site.example/', 'https://www.site.example/index.html', 'https://site.example/en/' ) as $home ) {
			$result = $classifier->from_response( 200, array(), 'https://site.example/article/123', $home, 1, 10 );
			$this->assertSame( LinkStatus::BROKEN, $result->category, $home );
			$this->assertSame( 'redirect_to_home', $result->error_code );
		}
	}

	public function test_home_to_home_redirect_is_not_broken(): void {
		$classifier = new Classifier();
		$this->assertSame( LinkStatus::OK, $classifier->from_response( 200, array(), 'http://site.example/', 'https://www.site.example/', 1, 10 )->category );
		$this->assertSame( LinkStatus::REDIRECT, $classifier->from_response( 200, array(), 'https://old.example/', 'https://new.example/', 1, 10 )->category );
		$this->assertSame( LinkStatus::REDIRECT, $classifier->from_response( 200, array(), 'https://site.example/a', 'https://site.example/?p=5', 1, 10 )->category );
	}

}
