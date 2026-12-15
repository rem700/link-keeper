<?php
/**
 * Languages of a multilingual site (Polylang, WPML).
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the site's languages and builds the SQL that limits posts to one of them.
 */
final class Languages {

	/**
	 * Which multilingual plugin is active: "polylang", "wpml" or "".
	 */
	public static function provider(): string {
		$provider = '';
		if ( function_exists( 'PLL' ) ) {
			$provider = 'polylang';
		} elseif ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$provider = 'wpml';
		}
		/**
		 * Filters the multilingual plugin Link Keeper reads languages from.
		 *
		 * @param string $provider "polylang", "wpml" or "" (none).
		 */
		return (string) apply_filters( 'lkeeper_language_provider', $provider );
	}

	/**
	 * Language code => name; empty on single-language sites.
	 *
	 * @return array<string, string>
	 */
	public static function options(): array {
		$options = array();
		switch ( self::provider() ) {
			case 'polylang':
				// Polylang keeps languages as terms of the "language" taxonomy (slug = language code).
				$terms = get_terms(
					array(
						'taxonomy'   => 'language',
						'hide_empty' => false,
						'orderby'    => 'term_group',
					)
				);
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$options[ (string) $term->slug ] = (string) $term->name;
				}
				break;
			case 'wpml':
				$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
				foreach ( is_array( $languages ) ? $languages : array() as $code => $language ) {
					$options[ (string) $code ] = (string) ( $language['native_name'] ?? $language['translated_name'] ?? $code );
				}
				break;
		}
		return count( $options ) > 1 ? $options : array();
	}

	/**
	 * SQL limiting post IDs in $column to one language.
	 *
	 * @param string $language Language code from options().
	 * @param string $column   SQL column that holds a post ID, such as "i.source_id".
	 * @return array{join:string, where:string, params:array<int, string>}|null Null when not possible.
	 */
	public static function post_filter( string $language, string $column ): ?array {
		global $wpdb;
		if ( '' === $language || ! array_key_exists( $language, self::options() ) ) {
			return null;
		}
		switch ( self::provider() ) {
			case 'polylang':
				return array(
					'join'   => "INNER JOIN {$wpdb->term_relationships} ltr ON ltr.object_id = {$column}"
						. " INNER JOIN {$wpdb->term_taxonomy} ltt ON ltt.term_taxonomy_id = ltr.term_taxonomy_id AND ltt.taxonomy = 'language'"
						. " INNER JOIN {$wpdb->terms} lt ON lt.term_id = ltt.term_id",
					'where'  => 'lt.slug = %s',
					'params' => array( $language ),
				);
			case 'wpml':
				return array(
					'join'   => "INNER JOIN {$wpdb->prefix}icl_translations lt ON lt.element_id = {$column} AND lt.element_type LIKE 'post\\_%'",
					'where'  => 'lt.language_code = %s',
					'params' => array( $language ),
				);
		}
		return null;
	}
}
