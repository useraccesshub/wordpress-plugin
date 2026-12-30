<?php
/**
 * Tests for logging in through the hub.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Accounts;
use UserAccessHub\Login_Page;
use UserAccessHub\Logouts;
use UserAccessHub\Origins;
use UserAccessHub\Plugin;
use UserAccessHub\Sessions;
use UserAccessHub\Sign_In;
use UserAccessHub\Sign_In_Refused;

/**
 * Sign_In, Accounts and the login and sso endpoints.
 */
class Test_Sign_In extends TestCase {

	const ORIGIN = 'http://example.org';

	/**
	 * The hub.
	 *
	 * @var Fake_Hub
	 */
	private $hub;

	/**
	 * Connects the site and this address to a fake hub.
	 */
	public function set_up() {
		parent::set_up();
		$this->hub = ( new Fake_Hub() )->listen();
		Fake_Hub::connect();
		( new Origins() )->add( self::ORIGIN );
		Plugin::replace( array( 'connection' => Fake_Hub::connection() ) );
		add_filter( 'send_auth_cookies', '__return_false' );
		unset( $_COOKIE[ Sign_In::COOKIE ] );
	}

	/**
	 * Starts a login and returns the query sent to the hub.
	 *
	 * @param string|null $return_to The path to come back to.
	 * @return array<string, string>
	 */
	private function start( $return_to = null ) {
		$start = Plugin::sign_in()->start( $return_to );
		$this->assertStringStartsWith( Fake_Hub::WWW . '/sso?', $start['url'] );
		parse_str( (string) wp_parse_url( $start['url'], PHP_URL_QUERY ), $query );
		$this->assertSame( $start['state'], $query['state'] );
		return $query;
	}

	/**
	 * The hub's token for a person, answering a start.
	 *
	 * @param array<string, string> $query  The start's query.
	 * @param array<string, mixed>  $claims The person's claims.
	 * @return string
	 */
	private function token( array $query, array $claims ) {
		return $this->hub->sign(
			Fake_Hub::claims(
				self::ORIGIN,
				array_merge(
					array(
						'nonce'          => $query['nonce'],
						'sub'            => 'uahu_01jfakeperson000000000000a',
						'email'          => 'robin@example.com',
						'email_verified' => true,
						'name'           => 'Robin Park',
						'roles'          => array( 'editor' ),
						'version'        => 1,
					),
					$claims
				)
			),
			'uah-sso+jwt'
		);
	}

	/**
	 * Starts and finishes a login.
	 *
	 * @param array<string, mixed> $claims The person's claims.
	 * @return array{user: \WP_User, return_to: string, sub: string, iat: int}
	 */
	private function log_in( array $claims = array() ) {
		$query = $this->start();
		return Plugin::sign_in()->finish( $query['state'], $query['state'], $this->token( $query, $claims ) );
	}

	/**
	 * Asserts a login is refused, and why.
	 *
	 * @param string   $reason The reason.
	 * @param callable $login  The login.
	 * @return void
	 */
	private function assertRefused( $reason, callable $login ) {
		try {
			$login();
		} catch ( Sign_In_Refused $e ) {
			$this->assertSame( $reason, $e->reason, $e->getMessage() );
			return;
		}
		$this->fail( "The login should have been refused ($reason)." );
	}

	/**
	 * A first login creates the account with the managed roles from the
	 * token.
	 */
	public function test_first_login_creates_the_account() {
		$query = $this->start( '/sample-page/?x=1' );
		$this->assertSame( Fake_Hub::SITE, $query['site'] );
		$this->assertSame( self::ORIGIN, $query['origin'] );
		$this->assertSame( '/sample-page/?x=1', $query['return_to'] );

		$result = Plugin::sign_in()->finish( $query['state'], $query['state'], $this->token( $query, array( 'roles' => array( 'editor', 'administrator' ) ) ) );
		$user   = $result['user'];
		$this->assertSame( '/sample-page/?x=1', $result['return_to'] );
		$this->assertSame( 'Robin Park', $user->user_login );
		$this->assertSame( 'Robin Park', $user->display_name );
		$this->assertSame( 'robin@example.com', $user->user_email );
		// Administrator isn't managed, so the hub can't give it.
		$this->assertSame( array( 'editor' ), array_values( $user->roles ) );
		$this->assertSame( 'uahu_01jfakeperson000000000000a', get_user_meta( $user->ID, Accounts::META_SUB, true ) );

		// The same person again finds the same account.
		$this->assertSame( $user->ID, $this->log_in()['user']->ID );
	}

	/**
	 * Return paths must be on this site; otherwise the Login tab's.
	 */
	public function test_return_to() {
		foreach ( array( null, '//evil.test/', 'https://evil.test/', '/\\evil', '/a b' ) as $path ) {
			$this->assertSame( '/wp-admin/', Sign_In::return_to( $path ) );
		}
		$this->assertSame( '/wp-admin/edit.php', Sign_In::return_to( '/wp-admin/edit.php' ) );
	}

