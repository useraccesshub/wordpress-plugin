<?php
/**
 * Accounts
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accounts linked to hub users.
 *
 * The link is user meta: uah_sub (the hub user ID, one account each, kept
 * unique under a database lock), uah_linked (when), uah_version (the
 * newest change applied, so an older one never undoes a newer one) and
 * uah_blocked (set when the hub removed the person's access).
 *
 * A login looks the account up by uah_sub, then by email, which converts
 * an existing account (administrators too): it gets a random password, its
 * application passwords are deleted and its sessions end. Otherwise a new
 * account is created. The hub manages only the managed roles; other roles
 * are kept.
 */
final class Accounts {

	const META_SUB     = 'uah_sub';
	const META_LINKED  = 'uah_linked';
	const META_VERSION = 'uah_version';
	const META_BLOCKED = 'uah_blocked';
	const META_LOGIN   = 'uah_last_login';
	const SUB_PATTERN  = '/^uahu_[0-9a-z]{26}$/';

	/**
	 * The managed roles.
	 *
	 * @var Managed_Roles
	 */
	private $managed_roles;

	/**
	 * Constructor.
	 *
	 * @param Managed_Roles $managed_roles The managed roles.
	 */
	public function __construct( Managed_Roles $managed_roles ) {
		$this->managed_roles = $managed_roles;
	}

	/**
	 * The account for a login through the hub: found, converted or created,
	 * then brought up to the token's state.
	 *
	 * @param array<string, mixed> $claims The SSO token's claims.
	 * @return \WP_User
	 * @throws Sign_In_Refused When the account can't log in.
	 */
	public function sign_in( array $claims ) {
		$sub   = isset( $claims['sub'] ) ? $claims['sub'] : null;
		$email = isset( $claims['email'] ) ? $claims['email'] : null;
		if ( ! is_string( $sub ) || ! preg_match( self::SUB_PATTERN, $sub ) || ! is_string( $email ) || ! is_email( $email ) ) {
			throw new Sign_In_Refused( 'invalid', 'The hub sent an incomplete login.' );
		}
		$name    = isset( $claims['name'] ) && is_string( $claims['name'] ) ? $claims['name'] : '';
		$version = isset( $claims['version'] ) && is_int( $claims['version'] ) ? $claims['version'] : 0;
		$roles   = isset( $claims['roles'] ) && is_array( $claims['roles'] ) ? $claims['roles'] : array();

		$user = $this->linked( $sub, $email, $name );
		if ( $version >= $this->version( $user->ID ) ) {
			// The token is the newest state: apply it.
			$this->refresh( $user, $email, $name );
			$this->set_roles( $user, $roles );
			if ( $this->is_blocked( $user->ID ) ) {
				delete_user_meta( $user->ID, self::META_BLOCKED );
				/* translators: %s: a hub user ID. */
				Log::add( 'unblocked', sprintf( __( 'Unblocked: given access again in User Access Hub (%s).', 'useraccesshub' ), $sub ), $user );
			}
			update_user_meta( $user->ID, self::META_VERSION, $version );
		} elseif ( $this->is_blocked( $user->ID ) ) {
			throw new Sign_In_Refused( 'removed', 'Their access was removed in User Access Hub.' );
		}
		if ( array() === $user->roles ) {
			throw new Sign_In_Refused( 'no_role', 'They have no role on this site.' );
		}
		return $user;
	}

	/**
	 * Applies a change from the hub: the person's whole state on the site,
	 * ignored when it's older than one already applied.
	 *
	 * @param array<string, mixed> $change {sub, version, roles} or {sub, version, blocked: true}.
	 * @return bool Whether it was applied.
	 */
	public function apply_change( array $change ) {
		$sub     = isset( $change['sub'] ) ? $change['sub'] : null;
		$version = isset( $change['version'] ) ? $change['version'] : null;
		if ( ! is_string( $sub ) || ! is_int( $version ) ) {
			return false;
		}
		$user = $this->find( $sub );
		if ( null === $user || $version <= $this->version( $user->ID ) ) {
			return false;
		}
		if ( isset( $change['blocked'] ) && true === $change['blocked'] ) {
			$this->block( $user );
			update_user_meta( $user->ID, self::META_VERSION, $version );
			return true;
		}
		if ( ! isset( $change['roles'] ) || ! is_array( $change['roles'] ) ) {
			return false;
		}
		// Given access again stays blocked until the next login, which
		// carries a token newer than the removal.
		$this->set_roles( $user, $this->is_blocked( $user->ID ) ? array() : $change['roles'] );
		update_user_meta( $user->ID, self::META_VERSION, $version );
		return true;
	}

