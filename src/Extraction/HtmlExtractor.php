<?php
/**
 * Finds links, images and iframes in HTML.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Extraction;

defined( 'ABSPATH' ) || exit;

/**
 * Uses the core HTML API (WP_HTML_Tag_Processor) instead of regular expressions.
 * Also finds oEmbed URLs: a bare URL alone on a line, in classic content or
 * inside an embed block wrapper.
 * Works the same for classic content and block markup: block delimiters are HTML
 * comments and are skipped, as are commented-out links and text inside script/style.
 */
final class HtmlExtractor {

	/**
	 * Tag => attributes that hold URLs.
	 */
	private const TARGETS = array(
		'A'      => array( 'href' ),
		'IMG'    => array( 'src', 'srcset' ),
		'IFRAME' => array( 'src' ),
	);

	private const MAX_ANCHOR = 255;

	/**
	 * Bump when extraction rules change: content hashes include it, so every
	 * post is parsed again (see migration M002).
	 */
	public const VERSION = 2;

	/**
	 * A URL alone on its line: WordPress turns it into an oEmbed (YouTube etc.).
	 */
	private const BARE_URL = '~^[ \t]*(https?://[^\s<>"]+)[ \t]*$~im';

	/**
	 * Extracts URL occurrences.
	 *
	 * @param string $html Raw HTML.
	 * @return array<int, array{element:string, attr:string, raw_url:string, anchor_text:string, occurrence:int}>
	 */
	public function extract( string $html ): array {
		if ( '' === trim( $html ) ) {
			return array();
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$items     = array();
		$open_link = null; // Index in $items of the <a> whose text we are collecting.
		$text      = '';
		$img_alt   = '';

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();

			if ( '#text' === $type ) {
				if ( null !== $open_link ) {
					$text .= $processor->get_modifiable_text();
				} elseif ( preg_match_all( self::BARE_URL, $processor->get_modifiable_text(), $matches ) ) {
					foreach ( $matches[1] as $url ) {
						$items[] = array(
							'element'     => 'embed',
							'attr'        => 'text',
							'raw_url'     => $url,
							'anchor_text' => '',
							'occurrence'  => count( $items ),
						);
					}
				}
				continue;
			}

			if ( '#tag' !== $type ) {
				continue;
			}

			$tag = $processor->get_tag();

			if ( 'A' === $tag && $processor->is_tag_closer() ) {
				if ( null !== $open_link ) {
					$items[ $open_link ]['anchor_text'] = $this->anchor( $text, $img_alt );
				}
				$open_link = null;
				continue;
			}

			if ( $processor->is_tag_closer() || ! isset( self::TARGETS[ $tag ] ) ) {
				continue;
			}

			if ( 'A' === $tag && null !== $open_link ) {
				// Unclosed <a> followed by another <a>: browsers close the first one.
				$items[ $open_link ]['anchor_text'] = $this->anchor( $text, $img_alt );
				$open_link                          = null;
			}

			if ( 'IMG' === $tag && null !== $open_link && '' === $img_alt ) {
				$alt     = $processor->get_attribute( 'alt' );
				$img_alt = is_string( $alt ) ? $alt : '';
			}

			foreach ( self::TARGETS[ $tag ] as $attr ) {
				$value = $processor->get_attribute( $attr );
				if ( ! is_string( $value ) || '' === trim( $value ) ) {
					continue;
				}
				$urls = 'srcset' === $attr ? self::parse_srcset( $value ) : array( $value );
				foreach ( $urls as $url ) {
					$items[] = array(
						'element'     => strtolower( $tag ),
						'attr'        => $attr,
						'raw_url'     => $url,
						'anchor_text' => '',
						'occurrence'  => count( $items ),
					);
				}
				if ( 'A' === $tag ) {
					$open_link = array_key_last( $items );
					$text      = '';
					$img_alt   = '';
				}
			}
		}

		if ( null !== $open_link ) {
			$items[ $open_link ]['anchor_text'] = $this->anchor( $text, $img_alt );
		}

		return $items;
	}

	/**
	 * Splits a srcset value into URLs (HTML spec algorithm, simplified).
	 * Handles commas inside URLs such as data: URIs.
	 *
	 * @param string $srcset Attribute value.
	 * @return string[]
	 */
	public static function parse_srcset( string $srcset ): array {
		$urls = array();
		$len  = strlen( $srcset );
		$pos  = 0;

		while ( $pos < $len ) {
			// Skip whitespace and commas.
			while ( $pos < $len && ( ctype_space( $srcset[ $pos ] ) || ',' === $srcset[ $pos ] ) ) {
				++$pos;
			}
			if ( $pos >= $len ) {
				break;
			}

			$start = $pos;
			while ( $pos < $len && ! ctype_space( $srcset[ $pos ] ) ) {
				++$pos;
			}
			$url = substr( $srcset, $start, $pos - $start );

			if ( ',' === substr( $url, -1 ) ) {
				$url = rtrim( $url, ',' );
				if ( '' !== $url ) {
					$urls[] = $url;
				}
				continue;
			}
			if ( '' !== $url ) {
				$urls[] = $url;
			}

			// Skip descriptors up to the next comma outside parentheses.
			$depth = 0;
			while ( $pos < $len ) {
				$char = $srcset[ $pos ];
				if ( '(' === $char ) {
					++$depth;
				} elseif ( ')' === $char && $depth > 0 ) {
					--$depth;
				} elseif ( ',' === $char && 0 === $depth ) {
					++$pos;
					break;
				}
				++$pos;
			}
		}

		return $urls;
	}

	/**
	 * Cleans anchor text; falls back to the alt of an image inside the link.
	 *
	 * @param string $text    Collected text.
	 * @param string $img_alt Alt of the first image inside the link.
	 */
	private function anchor( string $text, string $img_alt ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' === $text ) {
			$text = trim( $img_alt );
		}
		return mb_substr( $text, 0, self::MAX_ANCHOR );
	}
}
