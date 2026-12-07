<?php
/**
 * Turns URLs found in content into one canonical absolute form.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Extraction;

defined( 'ABSPATH' ) || exit;

/**
 * Normalization rules:
 * - only http/https are kept (mailto:, tel:, javascript:, data:, ftp: etc. are skipped);
 * - relative and protocol-relative URLs are resolved against the page URL;
 * - scheme and host are lower-cased, default ports and #fragments are removed;
 * - "." and ".." path segments are resolved, spaces are encoded.
 */
final class UrlNormalizer {

	/**
	 * Hosts treated as "this site" (home host with and without www.).
	 *
	 * @var string[]
	 */
	private array $site_hosts;

	/**
	 * Constructor.
	 *
	 * @param string|null $home_url Site URL; defaults to home_url().
	 */
	public function __construct( ?string $home_url = null ) {
		$home = (string) wp_parse_url( $home_url ?? home_url( '/' ), PHP_URL_HOST );
		$home = strtolower( $home );
		$bare = preg_replace( '/^www\./', '', $home );

		$this->site_hosts = array_values( array_unique( array_filter( array( $home, $bare, 'www.' . $bare ) ) ) );
	}

	/**
	 * Normalizes a URL.
	 *
	 * @param string $raw  URL as found in HTML (entities already decoded).
	 * @param string $base Absolute URL of the page the link is on.
	 * @return string|null Absolute URL, or null when it is not a checkable web link.
	 */
	public function normalize( string $raw, string $base ): ?string {
		$url = trim( $raw, " \t\n\r\0\x0B\xC2\xA0" );
		if ( '' === $url || '#' === $url[0] ) {
			return null;
		}

		// Remove fragment early.
		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}

		if ( preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $url, $m ) ) {
			$scheme = strtolower( $m[1] );
			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				return null;
			}
		} else {
			$url = $this->resolve( $url, $base );
			if ( null === $url ) {
				return null;
			}
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = rtrim( strtolower( $parts['host'] ), '.' );
		if ( '' === $host || preg_match( '/[\s<>"{}|\\\\^`]/', $host ) ) {
			return null;
		}

		$port = '';
		if ( isset( $parts['port'] ) ) {
			$default = ( 'https' === $scheme ) ? 443 : 80;
			if ( (int) $parts['port'] !== $default ) {
				$port = ':' . (int) $parts['port'];
			}
		}

		$userinfo = '';
		if ( isset( $parts['user'] ) ) {
			$userinfo = $parts['user'] . ( isset( $parts['pass'] ) ? ':' . $parts['pass'] : '' ) . '@';
		}

		$path = $this->remove_dot_segments( $parts['path'] ?? '' );
		if ( '' === $path ) {
			$path = '/';
		}

		$query = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';

		$normalized = $scheme . '://' . $userinfo . $host . $port . $path . $query;

		return str_replace( ' ', '%20', $normalized );
	}

	/**
	 * Whether the URL points to this site.
	 *
	 * @param string $url Normalized URL.
	 */
	public function is_internal( string $url ): bool {
		return in_array( $this->host( $url ), $this->site_hosts, true );
	}

	/**
	 * Lower-case host of a normalized URL.
	 *
	 * @param string $url Normalized URL.
	 */
	public function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/**
	 * Hash used as the unique key of a URL.
	 *
	 * @param string $url Normalized URL.
	 */
	public static function hash( string $url ): string {
		return sha1( $url );
	}

	/**
	 * Resolves a relative reference against a base URL (RFC 3986, section 5.2).
	 *
	 * @param string $ref  Relative reference.
	 * @param string $base Absolute base URL.
	 */
	private function resolve( string $ref, string $base ): ?string {
		$b = wp_parse_url( $base );
		if ( ! is_array( $b ) || empty( $b['scheme'] ) || empty( $b['host'] ) ) {
			return null;
		}
		$scheme    = strtolower( $b['scheme'] );
		$authority = $b['host'] . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );

		if ( 0 === strpos( $ref, '//' ) ) {
			return $scheme . ':' . $ref;
		}

		$base_path = $b['path'] ?? '/';
		if ( '' === $base_path ) {
			$base_path = '/';
		}

		if ( '' === $ref ) {
			return null;
		}

		if ( '?' === $ref[0] ) {
			return $scheme . '://' . $authority . $base_path . $ref;
		}

		if ( '/' === $ref[0] ) {
			return $scheme . '://' . $authority . $ref;
		}

		$dir = substr( $base_path, 0, (int) strrpos( $base_path, '/' ) + 1 );
		return $scheme . '://' . $authority . $dir . $ref;
	}

	/**
	 * Removes "." and ".." segments from a path.
	 *
	 * @param string $path URL path.
	 */
	private function remove_dot_segments( string $path ): string {
		if ( '' === $path || ( false === strpos( $path, './' ) && ! preg_match( '#/\.\.?$#', $path ) ) ) {
			return $path;
		}

		$segments = explode( '/', $path );
		$output   = array();
		$last     = count( $segments ) - 1;

		foreach ( $segments as $i => $segment ) {
			if ( '.' === $segment ) {
				if ( $i === $last ) {
					$output[] = '';
				}
				continue;
			}
			if ( '..' === $segment ) {
				if ( count( $output ) > 1 ) {
					array_pop( $output );
				}
				if ( $i === $last ) {
					$output[] = '';
				}
				continue;
			}
			$output[] = $segment;
		}

		$result = implode( '/', $output );
		if ( '/' === $path[0] && ( '' === $result || '/' !== $result[0] ) ) {
			$result = '/' . $result;
		}
		return $result;
	}
}
