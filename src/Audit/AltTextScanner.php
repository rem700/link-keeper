<?php
/**
 * Finds images without alt text in post HTML.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless HTML scan, kept apart from the auditor that stores the results.
 */
final class AltTextScanner {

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
	public static function scan( string $html ): array {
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
}
