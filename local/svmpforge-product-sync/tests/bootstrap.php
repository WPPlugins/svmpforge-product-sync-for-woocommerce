<?php
/**
 * Unit-test bootstrap: no WordPress. WordPress functions are stubbed per test with Brain Monkey.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/wordpress/' );
}
