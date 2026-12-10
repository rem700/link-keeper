<?php
/**
 * CSV download of the report and the audit.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Admin;

use LinkKeeper\Plugin;
use LinkKeeper\Report\DataExport;

defined( 'ABSPATH' ) || exit;

/**
 * Streams the current view (same filters as on screen) as a CSV file.
 */
final class CsvExport {

	public const ACTION = 'lkeeper_export';
	public const NONCE  = 'lkeeper_export';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Download URL for the current screen.
	 *
	 * @param string               $what    links or audit.
	 * @param array<string, mixed> $filters Filters to keep.
	 */
	public static function url( string $what, array $filters ): string {
		$args = array_filter(
			array_merge(
				$filters,
				array(
					'action' => self::ACTION,
					'what'   => $what,
				)
			),
			static function ( $value ): bool {
				return '' !== $value && 0 !== $value && null !== $value;
			}
		);
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::NONCE );
	}

	/**
	 * Handler (admin-post.php).
	 */
	public function handle(): void {
		Admin::verify( self::NONCE );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above.
		$what   = isset( $_GET['what'] ) && 'audit' === $_GET['what'] ? 'audit' : 'links';
		$export = $this->plugin->export();

		if ( 'audit' === $what ) {
			$filters = AuditTable::current_filters( array_merge( $this->plugin->auditor->enabled_checks(), array( 'dismissed' ) ) );
			$rows    = $export->each_audit( $filters['check'], $filters['post_type'], $filters['search'] );
			$columns = DataExport::AUDIT_FIELDS;
		} else {
			$filters = ReportTable::current_filters();
			$rows    = $export->each_link( $filters );
			$columns = DataExport::LINK_FIELDS;
		}

		$name = sprintf( 'link-keeper-%s-%s.csv', $what, wp_date( 'Y-m-d' ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a download.
		if ( false === $out ) {
			exit;
		}
		self::write( $out, $rows, $columns );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Writes rows with a header line. A BOM lets Excel read UTF-8.
	 *
	 * @param resource $out     Stream.
	 * @param iterable $rows    Rows (a generator is written as it is read).
	 * @param string[] $columns Header; taken from the first row when empty.
	 * @phpstan-param iterable<int, array<string, mixed>> $rows
	 */
	public static function write( $out, iterable $rows, array $columns = array() ): void {
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$header_done = false;
		if ( array() !== $columns ) {
			fputcsv( $out, $columns, ',', '"', '' );
			$header_done = true;
		}
		foreach ( $rows as $row ) {
			if ( ! $header_done ) {
				fputcsv( $out, array_keys( $row ), ',', '"', '' );
				$header_done = true;
			}
			fputcsv( $out, array_map( array( self::class, 'cell' ), array_values( $row ) ), ',', '"', '' );
		}
	}

	/**
	 * Neutralizes spreadsheet formulas (CSV injection): URLs and titles come
	 * from post content and could start with "=".
	 *
	 * @param mixed $value Cell.
	 */
	public static function cell( $value ): string {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}
		return $value;
	}
}
