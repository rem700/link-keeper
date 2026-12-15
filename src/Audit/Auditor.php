<?php
/**
 * Content audit checks.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Audit;

use LinkKeeper\Extraction\Sources\PostSource;
use LinkKeeper\Repository\AuditRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\SourceRepository;
use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Per-post checks run right after a post is indexed (no extra pass over the
 * content). Orphans depend on all posts, so they are recomputed site-wide
 * once indexing is idle.
 */
final class Auditor {

	public const ALT_MISSING  = 'alt_missing';
	public const ALT_EMPTY    = 'alt_empty';
	public const NO_THUMBNAIL = 'no_thumbnail';
	public const NO_META      = 'no_meta_description';
	public const ORPHAN       = 'orphan';

	/**
	 * Option that marks orphans as out of date.
	 */
	public const ORPHANS_DIRTY = 'lkeeper_orphans_dirty';

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private Options $options;

	/**
	 * Issues.
	 *
	 * @var AuditRepository
	 */
	private AuditRepository $issues;

	/**
	 * Index queue.
	 *
	 * @var SourceRepository
	 */
	private SourceRepository $sources;

	/**
	 * Links (orphan lookups).
	 *
	 * @var LinkRepository
	 */
	private LinkRepository $links;

	/**
	 * Constructor.
	 *
	 * @param Options               $options Settings.
	 * @param AuditRepository|null  $issues  Issues.
	 * @param SourceRepository|null $sources Index queue.
	 * @param LinkRepository|null   $links Links (orphan lookups).
	 */
	public function __construct( Options $options, ?AuditRepository $issues = null, ?SourceRepository $sources = null, ?LinkRepository $links = null ) {
		$this->options = $options;
		$this->issues  = $issues ?? new AuditRepository();
		$this->sources = $sources ?? new SourceRepository();
		$this->links   = $links ?? new LinkRepository();
	}

