<?php
/**
 * Version 3: run the content audit over existing content.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Database\Migrations;

use LinkKeeper\Audit\Auditor;
use LinkKeeper\Repository\SourceRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Data-only migration: the audit runs when a post is indexed, so every known
 * source is marked dirty and the background queue audits it in small batches.
 * Unchanged content is not parsed again (its hash matches).
 *
 * phpcs:disable PEAR.NamingConventions.ValidClassName -- version prefix is intentional.
 */
final class M003_Content_Audit implements Migration {

	/**
	 * {@inheritDoc}
	 */
	public function up(): void {
		( new SourceRepository() )->mark_all_dirty();
		update_option( Auditor::ORPHANS_DIRTY, 1, false );
	}
}
