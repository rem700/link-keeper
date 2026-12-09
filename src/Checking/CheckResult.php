<?php
/**
 * Result of one link check.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value object.
 */
final class CheckResult {

	/**
	 * Constructor.
	 *
	 * @param string      $category    One of LinkStatus::OK, REDIRECT, BROKEN, TIMEOUT, MANUAL.
	 * @param int|null    $http_code   Final HTTP status code.
	 * @param string|null $error_code  Short machine code: http_404, dns, timeout, cf_challenge, ...
	 * @param string|null $final_url   Last URL of the redirect chain.
	 * @param int         $hops        Number of redirects followed.
	 * @param int|null    $response_ms Total time in milliseconds.
	 * @param int|null    $retry_after Seconds from a Retry-After header.
	 * @param bool        $definitive  True when the answer is certain (local checks): no repeat needed.
	 */
	public function __construct(
		public string $category,
		public ?int $http_code = null,
		public ?string $error_code = null,
		public ?string $final_url = null,
		public int $hops = 0,
		public ?int $response_ms = null,
		public ?int $retry_after = null,
		public bool $definitive = false
	) {
	}

	/**
	 * Whether the link works.
	 */
	public function is_success(): bool {
		return LinkStatus::OK === $this->category || LinkStatus::REDIRECT === $this->category;
	}
}
