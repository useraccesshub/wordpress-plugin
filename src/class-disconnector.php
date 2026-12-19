<?php
/**
 * Disconnector
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Disconnecting, and what happens to the accounts linked to the hub.
 *
 * - keep: they become normal accounts, with their roles and content. Their
 *   passwords are random, so each person uses Lost your password?.
 * - remove-roles: every role is taken away and their sessions end;
 *   WordPress has no blocked status.
 * - delete: their content goes to the account chosen.
 *
 * The administrator doing it is never touched by remove-roles or delete,
 * so someone who logs in through the hub can't lock themselves out
 * mid-click; they're kept as a normal account. The site ID is removed;
 * managed roles and login settings stay. The hub isn't told: its next
 * signed request gets "not connected" back.
 */
final class Disconnector {

	const MODES = array( 'keep', 'remove-roles', 'delete' );

	/**
	 * The accounts.
	 *
	 * @var Accounts
	 */
	private $accounts;

	/**
	 * Constructor.
	 *
	 * @param Accounts $accounts The accounts.
	 */
	public function __construct( Accounts $accounts ) {
		$this->accounts = $accounts;
	}

	/**
	 * Disconnects.
	 *
	 * @param string   $mode     keep, remove-roles or delete.
	 * @param int|null $reassign For delete: who gets their content.
	 * @param int      $actor    The account doing it, which is kept.
	 * @return array{kept: int, removed_roles: int, deleted: int}
	 * @throws \InvalidArgumentException For an unknown mode, or a delete without a valid account for the content.
	 */
	public function disconnect( $mode, $reassign, $actor ) {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			throw new \InvalidArgumentException( 'Choose keep, remove-roles or delete.' );
		}
		$linked = $this->accounts->all();
		if ( 'delete' === $mode ) {
			$target = null === $reassign ? false : get_userdata( (int) $reassign );
			// Their content can't go to an account that's being deleted too.
			if ( ! $target instanceof \WP_User || ( in_array( $target->ID, $linked, true ) && $target->ID !== (int) $actor ) ) {
				throw new \InvalidArgumentException( "Choose an account that isn't linked to the hub to give their content to." );
			}
		}
		$counts = array(
			'kept'          => 0,
			'removed_roles' => 0,
			'deleted'       => 0,
		);
		foreach ( $linked as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			if ( 'delete' === $mode && $user_id !== (int) $actor ) {
				if ( ! function_exists( 'wp_delete_user' ) ) {
					require_once ABSPATH . 'wp-admin/includes/user.php';
				}
				wp_delete_user( $user_id, (int) $reassign );
				++$counts['deleted'];
				continue;
			}
			$this->accounts->unlink( $user_id );
			if ( 'remove-roles' === $mode && $user_id !== (int) $actor ) {
				$user->set_role( '' );
				\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
				++$counts['removed_roles'];
				continue;
			}
			++$counts['kept'];
		}
		self::forget();
		$labels = array(
			'keep'         => __( 'kept as normal accounts', 'useraccesshub' ),
			'remove-roles' => __( 'roles removed', 'useraccesshub' ),
			'delete'       => __( 'deleted', 'useraccesshub' ),
		);
		Log::add(
			'settings',
			sprintf(
				/* translators: 1: what happened to the accounts, 2: how many were kept, 3: how many lost their roles, 4: how many were deleted. */
				__( 'Disconnected from User Access Hub. Linked accounts: %1$s (%2$d kept, %3$d with roles removed, %4$d deleted).', 'useraccesshub' ),
				$labels[ $mode ],
				$counts['kept'],
				$counts['removed_roles'],
				$counts['deleted']
			),
			(int) $actor > 0 ? (int) $actor : null
		);
		return $counts;
	}

	/**
	 * Forgets the connection: the site ID, addresses, keys, checks and any
	 * connect request. Managed roles and login settings stay.
	 *
	 * @return void
	 */
	public static function forget() {
		Plugin::connection()->forget();
		Plugin::connector()->forget();
		Plugin::origins()->clear();
		Plugin::key_set()->clear();
		Plugin::checks()->clear();
	}

	/**
	 * When the plugin is deactivated without the question (the command
	 * line, bulk deactivation): disconnects, keeping the accounts.
	 *
	 * @return void
	 */
	public static function deactivated() {
		wp_clear_scheduled_hook( Checks::CRON_HOOK );
		if ( ! Plugin::connection()->is_connected() && array() === Plugin::accounts()->all() ) {
			return;
		}
		Plugin::disconnector()->disconnect( 'keep', null, get_current_user_id() );
		Log::add( 'settings', __( 'The plugin was deactivated without choosing what happens to the linked accounts, so they were kept as normal accounts.', 'useraccesshub' ) );
	}
}
