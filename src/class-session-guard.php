<?php
/**
 * Session_Guard
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps accounts linked to the hub from getting in any other way.
 *
 * Blocking each way in one by one always misses one, so every request is
 * checked: a linked account is let in only with a session the hub made
 * (within the Login tab's session length) or a break-glass session (an
 * hour at most), and not one from before an emergency stop (see Logouts).
 * Anything else is logged out, and a linked account
 * authenticated without a session at all (application passwords, Basic
 * Auth and the like) is refused. The known ways in are also closed
 * explicitly, with clear messages: passwords, password resets and
 * application passwords.
 */
final class Session_Guard {

	const BREAK_GLASS_LIFETIME = HOUR_IN_SECONDS;

	/**
	 * The user and session token of the last auth cookie that validated.
	 *
	 * @var array{user: int, token: string}|null
	 */
	private static $cookie = null;

	/**
	 * Why this request's session was ended, to say so on the login page.
	 *
	 * @var string|null
	 */
	private static $ended = null;

	/**
	 * Adds the guard's hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'auth_cookie_valid', array( self::class, 'record_cookie' ), 10, 2 );
		add_filter( 'determine_current_user', array( self::class, 'check' ), 100 );
		add_action( 'init', array( self::class, 'redirect_ended' ), 1 );
		add_filter( 'authenticate', array( self::class, 'refuse_password' ), 100, 2 );
		add_filter( 'allow_password_reset', array( self::class, 'allow_password_reset' ), 10, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( self::class, 'allow_application_passwords' ), 10, 2 );
	}

	/**
	 * Notes which session a valid auth cookie belongs to.
	 *
	 * @param array<string, string> $cookie The cookie's parts.
	 * @param \WP_User              $user   Its user.
	 * @return void
	 */
	public static function record_cookie( $cookie, $user ) {
		self::$cookie = array(
			'user'  => (int) $user->ID,
			'token' => isset( $cookie['token'] ) ? (string) $cookie['token'] : '',
		);
	}

	/**
	 * Checks the user WordPress authenticated for this request.
	 *
	 * @param int|false $user_id The user, or false.
	 * @return int|false
	 */
	public static function check( $user_id ) {
		if ( ! is_numeric( $user_id ) || (int) $user_id <= 0 ) {
			return $user_id;
		}
		$user_id  = (int) $user_id;
		$accounts = Plugin::accounts();
		$sub      = $accounts->sub( $user_id );
		if ( null === $sub ) {
			return $user_id;
		}
		if ( null === self::$cookie || self::$cookie['user'] !== $user_id || '' === self::$cookie['token'] ) {
			// Authenticated without a session: Basic Auth, a token or similar.
			self::log_once( $user_id, 'refused', __( 'Refused a login without a session: accounts linked to User Access Hub log in only through the hub.', 'useraccesshub' ) );
			return false;
		}
		$token   = self::$cookie['token'];
		$session = \WP_Session_Tokens::get_instance( $user_id )->get( $token );
		$mark    = is_array( $session ) && isset( $session[ Sessions::KEY ] ) && is_array( $session[ Sessions::KEY ] ) ? $session[ Sessions::KEY ] : null;
		$problem = $accounts->is_blocked( $user_id ) ? 'removed' : self::problem( $mark, $sub );
		if ( null === $problem ) {
			return $user_id;
		}
		\WP_Session_Tokens::get_instance( $user_id )->destroy( $token );
		self::$cookie = null;
		self::$ended  = $problem;
		if ( ! headers_sent() ) {
			wp_clear_auth_cookie();
		}
		$messages = Login_Page::messages();
		/* translators: %s: why. */
		self::log_once( $user_id, 'logged_out', sprintf( __( 'Logged out: %s', 'useraccesshub' ), isset( $messages[ $problem ] ) ? $messages[ $problem ] : $problem ) );
		return false;
	}

