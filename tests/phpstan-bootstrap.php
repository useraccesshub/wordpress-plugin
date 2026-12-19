<?php
/**
 * What WordPress and the plugin file define, for PHPStan, which runs
 * without a WordPress install.
 *
 * @package useraccesshub
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', '/' );
defined( 'WPINC' ) || define( 'WPINC', 'wp-includes' );
define( 'USERACCESSHUB_VERSION', '2.0.0-dev' );
define( 'USERACCESSHUB_FILE', dirname( __DIR__ ) . '/useraccesshub.php' );
defined( 'LOGGED_IN_COOKIE' ) || define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_' );
