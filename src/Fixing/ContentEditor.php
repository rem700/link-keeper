<?php
/**
 * Changes one URL in HTML without touching anything else.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Fixing;

use LinkKeeper\Extraction\HtmlExtractor;
use LinkKeeper\Extraction\UrlNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Pure string transformations, no database access.
 *
 * - Replace: sets the attribute through the core Tag Processor (only that
 *   attribute changes), replaces bare oEmbed URL lines, and keeps copies of
 *   the URL inside block comment attributes ({"url":"..."}) in sync, so the
 *   block editor does not report the block as invalid.
 * - Unlink: removes the <a> start and end tags and keeps the inner HTML.
 *   Links that are part of a block's structure (buttons, image links,
 *   navigation, files) are skipped: removing them would break the block.
 */
final class ContentEditor {

	public const UNLINK  = 'unlink';
	public const REPLACE = 'replace';

	/**
	 * Blocks whose links must not be unwrapped automatically.
	 */
	private const NO_UNLINK_BLOCKS = array(
		'core/button',
		'core/buttons',
		'core/image',
		'core/gallery',
		'core/navigation',
		'core/navigation-link',
		'core/navigation-submenu',
		'core/file',
		'core/cover',
		'core/media-text',
		'core/social-link',
		'core/social-links',
		'core/embed',
		'core/video',
		'core/audio',
	);

	private const TARGETS = array(
		'A'      => array( 'href' ),
		'IMG'    => array( 'src', 'srcset' ),
		'IFRAME' => array( 'src' ),
	);

	private const BARE_URL_LINE = '~^([ \t]*)(https?://[^\s<>"]+)([ \t]*)$~m';

	/**
	 * Normalizer.
	 *
	 * @var UrlNormalizer
	 */
	private UrlNormalizer $normalizer;

	/**
	 * Constructor.
	 *
	 * @param UrlNormalizer|null $normalizer Normalizer.
	 */
	public function __construct( ?UrlNormalizer $normalizer = null ) {
		$this->normalizer = $normalizer ?? new UrlNormalizer();
	}

	/**
	 * Applies one operation for one URL.
	 *
	 * @param string $html    HTML.
	 * @param string $base    Page URL for relative links.
	 * @param string $target  Normalized URL to change.
	 * @param string $op      self::UNLINK or self::REPLACE.
	 * @param string $new_url New URL for REPLACE.
	 * @return array{html:string, changed:int, skipped:string[]} skipped holds reason codes.
	 */
	public function transform( string $html, string $base, string $target, string $op, string $new_url = '' ): array {
		if ( self::UNLINK === $op ) {
			return $this->unlink( $html, $base, $target );
		}
		return $this->replace( $html, $base, $target, $new_url );
	}

	/**
	 * Replaces the URL everywhere it is used.
	 *
	 * @param string $html    HTML.
	 * @param string $base    Base URL.
	 * @param string $target  Normalized URL.
	 * @param string $new_url New URL.
	 * @return array{html:string, changed:int, skipped:string[]}
	 */
	private function replace( string $html, string $base, string $target, string $new_url ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$changed   = 0;
		$raws      = array( $target );

		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();
			if ( ! isset( self::TARGETS[ $tag ] ) ) {
				continue;
			}
			foreach ( self::TARGETS[ $tag ] as $attr ) {
				$value = $processor->get_attribute( $attr );
				if ( ! is_string( $value ) || '' === trim( $value ) ) {
					continue;
				}
				if ( 'srcset' === $attr ) {
					$updated = $value;
					foreach ( HtmlExtractor::parse_srcset( $value ) as $candidate ) {
						if ( $this->matches( $candidate, $base, $target ) ) {
							$updated = self::replace_srcset_candidate( $updated, $candidate, $new_url );
							$raws[]  = $candidate;
							++$changed;
						}
					}
					if ( $updated !== $value ) {
						$processor->set_attribute( 'srcset', $updated );
					}
				} elseif ( $this->matches( $value, $base, $target ) ) {
					$processor->set_attribute( $attr, self::keep_fragment( $value, $new_url ) );
					$raws[] = $value;
					++$changed;
				}
			}
		}

		$out = $processor->get_updated_html();

