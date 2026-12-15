<?php
/**
 * Reads meta descriptions from SEO plugins.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Supports Yoast SEO, Rank Math, SEOPress and All in One SEO. Only reads
 * their data; nothing is written.
 */
final class SeoMeta {

	public const SET      = 'set';
	public const TEMPLATE = 'template';
	public const MISSING  = 'missing';

	/**
	 * Whether AIOSEO's table exists, per table name, for this request.
	 *
	 * @var array<string, bool>
	 */
	private static array $table_exists = array();

	/**
	 * Active SEO plugin, or '' when none is detected.
	 */
	public static function provider(): string {
		$provider = '';
		if ( defined( 'WPSEO_VERSION' ) ) {
			$provider = 'yoast';
		} elseif ( defined( 'RANK_MATH_VERSION' ) ) {
			$provider = 'rankmath';
		} elseif ( defined( 'SEOPRESS_VERSION' ) ) {
			$provider = 'seopress';
		} elseif ( defined( 'AIOSEO_VERSION' ) ) {
			$provider = 'aioseo';
		}
		/**
		 * Filters the detected SEO plugin (yoast, rankmath, seopress, aioseo or '').
		 *
		 * @param string $provider Provider.
		 */
		return (string) apply_filters( 'lkeeper_seo_provider', $provider );
	}

	/**
	 * Human name of a provider.
	 *
	 * @param string $provider Provider.
	 */
	public static function name( string $provider ): string {
		$names = array(
			'yoast'    => 'Yoast SEO',
			'rankmath' => 'Rank Math',
			'seopress' => 'SEOPress',
			'aioseo'   => 'All in One SEO',
		);
		return $names[ $provider ] ?? '';
	}

	/**
	 * Whether the post has its own description, falls back to a template, or has none.
	 *
	 * @param \WP_Post $post     Post.
	 * @param string   $provider Provider.
	 * @return string self::SET, self::TEMPLATE or self::MISSING.
	 */
	public static function status( \WP_Post $post, string $provider ): string {
		$own      = '';
		$template = '';
		switch ( $provider ) {
			case 'yoast':
				$own      = (string) get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true );
				$titles   = get_option( 'wpseo_titles' );
				$template = is_array( $titles ) ? (string) ( $titles[ 'metadesc-' . $post->post_type ] ?? '' ) : '';
				break;
			case 'rankmath':
				$own      = (string) get_post_meta( $post->ID, 'rank_math_description', true );
				$titles   = get_option( 'rank-math-options-titles' );
				$template = is_array( $titles ) ? (string) ( $titles[ 'pt_' . $post->post_type . '_description' ] ?? '' ) : '';
				break;
			case 'seopress':
				$own      = (string) get_post_meta( $post->ID, '_seopress_titles_desc', true );
				$titles   = get_option( 'seopress_titles_option_name' );
				$template = is_array( $titles ) ? (string) ( $titles['seopress_titles_single_titles'][ $post->post_type ]['description'] ?? '' ) : '';
				break;
			case 'aioseo':
				$own      = self::aioseo_description( $post->ID );
				$template = self::aioseo_template( $post->post_type );
				break;
		}
		if ( '' !== trim( $own ) ) {
			return self::SET;
		}
		return '' !== trim( $template ) ? self::TEMPLATE : self::MISSING;
	}

	/**
	 * AIOSEO keeps post data in its own table.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function aioseo_description( int $post_id ): string {
		global $wpdb;
		$table = $wpdb->prefix . 'aioseo_posts';
		if ( ! isset( self::$table_exists[ $table ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- AIOSEO's own table, read only; checked once per request.
			self::$table_exists[ $table ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		if ( ! self::$table_exists[ $table ] ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- AIOSEO's own table, read only.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT description FROM %i WHERE post_id = %d', $table, $post_id ) );
	}

	/**
	 * AIOSEO default description for a post type (stored as JSON).
	 *
	 * @param string $post_type Post type.
	 */
	private static function aioseo_template( string $post_type ): string {
		$options = json_decode( (string) get_option( 'aioseo_options_dynamic', '' ), true );
		if ( ! is_array( $options ) ) {
			return '';
		}
		return (string) ( $options['searchAppearance']['postTypes'][ $post_type ]['metaDescription'] ?? '' );
	}
}
