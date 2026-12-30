<?php
/**
 * Logouts
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The emergency stop: ends the sessions the hub made.
 *
 * The hub sends a time on its own clock, in a signed message or in a login
 * token. Every session from a token issued at or before it ends, and so
 * does one that doesn't say. The latest time is kept: the session guard
 * and the sign-in check it, so a session this can't find (kept somewhere
 * else by another plugin, or saved again by a request that was already
 * running) ends at its next request, and a token from before it can't log
 * anyone in. Accounts, roles, local logins and break-glass sessions aren't
 * touched.
 */
final class Logouts {

	/**
	 * The latest time everyone was logged out, on the hub's clock.
	 */
	const OPTION = 'useraccesshub_logged_out_before';

	/**
	 * Whether a session or token was issued before everyone was logged out.
	 *
	 * @param mixed $issued The login token's iat, as kept with the session.
	 * @return bool
	 */
	public static function covers( $issued ) {
		$before = self::before();
		return $before > 0 && ( ! is_int( $issued ) || $issued <= $before );
	}

	/**
	 * Logs out everyone whose login token was issued at or before a time.
	 *
	 * @param mixed $before The time the hub sent.
	 * @param int   $issued When the hub signed the message or token that
	 *                      carried it. A later time is refused: it would
	 *                      keep people out until it passed.
	 * @return int|null How many sessions were ended now, or null if the time isn't valid.
	 */
	public static function apply( $before, $issued ) {
		if ( ! is_int( $before ) || $before < 1 || $before > $issued + Token_Verifier::LEEWAY ) {
			return null;
		}
		// Kept first, so a login finishing meanwhile is caught by the guard.
		$new = $before > self::before();
		if ( $new ) {
			update_option( self::OPTION, $before, false );
		}
		$ended = self::end_sessions();
		if ( $new || $ended > 0 ) {
			/* translators: %d: how many sessions. */
			Log::add( 'logged_out', sprintf( __( 'User Access Hub logged everyone out: logins through the hub were stopped. Sessions ended: %d.', 'useraccesshub' ), $ended ) );
		}
		return $ended;
	}

	/**
	 * The latest time everyone was logged out, or 0. From the database on
	 * each check: get_option() is cached.
	 *
	 * @return int
	 */
	private static function before() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
	}

	/**
	 * Ends the linked accounts' sessions that are covered.
	 *
	 * WP_Session_Tokens can't end one session without its token, so this
	 * changes the user meta WordPress keeps sessions in. A site whose
	 * sessions are kept elsewhere is left to the session guard.
	 *
	 * @return int How many.
	 */
	private static function end_sessions() {
		global $wpdb;
		/** This filter is documented in wp-includes/class-wp-session-tokens.php */
		$manager = apply_filters( 'session_token_manager', 'WP_User_Meta_Session_Tokens' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
		if ( 'WP_User_Meta_Session_Tokens' !== $manager ) {
			return 0;
		}
		$ended = 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$users = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT s.user_id FROM {$wpdb->usermeta} s INNER JOIN {$wpdb->usermeta} l ON l.user_id = s.user_id AND l.meta_key = %s WHERE s.meta_key = 'session_tokens'", Accounts::META_SUB ) );
		foreach ( array_map( 'intval', $users ) as $user_id ) {
			wp_cache_delete( $user_id, 'user_meta' );
			$sessions = get_user_meta( $user_id, 'session_tokens', true );
			if ( ! is_array( $sessions ) ) {
				continue;
			}
			$kept = array_filter( $sessions, array( self::class, 'keeps' ) );
			if ( count( $kept ) === count( $sessions ) ) {
				continue;
			}
			$ended += count( $sessions ) - count( $kept );
			if ( array() === $kept ) {
				delete_user_meta( $user_id, 'session_tokens' );
			} else {
				update_user_meta( $user_id, 'session_tokens', $kept );
			}
		}
		return $ended;
	}

	/**
	 * Whether a stored session goes on: the hub didn't make it, or made it
	 * later.
	 *
	 * @param mixed $session The session's information.
	 * @return bool
	 */
	private static function keeps( $session ) {
		$mark = is_array( $session ) && isset( $session[ Sessions::KEY ] ) && is_array( $session[ Sessions::KEY ] ) ? $session[ Sessions::KEY ] : array();
		return ! isset( $mark['sso'] ) || ! self::covers( isset( $mark['iat'] ) ? $mark['iat'] : null );
	}
}
