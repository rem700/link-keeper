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

	/**
	 * Comment content for editing.
	 *
	 * @param int $id Comment ID.
	 * @return array{html:string, base:string, title:string, edit_url:string, version:string}|null
	 */
	public function load( int $id ): ?array {
		clean_comment_cache( $id );
		$comment = get_comment( $id );
		if ( ! $comment instanceof \WP_Comment ) {
			return null;
		}
		$permalink = get_permalink( (int) $comment->comment_post_ID );
		return array(
			'html'     => (string) $comment->comment_content,
			'base'     => is_string( $permalink ) ? $permalink : home_url( '/' ),
			/* translators: %s: post title. */
			'title'    => sprintf( __( 'Comment on “%s”', 'link-keeper' ), get_the_title( (int) $comment->comment_post_ID ) ),
			'edit_url' => (string) get_edit_comment_link( $id ),
			'version'  => md5( (string) $comment->comment_content ),
		);
	}

	/**
	 * Saves the comment unless its text changed since load(). Comments have no revisions.
	 *
	 * @param int    $id      Comment ID.
	 * @param string $html    New content.
	 * @param string $version md5 of the text read by load().
	 */
	public function save( int $id, string $html, string $version ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- must bypass the object cache to see a concurrent edit.
		$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT comment_content FROM {$wpdb->comments} WHERE comment_ID = %d", $id ) );
		if ( md5( $current ) !== $version ) {
			return 'changed_meanwhile';
		}
		$result = wp_update_comment(
			wp_slash(
				array(
					'comment_ID'      => $id,
					'comment_content' => $html,
				)
			),
			true
		);
		return is_wp_error( $result ) || false === $result ? 'save_failed' : null;
	}
}
