<?php
/**
 * Checks one URL over HTTP.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

use LinkKeeper\Extraction\UrlNormalizer;
use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * HEAD first, GET when HEAD fails or is refused. Redirects are followed by hand
 * (max 5) so the chain and the final URL are known.
 */
final class HttpChecker {

	public const MAX_HOPS = 5;

	/**
	 * A request is not started with less time than this left before the deadline.
	 */
	public const MIN_REQUEST_SECONDS = 2;

	/**
	 * Codes after which a HEAD answer is not trusted and GET is tried.
	 */
	private const RETRY_WITH_GET = array( 400, 403, 404, 405, 406, 409, 500, 501, 502, 503 );

	private const REDIRECTS = array( 301, 302, 303, 307, 308 );

	private const BROWSER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private Options $options;

	/**
	 * Resolves Location headers.
	 *
	 * @var UrlNormalizer
	 */
	private UrlNormalizer $normalizer;

	/**
	 * Classifier.
	 *
	 * @var Classifier
	 */
	private Classifier $classifier;

	/**
	 * Constructor.
	 *
	 * @param Options         $options    Settings.
	 * @param UrlNormalizer   $normalizer Normalizer.
	 * @param Classifier|null $classifier Classifier.
	 */
	public function __construct( Options $options, UrlNormalizer $normalizer, ?Classifier $classifier = null ) {
		$this->options    = $options;
		$this->normalizer = $normalizer;
		$this->classifier = $classifier ?? new Classifier();
	}

	/**
	 * Checks a URL.
	 *
	 * @param string     $url      Normalized URL.
	 * @param bool       $internal Own site: private IPs are allowed (local copies, intranets).
	 * @param bool       $browser  Send a browser User-Agent regardless of settings.
	 * @param float|null $deadline microtime(true) the whole check must finish by. Each request's
	 *                             timeout is capped by the time left; when too little is left,
	 *                             the check is deferred instead of failing the link.
	 */
	public function check( string $url, bool $internal = false, bool $browser = false, ?float $deadline = null ): CheckResult {
		$start   = microtime( true );
		$current = self::check_target( $url );
		$seen    = array( $current => true );
		$hops    = 0;

		while ( true ) {
			// Private addresses are allowed only for this site's own host. A redirect from an
			// internal link to another host (an open redirect, say) gets the full check again.
			$own      = $internal && ( 0 === $hops || $this->normalizer->is_internal( $current ) );
			$response = $this->timed_request( $current, 'HEAD', $own, $browser, $deadline );
			if ( null !== $response && $this->should_retry_with_get( $response ) ) {
				$get = $this->timed_request( $current, 'GET', $own, $browser, $deadline );
				// HEAD already waited the full timeout: if GET cannot run or is cut short,
				// that timeout is the answer. Deferring here would retry the same slow link
				// at the head of every batch and never reach a verdict.
				$head_timed_out = is_wp_error( $response ) && 'timeout' === Classifier::error_code( $response );
				$response       = ( null === $get && $head_timed_out ) ? $response : $get;
			}
			if ( null === $response ) {
				return CheckResult::deferred();
			}

			$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

			if ( is_wp_error( $response ) ) {
				return $this->classifier->from_error( $response, $current, $hops, $ms );
			}

			$code    = (int) wp_remote_retrieve_response_code( $response );
			$headers = self::headers( $response );

			if ( in_array( $code, self::REDIRECTS, true ) && ! empty( $headers['location'] ) ) {
				$location = is_array( $headers['location'] ) ? (string) end( $headers['location'] ) : (string) $headers['location'];
				$next     = $this->normalizer->normalize( $location, $current );
				++$hops;
				if ( null === $next ) {
					return new CheckResult( LinkStatus::MANUAL, $code, 'bad_redirect', $current, $hops, $ms );
				}
				if ( $hops > self::MAX_HOPS || isset( $seen[ $next ] ) ) {
					// Often a cookie or consent loop that browsers get through: a human should look.
					return new CheckResult( LinkStatus::MANUAL, $code, 'redirect_loop', $next, $hops, $ms );
				}
				$seen[ $next ] = true;
				$current       = $next;
				continue;
			}

			return $this->classifier->from_response( $code, $headers, $url, $current, $hops, $ms );
		}
	}

