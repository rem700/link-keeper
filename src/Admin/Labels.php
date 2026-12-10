<?php
/**
 * Human-readable labels.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Admin;

use LinkKeeper\Checking\LinkStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Translatable texts for statuses, tabs and error codes.
 */
final class Labels {

	/**
	 * Status label.
	 *
	 * @param string $status Status.
	 */
	public static function status( string $status ): string {
		$labels = array(
			LinkStatus::PENDING  => __( 'Waiting for check', 'link-keeper' ),
			LinkStatus::OK       => __( 'OK', 'link-keeper' ),
			LinkStatus::REDIRECT => __( 'Redirect', 'link-keeper' ),
			LinkStatus::SUSPECT  => __( 'Rechecking', 'link-keeper' ),
			LinkStatus::BROKEN   => __( 'Broken', 'link-keeper' ),
			LinkStatus::TIMEOUT  => __( 'Timeout', 'link-keeper' ),
			LinkStatus::MANUAL   => __( 'Needs manual check', 'link-keeper' ),
			LinkStatus::IGNORED  => __( 'Ignored', 'link-keeper' ),
			LinkStatus::EXCLUDED => __( 'Excluded', 'link-keeper' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Report tab label.
	 *
	 * @param string $tab Tab key.
	 */
	public static function tab( string $tab ): string {
		$labels = array(
			'problems' => __( 'Problems', 'link-keeper' ),
			'broken'   => __( 'Broken', 'link-keeper' ),
			'manual'   => __( 'Manual check', 'link-keeper' ),
			'timeout'  => __( 'Timeout', 'link-keeper' ),
			'redirect' => __( 'Redirects', 'link-keeper' ),
			'suspect'  => __( 'Rechecking', 'link-keeper' ),
			'pending'  => __( 'Not checked yet', 'link-keeper' ),
			'ok'       => __( 'OK', 'link-keeper' ),
			'ignored'  => __( 'Ignored', 'link-keeper' ),
			'excluded' => __( 'Excluded', 'link-keeper' ),
			'all'      => __( 'All', 'link-keeper' ),
		);
		return $labels[ $tab ] ?? $tab;
	}

	/**
	 * Element label.
	 *
	 * @param string $element Element name.
	 */
	public static function element( string $element ): string {
		$labels = array(
			'a'      => __( 'Link', 'link-keeper' ),
			'img'    => __( 'Image', 'link-keeper' ),
			'iframe' => __( 'Iframe', 'link-keeper' ),
			'embed'  => __( 'Embed', 'link-keeper' ),
		);
		return $labels[ $element ] ?? $element;
	}

	/**
	 * Explanation of a check result.
	 *
	 * @param string|null $error_code Error code.
	 * @param int|null    $http_code  HTTP status.
	 */
	public static function reason( ?string $error_code, ?int $http_code ): string {
		$fixed = array(
			'dns'              => __( 'Domain does not exist', 'link-keeper' ),
			'connect'          => __( 'Server refused the connection', 'link-keeper' ),
			'timeout'          => __( 'Server did not answer in time', 'link-keeper' ),
			'ssl'              => __( 'SSL certificate problem', 'link-keeper' ),
			'cf_challenge'     => __( 'Bot protection (Cloudflare) — open it in a browser', 'link-keeper' ),
			'redirect_loop'    => __( 'Redirect loop — open it in a browser', 'link-keeper' ),
			'redirect_to_home' => __( 'Redirects to the home page: the page was probably removed', 'link-keeper' ),
			'bad_redirect'     => __( 'Invalid redirect', 'link-keeper' ),
			'blocked'          => __( 'Address in a private network, not checked', 'link-keeper' ),
			'bot_blocked'      => __( 'Works in a browser, refuses automated checks', 'link-keeper' ),
			'file_missing'     => __( 'File is missing from the uploads folder', 'link-keeper' ),
			'post_missing'     => __( 'Post does not exist', 'link-keeper' ),
			'post_draft'       => __( 'Links to a draft', 'link-keeper' ),
			'post_pending'     => __( 'Links to a post pending review', 'link-keeper' ),
			'post_trash'       => __( 'Links to a post in the trash', 'link-keeper' ),
			'post_private'     => __( 'Links to a private post', 'link-keeper' ),
			'post_future'      => __( 'Links to a scheduled post', 'link-keeper' ),
		);
		if ( null !== $error_code && isset( $fixed[ $error_code ] ) ) {
			return $fixed[ $error_code ];
		}

		$http = array(
			401 => __( 'Requires login (401)', 'link-keeper' ),
			403 => __( 'Access denied (403)', 'link-keeper' ),
			404 => __( 'Not found (404)', 'link-keeper' ),
			410 => __( 'Gone (410)', 'link-keeper' ),
			429 => __( 'Too many requests (429)', 'link-keeper' ),
			500 => __( 'Server error (500)', 'link-keeper' ),
			502 => __( 'Bad gateway (502)', 'link-keeper' ),
			503 => __( 'Service unavailable (503)', 'link-keeper' ),
		);
		if ( null !== $http_code && isset( $http[ $http_code ] ) ) {
			return $http[ $http_code ];
		}
		if ( null !== $http_code && $http_code > 0 ) {
			/* translators: %d: HTTP status code. */
			return sprintf( __( 'HTTP %d', 'link-keeper' ), $http_code );
		}
		return null === $error_code ? '' : $error_code;
	}

	/**
	 * Why a post was not changed.
	 *
	 * @param string $code Skip or error code.
	 */
	public static function skip( string $code ): string {
		if ( 0 === strpos( $code, 'block:' ) ) {
			/* translators: %s: block name, e.g. core/button. */
			return sprintf( __( 'Part of a %s block — change it in the editor', 'link-keeper' ), substr( $code, 6 ) );
		}
		$labels = array(
			'media'             => __( 'Used as an image or iframe — only “Replace URL” applies', 'link-keeper' ),
			'embed'             => __( 'Embedded URL — only “Replace URL” applies', 'link-keeper' ),
			'changed_meanwhile' => __( 'The content was edited meanwhile — nothing saved, try again', 'link-keeper' ),
			'save_failed'       => __( 'Could not save', 'link-keeper' ),
			'missing'           => __( 'The post or comment no longer exists', 'link-keeper' ),
			'no_final_url'      => __( 'No final URL to use', 'link-keeper' ),
			'invalid_url'       => __( 'The new URL is not valid', 'link-keeper' ),
		);
		return $labels[ $code ] ?? $code;
	}

	/**
	 * Name of a content audit check (tab title).
	 *
	 * @param string $check Check type.
	 */
	public static function audit_check( string $check ): string {
		$labels = array(
			'alt_missing'         => __( 'Images without alt text', 'link-keeper' ),
			'alt_empty'           => __( 'Decorative images (empty alt)', 'link-keeper' ),
			'no_thumbnail'        => __( 'No featured image', 'link-keeper' ),
			'no_meta_description' => __( 'No meta description', 'link-keeper' ),
			'orphan'              => __( 'Orphan posts', 'link-keeper' ),
			'dismissed'           => __( 'Hidden', 'link-keeper' ),
		);
		return $labels[ $check ] ?? $check;
	}

	/**
	 * Short explanation shown above an audit tab.
	 *
	 * @param string $check Check type.
	 */
	public static function audit_help( string $check ): string {
		$help = array(
			'alt_missing'         => __( 'Images in the content with no alt attribute, and images that are the only content of a link but have an empty alt. Screen readers and search engines cannot tell what they show.', 'link-keeper' ),
			'alt_empty'           => __( 'Images with alt="". This is correct for purely decorative images, so these are not counted as problems. Check that none of them carries meaning.', 'link-keeper' ),
			'no_thumbnail'        => __( 'Published posts without a featured image. Pages are not checked.', 'link-keeper' ),
			'no_meta_description' => __( 'Posts with neither their own meta description nor a template for their post type in the SEO plugin.', 'link-keeper' ),
			'orphan'              => __( 'Published posts that no other scanned post links to. Links in menus, widgets, theme templates and page builders are not scanned, so check before acting. The front page, blog page and privacy policy are skipped.', 'link-keeper' ),
			'dismissed'           => __( 'Issues you chose not to see. They come back here as long as they still exist.', 'link-keeper' ),
		);
		return $help[ $check ] ?? '';
	}
}
