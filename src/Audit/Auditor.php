<?php
/**
 * Content audit checks.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Audit;

use LinkKeeper\Database\Schema;
use LinkKeeper\Extraction\Sources\PostSource;
use LinkKeeper\Repository\AuditRepository;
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
	 * Constructor.
	 *
	 * @param Options               $options Settings.
	 * @param AuditRepository|null  $issues  Issues.
	 * @param SourceRepository|null $sources Index queue.
	 */
	public function __construct( Options $options, ?AuditRepository $issues = null, ?SourceRepository $sources = null ) {
		$this->options = $options;
		$this->issues  = $issues ?? new AuditRepository();
		$this->sources = $sources ?? new SourceRepository();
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
			foreach ( self::images_without_alt( $content ) as $image ) {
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
	 * Images whose alt text is missing, or empty without being decorative.
	 *
	 * An empty alt is valid for decorative images and is reported separately;
	 * an image that is the only content of a link needs alt text, so an empty
	 * alt there counts as missing.
	 *
	 * @param string $html Content.
	 * @return array<int, array{src:string, empty:bool}>
	 */
	public static function images_without_alt( string $html ): array {
		if ( false === stripos( $html, '<img' ) ) {
			return array();
		}
		$found     = array();
		$processor = new \WP_HTML_Tag_Processor( $html );
		$link_text = null; // Text seen inside the open <a>, null when outside a link.
		$link_imgs = array(); // Empty-alt images inside the open <a>.

		while ( $processor->next_token() ) {
			$token = $processor->get_token_type();
			if ( '#text' === $token && null !== $link_text ) {
				$link_text .= trim( (string) $processor->get_modifiable_text() );
				continue;
			}
			if ( '#tag' !== $token ) {
				continue;
			}
			$tag = $processor->get_tag();
			if ( 'A' === $tag ) {
				if ( $processor->is_tag_closer() ) {
					foreach ( $link_imgs as $src ) {
						$found[] = array(
							'src'   => $src,
							'empty' => '' !== $link_text,
						);
					}
					$link_text = null;
					$link_imgs = array();
				} else {
					$link_text = '';
					$link_imgs = array();
				}
				continue;
			}
			if ( 'IMG' !== $tag ) {
				continue;
			}
			$src = trim( (string) $processor->get_attribute( 'src' ) );
			if ( '' === $src ) {
				continue;
			}
			$alt = $processor->get_attribute( 'alt' );
			if ( true === $alt ) {
				$alt = ''; // <img alt> is the same as alt="".
			}
			if ( null === $alt ) {
				$found[] = array(
					'src'   => $src,
					'empty' => false,
				);
				if ( null !== $link_text ) {
					$link_text .= 'img';
				}
			} elseif ( '' === trim( (string) $alt ) ) {
				if ( null !== $link_text ) {
					$link_imgs[] = $src;
				} else {
					$found[] = array(
						'src'   => $src,
						'empty' => true,
					);
				}
			} elseif ( null !== $link_text ) {
				$link_text .= 'img';
			}
		}
		// Unclosed link at the end of the content.
		foreach ( $link_imgs as $src ) {
			$found[] = array(
				'src'   => $src,
				'empty' => '' !== (string) $link_text,
			);
		}
		return $found;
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
		global $wpdb;
		$types = $this->options->post_types();
		if ( array() === $types ) {
			return array();
		}
		$links     = Schema::table( Schema::LINKS );
		$instances = Schema::table( Schema::INSTANCES );
		$type_in   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		$skip = array_filter(
			array(
				(int) get_option( 'page_on_front' ),
				(int) get_option( 'page_for_posts' ),
				(int) get_option( 'wp_page_for_privacy_policy' ),
			)
		);
		/**
		 * Filters posts never reported as orphans (front page, blog page, privacy policy by default).
		 *
		 * @param int[] $skip Post IDs.
		 */
		$skip     = array_map( 'intval', (array) apply_filters( 'lkeeper_audit_orphan_exclude', array_values( $skip ) ) );
		$skip_sql = array() === $skip ? '' : ' AND p.ID NOT IN (' . implode( ',', $skip ) . ')';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own tables; values prepared, IDs are integers.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				WHERE p.post_status = 'publish' AND p.post_type IN ({$type_in}){$skip_sql}
				AND NOT EXISTS (
					SELECT 1 FROM {$links} l
					INNER JOIN {$instances} i ON i.link_id = l.id
					WHERE l.target_post_id = p.ID AND i.element = 'a' AND i.source_type = 'post' AND i.source_id <> p.ID
				)",
				$types
			)
		);
		// phpcs:enable
		$ids = array_map( 'intval', (array) $ids );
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
		$links     = Schema::table( Schema::LINKS );
		$instances = Schema::table( Schema::INSTANCES );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables, no input.
		$rows = $wpdb->get_results(
			"SELECT DISTINCT l.url, l.final_url, i.source_id FROM {$links} l INNER JOIN {$instances} i ON i.link_id = l.id
			WHERE l.is_internal = 1 AND l.target_post_id IS NULL AND i.element = 'a' AND i.source_type = 'post'",
			ARRAY_A
		);
		// phpcs:enable

		$linked  = array();
		$by_slug = array();
		foreach ( (array) $rows as $row ) {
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
}
