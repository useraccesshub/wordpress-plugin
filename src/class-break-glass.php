<?php
/**
 * Break_Glass
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-time login links from wp uah login-link, for when the hub can't be
 * used.
 *
 * A link works once, within 15 minutes; only its hash is kept. Opening it
 * shows a button rather than logging in straight away, so a link preview
 * or mail scanner can't use it up. The session it starts is marked
 * break-glass and lasts at most an hour. Links work whether or not the hub
 * is reachable or the site is connected.
 */
final class Break_Glass {

	const ACTION   = 'useraccesshub-link';
	const META     = 'uah_login_link';
	const LIFETIME = 15 * MINUTE_IN_SECONDS;

	/**
	 * Adds the link's page to wp-login.php.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'login_form_' . self::ACTION, array( self::class, 'page' ) );
	}

	/**
	 * Creates a link for an account, replacing any earlier one.
	 *
	 * @param \WP_User $user The account.
	 * @return string The link.
	 * @throws Sign_In_Refused When the account was removed in the hub.
	 */
	public static function create( \WP_User $user ) {
		if ( Plugin::accounts()->is_blocked( $user->ID ) ) {
			throw new Sign_In_Refused( 'removed', "This account's access was removed in User Access Hub." );
		}
		$key = Base64url::encode( random_bytes( 32 ) );
		update_user_meta(
			$user->ID,
			self::META,
			array(
				'hash'    => hash( 'sha256', $key ),
				'expires' => Clock::now() + self::LIFETIME,
			)
		);
		Log::add( 'break_glass', __( 'Created a one-time login link with wp uah login-link.', 'useraccesshub' ), $user );
		return add_query_arg(
			array(
				'action'    => self::ACTION,
				'uah_user'  => $user->ID,
				'uah_token' => $key,
			),
			wp_login_url()
		);
	}

	/**
	 * The account a link is for, if it's still good.
	 *
	 * @param mixed $user_id The link's account.
	 * @param mixed $key     The link's key.
	 * @return \WP_User|null
	 */
	public static function check( $user_id, $key ) {
		if ( ! is_numeric( $user_id ) || ! is_string( $key ) || '' === $key ) {
			return null;
		}
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return null;
		}
		$link = get_user_meta( $user->ID, self::META, true );
		if ( ! is_array( $link ) || ! isset( $link['hash'], $link['expires'] ) || (int) $link['expires'] <= Clock::now()
			|| ! hash_equals( (string) $link['hash'], hash( 'sha256', $key ) ) || Plugin::accounts()->is_blocked( $user->ID ) ) {
			return null;
		}
		return $user;
	}

	/**
	 * Uses a link: it's gone, and the account is logged in for at most an
	 * hour.
	 *
	 * @param mixed $user_id The link's account.
	 * @param mixed $key     The link's key.
	 * @return \WP_User|null The account, or null if the link isn't good.
	 */
	public static function use_link( $user_id, $key ) {
		$user = self::check( $user_id, $key );
		if ( null === $user ) {
			return null;
		}
		delete_user_meta( $user->ID, self::META );
		Sessions::end_cookie_session();
		Session_Guard::log_in_break_glass( $user );
		Log::add(
			'break_glass',
			/* translators: %s: a time. */
			sprintf( __( 'Break-glass login from wp uah login-link. Session until %s.', 'useraccesshub' ), Admin::date( Clock::now() + Session_Guard::BREAK_GLASS_LIFETIME, (string) get_option( 'time_format' ) ) ),
			$user
		);
		return $user;
	}

	/**
	 * The link's page on wp-login.php: a button, then the login.
	 *
	 * @return void
	 */
	public static function page() {
		// phpcs:disable WordPress.Security.NonceVerification -- The link's key is its own check.
		// Not "key": wp-login.php takes that for a password reset.
		$user_id = isset( $_REQUEST['uah_user'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['uah_user'] ) ) : '';
		$key     = isset( $_REQUEST['uah_token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['uah_token'] ) ) : '';
		$post    = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		// phpcs:enable WordPress.Security.NonceVerification
		nocache_headers();
		if ( $post ) {
			if ( null !== self::use_link( $user_id, $key ) ) {
				wp_safe_redirect( admin_url() );
				exit;
			}
		}
		$user = self::check( $user_id, $key );
		login_header( __( 'One-time login', 'useraccesshub' ) );
		if ( null === $user ) {
			echo '<div id="login_error" class="notice notice-error"><p>' . esc_html__( 'This login link has expired or was already used. Create a new one with wp uah login-link.', 'useraccesshub' ) . '</p></div>';
		} else {
			echo '<form name="useraccesshub-link" id="loginform" method="post" action="' . esc_url( add_query_arg( 'action', self::ACTION, wp_login_url() ) ) . '">';
			/* translators: %s: a username. */
			echo '<p>' . esc_html( sprintf( __( 'This one-time link logs you in as %s. The session lasts at most an hour and is recorded in the User Access Hub log.', 'useraccesshub' ), $user->user_login ) ) . '</p>';
			echo '<input type="hidden" name="uah_user" value="' . esc_attr( (string) $user->ID ) . '"><input type="hidden" name="uah_token" value="' . esc_attr( $key ) . '">';
			echo '<p class="submit"><input type="submit" class="button button-primary button-large" value="' . esc_attr__( 'Log in', 'useraccesshub' ) . '"></p></form>';
		}
		login_footer();
		exit;
	}
}
