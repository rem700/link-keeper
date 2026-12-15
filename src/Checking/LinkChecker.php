<?php
/**
 * Checks a batch of due links.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

use LinkKeeper\Extraction\UrlNormalizer;
use LinkKeeper\Repository\HostRepository;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Settings\Options;
use LinkKeeper\Support\Time;

defined( 'ABSPATH' ) || exit;

/**
 * One batch: claim due links, respect per-domain pauses, check, store the new state.
 */
final class LinkChecker {

	private const CLAIM_SECONDS   = 120;
	private const MAX_INLINE_WAIT = 2.0;  // Seconds we may sleep for a domain pause inside a batch.
	private const MAX_BACKOFF     = 6;    // 60 s * 2^6 = 64 minutes.
	private const LOCAL_LIMIT     = 200;  // Internal links per batch (local answers are cheap).

	/**
	 * Per-batch state.
	 *
	 * @var StateMachine
	 */
	private StateMachine $machine;

	/**
	 * Per-batch exclusion rules.
	 *
	 * @var Exclusions
	 */
	private Exclusions $exclusions;

	/**
	 * Pause between requests to one domain, seconds.
	 *
	 * @var int
	 */
	private int $pause = 1;

	/**
	 * Host => microtime of the next allowed request in this batch.
	 *
	 * @var array<string, float>
	 */
	private array $host_next = array();

	/**
	 * Domain state read from the hosts table during this batch.
	 *
	 * @var array<string, array{next_allowed:int, backoff_level:int}>
	 */
	private array $host_state = array();

	/**
	 * HTTP checks in this batch.
	 *
	 * @var int
	 */
	private int $http_done = 0;

	/**
	 * HTTP checks of the own site in this batch.
	 *
	 * @var int
	 */
	private int $self_done = 0;

	/**
	 * Max HTTP checks of the own site per batch.
	 *
	 * @var int
	 */
	private int $self_limit = 0;

	/**
	 * Local checks in this batch.
	 *
	 * @var int
	 */
	private int $local_done = 0;

	/**
	 * Set when the batch ran out of time.
	 *
	 * @var bool
	 */
	private bool $stopped = false;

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
	 * Hosts.
	 *
	 * @var HostRepository
	 */
	private HostRepository $hosts;

	/**
	 * HTTP checker.
	 *
	 * @var HttpChecker
	 */
	private HttpChecker $http;

	/**
	 * Local resolver.
	 *
	 * @var LocalResolver
	 */
	private LocalResolver $local;

	/**
	 * Constructor.
	 *
	 * @param Options             $options Settings.
	 * @param LinkRepository|null $links   Links.
	 * @param HostRepository|null $hosts   Hosts.
	 * @param HttpChecker|null    $http    HTTP checker.
	 * @param LocalResolver|null  $local   Local resolver.
	 */
	public function __construct(
		Options $options,
		?LinkRepository $links = null,
		?HostRepository $hosts = null,
		?HttpChecker $http = null,
		?LocalResolver $local = null
	) {
		$this->options = $options;
		$this->links   = $links ?? new LinkRepository();
		$this->hosts   = $hosts ?? new HostRepository();
		$this->http    = $http ?? new HttpChecker( $options, new UrlNormalizer() );
		$this->local   = $local ?? new LocalResolver();
	}

	/**
	 * Elements whose URLs are checked, from settings.
	 *
	 * @return string[]
	 */
	public function elements(): array {
		$elements = array( 'a' );
		if ( $this->options->get( 'check_images' ) ) {
			$elements[] = 'img';
		}
		if ( $this->options->get( 'check_iframes' ) ) {
			$elements[] = 'iframe';
			$elements[] = 'embed';
		}
		return $elements;
	}

	/**
	 * Checks due links until the limit or the deadline.
	 *
	 * Internal links answered locally (no HTTP) are cheap, so they do not count
	 * against $limit; up to LOCAL_LIMIT of them are handled per batch, first.
	 * $limit only caps real HTTP requests.
	 *
	 * @param int   $limit    Max HTTP checks.
	 * @param float $deadline microtime(true) to stop at.
	 * @return int Links checked (local + HTTP).
	 */
	public function process_batch( int $limit, float $deadline ): int {
		$this->begin();

		$elements = $this->elements();
		$now      = time();

		// Internal links first: mostly local answers, HTTP only for archives and the like.
		foreach ( $this->links->due( $now, self::LOCAL_LIMIT, $elements, true ) as $row ) {
			if ( ! $this->handle( $row, $limit, $deadline ) ) {
				break;
			}
		}
		foreach ( $this->links->due( $now, $limit * 3, $elements, false ) as $row ) {
			if ( ! $this->handle( $row, $limit, $deadline ) ) {
				break;
			}
		}

		return $this->http_done + $this->local_done;
	}

