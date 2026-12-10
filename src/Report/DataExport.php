<?php
/**
 * Flat rows of the link report and the audit, for CSV, WP-CLI and abilities.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Report;

use LinkKeeper\Admin\Labels;
use LinkKeeper\Audit\Auditor;
use LinkKeeper\Repository\AuditRepository;
use LinkKeeper\Repository\InstanceRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\ReportQuery;
use LinkKeeper\Repository\SourceRepository;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only views of the plugin data. Every consumer (CSV download, WP-CLI,
 * Abilities API) gets the same columns.
 */
final class DataExport {

	/**
	 * Rows fetched per query while walking a large result.
	 */
	private const PAGE = 200;

	/**
	 * Columns of a link row.
	 */
	public const LINK_FIELDS = array( 'id', 'url', 'status', 'reason', 'http_code', 'final_url', 'internal', 'elements', 'post_ids', 'posts', 'last_checked' );

	/**
	 * Columns of an audit row.
	 */
	public const AUDIT_FIELDS = array( 'id', 'check', 'post_id', 'title', 'post_type', 'detail', 'edit_url' );

	/**
	 * Link rows.
	 *
	 * @param array<string, mixed> $filters ReportQuery filters (tab, element, scope, post_type, search...).
	 * @param int                  $limit   Max rows, 0 = all.
	 * @return array<int, array<string, mixed>>
	 */
	public function links( array $filters, int $limit = 0 ): array {
		$query     = new ReportQuery();
		$instances = new InstanceRepository();
		$rows      = array();
		$page      = 1;
		do {
			$result = $query->find(
				array_merge(
					$filters,
					array(
						'per_page' => self::PAGE,
						'paged'    => $page,
						'orderby'  => $filters['orderby'] ?? 'url',
						'order'    => $filters['order'] ?? 'asc',
					)
				)
			);
			$items  = $result['items'];
			$found  = count( $items );
			$usage  = $instances->for_links( array_map( 'intval', array_column( $items, 'id' ) ) );
			foreach ( $items as $item ) {
				$rows[] = $this->link_row( $item, $usage[ (int) $item['id'] ] ?? array() );
				if ( $limit > 0 && count( $rows ) >= $limit ) {
					return $rows;
				}
			}
			++$page;
		} while ( self::PAGE === $found );
		return $rows;
	}

	/**
	 * One flat link row.
	 *
	 * @param array<string, mixed>             $item  Link row.
	 * @param array<int, array<string, mixed>> $usage Occurrences.
	 * @return array<string, mixed>
	 */
	private function link_row( array $item, array $usage ): array {
		$posts    = array();
		$elements = array();
		foreach ( $usage as $occurrence ) {
			$elements[ (string) $occurrence['element'] ] = true;
			if ( 'post' === $occurrence['source_type'] ) {
				$posts[ (int) $occurrence['source_id'] ] = true;
			}
		}
		$titles = array();
		foreach ( array_keys( $posts ) as $post_id ) {
			$titles[] = html_entity_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . ' (#' . $post_id . ')';
		}

		return array(
			'id'           => (int) $item['id'],
			'url'          => (string) $item['url'],
			'status'       => (string) $item['status'],
			'reason'       => Labels::reason(
				null === $item['error_code'] ? null : (string) $item['error_code'],
				null === $item['http_code'] ? null : (int) $item['http_code']
			),
			'http_code'    => null === $item['http_code'] ? '' : (int) $item['http_code'],
			'final_url'    => (string) ( $item['final_url'] ?? '' ),
			'internal'     => (int) $item['is_internal'] ? 'yes' : 'no',
			'elements'     => implode( ', ', array_keys( $elements ) ),
			'post_ids'     => implode( ', ', array_keys( $posts ) ),
			'posts'        => implode( ' | ', $titles ),
			'last_checked' => (string) ( $item['last_checked_at'] ?? '' ),
		);
	}

	/**
	 * Audit rows.
	 *
	 * @param string $check     Check type, or 'all' for every open issue.
	 * @param string $post_type Post type filter.
	 * @param int    $limit     Max rows, 0 = all.
	 * @param string $search    Search in titles and details.
	 * @return array<int, array<string, mixed>>
	 */
	public function audit( string $check, string $post_type = '', int $limit = 0, string $search = '' ): array {
		$repo   = new AuditRepository();
		$checks = 'all' === $check ? Auditor::all_checks() : array( $check );
		$rows   = array();
		foreach ( $checks as $one ) {
			$page = 1;
			do {
				$result = $repo->find(
					array(
						'check'     => $one,
						'post_type' => $post_type,
						'search'    => $search,
						'per_page'  => self::PAGE,
						'paged'     => $page,
					)
				);
				$found  = count( $result['items'] );
				foreach ( $result['items'] as $item ) {
					$rows[] = array(
						'id'        => (int) $item['id'],
						'check'     => (string) $item['check_type'],
						'post_id'   => (int) $item['object_id'],
						'title'     => html_entity_decode( (string) $item['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
						'post_type' => (string) $item['post_type'],
						'detail'    => (string) $item['detail'],
						'edit_url'  => (string) get_edit_post_link( (int) $item['object_id'], 'raw' ),
					);
					if ( $limit > 0 && count( $rows ) >= $limit ) {
						return $rows;
					}
				}
				++$page;
			} while ( self::PAGE === $found );
		}
		return $rows;
	}

	/**
	 * Numbers for the status overview.
	 *
	 * @param Options $options Settings.
	 * @return array<string, mixed>
	 */
	public function status( Options $options ): array {
		$links     = new LinkRepository();
		$last      = get_option( Scheduler::LAST_OPTION );
		$next      = wp_next_scheduled( Scheduler::HOOK );
		$now       = time();
		$host_wait = $links->count_due_paused_host( $now );
		// Same split as the Scan status page: links of a domain paused after HTTP 429 are not due yet.
		return array(
			'links'             => ReportQuery::tab_counts( $links->count_by_status() ),
			'audit'             => ( new AuditRepository() )->counts(),
			'posts_queued'      => ( new SourceRepository() )->count_dirty(),
			'links_due'         => max( 0, $links->count_due( $now ) - $host_wait ),
			'links_paused_host' => $host_wait,
			'paused'            => (bool) $options->get( 'paused' ),
			'last_run'          => is_array( $last ) && isset( $last['time'] ) ? gmdate( 'c', (int) $last['time'] ) : '',
			'next_run'          => false === $next ? '' : gmdate( 'c', (int) $next ),
			'cron_disabled'     => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
	}
}
