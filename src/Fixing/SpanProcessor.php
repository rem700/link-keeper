<?php
/**
 * Tag processor that exposes the byte span of the current token.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Fixing;

defined( 'ABSPATH' ) || exit;

/**
 * Needed to remove an <a> tag pair while keeping its inner HTML: the core
 * Tag Processor can change attributes but has no API to drop a tag.
 */
final class SpanProcessor extends \WP_HTML_Tag_Processor {

	/**
	 * Start and length (bytes) of the current token.
	 *
	 * @return array{0:int, 1:int}|null
	 */
	public function current_span(): ?array {
		if ( ! $this->set_bookmark( 'lkeeper_span' ) ) {
			return null;
		}
		$span = $this->bookmarks['lkeeper_span'];
		$this->release_bookmark( 'lkeeper_span' );
		return array( (int) $span->start, (int) $span->length );
	}
}
