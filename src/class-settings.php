<?php
/**
 * Settings
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Login tab's settings.
 */
final class Settings {

	const OPTION_SESSION_LIFETIME = 'useraccesshub_session_lifetime';
	const OPTION_REDIRECT         = 'useraccesshub_redirect';
	const DEFAULT_LIFETIME        = 12 * HOUR_IN_SECONDS;
	const DEFAULT_REDIRECT        = '/wp-admin/';
	const LIFETIMES               = array(
		HOUR_IN_SECONDS,
		4 * HOUR_IN_SECONDS,
		8 * HOUR_IN_SECONDS,
		12 * HOUR_IN_SECONDS,
		DAY_IN_SECONDS,
		3 * DAY_IN_SECONDS,
		7 * DAY_IN_SECONDS,
	);

	/**
	 * The longest login session through the hub, in seconds.
	 *
	 * @return int
	 */
	public static function session_lifetime() {
		$lifetime = (int) get_option( self::OPTION_SESSION_LIFETIME, self::DEFAULT_LIFETIME );
		return in_array( $lifetime, self::LIFETIMES, true ) ? $lifetime : self::DEFAULT_LIFETIME;
	}

	/**
	 * Where people go after logging in, when the login didn't start from a
	 * particular page.
	 *
	 * @return string
	 */
	public static function redirect() {
		$redirect = get_option( self::OPTION_REDIRECT, self::DEFAULT_REDIRECT );
		return is_string( $redirect ) && self::is_local_path( $redirect ) ? $redirect : self::DEFAULT_REDIRECT;
	}

	/**
	 * Whether a value is a path on this site: starts with one slash, no
	 * backslash, no spaces, at most 2048 characters.
	 *
	 * @param mixed $path The value.
	 * @return bool
	 */
	public static function is_local_path( $path ) {
		return is_string( $path ) && strlen( $path ) <= 2048 && 1 === preg_match( '#^/(?![/\\\\])[^\s\\\\]*$#', $path );
	}

	/**
	 * Labels for the session lengths.
	 *
	 * @return array<int, string>
	 */
	public static function lifetime_options() {
		return array(
			HOUR_IN_SECONDS      => __( '1 hour', 'useraccesshub' ),
			4 * HOUR_IN_SECONDS  => __( '4 hours', 'useraccesshub' ),
			8 * HOUR_IN_SECONDS  => __( '8 hours', 'useraccesshub' ),
			12 * HOUR_IN_SECONDS => __( '12 hours (default)', 'useraccesshub' ),
			DAY_IN_SECONDS       => __( '1 day', 'useraccesshub' ),
			3 * DAY_IN_SECONDS   => __( '3 days', 'useraccesshub' ),
			7 * DAY_IN_SECONDS   => __( '7 days', 'useraccesshub' ),
		);
	}
}
