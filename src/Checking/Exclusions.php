<?php
/**
 * User exclusion rules.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Checking;

defined( 'ABSPATH' ) || exit;

/**
 * Rule formats (one per line in settings):
 * - "example.com"            the domain and all its subdomains;
 * - "*.example.com/private*" a pattern; "*" matches anything. Patterns without
 *   a scheme match URLs with any scheme.
 */
final class Exclusions {

	/**
	 * Domains.
	 *
	 * @var string[]
	 */
	private array $domains = array();

	/**
	 * Regular expressions.
	 *
	 * @var string[]
	 */
	private array $patterns = array();

	/**
	 * Constructor.
	 *
	 * @param string[] $rules Raw rules.
	 */
	public function __construct( array $rules ) {
		foreach ( $rules as $rule ) {
			$rule = strtolower( trim( (string) $rule ) );
			if ( '' === $rule ) {
				continue;
			}
			if ( false === strpos( $rule, '*' ) && false === strpos( $rule, '/' ) ) {
				$this->domains[] = (string) preg_replace( '/^www\./', '', $rule );
				continue;
			}
			$rule             = (string) preg_replace( '#^https?://#', '', $rule );
			$this->patterns[] = '#^' . str_replace( '\*', '.*', preg_quote( $rule, '#' ) ) . '$#';
		}
	}

	/**
	 * Whether a URL is excluded.
	 *
	 * @param string $url  Normalized URL.
	 * @param string $host Lower-case host.
	 */
	public function matches( string $url, string $host ): bool {
		foreach ( $this->domains as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}
		$bare = strtolower( (string) preg_replace( '#^https?://#i', '', $url ) );
		foreach ( $this->patterns as $pattern ) {
			if ( preg_match( $pattern, $bare ) ) {
				return true;
			}
		}
		return false;
	}
}
