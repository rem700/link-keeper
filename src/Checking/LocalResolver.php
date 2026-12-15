<?php
/**
 * Checks internal links without HTTP requests.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

defined( 'ABSPATH' ) || exit;

/**
 * Answers for posts, uploaded files and home pages are certain, so they are
 * definitive (no repeat check). Anything else (archives, custom routes) falls
 * back to an HTTP request to the own site.
 *
 * Multilingual sites (Polylang, WPML): the home page of every language counts
 * as a home page, and a post URL with a language prefix that url_to_postid()
 * does not understand is tried again without the prefix. Each HTTP request to
 * the own site renders a full page, which can exhaust shared hosting limits.
 */
final class LocalResolver {

	/**
	 * Resolves an internal URL.
	 *
	 * @param string $url Normalized internal URL.
	 * @return CheckResult|null Null when the URL cannot be judged locally.
	 */
	public function resolve( string $url ): ?CheckResult {
		$file = $this->resolve_upload( $url );
		if ( null !== $file ) {
			return $file;
		}

		if ( $this->is_home( $url ) ) {
			return CheckResult::local( LinkStatus::OK );
		}

		$post_id = url_to_postid( $url );
		if ( $post_id <= 0 ) {
			$post_id = $this->post_id_without_language( $url );
		}
		if ( $post_id <= 0 ) {
			return null;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return CheckResult::local( LinkStatus::BROKEN, 'post_missing' );
		}

		switch ( $post->post_status ) {
			case 'publish':
			case 'inherit': // Attachment pages.
				return CheckResult::local( LinkStatus::OK );
			case 'private':
			case 'future':
				return CheckResult::local( LinkStatus::MANUAL, 'post_' . $post->post_status );
			default:
				return CheckResult::local( LinkStatus::BROKEN, 'post_' . sanitize_key( $post->post_status ) );
		}
	}

	/**
	 * Files under the uploads folder: checks that the file exists.
	 *
	 * @param string $url Normalized URL.
	 */
	private function resolve_upload( string $url ): ?CheckResult {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
			return null;
		}

		$strip = static function ( string $u ): string {
			return (string) preg_replace( '#^https?://(www\.)?#i', '', $u );
		};
		$base  = trailingslashit( $strip( $uploads['baseurl'] ) );
		$path  = $strip( (string) strtok( $url, '?' ) );

		if ( 0 !== stripos( $path, $base ) ) {
			return null;
		}

		$relative = rawurldecode( substr( $path, strlen( $base ) ) );
		// Reject path traversal, but not file names such as "photo..jpg".
		if ( '' === $relative || in_array( '..', preg_split( '~[/\x5C]~', $relative ), true ) ) {
			return null;
		}

		$file = trailingslashit( $uploads['basedir'] ) . $relative;
		return file_exists( $file )
			? CheckResult::local( LinkStatus::OK )
			: CheckResult::local( LinkStatus::BROKEN, 'file_missing' );
	}

	/**
	 * Home URLs of all languages (one entry on a single-language site).
	 *
	 * @return string[] Comparable forms, see comparable().
	 */
	public function home_urls(): array {
		$homes = array( home_url( '/' ) );

		$homes = array_merge( $homes, $this->polylang_homes() );

		if ( has_filter( 'wpml_permalink' ) ) {
			$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
			foreach ( is_array( $languages ) ? array_keys( $languages ) : array() as $code ) {
				$homes[] = (string) apply_filters( 'wpml_permalink', home_url( '/' ), (string) $code, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
			}
		}

		/**
		 * Filters the URLs treated as the site's home pages (always working).
		 *
		 * @param string[] $homes Home URLs.
		 */
		$homes = (array) apply_filters( 'lkeeper_home_urls', $homes );

		return array_values( array_unique( array_filter( array_map( array( self::class, 'comparable' ), array_map( 'strval', $homes ) ) ) ) );
	}

	/**
	 * Home URLs of Polylang languages. pll_home_url() returns the root URL in
	 * wp-admin (where "Run one batch now" runs), so the language objects are asked.
	 *
	 * @return string[]
	 */
	private function polylang_homes(): array {
		if ( ! function_exists( 'PLL' ) ) {
			return array();
		}
		$pll = PLL();
		if ( ! is_object( $pll ) || ! isset( $pll->model ) || ! is_object( $pll->model ) || ! method_exists( $pll->model, 'get_languages_list' ) ) {
			return array();
		}
		$homes = array();
		foreach ( (array) $pll->model->get_languages_list() as $language ) {
			if ( is_object( $language ) && method_exists( $language, 'get_home_url' ) ) {
				$homes[] = (string) $language->get_home_url();
			} elseif ( is_object( $language ) && isset( $pll->links_model ) && is_object( $pll->links_model ) && method_exists( $pll->links_model, 'home_url' ) ) {
				$homes[] = (string) $pll->links_model->home_url( $language );
			}
		}
		return $homes;
	}

	/**
	 * Language prefixes of the home URLs, such as "/en/" or "/ua/".
	 *
	 * @return string[] Paths that start and end with a slash; never "/".
	 */
	private function language_paths(): array {
		$root  = self::comparable( home_url( '/' ) );
		$paths = array();
		foreach ( $this->home_urls() as $home ) {
			if ( $home !== $root && 0 === strpos( $home, $root ) ) {
				$paths[] = substr( $home, strlen( $root ) );
			}
		}
		return $paths;
	}

	/**
	 * Whether the URL is a home page (without query string).
	 *
	 * @param string $url Normalized URL.
	 */
	private function is_home( string $url ): bool {
		if ( false !== strpos( $url, '?' ) ) {
			return false;
		}
		return in_array( self::comparable( $url ), $this->home_urls(), true );
	}

	/**
	 * Post ID for a URL with a language prefix that url_to_postid() could not read.
	 *
	 * @param string $url Normalized URL.
	 */
	private function post_id_without_language( string $url ): int {
		$root = self::comparable( home_url( '/' ) );
		$path = self::comparable( $url );
		if ( 0 !== strpos( $path, $root ) ) {
			return 0;
		}
		$rest = '/' . ltrim( substr( $path, strlen( $root ) ), '/' );
		foreach ( $this->language_paths() as $prefix ) {
			$prefix = '/' . ltrim( $prefix, '/' );
			if ( 0 === strpos( $rest, $prefix ) && strlen( $rest ) > strlen( $prefix ) ) {
				$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
				$plain = home_url( '/' . substr( $rest, strlen( $prefix ) ) ) . ( '' !== $query ? '?' . $query : '' );
				return (int) url_to_postid( $plain );
			}
		}
		return 0;
	}

	/**
	 * URL without scheme, "www.", query and fragment, with a lowercase host and a trailing slash.
	 *
	 * @param string $url URL.
	 */
	public static function comparable( string $url ): string {
		$url = (string) strtok( (string) strtok( $url, '#' ), '?' );
		$url = (string) preg_replace( '#^https?://(www\.)?#i', '', $url );
		if ( '' === $url ) {
			return '';
		}
		$slash = strpos( $url, '/' );
		$host  = false === $slash ? $url : substr( $url, 0, $slash );
		$path  = false === $slash ? '' : substr( $url, $slash );
		return trailingslashit( strtolower( $host ) . $path ); // Paths are case-sensitive; hosts are not.
	}
}
