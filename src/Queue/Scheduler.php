<?php
/**
 * Background ticks on WP-Cron.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Queue;

use LinkKeeper\Audit\Auditor;
use LinkKeeper\Checking\LinkChecker;
use LinkKeeper\Checking\SelfOverload;
use LinkKeeper\Database\Migrator;
use LinkKeeper\Extraction\Indexer;
use LinkKeeper\Notifications\WeeklyDigest;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Repository\SourceRepository;
use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * One tick = one small batch under a lock with a time budget.
 * All progress lives in the database, so an interrupted tick simply resumes next time.
 * A tick first indexes changed content, then checks due links with the time left.
 * While there is a backlog, one extra tick is scheduled a minute later, so the
 * first scan does not crawl at 10 links per 5 minutes.
 */
final class Scheduler {

	public const HOOK        = 'lkeeper_tick';
	public const SCHEDULE    = 'lkeeper_five_minutes';
	public const LOCK_OPTION = 'lkeeper_tick_lock';
	public const HOOK_MORE   = 'lkeeper_tick_more';
	public const LAST_OPTION = 'lkeeper_last_tick';

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private Options $options;

	/**
	 * Indexer.
	 *
	 * @var Indexer
	 */
	private Indexer $indexer;

	/**
	 * Link checker.
	 *
	 * @var LinkChecker
	 */
	private LinkChecker $checker;

	/**
	 * Content auditor (orphans are recomputed at the end of a tick).
	 *
	 * @var Auditor|null
	 */
	private ?Auditor $auditor;

	/**
	 * Index queue.
	 *
	 * @var SourceRepository
	 */
	private SourceRepository $sources;

	/**
	 * Links.
	 *
	 * @var LinkRepository
	 */
	private LinkRepository $links;

	/**
	 * Constructor.
	 *
	 * @param Options               $options Settings.
	 * @param Indexer               $indexer Indexer.
	 * @param LinkChecker           $checker Link checker.
	 * @param Auditor|null          $auditor Content auditor.
	 * @param SourceRepository|null $sources Index queue.
	 * @param LinkRepository|null   $links Links.
	 */
	public function __construct( Options $options, Indexer $indexer, LinkChecker $checker, ?Auditor $auditor = null, ?SourceRepository $sources = null, ?LinkRepository $links = null ) {
		$this->options = $options;
		$this->indexer = $indexer;
		$this->checker = $checker;
		$this->auditor = $auditor;
		$this->sources = $sources ?? new SourceRepository();
		$this->links   = $links ?? new LinkRepository();
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 5 minutes is intended; work per tick is small.
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( self::HOOK_MORE, array( $this, 'run' ) );
		add_action( 'admin_init', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Adds the 5-minute interval.
	 *
	 * @param array<string, array{interval:int, display:string}> $schedules Schedules.
	 * @return array<string, array{interval:int, display:string}>
	 */
	public static function add_schedule( $schedules ): array {
		$schedules                   = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (Link Keeper)', 'link-keeper' ),
		);
		return $schedules;
	}

	/**
	 * Schedules the tick if it is missing (self-healing after cron resets).
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Removes the tick.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::HOOK_MORE );
		WeeklyDigest::unschedule();
	}

	/**
	 * Seconds this tick may work.
	 */
	public function time_budget(): float {
		$budget = (float) $this->options->time_budget();
		$max    = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$budget = min( $budget, $max / 2 );
		}
		return max( 1.0, $budget );
	}

	/**
	 * Cron callback (actions must not return a value).
	 */
	public function run(): void {
		$this->tick();
	}

	/**
	 * One background run.
	 *
	 * @return array{indexed:int, checked:int}|null Null when another run holds the lock or the schema is not ready.
	 */
	public function tick(): ?array {
		if ( Migrator::needs_migration() && ! Migrator::migrate() ) {
			return null;
		}

		if ( $this->options->get( 'paused' ) || SelfOverload::until() > 0 ) {
			return null;
		}

		$budget = $this->time_budget();
		$lock   = new Lock( self::LOCK_OPTION );
		if ( ! $lock->acquire( (int) ceil( $budget ) + 60 ) ) {
			return null;
		}

		try {
			$deadline = microtime( true ) + $budget;
			$indexed  = $this->indexer->process_batch( $this->options->index_batch_size(), $deadline );
			$checked  = 0;
			if ( microtime( true ) < $deadline ) {
				$checked = $this->checker->process_batch( $this->options->check_batch_size(), $deadline );
			}
			if ( null !== $this->auditor && microtime( true ) < $deadline ) {
				$this->auditor->maybe_refresh_orphans();
			}
		} finally {
			$lock->release();
		}

		update_option(
			self::LAST_OPTION,
			array(
				'time'     => time(),
				'indexed'  => $indexed,
				'checked'  => $checked,
				'duration' => round( microtime( true ) - ( $deadline - $budget ), 1 ),
			),
			false
		);

		$this->schedule_more_if_needed();

		return array(
			'indexed' => $indexed,
			'checked' => $checked,
		);
	}

	/**
	 * Whether content or links are waiting.
	 */
	public function has_backlog(): bool {
		return $this->sources->count_dirty() > 0 || $this->links->count_due( time() ) > 0;
	}

	/**
	 * Schedules one extra tick in a minute while there is a backlog (not in gentle mode).
	 */
	private function schedule_more_if_needed(): void {
		if ( $this->options->gentle() || SelfOverload::until() > 0 ) {
			return; // Gentle mode keeps to one run every 5 minutes.
		}
		if ( false === wp_next_scheduled( self::HOOK_MORE ) && $this->has_backlog() ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK_MORE );
		}
	}
}
