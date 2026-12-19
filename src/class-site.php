<?php
/**
 * Site
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * This site's own address.
 */
final class Site {

	const LOCAL_HOST = '/^(localhost|127\.0\.0\.1|\[::1\]|.+\.(ddev\.site|lndo\.site|test|localhost))$/';

	/**
	 * The site's origin, from its WordPress Address setting: scheme, host
	 * and any port. Not from the request, whose Host header a visitor
	 * chooses.
	 *
	 * @return string
	 */
	public static function origin() {
		return self::origin_of( home_url( '/' ) );
	}

	/**
	 * The origin of a URL, lowercase, or '' when it has none.
	 *
	 * @param string $url A URL.
	 * @return string
	 */
	public static function origin_of( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$origin = strtolower( $parts['scheme'] . '://' . $parts['host'] );
		return isset( $parts['port'] ) ? $origin . ':' . $parts['port'] : $origin;
	}

	/**
	 * The folder WordPress is in, such as "/blog", or '' at the root.
	 * The hub reaches sites at their origin's root only.
	 *
	 * @return string
	 */
	public static function subfolder() {
		$path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return is_string( $path ) ? rtrim( $path, '/' ) : '';
	}

	/**
	 * Whether an origin is a local development address, which the hub
	 * never contacts or verifies.
	 *
	 * @param string $origin An origin.
	 * @return bool
	 */
	public static function is_local( $origin ) {
		$host = wp_parse_url( $origin, PHP_URL_HOST );
		return is_string( $host ) && 1 === preg_match( self::LOCAL_HOST, strtolower( $host ) );
	}
}
