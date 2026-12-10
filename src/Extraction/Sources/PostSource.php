<?php
/**
 * Posts, pages and custom post types.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Extraction\Sources;

use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads post_content of posts whose type and status are selected in settings.
 * Page builders that keep content in post meta are not scanned in the MVP.
 */
final class PostSource implements Source {

	public const TYPE = 'post';

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private Options $options;

	/**
	 * Constructor.
	 *
	 * @param Options $options Settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * Whether a post should be scanned.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function is_eligible( \WP_Post $post ): bool {
		return in_array( $post->post_type, $this->options->post_types(), true )
			&& in_array( $post->post_status, $this->options->post_statuses(), true );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $id Object ID.
	 */
	public function content( int $id ): ?string {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ! $this->is_eligible( $post ) ) {
			return null;
		}
		return (string) $post->post_content;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $id Object ID.
	 */
	public function base_url( int $id ): string {
		$url = get_permalink( $id );
		return is_string( $url ) && '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * Post content for editing.
	 *
	 * @param int $id Post ID.
	 * @return array{html:string, base:string, title:string, edit_url:string, version:string}|null
	 */
	public function load( int $id ): ?array {
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$permalink = get_permalink( $post );
		return array(
			'html'     => (string) $post->post_content,
			'base'     => is_string( $permalink ) ? $permalink : home_url( '/' ),
			'title'    => '' !== $post->post_title ? $post->post_title : '#' . $id,
			'edit_url' => (string) get_edit_post_link( $id, 'raw' ),
			'version'  => (string) $post->post_modified_gmt,
		);
	}

	/**
	 * Saves the post (with a revision) unless it was modified since load().
	 *
	 * @param int    $id      Post ID.
	 * @param string $html    New content.
	 * @param string $version post_modified_gmt read by load().
	 */
	public function save( int $id, string $html, string $version ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- must bypass the object cache to see a concurrent edit.
		$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_modified_gmt FROM {$wpdb->posts} WHERE ID = %d", $id ) );
		if ( $current !== $version ) {
			return 'changed_meanwhile';
		}
		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_content' => $html,
				)
			),
			true
		);
		return is_wp_error( $result ) ? 'save_failed' : null;
	}
}
