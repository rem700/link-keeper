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
	 * Report query.
	 *
	 * @var ReportQuery
	 */
	private ReportQuery $query;

	/**
	 * Links.
	 *
	 * @var LinkRepository
	 */
	private LinkRepository $links;

	/**
	 * Link occurrences.
	 *
	 * @var InstanceRepository
	 */
	private InstanceRepository $instances;

	/**
	 * Index queue.
	 *
	 * @var SourceRepository
	 */
	private SourceRepository $sources;

	/**
	 * Content audit issues.
	 *
	 * @var AuditRepository
	 */
	private AuditRepository $issues;

	/**
	 * Constructor.
	 *
	 * @param LinkRepository|null     $links     Links.
	 * @param InstanceRepository|null $instances Link occurrences.
	 * @param SourceRepository|null   $sources   Index queue.
	 * @param AuditRepository|null    $issues    Content audit issues.
	 * @param ReportQuery|null        $query     Report query.
	 */
	public function __construct(
		?LinkRepository $links = null,
		?InstanceRepository $instances = null,
		?SourceRepository $sources = null,
		?AuditRepository $issues = null,
		?ReportQuery $query = null
	) {
		$this->links     = $links ?? new LinkRepository();
		$this->instances = $instances ?? new InstanceRepository();
		$this->sources   = $sources ?? new SourceRepository();
		$this->issues    = $issues ?? new AuditRepository();
		$this->query     = $query ?? new ReportQuery();
	}

	/**
	 * Link rows.
	 *
	 * @param array<string, mixed> $filters ReportQuery filters (tab, element, scope, post_type, search...).
	 * @param int                  $limit   Max rows, 0 = all.
	 * @return array<int, array<string, mixed>>
	 */
	public function links( array $filters, int $limit = 0 ): array {
		return self::take( $this->each_link( $filters ), $limit );
	}

	/**
	 * Link report rows one by one, read 200 at a time (for streaming a CSV).
	 *
	 * @param array<string, mixed> $filters Same keys as ReportQuery::find().
	 * @return \Generator<int, array<string, mixed>>
	 */
	public function each_link( array $filters ): \Generator {
		$page = 1;
		do {
			$result = $this->query->find(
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
			$usage  = $this->instances->for_links( array_map( 'intval', array_column( $items, 'id' ) ) );
			foreach ( $items as $item ) {
				yield $this->link_row( $item, $usage[ (int) $item['id'] ] ?? array() );
			}
			++$page;
		} while ( self::PAGE === $found );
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
		return self::take( $this->each_audit( $check, $post_type, $search ), $limit );
	}

	/**
	 * Content audit rows one by one, read 200 at a time (for streaming a CSV).
	 *
	 * @param string $check     Check type, "all" or "dismissed".
	 * @param string $post_type Post type filter.
	 * @param string $search    Title or detail search.
	 * @return \Generator<int, array<string, mixed>>
	 */
	public function each_audit( string $check, string $post_type = '', string $search = '' ): \Generator {
		$checks = 'all' === $check ? Auditor::all_checks() : array( $check );
		foreach ( $checks as $one ) {
			$page = 1;
			do {
				$result = $this->issues->find(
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
					yield array(
						'id'        => (int) $item['id'],
						'check'     => (string) $item['check_type'],
						'post_id'   => (int) $item['object_id'],
						'title'     => html_entity_decode( (string) $item['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
						'post_type' => (string) $item['post_type'],
						'detail'    => (string) $item['detail'],
						'edit_url'  => (string) get_edit_post_link( (int) $item['object_id'], 'raw' ),
					);
				}
				++$page;
			} while ( self::PAGE === $found );
		}
	}

	/**
	 * First $limit items of a generator as a list (all when $limit is 0).
	 *
	 * @param \Generator $rows  Rows.
	 * @param int        $limit Maximum, 0 for all.
	 * @phpstan-param \Generator<int, array<string, mixed>> $rows
	 * @return array<int, array<string, mixed>>
	 */
	private static function take( \Generator $rows, int $limit ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = $row;
			if ( $limit > 0 && count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Numbers for the status overview.
	 *
	 * @param Options $options Settings.
	 * @return array<string, mixed>
	 */
	public function status( Options $options ): array {
		$status = ( new StatusReport( $options, $this->links, $this->instances, $this->sources, $this->issues ) )->collect();
		return array(
			'links'             => $status['tabs'],
			'audit'             => $status['audit'],
			'posts_queued'      => $status['posts_queued'],
			'links_due'         => $status['links_due'],
			'links_paused_host' => $status['links_paused_host'],
			'paused'            => $status['paused'],
			'last_run'          => null === $status['last_run'] ? '' : gmdate( 'c', (int) $status['last_run']['time'] ),
			'next_run'          => null === $status['next_run'] ? '' : gmdate( 'c', $status['next_run'] ),
			'cron_disabled'     => $status['cron_disabled'],
		);
	}
}
