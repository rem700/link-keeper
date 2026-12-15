<?php
/**
 * Maps HTTP answers and transport errors to link categories.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

defined( 'ABSPATH' ) || exit;

/**
 * Conservative by design: only answers that really mean "gone" are BROKEN.
 * Anything that may be bot protection, rate limiting or a temporary server
 * problem is MANUAL, so the report never cries wolf.
 */
final class Classifier {

	public const SHORT_LINK_HOSTS = array(
		'maps.app.goo.gl',
		'goo.gl',
		'g.co',
		'bit.ly',
		'tinyurl.com',
		't.co',
		'ow.ly',
		'buff.ly',
		'is.gd',
		'cutt.ly',
		'rebrand.ly',
		'shorturl.at',
		'lnkd.in',
		'fb.me',
		'ig.me',
		'm.me',
		'wa.me',
		'youtu.be',
		'amzn.to',
		'spoti.fi',
		'tiny.cc',
	);

	private const GONE = array( 404, 410 );

	/**
	 * Classifies a final (non-redirect) HTTP response.
	 *
	 * @param int                  $code         HTTP status.
	 * @param array<string, mixed> $headers Lower-case header name => value.
	 * @param string               $original_url URL that was checked.
	 * @param string               $final_url    URL that answered.
	 * @param int                  $hops         Redirects followed.
	 * @param int                  $ms           Elapsed milliseconds.
	 */
	public function from_response( int $code, array $headers, string $original_url, string $final_url, int $hops, int $ms ): CheckResult {
		$final = $hops > 0 ? $final_url : null;

		if ( $this->is_cloudflare_challenge( $code, $headers ) ) {
			return new CheckResult( LinkStatus::MANUAL, $code, 'cf_challenge', $final, $hops, $ms );
		}

		if ( $code >= 200 && $code < 300 ) {
			if ( $hops > 0 && self::is_redirect_to_home( $original_url, $final_url ) ) {
				// Typical for deleted pages: the site sends everything it no longer has to the home page.
				return new CheckResult( LinkStatus::BROKEN, $code, 'redirect_to_home', $final, $hops, $ms );
			}
			$category = ( $hops > 0 && ! self::is_trivial_redirect( $original_url, $final_url ) && ! self::is_short_link( $original_url ) )
				? LinkStatus::REDIRECT
				: LinkStatus::OK;
			return new CheckResult( $category, $code, null, $final, $hops, $ms );
		}

		if ( in_array( $code, self::GONE, true ) ) {
			return new CheckResult( LinkStatus::BROKEN, $code, 'http_' . $code, $final, $hops, $ms );
		}

		$retry_after = 429 === $code || 503 === $code ? self::parse_retry_after( $headers['retry-after'] ?? null ) : null;

		return new CheckResult( LinkStatus::MANUAL, $code, 'http_' . $code, $final, $hops, $ms, $retry_after );
	}

	/**
	 * Classifies a transport error (DNS, timeout, SSL, ...).
	 *
	 * @param \WP_Error $error     Error from the HTTP API.
	 * @param string    $final_url URL that failed.
	 * @param int       $hops      Redirects followed before the error.
	 * @param int       $ms        Elapsed milliseconds.
	 */
	public function from_error( \WP_Error $error, string $final_url, int $hops, int $ms ): CheckResult {
		$code  = self::error_code( $error );
		$final = $hops > 0 ? $final_url : null;

		// wp_safe_remote_*() rejects a host it cannot resolve with the same
		// "not a valid URL" error as a private IP; a dead domain is a DNS failure.
		if ( 'blocked' === $code && self::host_does_not_resolve( $final_url ) ) {
			$code = 'dns';
		}

		switch ( $code ) {
			case 'dns':
			case 'connect':
				$category = LinkStatus::BROKEN;
				break;
			case 'timeout':
				$category = LinkStatus::TIMEOUT;
				break;
			default:
				$category = LinkStatus::MANUAL;
		}

		return new CheckResult( $category, null, $code, $final, $hops, $ms );
	}

