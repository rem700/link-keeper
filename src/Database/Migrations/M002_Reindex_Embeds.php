<?php
/**
 * Version 2: re-parse content after oEmbed URLs became part of extraction.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Database\Migrations;

use LinkKeeper\Repository\SourceRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Data-only migration: marks every known source dirty. The background queue
 * re-parses it in small batches; nothing heavy runs during the update itself.
 *
 * phpcs:disable PEAR.NamingConventions.ValidClassName -- version prefix is intentional.
 */
final class M002_Reindex_Embeds implements Migration {

	/**
	 * {@inheritDoc}
	 */
	public function up(): void {
		( new SourceRepository() )->mark_all_dirty();
	}
}
