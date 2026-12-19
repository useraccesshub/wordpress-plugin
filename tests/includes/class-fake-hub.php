<?php
/**
 * A stand-in for User Access Hub.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Base64url;
use UserAccessHub\Clock;
use UserAccessHub\Connection;

/**
 * Signs what the hub signs, with a key made for each test, and answers the
 * plugin's requests to https://api.hub.test without the network. A token
 * from another Fake_Hub stands in for a forgery.
 */
class Fake_Hub {

	const HUB  = 'https://api.hub.test';
	const WWW  = 'https://hub.test';
	const SITE = 'uahs_01jfakehubsite000000000000';

	/**
	 * The private key.
	 *
	 * @var resource|\OpenSSLAsymmetricKey
	 */
	private $key;

	/**
	 * The key's ID.
	 *
	 * @var string
	 */
	public $kid;

	/**
	 * Every request the plugin made, in order: method, URL and arguments.
	 *
	 * @var array<int, array{method: string, url: string, args: array<string, mixed>}>
	 */
	public $requests = array();

	/**
	 * Answers to give, keyed by "METHOD path", each a callable taking the
	 * request's arguments and returning an array, or a WP_Error.
	 *
	 * @var array<string, callable>
	 */
	public $routes = array();

	/**
	 * The key set's ETag.
	 *
	 * @var string
	 */
	public $etag = '"keys-1"';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->key = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		$this->kid = 'kid-' . bin2hex( random_bytes( 4 ) );

		$this->routes['GET /v1/hub/keys'] = function ( array $args ) {
			$headers = isset( $args['headers'] ) ? (array) $args['headers'] : array();
			if ( isset( $headers['If-None-Match'] ) && $headers['If-None-Match'] === $this->etag ) {
				return self::response( 304, '', array( 'etag' => $this->etag ) );
			}
			return self::response( 200, (string) wp_json_encode( $this->key_set() ), array( 'etag' => $this->etag ) );
		};
	}

	/**
	 * A connection to this hub, as wp-config.php constants would give.
	 *
	 * @return Connection
	 */
	public static function connection() {
		return new Connection( array( 'hub' => self::HUB ) );
	}

	/**
	 * Connects the site to this hub.
	 *
	 * @return void
	 */
	public static function connect() {
		update_option( Connection::OPTION_SITE_ID, self::SITE );
		update_option( Connection::OPTION_ISSUER, self::HUB );
		update_option( Connection::OPTION_KEYS_URL, self::HUB . '/v1/hub/keys' );
	}

	/**
	 * Starts answering the plugin's requests to the hub.
	 *
	 * @return $this
	 */
	public function listen() {
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
		return $this;
	}

	/**
	 * Answers a request to the hub; others go nowhere.
	 *
	 * @param false|array<string, mixed>|\WP_Error $preempt What another filter answered.
	 * @param array<string, mixed>                 $args    The request's arguments.
	 * @param string                               $url     The URL.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function answer( $preempt, $args, $url ) {
		$method           = isset( $args['method'] ) ? (string) $args['method'] : 'GET';
		$this->requests[] = array(
			'method' => $method,
			'url'    => $url,
			'args'   => $args,
		);
		if ( 0 !== strpos( $url, self::HUB . '/' ) ) {
			return new \WP_Error( 'http_request_failed', "Tests don't reach $url." );
		}
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$route = $method . ' ' . $path;
		if ( ! isset( $this->routes[ $route ] ) ) {
			return self::response( 404, '{"error":"not_found"}' );
		}
		return call_user_func( $this->routes[ $route ], $args );
	}

	/**
	 * The requests made to a path.
	 *
	 * @param string $path The path, such as /v1/hub/keys.
	 * @return array<int, array{method: string, url: string, args: array<string, mixed>}>
	 */
	public function requests_to( $path ) {
		return array_values(
			array_filter(
				$this->requests,
				static function ( $request ) use ( $path ) {
					return wp_parse_url( $request['url'], PHP_URL_PATH ) === $path;
				}
			)
		);
	}

	/**
	 * The published key set.
	 *
	 * @return array{keys: array<int, array<string, string>>}
	 */
	public function key_set() {
		$details = openssl_pkey_get_details( $this->key );
		return array(
			'keys' => array(
				array(
					'kty' => 'RSA',
					'kid' => $this->kid,
					'use' => 'sig',
					'alg' => 'RS256',
					'n'   => Base64url::encode( $details['rsa']['n'] ),
					'e'   => Base64url::encode( $details['rsa']['e'] ),
				),
			),
		);
	}

	/**
	 * Signs claims as a JWT.
	 *
	 * @param array<string, mixed> $claims The claims.
	 * @param string               $typ    The typ header.
	 * @param array<string, mixed> $header Other header values, which win.
	 * @return string
	 */
	public function sign( array $claims, $typ, array $header = array() ) {
		$header = array_merge(
			array(
				'alg' => 'RS256',
				'typ' => $typ,
				'kid' => $this->kid,
			),
			$header
		);
		$input  = Base64url::encode( (string) wp_json_encode( $header ) ) . '.' . Base64url::encode( (string) wp_json_encode( $claims ) );
		openssl_sign( $input, $signature, $this->key, OPENSSL_ALGO_SHA256 );
		return $input . '.' . Base64url::encode( $signature );
	}

	/**
	 * The claims every hub token has, for this site at an address.
	 *
	 * @param string               $audience The address.
	 * @param array<string, mixed> $claims   Other claims, which win.
	 * @return array<string, mixed>
	 */
	public static function claims( $audience, array $claims = array() ) {
		$now = Clock::now();
		return array_merge(
			array(
				'iss'  => self::HUB,
				'aud'  => $audience,
				'site' => self::SITE,
				'iat'  => $now,
				'exp'  => $now + 60,
				'jti'  => bin2hex( random_bytes( 12 ) ),
			),
			$claims
		);
	}

	/**
	 * An HTTP answer as WordPress's HTTP API gives it.
	 *
	 * @param int                   $status  The status.
	 * @param string                $body    The body.
	 * @param array<string, string> $headers The headers.
	 * @return array<string, mixed>
	 */
	public static function response( $status, $body, array $headers = array() ) {
		$headers['date'] = gmdate( 'D, d M Y H:i:s', Clock::now() ) . ' GMT';
		return array(
			'headers'  => array_change_key_case( $headers ),
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