	/**
	 * An existing account with the email converts, administrators too: a
	 * new password, no application passwords, no old sessions; roles the
	 * hub doesn't manage stay.
	 */
	public function test_conversion() {
		$admin = self::factory()->user->create_and_get(
			array(
				'role'       => 'administrator',
				'user_email' => 'robin@example.com',
				'user_pass'  => 'old-password',
			)
		);
		$admin->add_role( 'subscriber' );
		$session = \WP_Session_Tokens::get_instance( $admin->ID );
		$session->create( self::NOW + DAY_IN_SECONDS );
		if ( class_exists( 'WP_Application_Passwords' ) ) {
			\WP_Application_Passwords::create_new_application_password( $admin->ID, array( 'name' => 'Old' ) );
		}

		$user = $this->log_in( array( 'roles' => array( 'author' ) ) )['user'];
		$this->assertSame( $admin->ID, $user->ID );
		$this->assertFalse( wp_check_password( 'old-password', get_userdata( $admin->ID )->user_pass, $admin->ID ) );
		$this->assertSame( array(), $session->get_all() );
		if ( class_exists( 'WP_Application_Passwords' ) ) {
			$this->assertSame( array(), \WP_Application_Passwords::get_user_application_passwords( $admin->ID ) );
		}
		$user = get_userdata( $admin->ID );
		$this->assertEqualsCanonicalizing( array( 'administrator', 'author' ), array_values( $user->roles ) );
	}

	/**
	 * An account with the email already linked to someone else.
	 */
	public function test_conflict() {
		$other = self::factory()->user->create( array( 'user_email' => 'robin@example.com' ) );
		update_user_meta( $other, Accounts::META_SUB, 'uahu_01jsomeoneelse000000000000' );
		$this->assertRefused(
			'conflict',
			function () {
				$this->log_in();
			}
		);
	}

	/**
	 * The state must match the cookie, and is used once; the nonce must
	 * match; the token must pass its checks.
	 */
	public function test_state_and_token_checks() {
		$query = $this->start();
		$token = $this->token( $query, array() );
		$this->assertRefused(
			'expired',
			static function () use ( $query, $token ) {
				Plugin::sign_in()->finish( $query['state'], 'other', $token );
			}
		);
		$this->assertRefused(
			'expired',
			static function () use ( $query, $token ) {
				Plugin::sign_in()->finish( $query['state'], null, $token );
			}
		);

		$query = $this->start();
		$this->assertRefused(
			'invalid',
			function () use ( $query ) {
				Plugin::sign_in()->finish( $query['state'], $query['state'], $this->token( $query, array( 'nonce' => 'other' ) ) );
			}
		);
		// The state went with the failed attempt.
		$this->assertRefused(
			'expired',
			function () use ( $query ) {
				Plugin::sign_in()->finish( $query['state'], $query['state'], $this->token( $query, array() ) );
			}
		);

		$query = $this->start();
		$this->advance( Sign_In::LIFETIME + 1 );
		$this->assertRefused(
			'expired',
			function () use ( $query ) {
				Plugin::sign_in()->finish( $query['state'], $query['state'], $this->token( $query, array() ) );
			}
		);
	}

	/**
	 * Logins are refused where the site or this address isn't connected.
	 */
	public function test_not_connected() {
		( new Origins() )->clear();
		$this->assertRefused(
			'unregistered',
			function () {
				$this->start();
			}
		);
		$this->assertFalse( Plugin::sign_in()->available() );
		delete_option( 'useraccesshub_site_id' );
		$this->assertRefused(
			'not_connected',
			function () {
				$this->start();
			}
		);
	}

	/**
	 * Removal blocks; only a newer token unblocks; the changes in a token
	 * are applied in order of version.
	 */
	public function test_removal_and_versions() {
		$user = $this->log_in( array( 'version' => 3 ) )['user'];

		$accounts = Plugin::accounts();
		$this->assertTrue(
			$accounts->apply_change(
				array(
					'sub'     => 'uahu_01jfakeperson000000000000a',
					'version' => 4,
					'blocked' => true,
				)
			)
		);
		$this->assertTrue( $accounts->is_blocked( $user->ID ) );
		$this->assertSame( array(), get_userdata( $user->ID )->roles );
		// An older change can't undo it.
		$this->assertFalse(
			$accounts->apply_change(
				array(
					'sub'     => 'uahu_01jfakeperson000000000000a',
					'version' => 3,
					'roles'   => array( 'editor' ),
				)
			)
		);

		// A token from before the removal is refused.
		$this->assertRefused(
			'removed',
			function () {
				$this->log_in( array( 'version' => 3 ) );
			}
		);
		// Given access again: the newer token unblocks.
		$user = $this->log_in( array( 'version' => 5 ) )['user'];
		$this->assertFalse( $accounts->is_blocked( $user->ID ) );
		$this->assertSame( array( 'editor' ), array_values( $user->roles ) );
	}

