<?php
/**
 * Log
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's own log: logins through the hub, refusals, conversions,
 * blocks, break-glass logins and settings changes. Kept 90 days. Tokens are
 * never logged.
 */
final class Log {

	const KEEP = 90 * DAY_IN_SECONDS;

	/**
	 * Adds an entry.
	 *
	 * @param string            $event   What kind, such as "login" or "refused".
	 * @param string            $message What happened, in plain words.
	 * @param \WP_User|int|null $user    The account it's about, if any.
	 * @return void
	 */
	public static function add( $event, $message, $user = null ) {
		global $wpdb;
		if ( is_int( $user ) ) {
			$user = get_userdata( $user );
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			Schema::log_table(),
			array(
				'time'    => Clock::now(),
				'event'   => substr( $event, 0, 32 ),
				'user_id' => $user instanceof \WP_User ? $user->ID : 0,
				'account' => $user instanceof \WP_User ? substr( $user->user_login, 0, 60 ) : '',
				'message' => $message,
			),
			array( '%d', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * Deletes entries older than 90 days.
	 *
	 * @return void
	 */
	public static function purge() {
		global $wpdb;
		$table = Schema::log_table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE time < %d", Clock::now() - self::KEEP ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
