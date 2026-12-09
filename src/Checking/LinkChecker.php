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

defined( 'ABSPATH' ) || exit;

/**
 * One batch: claim due links, respect per-domain pauses, check, store the new state.
 */
final class LinkChecker {

	private const CLAIM_SECONDS   = 120;
	private const MAX_INLINE_WAIT = 2.0;  // Seconds we may sleep for a domain pause inside a batch.
	private const MAX_BACKOFF     = 6;    // 60 s * 2^6 = 64 minutes.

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
	 * @param int   $limit    Max links checked.
	 * @param float $deadline microtime(true) to stop at.
	 * @return int Links checked.
	 */
	public function process_batch( int $limit, float $deadline ): int {
		$machine    = StateMachine::from_options( $this->options );
		$exclusions = new Exclusions( (array) $this->options->get( 'exclusions' ) );
		$pause      = max( 0, (int) $this->options->get( 'request_pause' ) );
		$host_next  = array(); // Host => microtime of the next allowed request (this batch).
		$done       = 0;

		foreach ( $this->links->due( time(), $limit * 3, $this->elements() ) as $row ) {
			if ( $done >= $limit || ( $done > 0 && microtime( true ) >= $deadline ) ) {
				break;
			}

			$id   = (int) $row['id'];
			$url  = (string) $row['url'];
			$host = (string) $row['host'];
			$now  = time();

			if ( ! $this->links->claim( $id, $now, $now + self::CLAIM_SECONDS ) ) {
				continue;
			}

			// Excluded: no request. Looked at again daily, so removing a rule brings the link back.
			if ( $exclusions->matches( $url, $host ) ) {
				$this->links->update(
					$id,
					array(
						'status'        => LinkStatus::EXCLUDED,
						'next_check_at' => StateMachine::time( $now + DAY_IN_SECONDS ),
						'claimed_until' => null,
						'updated_at'    => StateMachine::time( $now ),
					)
				);
				continue;
			}

			$internal = (bool) (int) $row['is_internal'];
			if ( LinkStatus::EXCLUDED === $row['status'] ) {
				$row['status']     = LinkStatus::PENDING;
				$row['fail_count'] = 0;
			}

			$result = $internal ? $this->local->resolve( $url ) : null;

			if ( null === $result ) {
				$allowed = max( $host_next[ $host ] ?? 0.0, (float) $this->hosts->get( $host )['next_allowed'] );
				$wait    = $allowed - microtime( true );
				if ( $wait > 0 ) {
					if ( $wait > self::MAX_INLINE_WAIT || microtime( true ) + $wait >= $deadline ) {
						$this->links->release( $id ); // Try another domain; this one waits for a later batch.
						continue;
					}
					usleep( (int) ( $wait * 1000000 ) );
				}

				$result = $this->http->check( $url, $internal );
				$this->remember_host( $host, $result, $pause, $host_next );
			}

			$this->links->update( $id, $machine->apply( $row, $result, time() ) );
			++$done;
		}

		return $done;
	}

	/**
	 * Stores when the domain may be asked again. 429 doubles the pause each time.
	 *
	 * @param string               $host      Host.
	 * @param CheckResult          $result    Result.
	 * @param int                  $pause     Normal pause in seconds.
	 * @param array<string, float> $host_next In-batch schedule (by reference).
	 */
	private function remember_host( string $host, CheckResult $result, int $pause, array &$host_next ): void {
		$state = $this->hosts->get( $host );
		if ( 429 === $result->http_code ) {
			$level = min( self::MAX_BACKOFF, $state['backoff_level'] + 1 );
			$delay = max( (int) $result->retry_after, MINUTE_IN_SECONDS * ( 2 ** ( $level - 1 ) ) );
		} else {
			$level = 0;
			$delay = $pause;
		}
		$host_next[ $host ] = microtime( true ) + $delay;
		$this->hosts->save( $host, (int) ceil( microtime( true ) + $delay ), $level, $result->category );
	}
}
