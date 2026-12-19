<?php
/**
 * User_Screens
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Linked accounts on WordPress's own user screens.
 *
 * Users: a User Access Hub column (Linked, Blocked, —) and "Hub: linked"
 * and "Hub: blocked" views.
 *
 * Profile and Edit User, for a linked account: says the account logs in
 * through the hub, makes the email read-only (it's refreshed from the hub
 * at each login), removes the password fields, and shows the hub account,
 * when it was linked and the last login. Application passwords are already
 * off for linked accounts.
 */
final class User_Screens {

	const COLUMN = 'useraccesshub';
	const VIEW   = 'useraccesshub';

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'manage_users_columns', array( self::class, 'columns' ) );
		add_filter( 'manage_users_custom_column', array( self::class, 'column' ), 10, 3 );
		add_filter( 'views_users', array( self::class, 'views' ) );
		add_filter( 'users_list_table_query_args', array( self::class, 'query_args' ) );
		add_filter( 'show_password_fields', array( self::class, 'show_password_fields' ), 10, 2 );
		add_action( 'show_user_profile', array( self::class, 'section' ) );
		add_action( 'edit_user_profile', array( self::class, 'section' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'user_profile_update_errors', array( self::class, 'keep_email' ), 10, 3 );
	}

	/**
	 * Adds the column.
	 *
	 * @param array<string, string> $columns The columns.
	 * @return array<string, string>
	 */
	public static function columns( $columns ) {
		$columns[ self::COLUMN ] = __( 'User Access Hub', 'useraccesshub' );
		return $columns;
	}

	/**
	 * The column's cell.
	 *
	 * @param string $output  The cell so far.
	 * @param string $column  The column.
	 * @param int    $user_id The row's account.
	 * @return string
	 */
	public static function column( $output, $column, $user_id ) {
		if ( self::COLUMN !== $column ) {
			return $output;
		}
		$status = self::status( (int) $user_id );
		if ( 'blocked' === $status ) {
			return '<span class="useraccesshub-tag useraccesshub-tag-blocked">' . esc_html__( 'Blocked', 'useraccesshub' ) . '</span>';
		}
		if ( 'linked' === $status ) {
			return '<span class="useraccesshub-tag useraccesshub-tag-linked">' . esc_html__( 'Linked', 'useraccesshub' ) . '</span>';
		}
		return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not linked', 'useraccesshub' ) . '</span>';
	}

	/**
	 * An account's status: linked, blocked or none.
	 *
	 * @param int $user_id The account.
	 * @return string
	 */
	public static function status( $user_id ) {
		$accounts = Plugin::accounts();
		if ( $accounts->is_blocked( $user_id ) ) {
			return 'blocked';
		}
		return null === $accounts->sub( $user_id ) ? 'none' : 'linked';
	}

	/**
	 * Adds the views.
	 *
	 * @param array<string, string> $views The views.
	 * @return array<string, string>
	 */
	public static function views( $views ) {
		$current = self::current_view();
		$labels  = array(
			/* translators: %s: a number of accounts. */
			'linked'  => __( 'Hub: linked %s', 'useraccesshub' ),
			/* translators: %s: a number of accounts. */
			'blocked' => __( 'Hub: blocked %s', 'useraccesshub' ),
		);
		foreach ( $labels as $view => $label ) {
			$count = self::count( $view );
			if ( 0 === $count && $current !== $view ) {
				continue;
			}
			$views[ self::VIEW . '-' . $view ] = sprintf(
				'<a href="%s"%s>%s</a>',
				esc_url( add_query_arg( self::VIEW, $view, admin_url( 'users.php' ) ) ),
				$current === $view ? ' class="current" aria-current="page"' : '',
				sprintf( esc_html( $label ), '<span class="count">(' . esc_html( number_format_i18n( $count ) ) . ')</span>' )
			);
		}
		if ( null !== $current && isset( $views['all'] ) ) {
			$views['all'] = str_replace( array( ' class="current"', ' aria-current="page"' ), '', $views['all'] );
		}
		return $views;
	}

	/**
	 * Narrows the Users list to a view.
	 *
	 * @param array<string, mixed> $args The query's arguments.
	 * @return array<string, mixed>
	 */
	public static function query_args( $args ) {
		$view = self::current_view();
		if ( null !== $view ) {
			$args['meta_query'] = self::meta_query( $view ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}
		return $args;
	}

	/**
	 * No password fields for linked accounts.
	 *
	 * @param bool          $show The answer so far.
	 * @param \WP_User|null $user The account being edited.
	 * @return bool
	 */
	public static function show_password_fields( $show, $user = null ) {
		return $user instanceof \WP_User && null !== Plugin::accounts()->sub( $user->ID ) ? false : $show;
	}

	/**
	 * Says on Profile and Edit User that a linked account logs in through
	 * the hub, and makes its email read-only.
	 *
	 * @return void
	 */
	public static function notice() {
		$user = self::edited_user();
		if ( null === $user || null === Plugin::accounts()->sub( $user->ID ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'This account logs in through User Access Hub.', 'useraccesshub' ) . '</strong> '
			. esc_html__( 'Its email and display name come from the hub at each login, and it has no password on this site.', 'useraccesshub' ) . '</p></div>';
		// The email field comes later in the page.
		echo '<script>document.addEventListener("DOMContentLoaded",function(){var e=document.getElementById("email");if(e){e.readOnly=true;}});</script>';
	}

	/**
	 * The User Access Hub section of Profile and Edit User.
	 *
	 * @param \WP_User $user The account.
	 * @return void
	 */
	public static function section( $user ) {
		$accounts = Plugin::accounts();
		$sub      = $accounts->sub( $user->ID );
		if ( null === $sub ) {
			return;
		}
		$linked  = $accounts->linked_at( $user->ID );
		$login   = (int) get_user_meta( $user->ID, Accounts::META_LOGIN, true );
		$managed = array();
		foreach ( Managed_Roles::available() as $role => $label ) {
			if ( in_array( $role, $user->roles, true ) && Plugin::managed_roles()->is_managed( $role ) ) {
				$managed[] = $label;
			}
		}
		echo '<h2>' . esc_html__( 'User Access Hub', 'useraccesshub' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Hub account', 'useraccesshub' ) . '</th><td><code>' . esc_html( $sub ) . '</code></td></tr>';
		if ( $accounts->is_blocked( $user->ID ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Status', 'useraccesshub' ) . '</th><td>' . esc_html__( 'Blocked: access to this site was removed in User Access Hub. It can log in again only if it is given access again there.', 'useraccesshub' ) . '</td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'Linked', 'useraccesshub' ) . '</th><td>' . ( null === $linked ? '—' : esc_html( Admin::date( $linked ) ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Last login', 'useraccesshub' ) . '</th><td>' . ( 0 === $login ? '—' : esc_html( Admin::date( $login ) ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Roles', 'useraccesshub' ) . '</th><td>';
		if ( array() === $managed ) {
			echo esc_html__( 'No managed roles at the moment.', 'useraccesshub' );
		} else {
			/* translators: %s: role names. */
			echo esc_html( sprintf( __( 'Managed roles (%s) are given in User Access Hub: changes made here are replaced at the next login.', 'useraccesshub' ), implode( ', ', $managed ) ) );
		}
		echo ' ' . esc_html__( "Roles that aren't managed are kept.", 'useraccesshub' ) . '</td></tr></table>';
	}

	/**
	 * Keeps a linked account's email when its profile is saved: it comes
	 * from the hub.
	 *
	 * @param \WP_Error $errors The form's errors.
	 * @param bool      $update Whether an account is being updated.
	 * @param object    $user   The account's new data.
	 * @return void
	 */
	public static function keep_email( $errors, $update, $user ) {
		unset( $errors );
		if ( ! $update || empty( $user->ID ) || null === Plugin::accounts()->sub( (int) $user->ID ) ) {
			return;
		}
		$current = get_userdata( (int) $user->ID );
		if ( $current instanceof \WP_User ) {
			$user->user_email = $current->user_email;
		}
	}

	/**
	 * How many accounts are in a view.
	 *
	 * @param string $view linked or blocked.
	 * @return int
	 */
	public static function count( $view ) {
		$query = new \WP_User_Query(
			array(
				'meta_query'  => self::meta_query( $view ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'fields'      => 'ID',
				'number'      => 1,
				'count_total' => true,
			)
		);
		return (int) $query->get_total();
	}

	/**
	 * The meta query for a view.
	 *
	 * @param string $view linked or blocked.
	 * @return array<int|string, mixed>
	 */
	private static function meta_query( $view ) {
		if ( 'blocked' === $view ) {
			return array(
				array(
					'key'     => Accounts::META_BLOCKED,
					'compare' => 'EXISTS',
				),
			);
		}
		return array(
			'relation' => 'AND',
			array(
				'key'     => Accounts::META_SUB,
				'compare' => 'EXISTS',
			),
			array(
				'key'     => Accounts::META_BLOCKED,
				'compare' => 'NOT EXISTS',
			),
		);
	}

	/**
	 * The view asked for on the Users list.
	 *
	 * @return string|null
	 */
	private static function current_view() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a view.
		$view = isset( $_GET[ self::VIEW ] ) ? sanitize_key( wp_unslash( $_GET[ self::VIEW ] ) ) : '';
		return in_array( $view, array( 'linked', 'blocked' ), true ) ? $view : null;
	}

	/**
	 * The account Profile or Edit User is showing.
	 *
	 * @return \WP_User|null
	 */
	private static function edited_user() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen ) {
			return null;
		}
		if ( 'profile' === $screen->id ) {
			$user = wp_get_current_user();
		} elseif ( 'user-edit' === $screen->id ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the account shown.
			$user = isset( $_GET['user_id'] ) ? get_userdata( absint( $_GET['user_id'] ) ) : false;
		} else {
			return null;
		}
		return $user instanceof \WP_User && $user->exists() ? $user : null;
	}
}
