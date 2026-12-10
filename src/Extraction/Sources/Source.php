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

	/**
	 * Content for editing, whatever the scan settings.
	 *
	 * @param int $id Object ID.
	 * @return array{html:string, base:string, title:string, edit_url:string, version:string}|null Null when it no longer exists.
	 */
	public function load( int $id ): ?array;

	/**
	 * Saves new content, unless it was changed since load() read it.
	 *
	 * @param int    $id      Object ID.
	 * @param string $html    New content.
	 * @param string $version Version marker from load().
	 * @return string|null Error code (changed_meanwhile, save_failed), or null on success.
	 */
	public function save( int $id, string $html, string $version ): ?string;
}