	/**
	 * All checks in display order.
	 *
	 * @return string[]
	 */
	public static function all_checks(): array {
		return array( self::ALT_MISSING, self::NO_THUMBNAIL, self::NO_META, self::ORPHAN, self::ALT_EMPTY );
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'lkeeper_source_indexed', array( $this, 'on_indexed' ), 10, 3 );
		add_action( 'lkeeper_source_removed', array( $this, 'on_removed' ), 10, 2 );
	}

	/**
	 * Checks switched on in the settings. Meta description needs an SEO plugin.
	 *
	 * @return string[]
	 */
	public function enabled_checks(): array {
		$setting = (array) $this->options->get( 'audit_checks' );
		$checks  = array();
		foreach ( self::all_checks() as $check ) {
			$group = self::ALT_EMPTY === $check ? self::ALT_MISSING : $check;
			if ( in_array( $group, $setting, true ) ) {
				$checks[] = $check;
			}
		}
		if ( '' === SeoMeta::provider() ) {
			$checks = array_values( array_diff( $checks, array( self::NO_META ) ) );
		}
		return $checks;
	}

	/**
	 * A post was indexed: run the per-post checks.
	 *
	 * @param string $type    Source type.
	 * @param int    $id      Object ID.
	 * @param string $content Content.
	 */
	public function on_indexed( $type, $id, $content ): void {
		if ( PostSource::TYPE !== $type ) {
			return;
		}
		$post = get_post( (int) $id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$this->audit_post( $post, (string) $content );
		update_option( self::ORPHANS_DIRTY, 1, false );
	}

	/**
	 * A post left the scan.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Object ID.
	 */
	public function on_removed( $type, $id ): void {
		if ( PostSource::TYPE !== $type ) {
			return;
		}
		$this->issues->delete_for_object( 'post', (int) $id );
		update_option( self::ORPHANS_DIRTY, 1, false );
	}

	/**
	 * Runs the per-post checks and stores the result.
	 *
	 * @param \WP_Post $post    Post.
	 * @param string   $content Content.
	 */
	public function audit_post( \WP_Post $post, string $content ): void {
		$checks = array_values( array_diff( $this->enabled_checks(), array( self::ORPHAN ) ) );
		$issues = array();

		if ( in_array( self::ALT_MISSING, $checks, true ) ) {
			foreach ( AltTextScanner::scan( $content ) as $image ) {
				$issues[] = array(
					'check_type' => $image['empty'] ? self::ALT_EMPTY : self::ALT_MISSING,
					'detail'     => $image['src'],
				);
			}
		}

		if ( in_array( self::NO_THUMBNAIL, $checks, true ) && in_array( $post->post_type, $this->thumbnail_post_types(), true ) && ! has_post_thumbnail( $post ) ) {
			$issues[] = array(
				'check_type' => self::NO_THUMBNAIL,
				'detail'     => '',
			);
		}

		if ( in_array( self::NO_META, $checks, true ) && SeoMeta::MISSING === SeoMeta::status( $post, SeoMeta::provider() ) ) {
			$issues[] = array(
				'check_type' => self::NO_META,
				'detail'     => '',
			);
		}

		// Remove rows of switched-off checks too, so the report matches the settings.
		$this->issues->replace_for_object( 'post', $post->ID, array_values( array_diff( self::all_checks(), array( self::ORPHAN ) ) ), $issues );
	}

	/**
	 * Post types checked for a featured image: scanned types that support
	 * thumbnails, except pages (pages rarely need one).
	 *
	 * @return string[]
	 */
	public function thumbnail_post_types(): array {
		$types = array();
		foreach ( $this->options->post_types() as $type ) {
			if ( 'page' !== $type && post_type_supports( $type, 'thumbnail' ) ) {
				$types[] = $type;
			}
		}
		/**
		 * Filters the post types that should have a featured image.
		 *
		 * @param string[] $types Post types.
		 */
		return array_values( (array) apply_filters( 'lkeeper_audit_thumbnail_post_types', $types ) );
	}

	/**
	 * Recomputes orphans when posts changed and indexing is idle.
	 *
	 * @param bool $force Run even if nothing changed.
	 * @return bool Whether orphans were recomputed.
	 */
	public function maybe_refresh_orphans( bool $force = false ): bool {
		if ( ! $force && ! get_option( self::ORPHANS_DIRTY ) ) {
			return false;
		}
		if ( $this->sources->count_dirty() > 0 ) {
			return false; // Half-indexed content would make every post look orphaned.
		}
		delete_option( self::ORPHANS_DIRTY );
		if ( ! in_array( self::ORPHAN, $this->enabled_checks(), true ) ) {
			$this->issues->delete_checks( array( self::ORPHAN ) );
			return true;
		}
		$this->issues->replace_check( self::ORPHAN, 'post', $this->find_orphans() );
		return true;
	}

	/**
	 * Published posts of the scanned types that no other scanned post links to.
	 * Menus, widgets and page builders are not scanned, so they do not count.
	 *
	 * @return int[]
	 */
	public function find_orphans(): array {
		$types = $this->options->post_types();
		if ( array() === $types ) {
			return array();
		}

		$skip = array_filter(
			array(
				(int) get_option( 'page_on_front' ),
				(int) get_option( 'page_for_posts' ),
				(int) get_option( 'wp_page_for_privacy_policy' ),
			)
		);
		$skip = self::with_translations( array_values( $skip ) );
		/**
		 * Filters posts never reported as orphans (front page, blog page, privacy policy
		 * and their translations by default).
		 *
		 * @param int[] $skip Post IDs.
		 */
		$skip = array_map( 'intval', (array) apply_filters( 'lkeeper_audit_orphan_exclude', array_values( $skip ) ) );

		$ids = $this->links->published_posts_without_inbound_links( $types, $skip );
		if ( array() === $ids ) {
			return array();
		}
		return array_values( array_diff( $ids, $this->posts_linked_by_old_url() ) );
	}

	/**
	 * Posts that other posts link to through an address with no known target:
	 * an old slug (WordPress redirects it to the post) or another URL whose
	 * redirect ends on the post.
	 *
	 * @return int[]
	 */
	private function posts_linked_by_old_url(): array {
		global $wpdb;
		$rows    = $this->links->unresolved_internal_post_links();
		$linked  = array();
		$by_slug = array();
		foreach ( $rows as $row ) {
			$target = 0;
			$final  = (string) $row['final_url'];
			if ( '' !== $final ) {
				$target = url_to_postid( $final );
			}
			if ( 0 === $target ) {
				$path = trim( (string) wp_parse_url( (string) $row['url'], PHP_URL_PATH ), '/' );
				$slug = '' === $path ? '' : sanitize_title( rawurldecode( basename( $path ) ) );
				if ( '' !== $slug ) {
					if ( ! isset( $by_slug[ $slug ] ) ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one lookup per distinct slug.
						$by_slug[ $slug ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_old_slug' AND meta_value = %s ORDER BY meta_id DESC LIMIT 1", $slug ) );
					}
					$target = $by_slug[ $slug ];
				}
			}
			if ( $target > 0 && (int) $row['source_id'] !== $target ) {
				$linked[ $target ] = true;
			}
		}
		return array_keys( $linked );
	}

	/**
	 * Adds the translations of the given posts (Polylang, WPML): on a multilingual
	 * site every language has its own front page, blog page and privacy policy.
	 *
	 * @param int[] $ids Post IDs.
	 * @return int[]
	 */
	public static function with_translations( array $ids ): array {
		$all = $ids;
		foreach ( $ids as $id ) {
			if ( function_exists( 'pll_get_post_translations' ) ) {
				$all = array_merge( $all, array_values( (array) pll_get_post_translations( $id ) ) );
			}
			if ( has_filter( 'wpml_element_trid' ) ) {
				$type         = 'post_' . get_post_type( $id );
				$trid         = apply_filters( 'wpml_element_trid', null, $id, $type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
				$translations = $trid ? apply_filters( 'wpml_get_element_translations', null, $trid, $type ) : null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
				foreach ( is_array( $translations ) ? $translations : array() as $translation ) {
					if ( is_object( $translation ) && isset( $translation->element_id ) ) {
						$all[] = (int) $translation->element_id;
					}
				}
			}
		}
		return array_values( array_unique( array_filter( array_map( 'intval', $all ) ) ) );
	}
}
