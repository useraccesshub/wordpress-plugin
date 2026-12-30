<?php
/**
 * Token_Verifier
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks messages from the hub: JWTs signed with RS256 by the hub's key.
 *
 * The cheap checks come first, so a forged or misdirected message is
 * refused without fetching anything: the shape, the type, the site, the
 * issuer, the audience and the times. Each message type is accepted by one
 * endpoint only. A token's jti is kept until it expires, so each token works
 * once.
 */
final class Token_Verifier {

	/**
	 * Seconds of clock difference allowed.
	 *
	 * @var int
	 */
	const LEEWAY = 30;

	/**
	 * The longest a token may live, from iat to exp.
	 *
	 * @var int
	 */
	const MAX_LIFETIME = 300;

	const TYPES = array(
		'sso'      => 'uah-sso+jwt',
		'notify'   => 'uah-notify+jwt',
		'verify'   => 'uah-verify+jwt',
		'roles'    => 'uah-roles+jwt',
		'packages' => 'uah-packages+jwt',
		'logout'   => 'uah-logout+jwt',
	);

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * The hub's keys.
	 *
	 * @var Key_Set
	 */
	private $key_set;

	/**
	 * The addresses seen registered.
	 *
	 * @var Origins
	 */
	private $origins;

	/**
	 * Constructor.
	 *
	 * @param Connection $connection The connection.
	 * @param Key_Set    $key_set    The hub's keys.
	 * @param Origins    $origins    The addresses seen registered.
	 */
	public function __construct( Connection $connection, Key_Set $key_set, Origins $origins ) {
		$this->connection = $connection;
		$this->key_set    = $key_set;
		$this->origins    = $origins;
	}

	/**
	 * Verifies a token and returns its claims.
	 *
	 * @param string                $jwt      The token.
	 * @param string                $type     The typ it must have.
	 * @param string                $audience The origin it must be for.
	 * @param array<string, string> $expect   Other string claims it must have, such as the nonce.
	 * @return array<string, mixed>
	 * @throws Invalid_Token When a check fails.
	 */
	public function verify( $jwt, $type, $audience, array $expect = array() ) {
		list( $header, $claims, $input, $signature ) = self::decode( $jwt );
		// Exactly RS256: never none, never HMAC with the public key.
		if ( ! isset( $header['alg'] ) || 'RS256' !== $header['alg'] ) {
			throw new Invalid_Token( 'wrong_algorithm', 'Only RS256 is accepted.' );
		}
		if ( ! isset( $header['typ'] ) || $header['typ'] !== $type ) {
			throw new Invalid_Token( 'wrong_type', "Expected a $type token." );
		}
		if ( ! isset( $header['kid'] ) || ! is_string( $header['kid'] ) || '' === $header['kid'] ) {
			throw new Invalid_Token( 'malformed', 'The token has no kid.' );
		}
		$site_id = $this->connection->site_id();
		if ( null === $site_id ) {
			throw new Invalid_Token( 'not_connected', "This site isn't connected." );
		}
		if ( self::claim( $claims, 'site' ) !== $site_id ) {
			throw new Invalid_Token( 'wrong_site', 'The token is for another site.' );
		}
		if ( self::claim( $claims, 'iss' ) !== $this->connection->issuer() ) {
			throw new Invalid_Token( 'wrong_issuer', 'The token is from another issuer.' );
		}
		if ( self::claim( $claims, 'aud' ) !== $audience ) {
			throw new Invalid_Token( 'wrong_audience', "The token is for another address than $audience." );
		}
		$now     = Clock::now();
		$issued  = self::claim( $claims, 'iat' );
		$expires = self::claim( $claims, 'exp' );
		if ( ! is_int( $issued ) || ! is_int( $expires ) || $expires <= $issued ) {
			throw new Invalid_Token( 'malformed', "The token's iat or exp is missing or wrong." );
		}
		if ( $expires + self::LEEWAY < $now ) {
			throw new Invalid_Token( 'expired', 'The token has expired.' );
		}
		if ( $issued - self::LEEWAY > $now || $expires - $issued > self::MAX_LIFETIME ) {
			throw new Invalid_Token( 'not_yet_valid', 'The token was issued in the future or lives too long.' );
		}
		$jti = self::claim( $claims, 'jti' );
		if ( ! is_string( $jti ) || '' === $jti || strlen( $jti ) > 128 ) {
			throw new Invalid_Token( 'malformed', 'The token has no jti.' );
		}
		foreach ( $expect as $name => $value ) {
			$actual = self::claim( $claims, $name );
			if ( ! is_string( $actual ) || ! hash_equals( $value, $actual ) ) {
				throw new Invalid_Token( 'claim_mismatch', "The token's $name doesn't match." );
			}
		}
		$key = $this->key_set->key( $header['kid'] );
		if ( null === $key ) {
			throw new Invalid_Token( 'unknown_key', 'The hub has no key ' . $header['kid'] . '.' );
		}
		if ( 1 !== openssl_verify( $input, $signature, Rsa::pem_from_jwk( $key['n'], $key['e'] ), OPENSSL_ALGO_SHA256 ) ) {
			throw new Invalid_Token( 'bad_signature', "The signature doesn't match the hub's key." );
		}
		if ( ! self::use_jti( $jti, $expires + self::LEEWAY ) ) {
			throw new Invalid_Token( 'replayed', 'The token was already used.' );
		}
		$this->origins->add( $audience );
		return $claims;
	}

