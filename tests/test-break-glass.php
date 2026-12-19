<?php
/**
 * Tests for one-time login links.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Accounts;
use UserAccessHub\Break_Glass;
use UserAccessHub\Cli;
use UserAccessHub\Session_Guard;
use UserAccessHub\Sessions;
use UserAccessHub\Sign_In_Refused;

/**
 * Break_Glass and wp uah login-link.
 */
class Test_Break_Glass extends TestCase {

	/**
	 * A linked editor.
	 *
	 * @var \WP_User
	 */
	private $user;

	/**
	 * Makes a linked editor.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'send_auth_cookies', '__return_false' );
		$this->user = self::factory()->user->create_and_get(
			array(
				'role'       => 'editor',
				'user_login' => 'robin',
				'user_email' => 'robin@example.com',
			)
		);
		update_user_meta( $this->user->ID, Accounts::META_SUB, 'uahu_01jfakeperson000000000000a' );
	}

	/**
	 * The link's user and key.
	 *
	 * @param string $url The link.
	 * @return array{0: string, 1: string}
	 */
	private function parts( $url ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( Break_Glass::ACTION, $query['action'] );
		return array( $query['uah_user'], $query['uah_token'] );
	}

	/**
	 * A link works once, keeps only a hash and starts a break-glass session
	 * of an hour.
	 */
	public function test_link_works_once() {
		list( $user, $key ) = $this->parts( Break_Glass::create( $this->user ) );
		$this->assertStringNotContainsString( $key, (string) wp_json_encode( get_user_meta( $this->user->ID, Break_Glass::META, true ) ) );
		$this->assertNull( Break_Glass::check( $user, 'wrong' ) );
		$this->assertSame( $this->user->ID, Break_Glass::check( $user, $key )->ID );

		$this->assertSame( $this->user->ID, Break_Glass::use_link( $user, $key )->ID );
		$this->assertSame( $this->user->ID, get_current_user_id() );
		$sessions = array_values( \WP_Session_Tokens::get_instance( $this->user->ID )->get_all() );
		$this->assertCount( 1, $sessions );
		$this->assertSame( array( 'break_glass' => self::NOW ), $sessions[0][ Sessions::KEY ] );
		$this->assertNull( Session_Guard::problem( $sessions[0][ Sessions::KEY ], 'uahu_01jfakeperson000000000000a' ) );

		$this->assertNull( Break_Glass::use_link( $user, $key ) );
	}

	/**
	 * Links last 15 minutes, and a new one replaces the old.
	 */
	public function test_expiry_and_replacement() {
		list( $user, $old ) = $this->parts( Break_Glass::create( $this->user ) );
		list( , $new )      = $this->parts( Break_Glass::create( $this->user ) );
		$this->assertNull( Break_Glass::check( $user, $old ) );
		$this->advance( Break_Glass::LIFETIME );
		$this->assertNull( Break_Glass::check( $user, $new ) );
	}

	/**
	 * Accounts removed in the hub get no link.
	 */
	public function test_blocked() {
		list( $user, $key ) = $this->parts( Break_Glass::create( $this->user ) );
		update_user_meta( $this->user->ID, Accounts::META_BLOCKED, self::NOW );
		$this->assertNull( Break_Glass::check( $user, $key ) );
		$this->expectException( Sign_In_Refused::class );
		Break_Glass::create( $this->user );
	}

	/**
	 * The command finds accounts by ID, email or username.
	 */
	public function test_find_user() {
		foreach ( array( (string) $this->user->ID, 'robin@example.com', 'robin' ) as $name ) {
			$this->assertSame( $this->user->ID, Cli::user( $name )->ID );
		}
		$this->assertNull( Cli::user( 'nobody' ) );
	}
}