	/**
	 * The account linked to a hub user.
	 *
	 * @param string $sub The hub user ID.
	 * @return \WP_User|null
	 */
	public function find( $sub ) {
		$ids = get_users(
			array(
				'meta_key'   => self::META_SUB, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $sub, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'number'     => 1,
				'fields'     => 'ID',
				'blog_id'    => 0,
			)
		);
		if ( array() === $ids ) {
			return null;
		}
		$user = get_userdata( (int) $ids[0] );
		return $user instanceof \WP_User ? $user : null;
	}

	/**
	 * The hub user ID an account is linked to.
	 *
	 * @param int $user_id The account.
	 * @return string|null
	 */
	public function sub( $user_id ) {
		$sub = get_user_meta( $user_id, self::META_SUB, true );
		return is_string( $sub ) && '' !== $sub ? $sub : null;
	}

	/**
	 * Whether the hub removed an account's access.
	 *
	 * @param int $user_id The account.
	 * @return bool
	 */
	public function is_blocked( $user_id ) {
		return '' !== (string) get_user_meta( $user_id, self::META_BLOCKED, true );
	}

	/**
	 * When an account was linked.
	 *
	 * @param int $user_id The account.
	 * @return int|null
	 */
	public function linked_at( $user_id ) {
		$linked = get_user_meta( $user_id, self::META_LINKED, true );
		return is_numeric( $linked ) ? (int) $linked : null;
	}

	/**
	 * Removes an account's link.
	 *
	 * @param int $user_id The account.
	 * @return void
	 */
	public function unlink( $user_id ) {
		foreach ( array( self::META_SUB, self::META_LINKED, self::META_VERSION, self::META_BLOCKED, self::META_LOGIN ) as $key ) {
			delete_user_meta( $user_id, $key );
		}
	}

	/**
	 * Every linked account's ID.
	 *
	 * @return int[]
	 */
	public function all() {
		return array_map(
			'intval',
			get_users(
				array(
					'meta_key' => self::META_SUB, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'fields'   => 'ID',
					'blog_id'  => 0,
					'orderby'  => 'ID',
				)
			)
		);
	}

	/**
	 * Removes an account's managed roles, marks it blocked and ends its
	 * sessions: WordPress has no blocked status.
	 *
	 * @param \WP_User $user The account.
	 * @return void
	 */
	public function block( \WP_User $user ) {
		foreach ( $this->managed_roles->ids() as $role ) {
			if ( in_array( $role, $user->roles, true ) ) {
				$user->remove_role( $role );
			}
		}
		update_user_meta( $user->ID, self::META_BLOCKED, Clock::now() );
		Sessions::end_all( $user->ID );
		Log::add( 'blocked', __( 'Blocked: their access was removed in User Access Hub.', 'useraccesshub' ), $user );
	}

	/**
	 * The newest change applied to an account.
	 *
	 * @param int $user_id The account.
	 * @return int
	 */
	private function version( $user_id ) {
		return (int) get_user_meta( $user_id, self::META_VERSION, true );
	}

	/**
	 * The account linked to a hub user, linking one under a lock so a hub
	 * user is only ever linked once.
	 *
	 * @param string $sub   The hub user ID.
	 * @param string $email Their email.
	 * @param string $name  Their display name.
	 * @return \WP_User
	 * @throws Sign_In_Refused When the email's account is linked to someone else.
	 */
	private function linked( $sub, $email, $name ) {
		$user = $this->find( $sub );
		if ( null !== $user ) {
			return $user;
		}
		$lock = self::lock( $sub );
		try {
			$user = $this->find( $sub );
			if ( null === $user ) {
				$user = $this->convert( $sub, $email );
			}
			if ( null === $user ) {
				$user = $this->create( $sub, $email, $name );
			}
		} finally {
			self::unlock( $lock );
		}
		return $user;
	}