	/**
	 * Whether the host of a URL is a name that has no DNS record.
	 *
	 * @param string $url URL.
	 */
	public static function host_does_not_resolve( string $url ): bool {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host || filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ) {
			return false;
		}
		return gethostbyname( $host ) === $host;
	}

	/**
	 * Short code for a transport error. cURL numbers: 6 DNS, 7 connect, 28 timeout,
	 * 35/51/58/60/77/83 SSL, 47 too many redirects.
	 *
	 * @param \WP_Error $error Error.
	 */
	public static function error_code( \WP_Error $error ): string {
		$message = (string) $error->get_error_message();

		if ( preg_match( '/cURL error (\d+)/', $message, $m ) ) {
			switch ( (int) $m[1] ) {
				case 6:
					return 'dns';
				case 7:
					return 'connect';
				case 28:
					return 'timeout';
				case 47:
					return 'redirect_loop';
				case 35:
				case 51:
				case 58:
				case 60:
				case 77:
				case 83:
					return 'ssl';
				default:
					return 'curl_' . (int) $m[1];
			}
		}

		// WordPress translates this message: on a Russian or Ukrainian site it is not "valid URL".
		// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's own string, matched in its translated form.
		$invalid_url = __( 'A valid URL was not provided.' );
		if ( 'http_request_not_executed' === $error->get_error_code() || false !== stripos( $message, 'valid URL' ) || $message === $invalid_url ) {
			return 'blocked'; // wp_safe_remote_*: private or reserved IP.
		}
		if ( false !== stripos( $message, 'timed out' ) ) {
			return 'timeout';
		}
		if ( false !== stripos( $message, 'resolve' ) ) {
			return 'dns';
		}
		if ( false !== stripos( $message, 'SSL' ) || false !== stripos( $message, 'certificate' ) ) {
			return 'ssl';
		}
		return 'error';
	}

	/**
	 * Cloudflare (and similar) bot challenge instead of the real page.
	 *
	 * @param int                  $code    HTTP status.
	 * @param array<string, mixed> $headers Lower-case headers.
	 */
	public function is_cloudflare_challenge( int $code, array $headers ): bool {
		if ( isset( $headers['cf-mitigated'] ) && false !== stripos( (string) $headers['cf-mitigated'], 'challenge' ) ) {
			return true;
		}
		$server = strtolower( (string) ( $headers['server'] ?? '' ) );
		return in_array( $code, array( 403, 503 ), true ) && ( false !== strpos( $server, 'cloudflare' ) || isset( $headers['cf-ray'] ) );
	}

	/**
	 * A redirect that only adds https, www or a trailing slash is not worth reporting.
	 *
	 * @param string $from Original URL.
	 * @param string $to   Final URL.
	 */
	public static function is_trivial_redirect( string $from, string $to ): bool {
		$strip = static function ( string $url ): string {
			$url = (string) preg_replace( '#^https?://(www\.)?#i', '', $url );
			return rtrim( strtolower( $url ), '/' );
		};
		return $strip( $from ) === $strip( $to );
	}

	/**
	 * Short links (maps.app.goo.gl, bit.ly, ...) always redirect: that is their job.
	 * Replacing them with the final URL would put long, often personal addresses
	 * into the content (for example Google Maps with authuser=1).
	 *
	 * @param string $url Original URL.
	 */
	public static function is_short_link( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$host = (string) preg_replace( '/^www\./', '', $host );
		/**
		 * Filters the hosts of link shorteners whose redirects are expected.
		 *
		 * @param string[] $hosts Hosts without "www.".
		 */
		$hosts = (array) apply_filters( 'lkeeper_short_link_hosts', self::SHORT_LINK_HOSTS );
		return '' !== $host && in_array( $host, array_map( 'strtolower', array_map( 'strval', $hosts ) ), true );
	}

	/**
	 * A deep link that ends on a home page (/, /index.html, /en/) is a removed page.
	 * A link to a home page itself, or a redirect between home pages, is not.
	 *
	 * @param string $from Original URL.
	 * @param string $to   Final URL.
	 */
	public static function is_redirect_to_home( string $from, string $to ): bool {
		return ! self::is_home( $from ) && self::is_home( $to );
	}

	/**
	 * Whether a URL is a site's home page.
	 *
	 * @param string $url URL.
	 */
	public static function is_home( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! empty( $parts['query'] ) ) {
			return false;
		}
		$path = strtolower( $parts['path'] ?? '/' );
		return (bool) preg_match( '#^/?(index\.(php|html?|aspx?))?$|^/[a-z]{2}(-[a-z]{2})?/?$#', $path );
	}

	/**
	 * Seconds from a Retry-After header (number or HTTP date).
	 *
	 * @param mixed $value Header value.
	 */
	public static function parse_retry_after( $value ): ?int {
		if ( is_array( $value ) ) {
			$value = end( $value );
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( ctype_digit( $value ) ) {
			return min( (int) $value, WEEK_IN_SECONDS );
		}
		$time = strtotime( $value );
		return false === $time ? null : max( 0, min( $time - time(), WEEK_IN_SECONDS ) );
	}
}
