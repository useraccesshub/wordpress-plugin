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

	const KEEP     = 90 * DAY_IN_SECONDS;
	const PER_PAGE = 25;

	/**
	 * The Log tab's event filters: label and the events each covers.
	 *
	 * @return array<string, array{0: string, 1: string[]}>
	 */
	public static function groups() {
		return array(
			'logins'      => array( __( 'Logins', 'useraccesshub' ), array( 'login', 'logged_out' ) ),
			'refused'     => array( __( 'Refused', 'useraccesshub' ), array( 'refused' ) ),
			'accounts'    => array( __( 'Linked and blocked', 'useraccesshub' ), array( 'created', 'converted', 'blocked', 'unblocked', 'unlinked' ) ),
			'break_glass' => array( __( 'Break-glass', 'useraccesshub' ), array( 'break_glass' ) ),
			'settings'    => array( __( 'Settings and connection', 'useraccesshub' ), array( 'settings', 'keys' ) ),
		);
	}

	/**
	 * An event's name on the Log tab.
	 *
	 * @param string $event The event.
	 * @return string
	 */
	public static function label( $event ) {
		$labels = array(
			'login'       => __( 'Logged in', 'useraccesshub' ),
			'logged_out'  => __( 'Logged out', 'useraccesshub' ),
			'refused'     => __( 'Refused', 'useraccesshub' ),
			'created'     => __( 'Account created', 'useraccesshub' ),
			'converted'   => __( 'Linked', 'useraccesshub' ),
			'blocked'     => __( 'Blocked', 'useraccesshub' ),
			'unblocked'   => __( 'Unblocked', 'useraccesshub' ),
			'unlinked'    => __( 'Unlinked', 'useraccesshub' ),
			'break_glass' => __( 'Break-glass', 'useraccesshub' ),
			'settings'    => __( 'Settings changed', 'useraccesshub' ),
			'keys'        => __( 'Hub keys', 'useraccesshub' ),
		);
		return isset( $labels[ $event ] ) ? $labels[ $event ] : $event;
	}

	/**
	 * A page of entries, newest first.
	 *
	 * @param string $group   A key of groups(), or ''.
	 * @param string $account Part of a username or email address, or ''.
	 * @param int    $page    The page, from 1.
	 * @return array{total: int, entries: array<int, object>}
	 */
	public static function find( $group, $account, $page ) {
		global $wpdb;
		$table  = Schema::log_table();
		$where  = array( '1=1' );
		$params = array();
		$groups = self::groups();
		if ( isset( $groups[ $group ] ) ) {
			$where[] = 'event IN (' . implode( ',', array_fill( 0, count( $groups[ $group ][1] ), '%s' ) ) . ')';
			$params  = array_merge( $params, $groups[ $group ][1] );
		}
		if ( '' !== $account ) {
			$like  = '%' . $wpdb->esc_like( $account ) . '%';
			$users = get_users(
				array(
					'search'         => '*' . $account . '*',
					'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
					'fields'         => 'ID',
					'number'         => 500,
				)
			);
			$ids   = array_map( 'intval', $users );
			$match = 'account LIKE %s';
			if ( array() !== $ids ) {
				$match .= ' OR user_id IN (' . implode( ',', $ids ) . ')';
			}
			$where[]  = "($match)";
			$params[] = $like;
		}
		$sql_where = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM $table WHERE $sql_where";
		$rows_sql  = "SELECT id, time, event, user_id, account, message FROM $table WHERE $sql_where ORDER BY time DESC, id DESC LIMIT %d OFFSET %d";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- The table name is the plugin's; every value is a placeholder.
		$total   = (int) $wpdb->get_var( array() === $params ? $count_sql : $wpdb->prepare( $count_sql, $params ) );
		$entries = $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( $params, array( self::PER_PAGE, ( max( 1, $page ) - 1 ) * self::PER_PAGE ) ) ) );
		// phpcs:enable
		return array(
			'total'   => $total,
			'entries' => is_array( $entries ) ? $entries : array(),
		);
	}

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
