<?php
/**
 * Starts WordPress's test suite with the plugin loaded.
 *
 * @package useraccesshub
 */

if ( false === getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) ) {
	putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );
}
$useraccesshub_suite = getenv( 'WP_PHPUNIT__DIR' );
if ( false === $useraccesshub_suite || '' === $useraccesshub_suite ) {
	$useraccesshub_suite = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
}

// The plugin keeps cookies in \$_COOKIE instead of sending them.
define( 'USERACCESSHUB_TESTING', true );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once $useraccesshub_suite . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/useraccesshub.php';
	}
);

require $useraccesshub_suite . '/includes/bootstrap.php';
require_once __DIR__ . ( method_exists( 'WP_UnitTestCase', 'set_up' ) ? '/includes/class-testcase-base.php' : '/includes/class-testcase-base-legacy.php' );
require_once __DIR__ . '/includes/class-testcase.php';
require_once __DIR__ . '/includes/class-fake-hub.php';
require_once __DIR__ . '/includes/class-redirected.php';
