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
	 * Disconnects the site from User Access Hub.
	 *
	 * The site ID is removed, so nobody can log in through the hub here.
	 * Managed roles and login settings are kept. Run it before
	 * `wp plugin deactivate`, which keeps the accounts.
	 *
	 * ## OPTIONS
	 *
	 * [--accounts=<accounts>]
	 * : What happens to the accounts linked to the hub.
	 * ---
	 * default: keep
	 * options:
	 *   - keep
	 *   - remove-roles
	 *   - delete
	 * ---
	 *
	 * [--reassign=<user>]
	 * : With --accounts=delete: the account (ID, username or email) that gets their content.
	 *
	 * [--yes]
	 * : Don't ask to confirm.
	 *
	 * ## EXAMPLES
	 *
	 *     wp uah disconnect
	 *     wp uah disconnect --accounts=delete --reassign=robin --yes
	 *
	 * @param array<int, string>    $args  The arguments.
	 * @param array<string, string> $assoc The options.
	 * @return void
	 */
	public function disconnect( $args, $assoc ) {
		unset( $args );
		$mode     = isset( $assoc['accounts'] ) ? $assoc['accounts'] : 'keep';
		$reassign = null;
		if ( 'delete' === $mode ) {
			$user = isset( $assoc['reassign'] ) ? self::user( $assoc['reassign'] ) : null;
			if ( null === $user ) {
				\WP_CLI::error( 'With --accounts=delete, give --reassign: the account that gets their content.' );
				return;
			}
			$reassign = $user->ID;
		}
		$count = count( Plugin::accounts()->all() );
		\WP_CLI::confirm( sprintf( 'Disconnect from User Access Hub, with %d linked account(s): %s?', $count, $mode ), $assoc );
		try {
			$counts = Plugin::disconnector()->disconnect( $mode, $reassign, get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			\WP_CLI::error( $e->getMessage() );
			return;
		}
		\WP_CLI::success( sprintf( 'Disconnected. Linked accounts: %d kept, %d with roles removed, %d deleted.', $counts['kept'], $counts['removed_roles'], $counts['deleted'] ) );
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
