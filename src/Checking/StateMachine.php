<?php
/**
 * Link state transitions.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Pure logic, no database access.
 *
 * Transitions:
 *   success                    -> ok | redirect, failures reset, next check in N days
 *   failure, fails < attempts  -> suspect, repeat after N hours (or Retry-After)
 *   failure, fails >= attempts -> broken | timeout | manual, next check in N days
 *   definitive failure (local) -> final category at once
 */
final class StateMachine {

	/**
	 * Consecutive failures needed for a final failure status.
	 *
	 * @var int
	 */
	private int $attempts;

	/**
	 * Seconds before the repeat check.
	 *
	 * @var int
	 */
	private int $recheck;

	/**
	 * Seconds between checks of working links.
	 *
	 * @var int
	 */
	private int $ok_interval;

	/**
	 * Seconds between checks of failed links (to notice recovery).
	 *
	 * @var int
	 */
	private int $failed_interval;

	/**
	 * Constructor.
	 *
	 * @param int $attempts      Failures needed, min 2.
	 * @param int $recheck_hours Hours before the repeat check.
	 * @param int $ok_days       Days between checks of working links.
	 * @param int $failed_days   Days between checks of failed links.
	 */
	public function __construct( int $attempts = 2, int $recheck_hours = 24, int $ok_days = 14, int $failed_days = 3 ) {
		$this->attempts        = max( 2, $attempts );
		$this->recheck         = max( 1, $recheck_hours ) * HOUR_IN_SECONDS;
		$this->ok_interval     = max( 1, $ok_days ) * DAY_IN_SECONDS;
		$this->failed_interval = max( 1, $failed_days ) * DAY_IN_SECONDS;
	}

	/**
	 * Builds from settings.
	 *
	 * @param Options $options Settings.
	 */
	public static function from_options( Options $options ): self {
		return new self(
			(int) $options->get( 'failure_attempts' ),
			(int) $options->get( 'recheck_hours' ),
			(int) $options->get( 'interval_ok_days' ),
			(int) $options->get( 'interval_broken_days' )
		);
	}

	/**
	 * Fields to store after a check.
	 *
	 * @param array<string, mixed> $link   Current row (fail_count, first_failed_at, check_count).
	 * @param CheckResult          $result Check result.
	 * @param int                  $now    Unix time.
	 * @return array<string, mixed>
	 */
	public function apply( array $link, CheckResult $result, int $now ): array {
		$fields = array(
			'http_code'       => $result->http_code,
			'error_code'      => $result->error_code,
			'final_url'       => $result->final_url,
			'redirect_hops'   => min( 255, $result->hops ),
			'response_ms'     => $result->response_ms,
			'check_count'     => (int) ( $link['check_count'] ?? 0 ) + 1,
			'last_checked_at' => self::time( $now ),
			'claimed_until'   => null,
			'updated_at'      => self::time( $now ),
		);

		if ( $result->is_success() ) {
			return array_merge(
				$fields,
				array(
					'status'          => $result->category,
					'fail_count'      => 0,
					'first_failed_at' => null,
					'next_check_at'   => self::time( $now + $this->ok_interval ),
				)
			);
		}

		$fails = min( 255, (int) ( $link['fail_count'] ?? 0 ) + 1 );
		$first = ! empty( $link['first_failed_at'] ) ? (string) $link['first_failed_at'] : self::time( $now );

		if ( $result->definitive || $fails >= $this->attempts ) {
			$status = $result->category;
			$next   = $now + $this->failed_interval;
		} else {
			$status = LinkStatus::SUSPECT;
			$next   = $now + max( $this->recheck, (int) $result->retry_after );
		}

		return array_merge(
			$fields,
			array(
				'status'          => $status,
				'fail_count'      => $fails,
				'first_failed_at' => $first,
				'next_check_at'   => self::time( $next ),
			)
		);
	}

	/**
	 * Whether this failure would give the link its final failure status.
	 *
	 * @param array<string, mixed> $link   Current row.
	 * @param CheckResult          $result Failed result.
	 */
	public function is_final_failure( array $link, CheckResult $result ): bool {
		return ! $result->is_success()
			&& ( $result->definitive || (int) ( $link['fail_count'] ?? 0 ) + 1 >= $this->attempts );
	}

	/**
	 * MySQL UTC datetime.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function time( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}
}
