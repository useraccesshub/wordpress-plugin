<?php
/**
 * Schema
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's tables.
 */
final class Schema {

	/**
	 * The table of hub token IDs already used, kept until the tokens expire.
	 *
	 * @return string
	 */
	public static function jti_table() {
		global $wpdb;
		return $wpdb->prefix . 'useraccesshub_jti';
	}

	/**
	 * The plugin's log, shown on its Log tab.
	 *
	 * @return string
	 */
	public static function log_table() {
		global $wpdb;
		return $wpdb->prefix . 'useraccesshub_log';
	}

	/**
	 * Creates or updates the tables.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		$jti     = self::jti_table();
		$log     = self::log_table();
		dbDelta(
			"CREATE TABLE $jti (
  jti varchar(128) NOT NULL,
  expires bigint(20) NOT NULL,
  PRIMARY KEY  (jti),
  KEY expires (expires)
) $collate;
CREATE TABLE $log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  time bigint(20) NOT NULL,
  event varchar(32) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  account varchar(60) NOT NULL DEFAULT '',
  message text NOT NULL,
  PRIMARY KEY  (id),
  KEY time (time),
  KEY event (event),
  KEY user_id (user_id)
) $collate;"
		);
	}

	/**
	 * Drops the tables.
	 *
	 * @return void
	 */
	public static function uninstall() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::jti_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::log_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
	}
}
