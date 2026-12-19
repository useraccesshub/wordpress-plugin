<?php
/**
 * Rest
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's endpoints, under /?rest_route=/useraccesshub/v1/, the form
 * the hub uses because it works whatever the permalink settings.
 *
 * - login (GET): starts a login through the hub.
 * - sso (POST): the hub's form post with the token.
 */
final class Rest {

	const NAMESPACE_V1 = 'useraccesshub/v1';

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/login',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'login' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/sso',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'sso' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Starts a login: sets the state cookie and sends the browser to the
	 * hub. Someone already logged in goes straight to the page.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function login( \WP_REST_Request $request ) {
		$return_to = $request->get_param( 'return_to' );
		// REST requests ignore the logged-in cookie without a nonce.
		$user = self::cookie_user();
		if ( 0 !== $user ) {
			return self::redirect( Site::origin() . Sign_In::return_to( $return_to ) );
		}
		try {
			$start = Plugin::sign_in()->start( $return_to );
		} catch ( Sign_In_Refused $e ) {
			return self::refused( $e );
		}
		self::set_cookie( $start['state'], Clock::now() + Sign_In::LIFETIME );
		return self::redirect( $start['url'] );
	}

	/**
	 * The hub's form post: checks it, logs the person in and goes to the
	 * page the login started from.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function sso( \WP_REST_Request $request ) {
		$cookie = isset( $_COOKIE[ Sign_In::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ Sign_In::COOKIE ] ) ) : null;
		self::set_cookie( '', 1 );
		try {
			$result = Plugin::sign_in()->finish( $request->get_param( 'state' ), $cookie, $request->get_param( 'token' ) );
		} catch ( Sign_In_Refused $e ) {
			return self::refused( $e );
		}
		$user = $result['user'];
		Sessions::end_cookie_session();
		Sessions::log_in(
			$user,
			array(
				'sso' => Clock::now(),
				'sub' => $result['sub'],
			),
			Settings::session_lifetime()
		);
		/* translators: %s: a hub user ID. */
		Log::add( 'login', sprintf( __( 'Logged in through User Access Hub as %s.', 'useraccesshub' ), $result['sub'] ), $user );
		return self::redirect( Site::origin() . $result['return_to'] );
	}

	/**
	 * Back to the login page with the reason.
	 *
	 * @param Sign_In_Refused $e The refusal.
	 * @return \WP_REST_Response
	 */
	private static function refused( Sign_In_Refused $e ) {
		/* translators: 1: a reason code, 2: what happened. */
		Log::add( 'refused', sprintf( __( 'Refused a login through User Access Hub (%1$s): %2$s', 'useraccesshub' ), $e->reason, $e->getMessage() ) );
		return self::redirect( add_query_arg( Login_Page::QUERY, $e->reason, wp_login_url() ) );
	}

	/**
	 * A redirect that's never cached.
	 *
	 * @param string $url Where to.
	 * @return \WP_REST_Response
	 */
	private static function redirect( $url ) {
		$response = new \WP_REST_Response( null, 302 );
		$response->header( 'Location', $url );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The user the logged-in cookie names, or 0.
	 *
	 * @return int
	 */
	private static function cookie_user() {
		if ( ! isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) {
			return 0;
		}
		$user = wp_validate_auth_cookie( sanitize_text_field( wp_unslash( $_COOKIE[ LOGGED_IN_COOKIE ] ) ), 'logged_in' );
		return false === $user ? 0 : (int) $user;
	}

	/**
	 * Sets or clears the state cookie: SameSite=None so the hub's cross-site
	 * form post carries it, Secure and HttpOnly.
	 *
	 * @param string $value   The state, or '' to clear it.
	 * @param int    $expires When it expires.
	 * @return void
	 */
	private static function set_cookie( $value, $expires ) {
		if ( headers_sent() || ( defined( 'USERACCESSHUB_TESTING' ) && USERACCESSHUB_TESTING ) ) {
			$_COOKIE[ Sign_In::COOKIE ] = $value;
			return;
		}
		setcookie(
			Sign_In::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => '/',
				'secure'   => true,
				'httponly' => true,
				'samesite' => 'None',
			)
		);
	}
}
