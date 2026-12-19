<?php
/**
 * Key_Set
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The hub's public keys, fetched from its published key set.
 *
 * Kept for 5 minutes, then fetched again with the stored ETag, so an
 * unchanged set costs a 304. A kid the site doesn't know triggers a fetch,
 * at most once a minute, so nobody can use the site to flood the hub. When
 * a fetch fails the site keeps its last good keys, so a keys outage doesn't
 * stop logins.
 *
 * Stored in an option rather than a transient: a transient can vanish from
 * an object cache, and the last good keys and the clock check would go with
 * it.
 */
final class Key_Set {

	const MAX_AGE          = 300;
	const REFETCH_INTERVAL = 60;
	const MAX_BYTES        = 65536;
	const OPTION           = 'useraccesshub_keyset';
	const OPTION_RETRY     = 'useraccesshub_keyset_retry';

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * Constructor.
	 *
	 * @param Connection $connection The connection.
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * A key by its kid, fetching the set when needed.
	 *
	 * @param string $kid The key ID.
	 * @return array{kty: string, kid: string, alg: string, n: string, e: string}|null
	 */
	public function key( $kid ) {
		$set = $this->current();
		if ( isset( $set['keys'][ $kid ] ) ) {
			return $set['keys'][ $kid ];
		}
		// Just fetched: asking again won't find it.
		if ( Clock::now() === $set['fetched'] || ! $this->may_retry() ) {
			return null;
		}
		$set = $this->fetch( $set );
		return isset( $set['keys'][ $kid ] ) ? $set['keys'][ $kid ] : null;
	}

	/**
	 * What the last fetch found, without the keys, or null when the keys
	 * were never fetched from the current address.
	 *
	 * @return array{url: string, fetched: int, date: int|null, etag: string, error: string|null, count: int}|null
	 */
	public function last_fetch() {
		$set = $this->stored();
		if ( null === $set ) {
			return null;
		}
		$set['count'] = count( $set['keys'] );
		unset( $set['keys'] );
		return $set;
	}

	/**
	 * Fetches the set now, as the checks do.
	 *
	 * @return bool Whether it worked.
	 */
	public function refresh() {
		$set = $this->fetch( $this->stored() );
		return null === $set['error'];
	}

	/**
	 * Forgets the keys.
	 *
	 * @return void
	 */
	public function clear() {
		delete_option( self::OPTION );
		delete_option( self::OPTION_RETRY );
	}

	/**
	 * The set to use now: the stored one while it's fresh, or while a failed
	 * fetch may not be retried yet; otherwise a new fetch.
	 *
	 * @return array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>}
	 */
	private function current() {
		$set = $this->stored();
		$now = Clock::now();
		if ( null !== $set && null === $set['error'] && $now - $set['fetched'] < self::MAX_AGE ) {
			return $set;
		}
		if ( null !== $set && null !== $set['error'] && ! $this->may_retry() ) {
			return $set;
		}
		return $this->fetch( $set );
	}

	/**
	 * The stored set, if it came from the current keys address.
	 *
	 * @return array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>}|null
	 */
	private function stored() {
		$set = get_option( self::OPTION );
		if ( ! is_array( $set ) || ! isset( $set['url'], $set['fetched'], $set['keys'] ) || $set['url'] !== $this->connection->keys_url() ) {
			return null;
		}
		return array(
			'url'     => (string) $set['url'],
			'fetched' => (int) $set['fetched'],
			'date'    => isset( $set['date'] ) ? (int) $set['date'] : null,
			'etag'    => isset( $set['etag'] ) ? (string) $set['etag'] : '',
			'error'   => isset( $set['error'] ) ? (string) $set['error'] : null,
			'keys'    => is_array( $set['keys'] ) ? $set['keys'] : array(),
		);
	}

	/**
	 * Whether a fetch may be tried now, at most once a minute. Asking
	 * counts as trying.
	 *
	 * @return bool
	 */
	private function may_retry() {
		$now  = Clock::now();
		$last = get_option( self::OPTION_RETRY );
		if ( is_numeric( $last ) && $now - (int) $last < self::REFETCH_INTERVAL ) {
			return false;
		}
		update_option( self::OPTION_RETRY, $now, false );
		return true;
	}

