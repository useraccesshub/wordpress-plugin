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
 * - verify, roles, notifications, packages, logout (POST): the hub's
 *   signed requests. Each takes exactly one token type, and the token in
 *   Authorization: Bearer must be for this method, request target and
 *   body. A site that isn't connected, or is connected as another site,
 *   answers 409 not_connected, which tells the hub it was disconnected;
 *   other bad tokens 401, a bad body 400.
 *
 * None of them use WordPress's logged-in user: they check their own
 * tokens. So another plugin's REST authentication errors (a plugin that
 * closes the REST API to visitors, or one that claims every Bearer token)
 * are set aside for them.
 */
final class Rest {

	const NAMESPACE_V1 = 'useraccesshub/v1';
	const MAX_BYTES    = 262144;
	const MAX_CHANGES  = 1000;
	const HUB_ROUTES   = array(
		'verify'        => 'verify',
		'roles'         => 'roles',
		'notifications' => 'notify',
		'packages'      => 'packages',
		'logout'        => 'logout',
	);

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
		foreach ( array_keys( self::HUB_ROUTES ) as $route ) {
			register_rest_route(
				self::NAMESPACE_V1,
				'/' . $route,
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'hub' ),
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/**
	 * Sets aside other plugins' REST authentication errors for this
	 * plugin's endpoints, which check their own tokens.
	 *
	 * @param \WP_Error|null|true $result The result so far.
	 * @return \WP_Error|null|true
	 */
	public static function authentication_errors( $result ) {
		return is_wp_error( $result ) && self::is_own_route() ? null : $result;
	}

	/**
	 * Whether this request is for one of the plugin's endpoints.
	 *
	 * @return bool
	 */
	private static function is_own_route() {
		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
		return 0 === strpos( untrailingslashit( $route ) . '/', '/' . self::NAMESPACE_V1 . '/' );
	}

	/**
	 * The hub's signed requests.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function hub( \WP_REST_Request $request ) {
		$route   = substr( (string) $request->get_route(), strlen( '/' . self::NAMESPACE_V1 . '/' ) );
		$message = isset( self::HUB_ROUTES[ $route ] ) ? self::HUB_ROUTES[ $route ] : '';
		$body    = (string) $request->get_body();
		if ( '' === $message ) {
			return self::error( 404, 'not_found', 'No such endpoint.' );
		}
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return self::error( 413, 'too_large', 'The body is too large.' );
		}
		try {
			$claims = Plugin::token_verifier()->verify_request(
				(string) $request->get_header( 'authorization' ),
				$request->get_method(),
				self::target(),
				$body,
				Token_Verifier::TYPES[ $message ]
			);
		} catch ( Invalid_Token $e ) {
			if ( in_array( $e->reason, array( 'not_connected', 'wrong_site' ), true ) ) {
				return self::error( 409, 'not_connected', "This site isn't connected to User Access Hub as that site." );
			}
			/* translators: 1: a kind of request, 2: a reason code, 3: what happened. */
			Log::add( 'refused', sprintf( __( 'Refused a %1$s request from the hub (%2$s): %3$s', 'useraccesshub' ), $message, $e->reason, $e->getMessage() ) );
			return self::error( 401, 'invalid_token', $e->reason );
		}
		$decoded = json_decode( $body, true, 32 );
		if ( ! is_array( $decoded ) ) {
			return self::error( 400, 'invalid_body', 'The body must be a JSON object.' );
		}
		$checks = Plugin::checks();
		switch ( $message ) {
			case 'verify':
				$nonce = isset( $decoded['nonce'] ) ? $decoded['nonce'] : null;
				if ( ! is_string( $nonce ) || '' === $nonce || strlen( $nonce ) > 64 ) {
					return self::error( 400, 'invalid_body', 'Send a nonce.' );
				}
				$checks->record_message( 'verification', Site::origin() );
				return new \WP_REST_Response(
					array(
						'site'  => Plugin::connection()->site_id(),
						'nonce' => $nonce,
					)
				);
			case 'roles':
				Plugin::managed_roles()->record_read();
				$checks->record_message( 'roles request' );
				return new \WP_REST_Response( array( 'roles' => Plugin::managed_roles()->report() ) );
			case 'notify':
				$changes = isset( $decoded['changes'] ) ? $decoded['changes'] : null;
				if ( ! is_array( $changes ) || array_values( $changes ) !== $changes || count( $changes ) > self::MAX_CHANGES ) {
					return self::error( 400, 'invalid_body', 'Send changes as a list of at most ' . self::MAX_CHANGES . '.' );
				}
				$applied = 0;
				foreach ( $changes as $change ) {
					if ( is_array( $change ) && Plugin::accounts()->apply_change( $change ) ) {
						++$applied;
					}
				}
				$checks->record_message( 'notification' );
				return new \WP_REST_Response(
					array(
						'received' => count( $changes ),
						'applied'  => $applied,
					)
				);
			case 'logout':
				// An emergency stop: log out everyone the hub logged in.
				$ended = Logouts::apply( isset( $decoded['before'] ) ? $decoded['before'] : null, (int) $claims['iat'] );
				if ( null === $ended ) {
					return self::error( 400, 'invalid_body', 'Send before as a Unix time that has passed.' );
				}
				$checks->record_message( 'logout' );
				return new \WP_REST_Response( array( 'ended' => $ended ) );
			default:
				$checks->record_message( 'package report' );
				return new \WP_REST_Response(
					array(
						'platform'         => 'wordpress',
						'platform_version' => (string) get_bloginfo( 'version' ),
						'packages'         => Packages::report(),
					)
				);
		}
	}

	/**
	 * The request target as the hub sent it: path and query.
	 *
	 * @return string
	 */
	private static function target() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared exactly with the signed target, never output.
		return isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	}

	/**
	 * An error answer.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $error  The error code.
	 * @param string $detail What went wrong.
	 * @return \WP_REST_Response
	 */
	private static function error( $status, $error, $detail ) {
		return new \WP_REST_Response(
			array(
				'error'  => $error,
				'detail' => $detail,
			),
			$status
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
				'iat' => $result['iat'],
			),
			Settings::session_lifetime()
		);
		update_user_meta( $user->ID, Accounts::META_LOGIN, Clock::now() );
		$labels = array();
		foreach ( Managed_Roles::available() as $role => $label ) {
			if ( in_array( $role, $user->roles, true ) ) {
				$labels[] = $label;
			}
		}
		Log::add(
			'login',
			sprintf(
				/* translators: 1: role names, 2: a date and time. */
				__( 'Logged in through User Access Hub. Roles: %1$s. Session until %2$s.', 'useraccesshub' ),
				array() === $labels ? __( 'none', 'useraccesshub' ) : implode( ', ', $labels ),
				Admin::date( Clock::now() + Settings::session_lifetime() )
			),
			$user
		);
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
