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
}