	/**
	 * A token's waiting changes are applied first, to other people too.
	 */
	public function test_piggybacked_changes() {
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_user_meta( $other, Accounts::META_SUB, 'uahu_01jfakeperson000000000000b' );
		$this->log_in(
			array(
				'changes' => array(
					array(
						'sub'     => 'uahu_01jfakeperson000000000000b',
						'version' => 2,
						'blocked' => true,
					),
				),
			)
		);
		$this->assertTrue( Plugin::accounts()->is_blocked( $other ) );
	}

	/**
	 * Without a managed role there's nothing to log in as.
	 */
	public function test_no_role() {
		$this->assertRefused(
			'no_role',
			function () {
				$this->log_in( array( 'roles' => array() ) );
			}
		);
	}

	/**
	 * An emergency stop: from the token, or already known.
	 */
	public function test_logged_out() {
		// A stop this site wasn't told about comes with the next login.
		$this->log_in( array( 'logout_before' => self::NOW - 1 ) );
		$this->assertTrue( Logouts::covers( self::NOW - 1 ) );
		$this->assertFalse( Logouts::covers( self::NOW ), "The new login isn't ended." );
		// One that isn't valid is ignored.
		$this->log_in( array( 'logout_before' => self::NOW + 9999 ) );
		$this->assertFalse( Logouts::covers( self::NOW ) );

		// A token from just before the stop is no use after it.
		Logouts::apply( self::NOW, self::NOW );
		$this->assertRefused(
			'logged_out',
			function () {
				$this->log_in( array() );
			}
		);
		$this->assertArrayHasKey( 'logged_out', Login_Page::messages() );
		$this->advance( 1 );
		$this->log_in( array( 'iat' => self::NOW + 1 ) );
	}

	/**
	 * The endpoints: login sets the cookie and goes to the hub; sso logs in
	 * with a marked session and goes back.
	 */
	public function test_endpoints() {
		$request = new \WP_REST_Request( 'GET', '/useraccesshub/v1/login' );
		$request->set_param( 'return_to', '/sample-page/' );
		$response = rest_do_request( $request );
		$this->assertSame( 302, $response->get_status() );
		$location = $response->get_headers()['Location'];
		$this->assertStringStartsWith( Fake_Hub::WWW . '/sso?', $location );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$this->assertSame( $query['state'], $_COOKIE[ Sign_In::COOKIE ] );

		$request = new \WP_REST_Request( 'POST', '/useraccesshub/v1/sso' );
		$request->set_body_params(
			array(
				'token'     => $this->token( $query, array() ),
				'state'     => $query['state'],
				'return_to' => '/ignored/',
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 302, $response->get_status() );
		// The return path stored with the state, not the posted one.
		$this->assertSame( self::ORIGIN . '/sample-page/', $response->get_headers()['Location'] );
		$this->assertSame( '', $_COOKIE[ Sign_In::COOKIE ] );
		$user = wp_get_current_user();
		$this->assertSame( 'robin@example.com', $user->user_email );
		$sessions = array_values( \WP_Session_Tokens::get_instance( $user->ID )->get_all() );
		$this->assertCount( 1, $sessions );
		$this->assertSame(
			array(
				'sso' => self::NOW,
				'sub' => 'uahu_01jfakeperson000000000000a',
				'iat' => self::NOW,
			),
			$sessions[0][ Sessions::KEY ]
		);
		// WordPress times sessions by the real clock.
		$this->assertEqualsWithDelta( time() + 12 * HOUR_IN_SECONDS, $sessions[0]['expiration'], 60 );

		// The same post again is refused: the state was used.
		wp_set_current_user( 0 );
		$_COOKIE[ Sign_In::COOKIE ] = $query['state'];
		$response                   = rest_do_request( $request );
		$this->assertSame( 302, $response->get_status() );
		$this->assertStringContainsString( 'useraccesshub=expired', $response->get_headers()['Location'] );
	}

	/**
	 * The login page shows the button only when connected here, and only
	 * the fixed messages.
	 */
	public function test_login_page() {
		$html = Login_Page::message( '' );
		$this->assertStringContainsString( 'Log in with User Access Hub', $html );
		$this->assertStringContainsString( '?rest_route=/useraccesshub/v1/login', $html );

		$_GET[ Login_Page::QUERY ] = 'removed';
		$this->assertStringContainsString( 'You weren&#039;t logged in. Your access to this site was removed in User Access Hub.', Login_Page::message( '' ) );
		$_GET[ Login_Page::QUERY ] = '<script>';
		$this->assertStringNotContainsString( 'login_error', Login_Page::message( '' ) );

		( new Origins() )->clear();
		$this->assertStringNotContainsString( 'Log in with User Access Hub', Login_Page::message( '' ) );
	}
}
