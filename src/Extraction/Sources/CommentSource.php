<?php
/**
 * Approved comments (optional).
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Extraction\Sources;

use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads comment text when comment scanning is enabled. The commenter's website
 * field is not scanned.
 */
final class CommentSource implements Source {

	public const TYPE = 'comment';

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
	 * {@inheritDoc}
	 *
	 * @param int $id Object ID.
	 */
	public function content( int $id ): ?string {
		if ( ! $this->options->scan_comments() ) {
			return null;
		}
		$comment = get_comment( $id );
		if ( ! $comment instanceof \WP_Comment || '1' !== (string) $comment->comment_approved ) {
			return null;
		}
		return (string) $comment->comment_content;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $id Object ID.
	 */
	public function base_url( int $id ): string {
		$comment = get_comment( $id );
		if ( $comment instanceof \WP_Comment ) {
			$url = get_permalink( (int) $comment->comment_post_ID );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		return home_url( '/' );
	}
}