	/**
	 * Sends a browser whose session was just ended to the login page, which
	 * says why. Only for page loads: other requests just carry on logged
	 * out.
	 *
	 * @return void
	 */
	public static function redirect_ended() {
		if ( null === self::$ended || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$login  = add_query_arg( Login_Page::QUERY, self::$ended, wp_login_url( 'GET' === $method ? self::current_url() : '' ) );
		if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
			return;
		}
		wp_safe_redirect( $login );
		exit;
	}

	/**
	 * Refuses passwords for linked accounts, wherever they're tried: the
	 * login form, XML-RPC and anything else that calls wp_authenticate().
	 * The form says so, since a password there could never work.
	 *
	 * @param \WP_User|\WP_Error|null $user     What authenticated so far.
	 * @param string|null             $username The username or email tried.
	 * @return \WP_User|\WP_Error|null
	 */
	public static function refuse_password( $user, $username ) {
		$account = $user instanceof \WP_User ? $user : null;
		if ( null === $account && is_string( $username ) && '' !== $username ) {
			$found   = is_email( $username ) ? get_user_by( 'email', $username ) : get_user_by( 'login', $username );
			$account = $found instanceof \WP_User ? $found : null;
		}
		if ( null === $account || null === Plugin::accounts()->sub( $account->ID ) ) {
			return $user;
		}
		Log::add( 'refused', __( 'Refused a password login: the account logs in through User Access Hub.', 'useraccesshub' ), $account );
		$messages = Login_Page::messages();
		return new \WP_Error( 'useraccesshub_linked', esc_html( $messages['password'] ) );
	}

	/**
	 * No password resets for linked accounts.
	 *
	 * @param bool $allow   Whether resets are allowed so far.
	 * @param int  $user_id The account.
	 * @return bool
	 */
	public static function allow_password_reset( $allow, $user_id ) {
		return null === Plugin::accounts()->sub( (int) $user_id ) ? $allow : false;
	}

	/**
	 * No application passwords for linked accounts.
	 *
	 * @param bool     $available Whether they're available so far.
	 * @param \WP_User $user      The account.
	 * @return bool
	 */
	public static function allow_application_passwords( $available, $user ) {
		return null !== Plugin::accounts()->sub( $user->ID ) ? false : $available;
	}

	/**
	 * Marks the next session made for a user as break-glass.
	 *
	 * @param \WP_User $user The user.
	 * @return void
	 */
	public static function log_in_break_glass( \WP_User $user ) {
		Sessions::log_in( $user, array( 'break_glass' => Clock::now() ), self::BREAK_GLASS_LIFETIME );
	}

	/**
	 * What's wrong with a linked account's session, if anything.
	 *
	 * @param array<string, mixed>|null $mark The session's mark.
	 * @param string                    $sub  The account's hub user ID.
	 * @return string|null ended, break_glass or not_hub.
	 */
	public static function problem( $mark, $sub ) {
		$now = Clock::now();
		if ( is_array( $mark ) && isset( $mark['sso'], $mark['sub'] ) && is_int( $mark['sso'] ) && $mark['sub'] === $sub ) {
			$stopped = Logouts::covers( isset( $mark['iat'] ) ? $mark['iat'] : null );
			return $stopped || $now - $mark['sso'] > Settings::session_lifetime() ? 'ended' : null;
		}
		if ( is_array( $mark ) && isset( $mark['break_glass'] ) && is_int( $mark['break_glass'] ) ) {
			return $now - $mark['break_glass'] > self::BREAK_GLASS_LIFETIME ? 'break_glass' : null;
		}
		return 'not_hub';
	}

	/**
	 * Forgets what this request recorded, for tests.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$cookie = null;
		self::$ended  = null;
	}

	/**
	 * Logs an event once per request and account.
	 *
	 * @param int    $user_id The account.
	 * @param string $event   The event.
	 * @param string $message What happened.
	 * @return void
	 */
	private static function log_once( $user_id, $event, $message ) {
		static $logged = array();
		$key           = $user_id . ':' . $event;
		if ( isset( $logged[ $key ] ) ) {
			return;
		}
		$logged[ $key ] = true;
		Log::add( $event, $message, $user_id );
	}

	/**
	 * This request's URL.
	 *
	 * @return string
	 */
	private static function current_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return Site::origin() . $uri;
	}
}
