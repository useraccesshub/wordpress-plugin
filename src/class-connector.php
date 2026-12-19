<?php
/**
 * Connector
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Connect button: state and PKCE, the trip to the hub, and the
 * exchange of the connect code for the site ID.
 *
 * The only server-to-server call is this site's exchange with the hub, so
 * connecting works behind a firewall or a password. Each state is kept for
 * an hour, tied to the administrator who clicked, and used once.
 */
final class Connector {

	const LIFETIME          = HOUR_IN_SECONDS;
	const TRANSIENT         = 'useraccesshub_connect_';
	const OPTION_PENDING    = 'useraccesshub_connect_pending';
	const OPTION_CONNECTED  = 'useraccesshub_connected';
	const CALLBACK_ACTION   = 'useraccesshub_connect_callback';
	const SPOKE_VERSION_DEV = '2.0.0-dev';

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * The addresses seen registered.
	 *
	 * @var Origins
	 */
	private $origins;

	/**
	 * The managed roles.
	 *
	 * @var Managed_Roles
	 */
	private $managed_roles;

	/**
	 * Constructor.
	 *
	 * @param Connection    $connection    The connection.
	 * @param Origins       $origins       The addresses seen registered.
	 * @param Managed_Roles $managed_roles The managed roles.
	 */
	public function __construct( Connection $connection, Origins $origins, Managed_Roles $managed_roles ) {
		$this->connection    = $connection;
		$this->origins       = $origins;
		$this->managed_roles = $managed_roles;
	}

	/**
	 * The Connection tab's state at an address: not_connected, connected,
	 * or unregistered (the site ID came with a copy).
	 *
	 * @param string $origin The address.
	 * @return string
	 */
	public function status( $origin ) {
		if ( ! $this->connection->is_connected() ) {
			return 'not_connected';
		}
		return $this->origins->is_registered( $origin ) ? 'connected' : 'unregistered';
	}

	/**
	 * The callback the hub sends the browser back to: a path on this site.
	 *
	 * @return string
	 */
	public static function callback() {
		$url  = admin_url( 'admin-post.php?action=' . self::CALLBACK_ACTION );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return $path . '?action=' . self::CALLBACK_ACTION;
	}