	/**
	 * Resets per-batch state.
	 */
	private function begin(): void {
		$this->machine    = StateMachine::from_options( $this->options );
		$this->exclusions = new Exclusions( (array) $this->options->get( 'exclusions' ) );
		$this->pause      = max( 0, (int) $this->options->get( 'request_pause' ) );
		$this->host_next  = array();
		$this->host_state = array();
		$this->http_done  = 0;
		$this->self_done  = 0;
		$this->self_limit = $this->options->self_requests();
		$this->local_done = 0;
		$this->stopped    = false;
	}

	/**
	 * Checks specific links right now (the "Recheck" action), within a deadline.
	 * Links not reached in time stay due and are checked by the next batch.
	 *
	 * @param int[] $ids      Link IDs.
	 * @param float $deadline microtime(true) to stop at.
	 * @return int Links checked.
	 */
	public function check_ids( array $ids, float $deadline ): int {
		$this->begin();
		$this->links->schedule_now( $ids );
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$row = $this->links->find( $id );
			if ( null === $row || LinkStatus::IGNORED === $row['status'] ) {
				continue;
			}
			if ( ! $this->handle( $row, PHP_INT_MAX, $deadline ) ) {
				break;
			}
		}
		return $this->http_done + $this->local_done;
	}

	/**
	 * Applies the current exclusion rules to all stored links: newly excluded
	 * links are marked at once, links no longer excluded go back to the queue.
	 *
	 * @return int Links changed.
	 */
	public function sync_exclusions(): int {
		$rules   = new Exclusions( (array) $this->options->get( 'exclusions' ) );
		$now     = time();
		$changed = 0;
		$after   = 0;
		do {
			$rows = $this->links->chunk( $after, 500 );
			foreach ( $rows as $row ) {
				$after    = (int) $row['id'];
				$excluded = LinkStatus::EXCLUDED === $row['status'];
				$matches  = $rules->matches( (string) $row['url'], (string) $row['host'] );
				if ( $matches && ! $excluded && LinkStatus::IGNORED !== $row['status'] ) {
					$this->links->update(
						$after,
						array(
							'status'        => LinkStatus::EXCLUDED,
							'next_check_at' => Time::mysql( $now + DAY_IN_SECONDS ),
						)
					);
					++$changed;
				} elseif ( ! $matches && $excluded ) {
					$this->links->update(
						$after,
						array(
							'status'        => LinkStatus::PENDING,
							'fail_count'    => 0,
							'next_check_at' => Time::mysql( $now - 1 ),
						)
					);
					++$changed;
				}
			}
			$batch_full = 500 === count( $rows );
		} while ( $batch_full );
		return $changed;
	}

	/**
	 * Checks one due link.
	 *
	 * @param array<string, mixed> $row      Link row.
	 * @param int                  $limit    Max HTTP checks.
	 * @param float                $deadline microtime(true) to stop at.
	 * @return bool False when the batch must stop.
	 */
	private function handle( array $row, int $limit, float $deadline ): bool {
		if ( $this->stopped || ( ( $this->http_done + $this->local_done ) > 0 && microtime( true ) >= $deadline ) ) {
			return false;
		}

		$id       = (int) $row['id'];
		$url      = (string) $row['url'];
		$host     = (string) $row['host'];
		$internal = (bool) (int) $row['is_internal'];
		$now      = time();

		// Out of HTTP budget: only internal links can still be answered locally.
		if ( $this->http_done >= $limit && ! $internal ) {
			return false;
		}

		if ( ! $this->links->claim( $id, $now, $now + self::CLAIM_SECONDS ) ) {
			return true;
		}

		// Excluded: no request. Looked at again daily, so removing a rule brings the link back.
		if ( $this->exclusions->matches( $url, $host ) ) {
			$this->links->update(
				$id,
				array(
					'status'        => LinkStatus::EXCLUDED,
					'next_check_at' => Time::mysql( $now + DAY_IN_SECONDS ),
					'claimed_until' => null,
					'updated_at'    => Time::mysql( $now ),
				)
			);
			return true;
		}

		if ( LinkStatus::EXCLUDED === $row['status'] ) {
			$row['status']     = LinkStatus::PENDING;
			$row['fail_count'] = 0;
		}

		$result = $internal ? $this->local->resolve( $url ) : null;

		if ( null !== $result ) {
			$this->links->update( $id, $this->machine->apply( $row, $result, time() ) );
			++$this->local_done;
			return true;
		}

		if ( $this->http_done >= $limit ) {
			$this->links->release( $id );
			return true; // Keep going: later internal links may still resolve locally.
		}

		// Each request to the own site renders a full page there: few per batch.
		if ( $internal && $this->self_done >= $this->self_limit ) {
			$this->links->release( $id );
			return true;
		}

		$allowed = max( $this->host_next[ $host ] ?? 0.0, (float) $this->host_state( $host )['next_allowed'] );
		$wait    = $allowed - microtime( true );
		if ( $wait > 0 ) {
			if ( $wait > self::MAX_INLINE_WAIT || microtime( true ) + $wait >= $deadline ) {
				$this->links->release( $id ); // Try another domain; this one waits for a later batch.
				return true;
			}
			usleep( (int) ( $wait * 1000000 ) );
		}

		$result = $this->http->check( $url, $internal, false, $deadline );
		if ( $internal ) {
			++$this->self_done;
			if ( ! $result->is_deferred() && SelfOverload::is_overload( $result ) ) {
				// The own server is struggling: not the link's fault. Leave it as it was and stop.
				$this->links->release( $id );
				SelfOverload::trip();
				$this->stopped = true;
				return false;
			}
		}
		if ( ! $result->is_deferred() ) {
			$this->remember_host( $host, $result );
			if ( ! $internal ) { // The own site answers bots and browsers alike; a repeat would render the page again.
				$result = $this->confirm_as_browser( $row, $url, $internal, $result, $deadline );
			}
		}

		if ( $result->is_deferred() ) {
			// Out of time: leave the result untouched for the next batch, but move the
			// link to the back of the queue so one slow link cannot stall the others.
			$this->links->update(
				$id,
				array(
					'next_check_at' => Time::mysql( time() ),
					'claimed_until' => null,
				)
			);
			$this->stopped = true;
			return false;
		}

		$this->links->update( $id, $this->machine->apply( $row, $result, time() ) );
		++$this->http_done;
		return true;
	}

	/**
	 * Before a link is finally marked broken (or 403), asks once more as a normal
	 * browser: some sites answer 404/403 only to non-browser User-Agents.
	 * If the browser gets the page, the link works for visitors.
	 *
	 * @param array<string, mixed> $row      Link row.
	 * @param string               $url      URL.
	 * @param bool                 $internal Internal link.
	 * @param CheckResult          $result   Result with the configured User-Agent.
	 * @param float                $deadline Batch deadline.
	 */
	private function confirm_as_browser( array $row, string $url, bool $internal, CheckResult $result, float $deadline ): CheckResult {
		$suspicious = ( LinkStatus::BROKEN === $result->category && null !== $result->http_code )
			|| 403 === $result->http_code;
		if ( ! $suspicious || $this->http->uses_browser_ua() ) {
			return $result;
		}

		$would_be_final = $this->machine->is_final_failure( $row, $result );
		if ( ! $would_be_final ) {
			return $result;
		}

		$browser = $this->http->check( $url, $internal, true, $deadline );
		if ( $browser->is_deferred() ) {
			return $browser; // Never finalize "broken" without the browser check.
		}
		if ( $browser->is_success() ) {
			$browser->error_code = 'bot_blocked'; // Works for people, refuses bots: worth knowing, not broken.
			return $browser;
		}
		return $result;
	}

	/**
	 * Stores when the domain may be asked again. 429 doubles the pause each time.
	 *
	 * @param string      $host   Host.
	 * @param CheckResult $result Result.
	 */
	private function remember_host( string $host, CheckResult $result ): void {
		$state = $this->host_state( $host );
		if ( 429 === $result->http_code ) {
			$level = min( self::MAX_BACKOFF, $state['backoff_level'] + 1 );
			$delay = max( (int) $result->retry_after, MINUTE_IN_SECONDS * ( 2 ** ( $level - 1 ) ) );
		} else {
			$level = 0;
			$delay = $this->pause;
		}
		$this->host_next[ $host ] = microtime( true ) + $delay;
		$next                     = (int) ceil( microtime( true ) + $delay );
		$this->hosts->save( $host, $next, $level, $result->category );
		$this->host_state[ $host ] = array(
			'next_allowed'  => $next,
			'backoff_level' => $level,
		);
	}

	/**
	 * Stored pause and back-off of a domain, read once per batch.
	 *
	 * @param string $host Host.
	 * @return array{next_allowed:int, backoff_level:int}
	 */
	private function host_state( string $host ): array {
		if ( ! isset( $this->host_state[ $host ] ) ) {
			$this->host_state[ $host ] = $this->hosts->get( $host );
		}
		return $this->host_state[ $host ];
	}
}
