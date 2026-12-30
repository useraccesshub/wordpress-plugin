<?php
/**
 * Sessions
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logging in, marking how a session was made, and ending sessions.
 *
 * A session made by a login through the hub carries
 * ['useraccesshub' => ['sso' => time, 'sub' => hub user ID, 'iat' => when
 * the hub issued the login token, on its clock]] in its session token's
 * information, and a break-glass session
 * ['useraccesshub' => ['break_glass' => time]]. The session guard (#9)
 * refuses linked accounts' sessions without either.
 */
final class Sessions {

	const KEY = 'useraccesshub';

	/**
	 * The mark to attach to the session being made, if any.
	 *
	 * @var array<string, int|string>|null
	 */
	private static $mark = null;

	/**
	 * Logs a user in, marking the session.
	 *
	 * @param \WP_User                  $user     The user.
	 * @param array<string, int|string> $mark     The mark, such as ['sso' => time, 'sub' => sub].
	 * @param int                       $lifetime The session's length in seconds.
	 * @return void
	 */
	public static function log_in( \WP_User $user, array $mark, $lifetime ) {
		$expiration = static function () use ( $lifetime ) {
			return $lifetime;
		};
		self::$mark = $mark;
		add_filter( 'attach_session_information', array( self::class, 'attach' ) );
		add_filter( 'auth_cookie_expiration', $expiration, PHP_INT_MAX );
		try {
			wp_set_current_user( $user->ID );
			wp_set_auth_cookie( $user->ID, false, is_ssl() );
		} finally {
			remove_filter( 'attach_session_information', array( self::class, 'attach' ), 10 );
			remove_filter( 'auth_cookie_expiration', $expiration, PHP_INT_MAX );
			self::$mark = null;
		}
		/** This action is documented in wp-includes/user.php */
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, as wp_signon() fires it.
	}

	/**
	 * Adds the mark to the session token being made.
	 *
	 * @param array<string, mixed> $session The session's information.
	 * @return array<string, mixed>
	 */
	public static function attach( $session ) {
		if ( null !== self::$mark ) {
			$session[ self::KEY ] = self::$mark;
		}
		return $session;
	}

	/**
	 * The mark on the current request's session, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current_mark() {
		$token = wp_get_session_token();
		$user  = get_current_user_id();
		if ( '' === $token || 0 === $user ) {
			return null;
		}
		$session = \WP_Session_Tokens::get_instance( $user )->get( $token );
		return is_array( $session ) && isset( $session[ self::KEY ] ) && is_array( $session[ self::KEY ] ) ? $session[ self::KEY ] : null;
	}

	/**
	 * Ends every session of a user.
	 *
	 * @param int $user_id The user.
	 * @return void
	 */
	public static function end_all( $user_id ) {
		\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
	}

	/**
	 * Ends the session the browser's logged-in cookie names, if it's still
	 * valid: a REST request ignores it without a nonce, but it would
	 * otherwise outlive a login as someone else.
	 *
	 * @return void
	 */
	public static function end_cookie_session() {
		if ( ! isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) {
			return;
		}
		$cookie  = sanitize_text_field( wp_unslash( $_COOKIE[ LOGGED_IN_COOKIE ] ) );
		$user_id = wp_validate_auth_cookie( $cookie, 'logged_in' );
		$parts   = wp_parse_auth_cookie( $cookie, 'logged_in' );
		if ( false !== $user_id && is_array( $parts ) && ! empty( $parts['token'] ) ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy( $parts['token'] );
		}
	}
}