	/**
	 * Starts connecting, or connecting this environment when the site
	 * already has a site ID.
	 *
	 * @param int $user_id The administrator who clicked.
	 * @return string Where to send the browser.
	 */
	public function start( $user_id ) {
		$state    = Base64url::encode( random_bytes( 32 ) );
		$verifier = Base64url::encode( random_bytes( 32 ) );
		$now      = Clock::now();
		$origin   = Site::origin();
		set_transient(
			self::TRANSIENT . self::key( $state ),
			array(
				'verifier' => $verifier,
				'user_id'  => (int) $user_id,
				'origin'   => $origin,
				'started'  => $now,
				'expires'  => $now + self::LIFETIME,
			),
			self::LIFETIME
		);
		$query = array(
			'origin'                => $origin,
			'callback'              => self::callback(),
			'state'                 => $state,
			'code_challenge'        => Base64url::encode( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
			'name'                  => self::site_name(),
		);
		// Connect this environment: the hub adds this address to the site.
		$site_id = $this->connection->site_id();
		if ( null !== $site_id ) {
			$query['site'] = $site_id;
		}
		$url = $this->connection->www_url() . '/connect?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		$this->discard_pending();
		update_option(
			self::OPTION_PENDING,
			array(
				'state'    => $state,
				'url'      => $url,
				'origin'   => $origin,
				'started'  => $now,
				'expires'  => $now + self::LIFETIME,
				'declined' => false,
			),
			false
		);
		return $url;
	}

	/**
	 * The request waiting for approval at an address, if any.
	 *
	 * @param string $origin The address.
	 * @return array{state: string, url: string, origin: string, started: int, expires: int, declined: bool}|null
	 */
	public function pending( $origin ) {
		$pending = get_option( self::OPTION_PENDING );
		if ( ! is_array( $pending ) || ! isset( $pending['state'], $pending['url'], $pending['origin'], $pending['started'], $pending['expires'] )
			|| $pending['origin'] !== $origin
			|| (int) $pending['expires'] <= Clock::now() ) {
			return null;
		}
		return array(
			'state'    => (string) $pending['state'],
			'url'      => (string) $pending['url'],
			'origin'   => (string) $pending['origin'],
			'started'  => (int) $pending['started'],
			'expires'  => (int) $pending['expires'],
			'declined' => ! empty( $pending['declined'] ),
		);
	}

	/**
	 * Throws away the request waiting for approval.
	 *
	 * @return void
	 */
	public function discard_pending() {
		$pending = get_option( self::OPTION_PENDING );
		if ( is_array( $pending ) && isset( $pending['state'] ) && is_string( $pending['state'] ) ) {
			delete_transient( self::TRANSIENT . self::key( $pending['state'] ) );
		}
		delete_option( self::OPTION_PENDING );
	}

	/**
	 * Finishes connecting, from the hub's redirect back.
	 *
	 * @param int                  $user_id The administrator the browser belongs to.
	 * @param array<string, mixed> $query   The callback's query: state, and code or error.
	 * @return array{site: string, hub_url: string, environment: bool} Environment is true when this added an address to a site already connected.
	 * @throws Connect_Failed When it didn't work.
	 */
	public function finish( $user_id, array $query ) {
		$state   = isset( $query['state'] ) && is_string( $query['state'] ) ? $query['state'] : '';
		$started = '' !== $state && strlen( $state ) <= 255 ? get_transient( self::TRANSIENT . self::key( $state ) ) : false;
		if ( ! is_array( $started ) || ! isset( $started['user_id'], $started['verifier'], $started['origin'], $started['expires'] )
			|| (int) $started['user_id'] !== (int) $user_id
			|| (int) $started['expires'] <= Clock::now() ) {
			throw new Connect_Failed( 'expired', __( 'This connection request has expired or was started by someone else. Connect again.', 'useraccesshub' ) );
		}
		// Each state is used once, whatever happens next.
		delete_transient( self::TRANSIENT . self::key( $state ) );

		if ( isset( $query['error'] ) && 'access_denied' === $query['error'] ) {
			$pending = get_option( self::OPTION_PENDING );
			if ( is_array( $pending ) && isset( $pending['state'] ) && $pending['state'] === $state ) {
				$pending['declined'] = true;
				update_option( self::OPTION_PENDING, $pending, false );
			}
			throw new Connect_Failed( 'declined', __( 'The connection was declined in User Access Hub.', 'useraccesshub' ) );
		}
		$code = isset( $query['code'] ) && is_string( $query['code'] ) ? $query['code'] : '';
		if ( '' === $code || strlen( $code ) > 128 ) {
			throw new Connect_Failed( 'invalid', __( "User Access Hub didn't send a connect code. Connect again.", 'useraccesshub' ) );
		}

		$result      = $this->exchange( $code, (string) $started['verifier'] );
		$environment = $this->connection->site_id() === $result['site'];
		$this->connection->save( $result['site'], $result['issuer'], $result['keys_url'] );
		$this->origins->add( (string) $started['origin'] );
		// The exchange sent the managed roles: the hub has read them.
		$this->managed_roles->record_read();
		delete_option( self::OPTION_PENDING );
		update_option(
			self::OPTION_CONNECTED,
			array(
				'environment' => $result['environment'],
				'group'       => $result['group'],
				'hub_url'     => $result['hub_url'],
				'connected'   => Clock::now(),
			),
			false
		);
		Log::add(
			'settings',
			/* translators: 1: this site's address, 2: its site ID. */
			sprintf( __( 'Connected %1$s to User Access Hub as %2$s.', 'useraccesshub' ), $started['origin'], $result['site'] ),
			(int) $user_id
		);
		return array(
			'site'        => $result['site'],
			'hub_url'     => $result['hub_url'],
			'environment' => $environment,
		);
	}

	/**
	 * What connecting recorded: the hub's address for the site, and when.
	 *
	 * @return array{hub_url: string|null, connected: int|null}
	 */
	public function connected() {
		$connected = get_option( self::OPTION_CONNECTED );
		$connected = is_array( $connected ) ? $connected : array();
		return array(
			'hub_url'   => isset( $connected['hub_url'] ) && is_string( $connected['hub_url'] ) ? $connected['hub_url'] : null,
			'connected' => isset( $connected['connected'] ) && is_numeric( $connected['connected'] ) ? (int) $connected['connected'] : null,
		);
	}

	/**
	 * Forgets the connection's state: the request waiting, and what
	 * connecting recorded.
	 *
	 * @return void
	 */
	public function forget() {
		$this->discard_pending();
		delete_option( self::OPTION_CONNECTED );
	}

	/**
	 * The plugin's version, as the hub records it.
	 *
	 * @return string
	 */
	public static function plugin_version() {
		return preg_match( '/^[0-9A-Za-z][0-9A-Za-z.+_-]{0,31}$/', USERACCESSHUB_VERSION ) ? USERACCESSHUB_VERSION : self::SPOKE_VERSION_DEV;
	}

	/**
	 * The site's name, from Settings › General, as the hub prefills it.
	 *
	 * @return string
	 */
	public static function site_name() {
		$name = wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES );
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 200 ) : substr( $name, 0, 200 );
	}

	/**
	 * Exchanges the connect code and PKCE verifier with the hub.
	 *
	 * @param string $code     The connect code.
	 * @param string $verifier The PKCE verifier.
	 * @return array{site: string, environment: string, group: string, issuer: string, keys_url: string, hub_url: string}
	 * @throws Connect_Failed When the hub can't be reached or refuses.
	 */
	private function exchange( $code, $verifier ) {
		$url      = $this->connection->hub_url() . '/v1/connect/exchange';
		$response = wp_remote_post(
			$url,
			array(
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => (string) wp_json_encode(
					array(
						'code'             => $code,
						'code_verifier'    => $verifier,
						'platform'         => 'wordpress',
						'platform_version' => (string) get_bloginfo( 'version' ),
						'spoke_version'    => self::plugin_version(),
						'roles'            => $this->managed_roles->report(),
					)
				),
				'timeout'     => 15,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			Log::add(
				'settings',
				/* translators: 1: the hub's address, 2: the error. */
				sprintf( __( 'The connect exchange with %1$s failed: %2$s', 'useraccesshub' ), $url, $response->get_error_message() )
			);
			throw new Connect_Failed(
				'unreachable',
				/* translators: %s: the hub's address. */
				sprintf( __( "This site couldn't reach User Access Hub to finish connecting. Check that it can make HTTPS requests to %s, then connect again.", 'useraccesshub' ), $this->connection->hub_url() )
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status ) {
			$detail = is_array( $body ) && isset( $body['detail'] ) && is_string( $body['detail'] )
				? $body['detail']
				/* translators: %d: an HTTP status code. */
				: sprintf( __( 'User Access Hub answered %d.', 'useraccesshub' ), $status );
			/* translators: %s: why. */
			Log::add( 'settings', sprintf( __( 'The connect exchange was refused: %s', 'useraccesshub' ), $detail ) );
			throw new Connect_Failed( 'refused', $detail );
		}
		$fields = array( 'site', 'environment', 'group', 'issuer', 'keys_url', 'hub_url' );
		$valid  = is_array( $body );
		foreach ( $fields as $field ) {
			$valid = $valid && isset( $body[ $field ] ) && is_string( $body[ $field ] );
		}
		$valid = $valid
			&& preg_match( Connection::SITE_ID_PATTERN, $body['site'] )
			&& 0 === strpos( $body['issuer'], 'http' )
			&& 0 === strpos( $body['keys_url'], 'http' );
		if ( ! $valid ) {
			throw new Connect_Failed( 'refused', __( "User Access Hub's answer wasn't in the expected format.", 'useraccesshub' ) );
		}
		return array(
			'site'        => $body['site'],
			'environment' => $body['environment'],
			'group'       => $body['group'],
			'issuer'      => $body['issuer'],
			'keys_url'    => $body['keys_url'],
			'hub_url'     => $body['hub_url'],
		);
	}

	/**
	 * The transient key for a state: a hash, so it fits and stays opaque.
	 *
	 * @param string $state The state.
	 * @return string
	 */
	private static function key( $state ) {
		return substr( hash( 'sha256', $state ), 0, 40 );
	}
}
