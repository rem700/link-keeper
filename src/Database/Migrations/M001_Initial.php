<?php
/**
 * Version 1: initial tables.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Database\Migrations;

use LinkKeeper\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Creates all plugin tables with dbDelta (safe to run again).
 *
 * phpcs:disable PEAR.NamingConventions.ValidClassName -- version prefix is intentional.
 */
final class M001_Initial implements Migration {

	/**
	 * Creates tables and checks that they exist.
	 *
	 * @throws \RuntimeException When a table is missing after dbDelta.
	 */
	public function up(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset   = $wpdb->get_charset_collate();
		$links     = Schema::table( Schema::LINKS );
		$instances = Schema::table( Schema::INSTANCES );
		$sources   = Schema::table( Schema::SOURCES );
		$hosts     = Schema::table( Schema::HOSTS );
		$audit     = Schema::table( Schema::AUDIT );

		// dbDelta format: one field per line, two spaces after PRIMARY KEY, KEY instead of INDEX.
		$sql = array(
			"CREATE TABLE {$links} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_hash char(40) NOT NULL,
  url text NOT NULL,
  host varchar(191) NOT NULL DEFAULT '',
  is_internal tinyint(1) NOT NULL DEFAULT 0,
  target_post_id bigint(20) unsigned DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  http_code smallint(5) unsigned DEFAULT NULL,
  error_code varchar(50) DEFAULT NULL,
  final_url text,
  redirect_hops tinyint(3) unsigned NOT NULL DEFAULT 0,
  fail_count tinyint(3) unsigned NOT NULL DEFAULT 0,
  check_count int(10) unsigned NOT NULL DEFAULT 0,
  response_ms int(10) unsigned DEFAULT NULL,
  first_failed_at datetime DEFAULT NULL,
  last_checked_at datetime DEFAULT NULL,
  next_check_at datetime DEFAULT NULL,
  claimed_until datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY status (status),
  KEY next_check_at (next_check_at),
  KEY host (host),
  KEY target_post_id (target_post_id)
) {$charset};",
			"CREATE TABLE {$instances} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  link_id bigint(20) unsigned NOT NULL,
  source_type varchar(20) NOT NULL,
  source_id bigint(20) unsigned NOT NULL,
  element varchar(20) NOT NULL,
  attr varchar(20) NOT NULL,
  raw_url text NOT NULL,
  anchor_text varchar(255) NOT NULL DEFAULT '',
  occurrence smallint(5) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY link_id (link_id),
  KEY source (source_type,source_id)
) {$charset};",
			"CREATE TABLE {$sources} (
  source_type varchar(20) NOT NULL,
  source_id bigint(20) unsigned NOT NULL,
  content_hash char(40) NOT NULL DEFAULT '',
  dirty tinyint(1) NOT NULL DEFAULT 1,
  parsed_at datetime DEFAULT NULL,
  PRIMARY KEY  (source_type,source_id),
  KEY dirty (dirty)
) {$charset};",
			"CREATE TABLE {$hosts} (
  host varchar(191) NOT NULL,
  next_allowed_at datetime DEFAULT NULL,
  backoff_level tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_status varchar(20) DEFAULT NULL,
  PRIMARY KEY  (host)
) {$charset};",
			"CREATE TABLE {$audit} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  check_type varchar(40) NOT NULL,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  detail varchar(255) NOT NULL DEFAULT '',
  detected_at datetime NOT NULL,
  dismissed tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY check_type (check_type),
  KEY object (object_type,object_id)
) {$charset};",
		);

		dbDelta( $sql );

		foreach ( array( $links, $instances, $sources, $hosts, $audit ) as $table ) {
			if ( ! Schema::table_exists( $table ) ) {
				throw new \RuntimeException( sprintf( 'Table %s was not created.', esc_html( $table ) ) );
			}
		}
	}
}