	/**
	 * Converts the account with the token's email, if there is one.
	 *
	 * @param string $sub   The hub user ID.
	 * @param string $email The email.
	 * @return \WP_User|null
	 * @throws Sign_In_Refused When that account is linked to someone else.
	 */
	private function convert( $sub, $email ) {
		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof \WP_User ) {
			return null;
		}
		if ( null !== $this->sub( $user->ID ) ) {
			throw new Sign_In_Refused( 'conflict', 'The account with their email is linked to another hub user.' );
		}
		$this->link( $user->ID, $sub );
		// Linked accounts never log in locally: forget the password, the
		// application passwords and every session that existed before.
		wp_set_password( wp_generate_password( 32, true, true ), $user->ID );
		if ( class_exists( 'WP_Application_Passwords' ) ) {
			\WP_Application_Passwords::delete_all_application_passwords( $user->ID );
		}
		Sessions::end_all( $user->ID );
		/* translators: %s: a hub user ID. */
		Log::add( 'converted', sprintf( __( 'Converted to an account linked to User Access Hub user %s.', 'useraccesshub' ), $sub ), $user );
		clean_user_cache( $user->ID );
		$user = get_userdata( $user->ID );
		return $user instanceof \WP_User ? $user : null;
	}

	/**
	 * Creates an account for a hub user's first login.
	 *
	 * @param string $sub   The hub user ID.
	 * @param string $email The email.
	 * @param string $name  The display name.
	 * @return \WP_User
	 * @throws Sign_In_Refused When WordPress refuses the account.
	 */
	private function create( $sub, $email, $name ) {
		$local   = (string) strstr( $email, '@', true );
		$user_id = wp_insert_user(
			array(
				'user_login'   => self::unique_login( '' !== $name ? $name : $local ),
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 32, true, true ),
				'display_name' => '' !== $name ? $name : $local,
				// No role until the token's managed roles are applied.
				'role'         => '',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			throw new Sign_In_Refused( 'invalid', 'The account could not be created: ' . $user_id->get_error_message() );
		}
		$this->link( $user_id, $sub );
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			throw new Sign_In_Refused( 'invalid', 'The account could not be created.' );
		}
		/* translators: %s: a hub user ID. */
		Log::add( 'created', sprintf( __( 'Created for User Access Hub user %s.', 'useraccesshub' ), $sub ), $user );
		return $user;
	}

	/**
	 * Links an account.
	 *
	 * @param int    $user_id The account.
	 * @param string $sub     The hub user ID.
	 * @return void
	 */
	private function link( $user_id, $sub ) {
		update_user_meta( $user_id, self::META_SUB, $sub );
		update_user_meta( $user_id, self::META_LINKED, Clock::now() );
		update_user_meta( $user_id, self::META_VERSION, 0 );
		delete_user_meta( $user_id, self::META_BLOCKED );
	}

	/**
	 * Refreshes the email and display name, unless another account has
	 * the email.
	 *
	 * @param \WP_User $user  The account.
	 * @param string   $email The email.
	 * @param string   $name  The display name.
	 * @return void
	 */
	private function refresh( \WP_User $user, $email, $name ) {
		$update = array();
		if ( strtolower( $user->user_email ) !== strtolower( $email ) ) {
			$owner = email_exists( $email );
			if ( false === $owner || (int) $owner === $user->ID ) {
				$update['user_email'] = $email;
			} else {
				/* translators: %s: an email address. */
				Log::add( 'login', sprintf( __( 'Kept the email: %s is used by another account.', 'useraccesshub' ), $email ), $user );
			}
		}
		if ( '' !== $name && $name !== $user->display_name ) {
			$update['display_name'] = $name;
		}
		if ( array() !== $update ) {
			$update['ID'] = $user->ID;
			wp_update_user( $update );
		}
	}

	/**
	 * Gives the managed roles in the list and takes away the others; other
	 * roles stay.
	 *
	 * @param \WP_User $user  The account.
	 * @param mixed[]  $roles The roles from the hub.
	 * @return void
	 */
	private function set_roles( \WP_User $user, array $roles ) {
		$given = $this->managed_roles->filter( $roles );
		foreach ( $this->managed_roles->ids() as $role ) {
			$has = in_array( $role, $user->roles, true );
			if ( in_array( $role, $given, true ) && ! $has ) {
				$user->add_role( $role );
			} elseif ( ! in_array( $role, $given, true ) && $has ) {
				$user->remove_role( $role );
			}
		}
	}

	/**
	 * A username from a display name: the characters WordPress allows,
	 * numbered if taken.
	 *
	 * @param string $name The name.
	 * @return string
	 */
	private static function unique_login( $name ) {
		$base = trim( (string) preg_replace( '/ {2,}/', ' ', sanitize_user( $name, true ) ) );
		$base = '' !== $base ? substr( $base, 0, 54 ) : 'user';
		for ( $i = 1; $i < 1000; $i++ ) {
			$candidate = 1 === $i ? $base : "$base $i";
			if ( false === username_exists( $candidate ) ) {
				return $candidate;
			}
		}
		return $base . ' ' . bin2hex( random_bytes( 3 ) );
	}

	/**
	 * Takes the database lock for linking a hub user.
	 *
	 * @param string $sub The hub user ID.
	 * @return string The lock's name.
	 */
	private static function lock( $sub ) {
		global $wpdb;
		$name = 'useraccesshub_' . $sub;
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $name;
	}

	/**
	 * Releases the lock.
	 *
	 * @param string $name The lock's name.
	 * @return void
	 */
	private static function unlock( $name ) {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
