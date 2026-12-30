<?php
/**
 * Tests for keeping linked accounts to the hub's sessions.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Accounts;
use UserAccessHub\Logouts;
use UserAccessHub\Session_Guard;
use UserAccessHub\Sessions;
use UserAccessHub\Settings;

/**
 * Session_Guard.
 */
class Test_Session_Guard extends TestCase {

	const SUB = 'uahu_01jfakeperson000000000000a';

	/**
	 * A linked account.
	 *
	 * @var \WP_User
	 */
	private $user;

	/**
	 * Makes a linked editor.
	 */
	public function set_up() {
		parent::set_up();
		Session_Guard::reset();
		$this->user = self::factory()->user->create_and_get(
			array(
				'role'       => 'editor',
				'user_login' => 'robin',
				'user_pass'  => 'known-password',
			)
		);
		update_user_meta( $this->user->ID, Accounts::META_SUB, self::SUB );
	}

	/**
	 * Tidies the cookie and the guard.
	 */
	public function tear_down() {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		Session_Guard::reset();
		parent::tear_down();
	}

	/**
	 * Makes a session with a mark, and its logged-in cookie.
	 *
	 * @param array<string, mixed>|null $mark The mark, or none.
	 * @return string The session token.
	 */
	private function session( $mark ) {
		$attach = static function ( $session ) use ( $mark ) {
			if ( null !== $mark ) {
				$session[ Sessions::KEY ] = $mark;
			}
			return $session;
		};
		add_filter( 'attach_session_information', $attach );
		$token = \WP_Session_Tokens::get_instance( $this->user->ID )->create( time() + DAY_IN_SECONDS );
		remove_filter( 'attach_session_information', $attach );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->user->ID, time() + DAY_IN_SECONDS, 'logged_in', $token );
		return $token;
	}

	/**
	 * Who WordPress decides is logged in for this request.
	 *
	 * @return int|false
	 */
	private function current() {
		Session_Guard::reset();
		return apply_filters( 'determine_current_user', false );
	}

	/**
	 * A hub session works for the Login tab's length, then ends.
	 */
	public function test_hub_session() {
		$token = $this->session(
			array(
				'sso' => self::NOW,
				'sub' => self::SUB,
			)
		);
		$this->assertSame( $this->user->ID, $this->current() );

		$this->advance( Settings::session_lifetime() + 1 );
		$this->assertFalse( $this->current() );
		$this->assertNull( \WP_Session_Tokens::get_instance( $this->user->ID )->get( $token ) );
	}

	/**
	 * A session from before everyone was logged out ends; break-glass and
	 * later ones don't.
	 */
	public function test_logged_out() {
		$before = self::NOW - 100;
		$mark   = array(
			'sso' => self::NOW,
			'sub' => self::SUB,
		);
		$old    = array_merge( $mark, array( 'iat' => $before ) );
		$later  = array_merge( $mark, array( 'iat' => $before + 1 ) );
		// The time alone, as if the message missed the session.
		update_option( Logouts::OPTION, $before, false );
		$this->session( $mark );
		$this->assertFalse( $this->current() );
		$this->session( $old );
		$this->assertFalse( $this->current() );
		$this->assertSame( 'ended', Session_Guard::problem( $old, self::SUB ) );
		$this->session( $later );
		$this->assertSame( $this->user->ID, $this->current() );
		$this->session( array( 'break_glass' => self::NOW - 200 ) );
		$this->assertSame( $this->user->ID, $this->current() );
	}

	/**
	 * A session the hub didn't make is ended: from before conversion, or a
	 * hub session for someone else's sub.
	 */
	public function test_other_sessions() {
		$this->session( null );
		$this->assertFalse( $this->current() );
		$this->session(
			array(
				'sso' => self::NOW,
				'sub' => 'uahu_01jsomeoneelse000000000000',
			)
		);
		$this->assertFalse( $this->current() );
	}

	/**
	 * Break-glass lasts an hour.
	 */
	public function test_break_glass() {
		$this->session( array( 'break_glass' => self::NOW ) );
		$this->assertSame( $this->user->ID, $this->current() );
		$this->advance( HOUR_IN_SECONDS + 1 );
		$this->assertFalse( $this->current() );
		$this->assertSame( 'break_glass', Session_Guard::problem( array( 'break_glass' => self::NOW ), self::SUB ) );
	}

	/**
	 * Blocked accounts are out, whatever the session.
	 */
	public function test_blocked() {
		$this->session(
			array(
				'sso' => self::NOW,
				'sub' => self::SUB,
			)
		);
		update_user_meta( $this->user->ID, Accounts::META_BLOCKED, self::NOW );
		$this->assertFalse( $this->current() );
	}

	/**
	 * A linked account authenticated without a session is refused; other
	 * accounts aren't touched.
	 */
	public function test_without_a_session() {
		Session_Guard::reset();
		$this->assertFalse( Session_Guard::check( $this->user->ID ) );

		$other = self::factory()->user->create();
		$this->assertSame( $other, Session_Guard::check( $other ) );
		$this->assertFalse( Session_Guard::check( false ) );
	}

	/**
	 * Passwords, password resets and application passwords are closed to
	 * linked accounts, and only to them.
	 */
	public function test_known_ways_in() {
		$result = wp_authenticate( 'robin', 'known-password' );
		$this->assertWPError( $result );
		$this->assertSame( 'useraccesshub_linked', $result->get_error_code() );
		$this->assertSame( 'useraccesshub_linked', wp_authenticate( 'robin', 'wrong' )->get_error_code() );
		$this->assertSame( 'useraccesshub_linked', wp_authenticate( $this->user->user_email, 'wrong' )->get_error_code() );

		$this->assertFalse( apply_filters( 'allow_password_reset', true, $this->user->ID ) );
		$this->assertFalse( apply_filters( 'wp_is_application_passwords_available_for_user', true, $this->user ) );

		$other = self::factory()->user->create_and_get( array( 'user_pass' => 'other-password' ) );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( $other->user_login, 'other-password' ) );
		$this->assertTrue( apply_filters( 'allow_password_reset', true, $other->ID ) );
		$this->assertTrue( apply_filters( 'wp_is_application_passwords_available_for_user', true, $other ) );
	}
}
