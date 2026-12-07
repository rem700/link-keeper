<?php
/**
 * A kind of content that contains links.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Extraction\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * Content provider for the indexer.
 */
interface Source {

	/**
	 * Short type key stored in the database ("post", "comment").
	 */
	public function type(): string;

	/**
	 * HTML to scan, or null when the object is missing or must not be scanned.
	 *
	 * @param int $id Object ID.
	 */
	public function content( int $id ): ?string;

	/**
	 * Absolute URL used to resolve relative links.
	 *
	 * @param int $id Object ID.
	 */
	public function base_url( int $id ): string;
}
