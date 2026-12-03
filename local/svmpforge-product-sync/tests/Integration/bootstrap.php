<?php
/**
 * Integration-test bootstrap: real WordPress, WooCommerce and MySQL/MariaDB.
 *
 * Run bin/install-wp-tests.sh first. The test suite path can be overridden with WP_TESTS_DIR.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

$svmp_root   = getenv( 'SVMP_TEST_ROOT' ) ? getenv( 'SVMP_TEST_ROOT' ) : '/tmp/svmp-tests';
$svmp_tests  = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : $svmp_root . '/wordpress-develop/tests/phpunit';

if ( ! file_exists( $svmp_tests . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$svmp_tests}. Run bin/install-wp-tests.sh.\n" );
	exit( 1 );
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' );
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once $svmp_tests . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		// Load both plugins from wp-content/plugins, as on a real site, so plugin_basename() is right.
		require_once WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		wp_register_plugin_realpath( WP_PLUGIN_DIR . '/svmpforge-product-sync/svmpforge-product-sync.php' );
		require_once WP_PLUGIN_DIR . '/svmpforge-product-sync/svmpforge-product-sync.php';
	}
);

tests_add_filter(
	'setup_theme',
	static function (): void {
		// Fresh WooCommerce tables and options, then this plugin's activation routine.
		WC_Install::install();
		Svmpforge\ProductSync\Core\Activator::activate();
	}
);

require_once $svmp_tests . '/includes/bootstrap.php';

// The test suite wraps each test in a transaction; plugin transactions must nest as savepoints.
Svmpforge\ProductSync\Db\Transaction::$use_savepoints = true;
