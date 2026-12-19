<?php
/**
 * Base class for the plugin's tests.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Clock;
use UserAccessHub\Plugin;

/**
 * What every test shares: a fixed clock, and fresh shared objects.
 */
abstract class TestCase extends TestCase_Base {

	/**
	 * A time to start each test at.
	 *
	 * @var int
	 */
	const NOW = 1800000000;

	/**
	 * Sets the clock and forgets the shared objects.
	 */
	public function set_up() {
		parent::set_up();
		Clock::set( self::NOW );
		Plugin::replace();
	}

	/**
	 * Puts the clock back.
	 */
	public function tear_down() {
		$_POST    = array();
		$_GET     = array();
		$_REQUEST = array();
		// Older WordPress test cases keep the admin screen between tests.
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resetting it, as newer test cases do.
		Clock::set( null );
		Plugin::replace();
		parent::tear_down();
	}

	/**
	 * Runs code that redirects, and returns where to.
	 *
	 * @param callable $code The code.
	 * @return string
	 */
	protected function redirect_from( callable $code ) {
		$throw = static function ( $location ) {
			throw new Redirected( $location );
		};
		add_filter( 'wp_redirect', $throw, 1000 );
		try {
			$code();
		} catch ( Redirected $redirect ) {
			return $redirect->location;
		} finally {
			remove_filter( 'wp_redirect', $throw, 1000 );
		}
		$this->fail( 'Expected a redirect.' );
	}

	/**
	 * Posts a form to an admin-post.php handler, with its nonce.
	 *
	 * @param string               $action The form's action and nonce action.
	 * @param array<string, mixed> $fields The fields.
	 * @return string Where it redirected to.
	 */
	protected function post_form( $action, array $fields = array() ) {
		// WordPress adds slashes to request data.
		$_POST    = wp_slash(
			array_merge(
				array(
					'action'   => $action,
					'_wpnonce' => wp_create_nonce( $action ),
				),
				$fields
			)
		);
		$_REQUEST = $_POST;
		return $this->redirect_from(
			static function () use ( $action ) {
				do_action( 'admin_post_' . $action );
			}
		);
	}

	/**
	 * Logs in a new administrator.
	 *
	 * @return int The user's ID.
	 */
	protected function log_in_admin() {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Moves the clock on.
	 *
	 * @param int $seconds How far.
	 * @return void
	 */
	protected function advance( $seconds ) {
		Clock::set( Clock::now() + $seconds );
	}
}
