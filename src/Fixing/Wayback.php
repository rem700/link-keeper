<?php
/**
 * Web Archive lookup.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Fixing;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the Internet Archive for the closest saved copy of a URL.
 *
 * Runs only when a user clicks "Find in Web Archive" for one link: the URL
 * is then sent to archive.org. Nothing is looked up in the background.
 */
final class Wayback {

	public const ENDPOINT = 'https://archive.org/wayback/available';

	/**
	 * Closest working snapshot.
	 *
	 * @param string $url Link URL.
	 * @return array{url:string, timestamp:string}|null|\WP_Error Null when the archive has no copy.
	 */
	public function lookup( string $url ) {
		$response = wp_safe_remote_get(
			add_query_arg( 'url', rawurlencode( $url ), self::ENDPOINT ),
			array(
				'timeout'    => 10,
				'user-agent' => 'LinkKeeper/' . LKEEPER_VERSION . '; +https://wordpress.org/plugins/link-keeper/',
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new \WP_Error( 'wayback_http', 'HTTP ' . (int) wp_remote_retrieve_response_code( $response ) );
		}

		$data    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$closest = is_array( $data ) ? ( $data['archived_snapshots']['closest'] ?? null ) : null;
		if ( ! is_array( $closest ) || empty( $closest['available'] ) || empty( $closest['url'] ) || '200' !== (string) ( $closest['status'] ?? '200' ) ) {
			return null;
		}

		$snapshot = (string) preg_replace( '~^http://~i', 'https://', (string) $closest['url'] );
		if ( ! preg_match( '~^https://web\.archive\.org/web/\d+~', $snapshot ) || null === LinkFixer::sanitize_new_url( $snapshot ) ) {
			return null;
		}
		return array(
			'url'       => $snapshot,
			'timestamp' => (string) ( $closest['timestamp'] ?? '' ),
		);
	}
}
