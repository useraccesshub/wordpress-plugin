<?php
/**
 * Rsa
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the hub's RSA keys, published as JWKs, into PEM for openssl_verify.
 */
final class Rsa {

	/**
	 * The smallest key accepted, in bits.
	 *
	 * @var int
	 */
	const MIN_BITS = 2048;

	/**
	 * A PEM public key from a JWK's modulus and exponent.
	 *
	 * @param string $n The modulus, base64url.
	 * @param string $e The exponent, base64url.
	 * @return string
	 * @throws Invalid_Token When the key isn't usable.
	 */
	public static function pem_from_jwk( $n, $e ) {
		try {
			$modulus  = ltrim( Base64url::decode( $n ), "\0" );
			$exponent = ltrim( Base64url::decode( $e ), "\0" );
		} catch ( \InvalidArgumentException $error ) {
			throw new Invalid_Token( 'unknown_key', "The hub's key isn't valid base64url." );
		}
		if ( strlen( $modulus ) * 8 < self::MIN_BITS || '' === $exponent ) {
			throw new Invalid_Token( 'unknown_key', "The hub's key is too small." );
		}
		// RSAPublicKey ::= SEQUENCE { modulus INTEGER, publicExponent INTEGER }.
		$rsa_key = self::sequence( self::integer( $modulus ) . self::integer( $exponent ) );
		// SubjectPublicKeyInfo with the rsaEncryption OID and NULL parameters.
		$algorithm = self::sequence( "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00" );
		$info      = self::sequence( $algorithm . "\x03" . self::length( strlen( $rsa_key ) + 1 ) . "\x00" . $rsa_key );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $info ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	/**
	 * A DER INTEGER, with a leading zero when the high bit is set.
	 *
	 * @param string $bytes Big-endian bytes.
	 * @return string
	 */
	private static function integer( $bytes ) {
		if ( ord( $bytes[0] ) > 0x7f ) {
			$bytes = "\0" . $bytes;
		}
		return "\x02" . self::length( strlen( $bytes ) ) . $bytes;
	}

	/**
	 * A DER SEQUENCE.
	 *
	 * @param string $contents The encoded contents.
	 * @return string
	 */
	private static function sequence( $contents ) {
		return "\x30" . self::length( strlen( $contents ) ) . $contents;
	}

	/**
	 * A DER length.
	 *
	 * @param int $length The length in bytes.
	 * @return string
	 */
	private static function length( $length ) {
		if ( $length < 0x80 ) {
			return chr( $length );
		}
		$bytes = ltrim( pack( 'N', $length ), "\0" );
		return chr( 0x80 | strlen( $bytes ) ) . $bytes;
	}
}
