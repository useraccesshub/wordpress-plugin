<?php
/**
 * Origins
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The addresses this site has seen registered in the hub.
 *
 * The site doesn't hold the hub's list of environments. An address is
 * added when a connect exchange made at it succeeds, and when a verified
 * hub token is addressed to it, since the hub sends tokens only to
 * registered environments. A copied database carries only the old ones,
 * so a copy at a new address shows "Connect this environment".
 */
final class Origins {

	const OPTION = 'useraccesshub_origins';
	const MAX    = 50;

	/**
	 * Whether an origin was seen registered.
	 *
	 * @param string $origin An origin.
	 * @return bool
	 */
	public function is_registered( $origin ) {
		return in_array( strtolower( $origin ), $this->all(), true );
	}

	/**
	 * Records an origin as registered.
	 *
	 * @param string $origin An origin.
	 * @return void
	 */
	public function add( $origin ) {
		$origin  = strtolower( $origin );
		$origins = $this->all();
		if ( in_array( $origin, $origins, true ) ) {
			return;
		}
		$origins[] = $origin;
		update_option( self::OPTION, array_slice( $origins, -self::MAX ), false );
	}

	/**
	 * Forgets every origin.
	 *
	 * @return void
	 */
	public function clear() {
		delete_option( self::OPTION );
	}

	/**
	 * Every origin, oldest first.
	 *
	 * @return string[]
	 */
	public function all() {
		$origins = get_option( self::OPTION, array() );
		return is_array( $origins ) ? array_values( array_filter( $origins, 'is_string' ) ) : array();
	}
}
