<?php
/**
 * Scan status figures, shared by the Status page, WP-CLI and the Abilities API.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Report;

use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Repository\AuditRepository;
use LinkKeeper\Repository\InstanceRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\ReportQuery;
use LinkKeeper\Repository\SourceRepository;
use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the numbers once; each screen formats them its own way.
 */
final class StatusReport {

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private Options $options;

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
	 * @param Options            $options   Settings.
	 * @param LinkRepository     $links     Links.
	 * @param InstanceRepository $instances Link occurrences.
	 * @param SourceRepository   $sources   Index queue.
	 * @param AuditRepository    $issues    Content audit issues.
	 */
	public function __construct( Options $options, LinkRepository $links, InstanceRepository $instances, SourceRepository $sources, AuditRepository $issues ) {
		$this->options   = $options;
		$this->links     = $links;
		$this->instances = $instances;
		$this->sources   = $sources;
		$this->issues    = $issues;
	}

	/**
	 * Current figures.
	 *
	 * Links of a domain paused after HTTP 429 are due but wait for the domain,
	 * so they are counted apart from the links due now.
	 *
	 * @return array{tabs: array<string, int>, audit: array<string, int>, instances: int, posts_queued: int, links_due: int, links_paused_host: int, paused: bool, last_run: array<string, mixed>|null, next_run: int|null, cron_disabled: bool}
	 */
	public function collect(): array {
		$now       = time();
		$host_wait = $this->links->count_due_paused_host( $now );
		$last      = get_option( Scheduler::LAST_OPTION );
		$next      = wp_next_scheduled( Scheduler::HOOK );

		return array(
			'tabs'              => ReportQuery::tab_counts( $this->links->count_by_status() ),
			'audit'             => $this->issues->counts(),
			'instances'         => $this->instances->count(),
			'posts_queued'      => $this->sources->count_dirty(),
			'links_due'         => max( 0, $this->links->count_due( $now ) - $host_wait ),
			'links_paused_host' => $host_wait,
			'paused'            => (bool) $this->options->get( 'paused' ),
			'last_run'          => is_array( $last ) && isset( $last['time'] ) ? $last : null,
			'next_run'          => false === $next ? null : (int) $next,
			'cron_disabled'     => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
	}
}