	/**
	 * Verifies a signed hub → site request: the bearer token, and that it
	 * was made for this method, request target and body.
	 *
	 * @param string $authorization The Authorization header.
	 * @param string $method        The request's method.
	 * @param string $target        The request target: path and query, as received.
	 * @param string $body          The request body.
	 * @param string $type          The typ the token must have.
	 * @return array<string, mixed> The claims.
	 * @throws Invalid_Token When a check fails.
	 */
	public function verify_request( $authorization, $method, $target, $body, $type ) {
		if ( ! preg_match( '/^Bearer\s+(\S+)$/', $authorization, $matches ) ) {
			throw new Invalid_Token( 'malformed', 'No bearer token.' );
		}
		$claims    = $this->verify( $matches[1], $type, Site::origin() );
		$body_hash = Base64url::encode( hash( 'sha256', $body, true ) );
		$bh        = self::claim( $claims, 'bh' );
		if ( self::claim( $claims, 'htm' ) !== $method
			|| self::claim( $claims, 'htu' ) !== $target
			|| ! is_string( $bh )
			|| ! hash_equals( $body_hash, $bh ) ) {
			throw new Invalid_Token( 'wrong_request', 'The token is for a different request.' );
		}
		return $claims;
	}

	/**
	 * Splits a JWT, without checking anything but its shape.
	 *
	 * @param string $jwt The token.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string, 3: string} The header, the claims, the signed input and the signature.
	 * @throws Invalid_Token When it isn't a JWT.
	 */
	public static function decode( $jwt ) {
		if ( strlen( $jwt ) > 16384 ) {
			throw new Invalid_Token( 'malformed', 'The token is too long.' );
		}
		$parts = explode( '.', $jwt );
		if ( 3 !== count( $parts ) ) {
			throw new Invalid_Token( 'malformed', 'A JWT has three parts.' );
		}
		try {
			$header    = json_decode( Base64url::decode( $parts[0] ), true, 8 );
			$claims    = json_decode( Base64url::decode( $parts[1] ), true, 16 );
			$signature = Base64url::decode( $parts[2] );
		} catch ( \InvalidArgumentException $e ) {
			throw new Invalid_Token( 'malformed', "The token isn't valid base64url." );
		}
		if ( ! is_array( $header ) || ! is_array( $claims ) || '' === $signature ) {
			throw new Invalid_Token( 'malformed', "The token isn't a JWT." );
		}
		return array( $header, $claims, $parts[0] . '.' . $parts[1], $signature );
	}

	/**
	 * Forgets used token IDs that have expired.
	 *
	 * @return void
	 */
	public static function purge() {
		global $wpdb;
		$table = Schema::jti_table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE expires < %d", Clock::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Records a token ID as used, unless it already was.
	 *
	 * @param string $jti     The token ID.
	 * @param int    $expires Until when to keep it.
	 * @return bool Whether it was new.
	 */
	private static function use_jti( $jti, $expires ) {
		global $wpdb;
		self::purge();
		$table = Schema::jti_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (jti, expires) VALUES (%s, %d)", $jti, $expires ) );
		return 1 === $inserted;
	}

	/**
	 * A claim, or null.
	 *
	 * @param array<string, mixed> $claims The claims.
	 * @param string               $name   The claim.
	 * @return mixed
	 */
	private static function claim( array $claims, $name ) {
		return array_key_exists( $name, $claims ) ? $claims[ $name ] : null;
	}
}
