<?php
/**
 * Base64url
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base64url without padding (RFC 4648 §5), as JWTs and PKCE use it.
 */
final class Base64url {

	/**
	 * Encodes bytes.
	 *
	 * @param string $bytes The bytes.
	 * @return string
	 */
	public static function encode( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decodes text.
	 *
	 * @param string $text Base64url text.
	 * @return string The bytes.
	 * @throws \InvalidArgumentException When the text isn't base64url.
	 */
	public static function decode( $text ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]*$/', $text ) ) {
			throw new \InvalidArgumentException( 'Not base64url.' );
		}
		$bytes = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $bytes ) {
			throw new \InvalidArgumentException( 'Not base64url.' );
		}
		return $bytes;
	}
}