		// Bare URL on its own line (oEmbed).
		$out = (string) preg_replace_callback(
			self::BARE_URL_LINE,
			function ( array $m ) use ( $base, $target, $new_url, &$changed, &$raws ): string {
				$decoded = html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5 );
				if ( ! $this->matches( $decoded, $base, $target ) ) {
					return $m[0];
				}
				++$changed;
				$raws[] = $decoded;
				return $m[1] . self::keep_fragment( $decoded, $new_url ) . $m[3];
			},
			$out
		);

		if ( $changed > 0 ) {
			$out = self::sync_block_attributes( $out, array_unique( $raws ), $new_url );
		}

		return array(
			'html'    => $out,
			'changed' => $changed,
			'skipped' => array(),
		);
	}

	/**
	 * Removes <a> tags around the URL, keeping their content.
	 *
	 * @param string $html   HTML.
	 * @param string $base   Base URL.
	 * @param string $target Normalized URL.
	 * @return array{html:string, changed:int, skipped:string[]}
	 */
	private function unlink( string $html, string $base, string $target ): array {
		$processor = new SpanProcessor( $html );
		$stack     = array(); // Open blocks.
		$removals  = array(); // Byte spans to delete.
		$pending   = null;    // Span of a matching <a> waiting for its </a>.
		$changed   = 0;
		$skipped   = array();

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();

			if ( '#comment' === $type ) {
				$text = trim( (string) $processor->get_modifiable_text() );
				if ( preg_match( '~^(/)?wp:([a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?)~', $text, $m ) ) {
					$name = false === strpos( $m[2], '/' ) ? 'core/' . $m[2] : $m[2];
					if ( '/' === $m[1] ) {
						array_pop( $stack );
					} elseif ( '/' !== substr( $text, -1 ) ) {
						$stack[] = $name;
					}
				}
				continue;
			}

			if ( '#tag' !== $type ) {
				continue;
			}

			$tag = $processor->get_tag();

			if ( 'A' !== $tag ) {
				if ( ! $processor->is_tag_closer() && isset( self::TARGETS[ $tag ] ) ) {
					foreach ( self::TARGETS[ $tag ] as $attr ) {
						$value = $processor->get_attribute( $attr );
						if ( is_string( $value ) && 'srcset' !== $attr && $this->matches( $value, $base, $target ) ) {
							$skipped[] = 'media'; // Images and iframes have no link to remove.
						}
					}
				}
				continue;
			}

			if ( $processor->is_tag_closer() ) {
				if ( null !== $pending ) {
					$closer = $processor->current_span();
					if ( null !== $closer ) {
						$removals[] = $pending;
						$removals[] = $closer;
						++$changed;
					}
					$pending = null;
				}
				continue;
			}

			$pending = null; // An unclosed matching <a> is left alone.
			$href    = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) || ! $this->matches( $href, $base, $target ) ) {
				continue;
			}

			$block = (string) end( $stack );
			$class = (string) $processor->get_attribute( 'class' );
			if ( in_array( $block, self::NO_UNLINK_BLOCKS, true ) || preg_match( '~(^|\s)(wp-block-button__link|wp-element-button)(\s|$)~', $class ) ) {
				$skipped[] = 'block:' . ( '' !== $block ? $block : 'core/button' );
				continue;
			}

			$pending = $processor->current_span();
		}

		if ( preg_match_all( self::BARE_URL_LINE, $html, $lines ) ) {
			foreach ( $lines[2] as $url ) {
				if ( $this->matches( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5 ), $base, $target ) ) {
					$skipped[] = 'embed';
				}
			}
		}

		usort(
			$removals,
			static function ( array $a, array $b ): int {
				return $b[0] <=> $a[0];
			}
		);
		foreach ( $removals as $span ) {
			$html = substr_replace( $html, '', $span[0], $span[1] );
		}

		return array(
			'html'    => $html,
			'changed' => $changed,
			'skipped' => $skipped,
		);
	}

	/**
	 * Whether a raw URL points to the target.
	 *
	 * @param string $raw    Raw URL.
	 * @param string $base   Base URL.
	 * @param string $target Normalized URL.
	 */
	private function matches( string $raw, string $base, string $target ): bool {
		return $this->normalizer->normalize( $raw, $base ) === $target;
	}

	/**
	 * The new URL, carrying over the #anchor of the old one.
	 *
	 * Links are tracked without their anchor, so one link row covers
	 * page#part-1 and page#part-2. The anchor belongs to each spot in the
	 * text and is kept unless the new URL brings its own.
	 *
	 * @param string $old     URL as written in the content.
	 * @param string $new_url New URL.
	 */
	public static function keep_fragment( string $old, string $new_url ): string {
		$hash = strpos( $old, '#' );
		if ( false === $hash || strlen( $old ) - 1 === $hash || false !== strpos( $new_url, '#' ) ) {
			return $new_url;
		}
		return $new_url . substr( $old, $hash );
	}

	/**
	 * Replaces one whole candidate inside a srcset value.
	 *
	 * @param string $srcset    Attribute value.
	 * @param string $candidate URL to replace.
	 * @param string $new_url   New URL.
	 */
	public static function replace_srcset_candidate( string $srcset, string $candidate, string $new_url ): string {
		return (string) preg_replace_callback(
			'~(^|[\s,])' . preg_quote( $candidate, '~' ) . '(?=[\s,]|$)~',
			static function ( array $m ) use ( $new_url ): string {
				return $m[1] . $new_url;
			},
			$srcset
		);
	}

	/**
	 * Updates copies of the old URL inside block comment attributes.
	 *
	 * @param string   $html    HTML with block delimiters.
	 * @param string[] $olds    Old URL spellings.
	 * @param string   $new_url New URL.
	 */
	public static function sync_block_attributes( string $html, array $olds, string $new_url ): string {
		if ( false === strpos( $html, '<!-- wp:' ) ) {
			return $html;
		}
		return (string) preg_replace_callback(
			'~<!--\s+wp:[a-z][a-z0-9_/-]*\s+(\{.*?\})\s+/?-->~s',
			static function ( array $m ) use ( $olds, $new_url ): string {
				$json = $m[1];
				foreach ( $olds as $old ) {
					$new_json = self::json_string( self::keep_fragment( $old, $new_url ) );
					foreach ( array( self::json_string( $old ), (string) wp_json_encode( $old ) ) as $encoded ) {
						$json = str_replace( $encoded, $new_json, $json );
					}
				}
				return $json === $m[1] ? $m[0] : str_replace( $m[1], $json, $m[0] );
			},
			$html
		);
	}

	/**
	 * A string encoded exactly like WordPress encodes block attributes.
	 *
	 * @param string $value Value.
	 */
	private static function json_string( string $value ): string {
		// Encoded as a JSON object with one key; keep only the quoted value.
		$encoded = serialize_block_attributes( array( 'v' => $value ) );
		return substr( $encoded, 5, -1 );
	}
}
