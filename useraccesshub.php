<?php
/**
 * Plugin Name:       User Access Hub
 * Plugin URI:        https://www.useraccesshub.com/
 * Description:       Log in to this site through User Access Hub, and manage who can log in, with which roles, from one place.
 * Version:           2.0.0-dev
 * Requires at least: 5.0
 * Requires PHP:      7.3
 * Author:            User Access Hub
 * Author URI:        https://www.useraccesshub.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       useraccesshub
 *
 * @package useraccesshub
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'USERACCESSHUB_VERSION', '2.0.0-dev' );
define( 'USERACCESSHUB_FILE', __FILE__ );

require_once __DIR__ . '/autoload.php';

UserAccessHub\Plugin::boot();
