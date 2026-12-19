<?php
/**
 * Cli
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * User Access Hub's WP-CLI commands.
 */
final class Cli {

	/**
	 * Creates a one-time login link, for when the hub can't be used.
	 *
	 * The link works once, within 15 minutes. The session it starts lasts at
	 * most an hour and is recorded in the User Access Hub log. It works even
	 * when the hub is down or the site isn't connected.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : The account's ID, username or email address.
	 *
	 * ## EXAMPLES
	 *
	 *     wp uah login-link robin@example.com
	 *
	 * @subcommand login-link
	 *
	 * @param array<int, string>    $args  The arguments.
	 * @param array<string, string> $assoc The options.
	 * @return void
	 */
	public function login_link( $args, $assoc ) {
		unset( $assoc );
		$user = self::user( $args[0] );
		if ( null === $user ) {
			\WP_CLI::error( "There's no account with that ID, username or email address." );
			return;
		}
		try {
			\WP_CLI::line( Break_Glass::create( $user ) );
		} catch ( Sign_In_Refused $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * Finds an account by ID, email address or username.
	 *
	 * @param string $name The ID, email address or username.
	 * @return \WP_User|null
	 */
	public static function user( $name ) {
		if ( ctype_digit( $name ) ) {
			$user = get_user_by( 'id', (int) $name );
		} elseif ( is_email( $name ) ) {
			$user = get_user_by( 'email', $name );
		} else {
			$user = get_user_by( 'login', $name );
		}
		return $user instanceof \WP_User ? $user : null;
	}
}
