<?php
/**
 * Background ticks on WP-Cron.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Queue;

use LinkKeeper\Database\Migrator;
use LinkKeeper\Extraction\Indexer;
use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * One tick = one small batch under a lock with a time budget.
 * All progress lives in the database, so an interrupted tick simply resumes next time.
 * Stage 2 adds link checking to the same tick.
 */
final class Scheduler {

	public const HOOK        = 'lkeeper_tick';
	public const SCHEDULE    = 'lkeeper_five_minutes';
	public const LOCK_OPTION = 'lkeeper_tick_lock';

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
	 * Constructor.
	 *
	 * @param Options $options Settings.
	 * @param Indexer $indexer Indexer.
	 */
	public function __construct( Options $options, Indexer $indexer ) {
		$this->options = $options;
		$this->indexer = $indexer;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 5 minutes is intended; work per tick is small.
		add_action( self::HOOK, array( $this, 'tick' ) );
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
	}

	/**
	 * Seconds this tick may work.
	 */
	public function time_budget(): float {
		$budget = (float) $this->options->get( 'time_budget' );
		$max    = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$budget = min( $budget, $max / 2 );
		}
		return max( 1.0, $budget );
	}

	/**
	 * One background run.
	 *
	 * @return array{indexed:int}|null Null when another run holds the lock or the schema is not ready.
	 */
	public function tick(): ?array {
		if ( Migrator::needs_migration() && ! Migrator::migrate() ) {
			return null;
		}

		$budget = $this->time_budget();
		$lock   = new Lock( self::LOCK_OPTION );
		if ( ! $lock->acquire( (int) ceil( $budget ) + 60 ) ) {
			return null;
		}

		try {
			$deadline = microtime( true ) + $budget;
			$indexed  = $this->indexer->process_batch( (int) $this->options->get( 'index_batch_size' ), $deadline );
			return array( 'indexed' => $indexed );
		} finally {
			$lock->release();
		}
	}
}
