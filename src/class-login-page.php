<?php
/**
 * Login_Page
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The login page: Log in with User Access Hub above the password form, and
 * why a login was refused.
 *
 * The button is a link, so it works without JavaScript, and it's the
 * plugin's only styling: graphite with the amber mark, the same on every
 * site. It's hidden while the site or this address isn't connected.
 */
final class Login_Page {

	const QUERY = 'useraccesshub';

	/**
	 * Adds the login page's hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'login_message', array( self::class, 'message' ) );
		add_action( 'login_enqueue_scripts', array( self::class, 'styles' ) );
	}

	/**
	 * Why a login was refused or a session ended, by the code in the URL.
	 * Only these codes show anything, so a link can't put words on the page.
	 *
	 * @return array<string, string>
	 */
	public static function messages() {
		return array(
			'expired'       => __( 'The login took too long, or was started in another browser. Try again.', 'useraccesshub' ),
			'invalid'       => __( "The login from User Access Hub couldn't be checked. Try again, and if it keeps happening, ask a site administrator to look at the checks on the User Access Hub settings page.", 'useraccesshub' ),
			'not_connected' => __( "This site isn't connected to User Access Hub.", 'useraccesshub' ),
			'unregistered'  => __( "This address isn't connected to User Access Hub yet. Ask a site administrator to connect it.", 'useraccesshub' ),
			'removed'       => __( 'Your access to this site was removed in User Access Hub.', 'useraccesshub' ),
			/* translators: %s: the site's name. */
			'no_role'       => sprintf( __( "Your User Access Hub account doesn't have a role on %s at the moment. Ask the person who manages this site in User Access Hub to give you a role.", 'useraccesshub' ), get_bloginfo( 'name' ) ),
			'conflict'      => __( 'An account here with your email address is linked to another User Access Hub account. Ask a site administrator.', 'useraccesshub' ),
			'logged_out'    => __( 'Everyone was logged out of this site while you were logging in. Try again.', 'useraccesshub' ),
			'password'      => __( "Accounts linked to User Access Hub can't log in with a password. Use Log in with User Access Hub.", 'useraccesshub' ),
			'ended'         => __( 'Your login session ended. Log in with User Access Hub again.', 'useraccesshub' ),
			'break_glass'   => __( 'Your one-time login session ended after an hour.', 'useraccesshub' ),
			'not_hub'       => __( 'This account logs in through User Access Hub, so you were logged out. Use Log in with User Access Hub.', 'useraccesshub' ),
		);
	}

	/**
	 * Adds the refusal and the button above the form.
	 *
	 * @param string $message The page's message so far.
	 * @return string
	 */
	public static function message( $message ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a fixed message.
		$code     = isset( $_GET[ self::QUERY ] ) ? sanitize_key( wp_unslash( $_GET[ self::QUERY ] ) ) : '';
		$messages = self::messages();
		$html     = '';
		if ( isset( $messages[ $code ] ) ) {
			$refused = in_array( $code, array( 'ended', 'break_glass', 'not_hub' ), true ) ? '' : __( "You weren't logged in.", 'useraccesshub' ) . ' ';
			$html   .= '<div id="login_error" class="notice notice-error"><p>' . esc_html( $refused . $messages[ $code ] ) . '</p></div>';
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'login' === $action && Plugin::sign_in()->available() ) {
			$html .= self::button( self::return_to() );
		}
		return $html . $message;
	}

	/**
	 * The button.
	 *
	 * @param string|null $return_to A path to come back to.
	 * @return string
	 */
	public static function button( $return_to = null ) {
		return '<p class="useraccesshub-login"><a class="useraccesshub-login-button" href="' . esc_url( Sign_In::start_url( $return_to ) ) . '">'
			. '<svg viewBox="0 0 58 66" aria-hidden="true" focusable="false"><path fill="currentColor" fill-rule="evenodd" d="M29 -0.49 L58 16.26 L58 49.74 L29 66.49 L0 49.74 L0 16.26 Z M29 8.75 L50 20.88 L50 45.12 L29 57.25 L8 45.12 L8 20.88 Z M29 15.68 L44 24.34 L44 41.66 L29 50.32 L14 41.66 L14 24.34 Z M29 24.92 L36 28.96 L36 37.04 L29 41.08 L22 37.04 L22 28.96 Z"/></svg>'
			. esc_html__( 'Log in with User Access Hub', 'useraccesshub' ) . '</a></p>'
			. '<p class="useraccesshub-or">' . esc_html__( 'or log in with a password', 'useraccesshub' ) . '</p>';
	}

	/**
	 * Adds the button's styles.
	 *
	 * @return void
	 */
	public static function styles() {
		wp_enqueue_style( 'useraccesshub-login', plugins_url( 'includes/css/login.css', USERACCESSHUB_FILE ), array(), USERACCESSHUB_VERSION );
	}

	/**
	 * The page the login page was sent from, as a path on this site.
	 *
	 * @return string|null
	 */
	private static function return_to() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only a path to come back to.
		$redirect = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		if ( '' === $redirect || Site::origin_of( $redirect ) !== Site::origin() ) {
			return null;
		}
		$path  = (string) wp_parse_url( $redirect, PHP_URL_PATH );
		$query = (string) wp_parse_url( $redirect, PHP_URL_QUERY );
		$path  = '' === $query ? $path : $path . '?' . $query;
		return Settings::is_local_path( $path ) ? $path : null;
	}
}
