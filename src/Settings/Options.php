<?php
/**
 * Plugin settings: defaults, reading and sanitizing.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * All settings live in one non-autoloaded option.
 */
final class Options {

	public const OPTION = 'lkeeper_settings';

	// Gentle mode caps (weak shared hosting with CPU or process limits).
	public const GENTLE_INDEX_BATCH   = 5;
	public const GENTLE_CHECK_BATCH   = 3;
	public const GENTLE_TIME_BUDGET   = 8;
	public const GENTLE_SELF_REQUESTS = 1;

	/**
	 * Default values. Stage 1 uses only part of them; the rest is reserved for later stages.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'post_types'             => array( 'post', 'page' ),
			'post_statuses'          => array( 'publish' ),
			'scan_comments'          => false,
			'check_images'           => true,
			'check_iframes'          => true,
			'index_batch_size'       => 20,
			'check_batch_size'       => 10,
			'time_budget'            => 20,
			'request_pause'          => 1,
			'self_requests'          => 2,
			'gentle_mode'            => false,
			'request_timeout'        => 10,
			'recheck_hours'          => 24,
			'failure_attempts'       => 2,
			'interval_ok_days'       => 14,
			'interval_broken_days'   => 3,
			'exclusions'             => array(),
			'browser_user_agent'     => false,
			'email_digest'           => false,
			'email_to'               => '',
			'email_day'              => 1,
			'audit_checks'           => array( 'alt_missing', 'no_thumbnail', 'no_meta_description', 'orphan' ),
			'keep_data_on_uninstall' => false,
			'paused'                 => false,
		);
	}

	/**
	 * Creates the option with defaults if it does not exist (never overwrites).
	 */
	public static function install(): void {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, self::defaults(), '', false );
		}
	}

	/**
	 * All settings merged over defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::defaults(), $stored );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( string $key ) {
		$all = $this->all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Post types selected for scanning that actually exist.
	 *
	 * @return string[]
	 */
	public function post_types(): array {
		$types = (array) $this->get( 'post_types' );
		return array_values( array_filter( array_map( 'strval', $types ), 'post_type_exists' ) );
	}

	/**
	 * Post statuses that are scanned.
	 *
	 * @return string[]
	 */
	public function post_statuses(): array {
		$statuses = array_map( 'strval', (array) $this->get( 'post_statuses' ) );
		return array() === $statuses ? array( 'publish' ) : $statuses;
	}

	/**
	 * Whether approved comments are scanned.
	 */
	public function scan_comments(): bool {
		return (bool) $this->get( 'scan_comments' );
	}

	/**
	 * Whether gentle mode (for weak shared hosting) is on.
	 */
	public function gentle(): bool {
		return (bool) $this->get( 'gentle_mode' );
	}

	/**
	 * Posts indexed per run.
	 */
	public function index_batch_size(): int {
		$size = max( 1, (int) $this->get( 'index_batch_size' ) );
		return $this->gentle() ? min( self::GENTLE_INDEX_BATCH, $size ) : $size;
	}

	/**
	 * External links checked per run.
	 */
	public function check_batch_size(): int {
		$size = max( 1, (int) $this->get( 'check_batch_size' ) );
		return $this->gentle() ? min( self::GENTLE_CHECK_BATCH, $size ) : $size;
	}

	/**
	 * Seconds one run may work.
	 */
	public function time_budget(): int {
		$budget = max( 1, (int) $this->get( 'time_budget' ) );
		return $this->gentle() ? min( self::GENTLE_TIME_BUDGET, $budget ) : $budget;
	}

	/**
	 * HTTP requests to the own site per run. Each one renders a full page on the
	 * own server, so they are capped separately from external checks.
	 */
	public function self_requests(): int {
		$limit = max( 0, (int) $this->get( 'self_requests' ) );
		return $this->gentle() ? min( self::GENTLE_SELF_REQUESTS, $limit ) : $limit;
	}

	/**
	 * Updates settings after sanitizing them.
	 *
	 * @param array<string, mixed> $values New values (partial is fine).
	 */
	public function update( array $values ): void {
		update_option( self::OPTION, self::sanitize( array_merge( $this->all(), $values ) ), false );
	}

	/**
	 * Sanitizes a full settings array. Unknown keys are dropped.
	 *
	 * @param array<string, mixed> $input Raw values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input ): array {
		$defaults = self::defaults();
		$clean    = array();

		foreach ( $defaults as $key => $default ) {
			$value = $input[ $key ] ?? $default;

			if ( is_bool( $default ) ) {
				$clean[ $key ] = (bool) $value;
			} elseif ( is_int( $default ) ) {
				$clean[ $key ] = max( 0, (int) $value );
			} elseif ( is_array( $default ) ) {
				$list          = is_array( $value ) ? $value : preg_split( '/[\r\n]+/', (string) $value );
				$clean[ $key ] = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $list ) ) ) );
			} else {
				$clean[ $key ] = sanitize_text_field( (string) $value );
			}
		}

		$clean['post_types']           = array_values( array_filter( array_map( 'sanitize_key', $clean['post_types'] ) ) );
		$clean['post_statuses']        = array_values( array_filter( array_map( 'sanitize_key', $clean['post_statuses'] ) ) );
		$clean['index_batch_size']     = min( 200, max( 1, $clean['index_batch_size'] ) );
		$clean['check_batch_size']     = min( 100, max( 1, $clean['check_batch_size'] ) );
		$clean['time_budget']          = min( 120, max( 5, $clean['time_budget'] ) );
		$clean['request_timeout']      = min( 60, max( 3, $clean['request_timeout'] ) );
		$clean['self_requests']        = min( 10, $clean['self_requests'] );
		$clean['failure_attempts']     = min( 5, max( 2, $clean['failure_attempts'] ) );
		$clean['recheck_hours']        = min( 168, max( 1, $clean['recheck_hours'] ) );
		$clean['interval_ok_days']     = min( 365, max( 1, $clean['interval_ok_days'] ) );
		$clean['interval_broken_days'] = min( 90, max( 1, $clean['interval_broken_days'] ) );
		$clean['email_to']             = sanitize_email( $clean['email_to'] );

		return $clean;
	}
}
