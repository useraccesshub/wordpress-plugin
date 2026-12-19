<?php
/**
 * WordPress test suite settings. The defaults suit the DDEV test sites,
 * where the plugin is mounted at wp-content/plugins/useraccesshub and
 * DDEV's root user can create the test database; CI sets the environment
 * variables.
 *
 * @package useraccesshub
 */

$useraccesshub_env = static function ( $name, $fallback ) {
	$value = getenv( $name );
	return false === $value || '' === $value ? $fallback : $value;
};

define( 'ABSPATH', rtrim( $useraccesshub_env( 'WP_CORE_DIR', '/var/www/html' ), '/' ) . '/' );
define( 'DB_NAME', $useraccesshub_env( 'WP_TESTS_DB_NAME', 'wordpress_test' ) );
define( 'DB_USER', $useraccesshub_env( 'WP_TESTS_DB_USER', 'root' ) );
define( 'DB_PASSWORD', $useraccesshub_env( 'WP_TESTS_DB_PASSWORD', 'root' ) );
define( 'DB_HOST', $useraccesshub_env( 'WP_TESTS_DB_HOST', 'db' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );

// Only tests use this database: the suite drops every table in it first.
$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

// The suite empties the database but doesn't create it.
mysqli_report( MYSQLI_REPORT_OFF );
$useraccesshub_db = mysqli_init();
if ( $useraccesshub_db && @$useraccesshub_db->real_connect( DB_HOST, DB_USER, DB_PASSWORD ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	$useraccesshub_db->query( 'CREATE DATABASE IF NOT EXISTS `' . str_replace( '`', '', DB_NAME ) . '`' );
	$useraccesshub_db->close();
}

unset( $useraccesshub_env, $useraccesshub_db );