	/**
	 * Fetches the set, conditionally when keys are held.
	 *
	 * @param array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>}|null $held The stored set.
	 * @return array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>}
	 */
	private function fetch( $held ) {
		$url     = $this->connection->keys_url();
		$now     = Clock::now();
		$set     = null !== $held ? $held : array(
			'url'     => $url,
			'fetched' => 0,
			'date'    => null,
			'etag'    => '',
			'error'   => null,
			'keys'    => array(),
		);
		$headers = array( 'Accept' => 'application/json' );
		if ( null !== $held && '' !== $held['etag'] && array() !== $held['keys'] ) {
			$headers['If-None-Match'] = $held['etag'];
		}
		try {
			$set = $this->request( $url, $headers, $set );
		} catch ( \UnexpectedValueException $e ) {
			Log::add(
				'keys',
				sprintf( "Couldn't fetch the hub's keys from %s: %s", $url, $e->getMessage() )
			);
			update_option( self::OPTION_RETRY, $now, false );
			$set['error'] = $e->getMessage();
		}
		update_option( self::OPTION, $set, false );
		return $set;
	}

	/**
	 * Asks for the key set.
	 *
	 * @param string                                                                                                                                                                      $url     The keys address.
	 * @param array<string, string>                                                                                                                                                       $headers The request headers.
	 * @param array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>} $set The set held so far.
	 * @return array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>}
	 * @throws \UnexpectedValueException When the hub can't be reached or its answer isn't usable.
	 */
	private function request( $url, array $headers, array $set ) {
		$now = Clock::now();
		if ( ! $this->allowed_url( $url ) ) {
			throw new \UnexpectedValueException( 'The keys URL must use HTTPS.' );
		}
		$response = wp_remote_get(
			$url,
			array(
				'headers'             => $headers,
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES + 1,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new \UnexpectedValueException( $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$date   = strtotime( (string) wp_remote_retrieve_header( $response, 'date' ) );
		$date   = false === $date ? null : $date;
		if ( 304 === $status && isset( $headers['If-None-Match'] ) ) {
			$set = array_merge(
				$set,
				array(
					'fetched' => $now,
					'date'    => $date,
					'error'   => null,
				)
			);
		} elseif ( 200 === $status ) {
			$body = wp_remote_retrieve_body( $response );
			if ( strlen( $body ) > self::MAX_BYTES ) {
				throw new \UnexpectedValueException( 'The key set is too large.' );
			}
			$set = array(
				'url'     => $url,
				'fetched' => $now,
				'date'    => $date,
				'etag'    => (string) wp_remote_retrieve_header( $response, 'etag' ),
				'error'   => null,
				'keys'    => self::parse( $body ),
			);
		} else {
			throw new \UnexpectedValueException( "The hub answered $status." );
		}
		return $set;
	}

	/**
	 * The usable keys in a key set: RSA, for signing with RS256.
	 *
	 * @param string $json The key set.
	 * @return array<string, array{kty: string, kid: string, alg: string, n: string, e: string}> Keyed by kid.
	 * @throws \UnexpectedValueException When it isn't a key set.
	 */
	public static function parse( $json ) {
		$data = json_decode( $json, true, 8 );
		if ( ! is_array( $data ) || ! isset( $data['keys'] ) || ! is_array( $data['keys'] ) ) {
			throw new \UnexpectedValueException( "The response isn't a key set." );
		}
		$keys = array();
		foreach ( $data['keys'] as $key ) {
			if ( ! is_array( $key ) || ! isset( $key['kty'] ) || 'RSA' !== $key['kty'] ) {
				continue;
			}
			if ( ( isset( $key['use'] ) && 'sig' !== $key['use'] ) || ( isset( $key['alg'] ) && 'RS256' !== $key['alg'] ) ) {
				continue;
			}
			if ( ! isset( $key['kid'], $key['n'], $key['e'] ) || ! is_string( $key['kid'] ) || ! is_string( $key['n'] ) || ! is_string( $key['e'] ) || '' === $key['kid'] ) {
				continue;
			}
			$keys[ $key['kid'] ] = array(
				'kty' => 'RSA',
				'kid' => $key['kid'],
				'alg' => 'RS256',
				'n'   => $key['n'],
				'e'   => $key['e'],
			);
		}
		return $keys;
	}

	/**
	 * Whether the keys may come from a URL: HTTPS, or HTTP for a
	 * non-production hub.
	 *
	 * @param string $url The URL.
	 * @return bool
	 */
	private function allowed_url( $url ) {
		return 0 === strpos( $url, 'https://' ) || ( ! $this->connection->is_production_hub() && 0 === strpos( $url, 'http://' ) );
	}
}
