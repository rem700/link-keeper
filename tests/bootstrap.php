<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite and the plugin.
 *
 * Works with wp-env (WP_TESTS_DIR is set inside the tests container) or with
 * the wp-phpunit Composer package (needs WP_PHPUNIT__TESTS_CONFIG).
 *
 * @package LinkKeeper
 */

$lkeeper_root = dirname( __DIR__ );

if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $lkeeper_root . '/vendor/yoast/phpunit-polyfills' );
}

$lkeeper_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $lkeeper_tests_dir ) {
	$lkeeper_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
}
if ( ! $lkeeper_tests_dir ) {
	$lkeeper_tests_dir = $lkeeper_root . '/vendor/wp-phpunit/wp-phpunit';
}

if ( ! file_exists( $lkeeper_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$lkeeper_tests_dir}. See TESTING.md.\n" );
	exit( 1 );
}

require_once $lkeeper_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $lkeeper_root ) {
		require $lkeeper_root . '/link-keeper.php';
	}
);

require $lkeeper_tests_dir . '/includes/bootstrap.php';

// Create real (not temporary) tables once, before test transactions start.
if ( ! \LinkKeeper\Database\Migrator::migrate() ) {
	fwrite( STDERR, "Link Keeper migrations failed.\n" );
	exit( 1 );
}

require_once __DIR__ . '/TestCase.php';
