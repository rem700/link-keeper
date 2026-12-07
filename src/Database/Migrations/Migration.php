<?php
/**
 * Migration contract.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Database\Migrations;

defined( 'ABSPATH' ) || exit;

/**
 * One forward-only schema step. Must be idempotent: running it twice is safe.
 */
interface Migration {

	/**
	 * Applies the migration.
	 *
	 * @throws \RuntimeException When the schema could not be changed.
	 */
	public function up(): void;
}
