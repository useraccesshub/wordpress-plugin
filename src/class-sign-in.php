<?php
/**
 * Sign_In
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logging in through the hub. Every login starts here: the hub never sends
 * a token the site didn't ask for.
 *
 * Start: a random state and nonce, kept 10 minutes with this address and
 * the return path, and a useraccesshub_state cookie (SameSite=None,
 * Secure, HttpOnly) binding the flow to this browser. Then the browser
 * goes to the hub's website.
 *
 * Finish: the hub posts the token and state back. The state must match the
 * cookie and is used once; the token must carry the nonce and pass every
 * check. The token's waiting changes are applied first, then the person's
 * own state.
 */
final class Sign_In {

	const COOKIE      = 'useraccesshub_state';
	const LIFETIME    = 10 * MINUTE_IN_SECONDS;
	const TRANSIENT   = 'useraccesshub_sso_';
	const MAX_CHANGES = 200;

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * The Connect button's flow, for the site's status.
	 *
	 * @var Connector
	 */
	private $connector;

	/**
	 * Checks the hub's tokens.
	 *
	 * @var Token_Verifier
	 */
	private $verifier;

	/**
	 * The linked accounts.
	 *
	 * @var Accounts
	 */
	private $accounts;

	/**
	 * Constructor.
	 *
	 * @param Connection     $connection The connection.
	 * @param Connector      $connector  The Connect button's flow.
	 * @param Token_Verifier $verifier   Checks the hub's tokens.
	 * @param Accounts       $accounts   The linked accounts.
	 */
	public function __construct( Connection $connection, Connector $connector, Token_Verifier $verifier, Accounts $accounts ) {
		$this->connection = $connection;
		$this->connector  = $connector;
		$this->verifier   = $verifier;
		$this->accounts   = $accounts;
	}

	/**
	 * Where "Log in with User Access Hub" goes.
	 *
	 * @param string|null $return_to A path to come back to.
	 * @return string
	 */
	public static function start_url( $return_to = null ) {
		$url = add_query_arg( 'rest_route', '/useraccesshub/v1/login', home_url( '/' ) );
		return null === $return_to ? $url : add_query_arg( 'return_to', rawurlencode( $return_to ), $url );
	}

	/**
	 * Whether the button should show: the site and this address are
	 * connected.
	 *
	 * @return bool
	 */
	public function available() {
		return 'connected' === $this->connector->status( Site::origin() ) && '' === Site::subfolder();
	}

	/**
	 * Starts a login.
	 *
	 * @param mixed $return_to The path asked to come back to.
	 * @return array{url: string, state: string} Where to send the browser, and the cookie's value.
	 * @throws Sign_In_Refused When this site or address isn't connected.
	 */
	public function start( $return_to ) {
		$origin = Site::origin();
		$this->assert_available( $origin );
		$state  = Base64url::encode( random_bytes( 32 ) );
		$nonce  = Base64url::encode( random_bytes( 32 ) );
		$return = self::return_to( $return_to );
		set_transient(
			self::TRANSIENT . self::key( $state ),
			array(
				'nonce'     => $nonce,
				'origin'    => $origin,
				'return_to' => $return,
				'expires'   => Clock::now() + self::LIFETIME,
			),
			self::LIFETIME
		);
		$query = array(
			'site'      => (string) $this->connection->site_id(),
			'origin'    => $origin,
			'state'     => $state,
			'nonce'     => $nonce,
			'return_to' => $return,
		);
		return array(
			'url'   => $this->connection->www_url() . '/sso?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ),
			'state' => $state,
		);
	}

	/**
	 * Finishes a login from the hub's form post.
	 *
	 * @param mixed $state  The posted state.
	 * @param mixed $cookie The state cookie.
	 * @param mixed $token  The posted token.
	 * @return array{user: \WP_User, return_to: string, sub: string, iat: int}
	 * @throws Sign_In_Refused When the login is refused.
	 */
	public function finish( $state, $cookie, $token ) {
		$origin = Site::origin();
		$this->assert_available( $origin );
		if ( ! is_string( $state ) || '' === $state || strlen( $state ) > 128 || ! is_string( $cookie ) || ! hash_equals( $cookie, $state ) ) {
			throw new Sign_In_Refused( 'expired', "The state cookie is missing or doesn't match." );
		}
		$key     = self::TRANSIENT . self::key( $state );
		$started = get_transient( $key );
		// Each state is used once, whatever happens next.
		delete_transient( $key );
		if ( ! is_array( $started ) || ! isset( $started['nonce'], $started['origin'], $started['return_to'], $started['expires'] )
			|| $started['origin'] !== $origin
			|| (int) $started['expires'] <= Clock::now() ) {
			throw new Sign_In_Refused( 'expired', 'The state expired, was used, or was started at another address.' );
		}
		try {
			$claims = $this->verifier->verify(
				is_string( $token ) ? $token : '',
				Token_Verifier::TYPES['sso'],
				$origin,
				array( 'nonce' => (string) $started['nonce'] )
			);
		} catch ( Invalid_Token $e ) {
			throw new Sign_In_Refused( 'expired' === $e->reason ? 'expired' : 'invalid', 'The token failed a check (' . $e->reason . '): ' . $e->getMessage() );
		}
		// An emergency stop this site wasn't told about: end the old sessions
		// before the new one starts. A token from before a stop is refused.
		if ( isset( $claims['logout_before'] ) ) {
			Logouts::apply( $claims['logout_before'], $claims['iat'] );
		}
		if ( Logouts::covers( $claims['iat'] ) ) {
			throw new Sign_In_Refused( 'logged_out', 'The token is from before everyone was logged out.' );
		}
		// Changes waiting for this environment, the person's own included,
		// then the person's current state from the token.
		$changes = isset( $claims['changes'] ) && is_array( $claims['changes'] ) ? array_slice( $claims['changes'], 0, self::MAX_CHANGES ) : array();
		foreach ( $changes as $change ) {
			if ( is_array( $change ) ) {
				$this->accounts->apply_change( $change );
			}
		}
		$user = $this->accounts->sign_in( $claims );
		return array(
			'user'      => $user,
			'return_to' => (string) $started['return_to'],
			'sub'       => (string) $claims['sub'],
			'iat'       => (int) $claims['iat'],
		);
	}

	/**
	 * A path to come back to: the one asked for, if it's a path on this
	 * site, or the Login tab's.
	 *
	 * @param mixed $path The path asked for.
	 * @return string
	 */
	public static function return_to( $path ) {
		return Settings::is_local_path( $path ) ? (string) $path : Settings::redirect();
	}

	/**
	 * Refuses a login where the site or this address isn't connected.
	 *
	 * @param string $origin This address.
	 * @return void
	 * @throws Sign_In_Refused When it isn't.
	 */
	private function assert_available( $origin ) {
		$status = $this->connector->status( $origin );
		if ( 'not_connected' === $status ) {
			throw new Sign_In_Refused( 'not_connected', "This site isn't connected." );
		}
		if ( 'unregistered' === $status ) {
			throw new Sign_In_Refused( 'unregistered', "This address ($origin) isn't connected." );
		}
	}

	/**
	 * The transient key for a state.
	 *
	 * @param string $state The state.
	 * @return string
	 */
	private static function key( $state ) {
		return substr( hash( 'sha256', $state ), 0, 40 );
	}
}
