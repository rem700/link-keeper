<?php
/**
 * Checks internal links without HTTP requests.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

defined( 'ABSPATH' ) || exit;

/**
 * Answers for posts and uploaded files are certain, so they are definitive
 * (no repeat check). Anything else (archives, home page, custom routes) falls
 * back to an HTTP request to the own site.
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

		$post_id = url_to_postid( $url );
		if ( $post_id <= 0 ) {
			return null;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new CheckResult( LinkStatus::BROKEN, null, 'post_missing', null, 0, 0, null, true );
		}

		switch ( $post->post_status ) {
			case 'publish':
			case 'inherit': // Attachment pages.
				return new CheckResult( LinkStatus::OK, null, null, null, 0, 0, null, true );
			case 'private':
			case 'future':
				return new CheckResult( LinkStatus::MANUAL, null, 'post_' . $post->post_status, null, 0, 0, null, true );
			default:
				return new CheckResult( LinkStatus::BROKEN, null, 'post_' . sanitize_key( $post->post_status ), null, 0, 0, null, true );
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
			? new CheckResult( LinkStatus::OK, null, null, null, 0, 0, null, true )
			: new CheckResult( LinkStatus::BROKEN, null, 'file_missing', null, 0, 0, null, true );
	}
}