	/**
	 * URL that is actually requested. YouTube answers 200 for removed videos, so
	 * video URLs are checked through YouTube's public oEmbed endpoint, which
	 * answers 404 for removed or private videos. The request goes straight to
	 * YouTube, exactly like checking the link itself.
	 *
	 * @param string $url Normalized URL.
	 */
	public static function check_target( string $url ): string {
		$pattern = '~^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~';
		if ( preg_match( $pattern, $url, $m ) ) {
			return 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode( 'https://www.youtube.com/watch?v=' . $m[1] );
		}
		return $url;
	}

	/**
	 * Configured timeout in seconds.
	 */
	public function configured_timeout(): int {
		return max( 1, (int) $this->options->get( 'request_timeout' ) );
	}

	/**
	 * Sends a request with its timeout capped by the deadline.
	 *
	 * @param string     $url      URL.
	 * @param string     $method   HEAD or GET.
	 * @param bool       $internal Allow private IPs.
	 * @param bool       $browser  Browser User-Agent.
	 * @param float|null $deadline Deadline or null.
	 * @return array<string, mixed>|\WP_Error|null Null when there is no time left, or when a capped
	 *                              request timed out (the link may be fine, only our time ran out).
	 */
	private function timed_request( string $url, string $method, bool $internal, bool $browser, ?float $deadline ) {
		$timeout = $this->configured_timeout();
		if ( null !== $deadline ) {
			$left = (int) floor( $deadline - microtime( true ) );
			if ( $left < self::MIN_REQUEST_SECONDS ) {
				return null;
			}
			$timeout = min( $timeout, $left );
		}

		$response = $this->request( $url, $method, $internal, $browser, $timeout );

		if ( $timeout < $this->configured_timeout() && is_wp_error( $response ) && 'timeout' === Classifier::error_code( $response ) ) {
			return null;
		}
		return $response;
	}

	/**
	 * Sends one request.
	 *
	 * @param string $url      URL.
	 * @param string $method   HEAD or GET.
	 * @param bool   $internal Allow private IPs.
	 * @param bool   $browser  Browser User-Agent.
	 * @param int    $timeout  Seconds.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( string $url, string $method, bool $internal, bool $browser, int $timeout ) {
		$args = array(
			'method'             => $method,
			'timeout'            => $timeout,
			'redirection'        => 0,
			'user-agent'         => $browser ? self::BROWSER_UA : $this->user_agent(),
			'headers'            => array(
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
				'Accept-Language' => 'en-US,en;q=0.8',
			),
			'sslverify'          => true,
			'reject_unsafe_urls' => ! $internal,
		);
		if ( 'GET' === $method ) {
			$args['limit_response_size'] = 32 * KB_IN_BYTES; // Body is not needed.
		}

		/**
		 * Filters request arguments for link checks.
		 *
		 * @param array  $args HTTP API arguments.
		 * @param string $url  URL being checked.
		 */
		$args = apply_filters( 'lkeeper_http_args', $args, $url );

		return wp_remote_request( $url, $args );
	}

	/**
	 * Whether a HEAD answer should be confirmed with GET.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response.
	 */
	private function should_retry_with_get( $response ): bool {
		if ( is_wp_error( $response ) ) {
			// A missing domain will not appear for GET either; a blocked URL is blocked for both.
			return ! in_array( Classifier::error_code( $response ), array( 'dns', 'blocked' ), true );
		}
		return in_array( (int) wp_remote_retrieve_response_code( $response ), self::RETRY_WITH_GET, true );
	}

	/**
	 * Whether every request already uses the browser User-Agent.
	 */
	public function uses_browser_ua(): bool {
		return (bool) $this->options->get( 'browser_user_agent' );
	}

	/**
	 * User agent: honest by default, browser-like when enabled in settings.
	 */
	public function user_agent(): string {
		if ( $this->uses_browser_ua() ) {
			return self::BROWSER_UA;
		}
		return 'LinkKeeper/' . ( defined( 'LKEEPER_VERSION' ) ? LKEEPER_VERSION : '0' ) . ' (+https://wordpress.org/plugins/link-keeper/)';
	}

	/**
	 * Lower-case header array.
	 *
	 * @param array<string, mixed> $response Response.
	 * @return array<string, string|string[]>
	 */
	private static function headers( array $response ): array {
		$headers = wp_remote_retrieve_headers( $response );
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}
		$out = array();
		foreach ( (array) $headers as $name => $value ) {
			$out[ strtolower( (string) $name ) ] = $value;
		}
		return $out;
	}
}
