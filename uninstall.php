<?php
/**
 * Deleting the plugin removes its settings, log and the links on accounts.
 *
 * @package useraccesshub
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/autoload.php';

UserAccessHub\Plugin::uninstall();
