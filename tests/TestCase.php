<?php
/**
 * Base test case.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Tests;

use LinkKeeper\Database\Migrator;
use LinkKeeper\Plugin;
use LinkKeeper\Queue\Scheduler;
use LinkKeeper\Repository\LinkRepository;
use LinkKeeper\Settings\Options;

/**
 * Shared helpers.
 */
abstract class TestCase extends \WP_UnitTestCase {

	/**
	 * Fake HTTP answers: URL prefix => response array, WP_Error, or callable( $args, $url ).
	 * Unknown URLs get 200. No test ever touches the network.
	 *
	 * @var array<string, mixed>
	 */
	protected array $http_routes = array();

	/**
	 * Requests made: list of [method, url].
	 *
	 * @var array<int, array{0:string, 1:string}>
	 */
	protected array $http_log = array();

	/**
	 * User-Agent of each logged request.
	 *
	 * @var string[]
	 */
	protected array $http_ua = array();

	/**
	 * Resets settings before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		LinkRepository::forget_counts();
		$this->clear_locks();
		delete_option( Options::OPTION );
		Options::install();
		( new Options() )->update( array( 'request_pause' => 0 ) );

		$this->http_routes = array();
		$this->http_log    = array();
		$this->http_ua     = array();
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
	}

	/**
	 * Answers HTTP requests from $http_routes.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request arguments.
	 * @param string $url  URL.
	 * @return array|\WP_Error
	 */
	public function fake_http( $pre, $args, $url ) {
		$this->http_log[] = array( (string) $args['method'], (string) $url );
		$this->http_ua[]  = (string) ( $args['user-agent'] ?? '' );
		$match            = null;
		foreach ( $this->http_routes as $prefix => $answer ) {
			if ( 0 === strpos( $url, $prefix ) && ( null === $match || strlen( $prefix ) > strlen( $match ) ) ) {
				$match = $prefix;
			}
		}
		$answer = null === $match ? self::response( 200 ) : $this->http_routes[ $match ];
		return is_callable( $answer ) ? $answer( $args, $url ) : $answer;
	}

	/**
	 * Builds a fake HTTP response.
	 *
	 * @param int                   $code    Status.
	 * @param array<string, string> $headers Headers.
	 */
	protected static function response( int $code, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => '',
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Lets a test run real DDL (CREATE/DROP TABLE) instead of temporary tables.
	 */
	protected function allow_real_ddl(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Recreates plugin tables after a test that dropped them.
	 */
	protected function restore_schema(): void {
		$this->clear_locks();
		delete_option( Migrator::VERSION_OPTION );
		Migrator::migrate();
		// The DDL inside migrate() commits implicitly; commit the option changes
		// too, or the rollback would leave the tables without a schema version.
		self::commit_transaction();
	}

	/**
	 * Removes lock rows left behind by DDL tests.
	 *
	 * CREATE/DROP TABLE commits the test transaction implicitly, so a lock row
	 * inserted before the DDL survives while its DELETE is rolled back at the end
	 * of the test. The next migration would then see a "running" migration and stop.
	 */
	protected function clear_locks(): void {
		global $wpdb;
		foreach ( array( Migrator::LOCK_OPTION, Scheduler::LOCK_OPTION ) as $name ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			wp_cache_delete( $name, 'options' );
		}
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Runs background ticks until nothing is left to index or check now.
	 */
	protected function run_queue(): void {
		$guard = 0;
		do {
			$result = Plugin::instance()->scheduler->tick();
			++$guard;
		} while ( is_array( $result ) && ( $result['indexed'] > 0 || $result['checked'] > 0 ) && $guard < 50 );
	}
}
