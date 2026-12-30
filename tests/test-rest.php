<?php
/**
 * Tests for the hub's signed requests.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Accounts;
use UserAccessHub\Base64url;
use UserAccessHub\Logouts;
use UserAccessHub\Managed_Roles;
use UserAccessHub\Packages;
use UserAccessHub\Plugin;
use UserAccessHub\Rest;
use UserAccessHub\Sessions;

/**
 * Rest: verify, roles, notifications, packages and logout.
 */
class Test_Rest extends TestCase {

	const ORIGIN = 'http://example.org';
	const SUB    = 'uahu_01jfakeperson000000000000a';

	/**
	 * The hub.
	 *
	 * @var Fake_Hub
	 */
	private $hub;

	/**
	 * The request URI before the test.
	 *
	 * @var string|null
	 */
	private $request_uri;

	/**
	 * Connects the site to a fake hub.
	 */
	public function set_up() {
		parent::set_up();
		$this->hub = ( new Fake_Hub() )->listen();
		Fake_Hub::connect();
		Plugin::replace( array( 'connection' => Fake_Hub::connection() ) );
		$this->request_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
	}

	/**
	 * Puts the request URI back.
	 */
	public function tear_down() {
		$_SERVER['REQUEST_URI'] = $this->request_uri;
		parent::tear_down();
	}

	/**
	 * Sends a signed request from the hub.
	 *
	 * @param string               $route  The endpoint.
	 * @param array<string, mixed> $body   The body.
	 * @param string               $typ    The token's type.
	 * @param array<string, mixed> $claims Other claims.
	 * @return \WP_REST_Response
	 */
	private function send( $route, array $body, $typ, array $claims = array() ) {
		$json                   = array() === $body ? '{}' : (string) wp_json_encode( $body );
		$target                 = '/?rest_route=/useraccesshub/v1/' . $route;
		$token                  = $this->hub->sign(
			Fake_Hub::claims(
				self::ORIGIN,
				array_merge(
					array(
						'htm' => 'POST',
						'htu' => $target,
						'bh'  => Base64url::encode( hash( 'sha256', $json, true ) ),
					),
					$claims
				)
			),
			$typ
		);
		$_SERVER['REQUEST_URI'] = $target;
		$request                = new \WP_REST_Request( 'POST', '/useraccesshub/v1/' . $route );
		$request->set_header( 'Authorization', 'Bearer ' . $token );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $json );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Verification answers with the site and the nonce.
	 */
	public function test_verify() {
		$response = $this->send( 'verify', array( 'nonce' => 'n-123' ), 'uah-verify+jwt' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'site'  => Fake_Hub::SITE,
				'nonce' => 'n-123',
			),
			$response->get_data()
		);
		$this->assertSame( 400, $this->send( 'verify', array(), 'uah-verify+jwt' )->get_status() );
	}

	/**
	 * Each endpoint takes one token type, for its own target; a site
	 * connected as another site says it isn't connected.
	 */
	public function test_tokens() {
		$this->assertSame( 401, $this->send( 'verify', array( 'nonce' => 'n' ), 'uah-roles+jwt' )->get_status() );
		$this->assertSame( 401, $this->send( 'roles', array(), 'uah-roles+jwt', array( 'htu' => '/?rest_route=/useraccesshub/v1/packages' ) )->get_status() );
		$response = $this->send( 'roles', array(), 'uah-roles+jwt', array( 'site' => 'uahs_01jsomeothersite00000000000' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'not_connected', $response->get_data()['error'] );
	}

	/**
	 * The managed roles, with administrator marked admin-level.
	 */
	public function test_roles() {
		( new Managed_Roles() )->save( array( 'editor', 'administrator' ) );
		$response = $this->send( 'roles', array(), 'uah-roles+jwt' );
		$this->assertSame( 200, $response->get_status() );
		$roles = $response->get_data()['roles'];
		$this->assertSame( array( 'administrator', 'editor' ), wp_list_pluck( $roles, 'machine_name' ) );
		$this->assertTrue( $roles[0]['admin_level'] );
		$this->assertFalse( $roles[1]['admin_level'] );
		$this->assertSame( self::NOW, ( new Managed_Roles() )->last_read() );
	}

	/**
	 * An emergency stop ends the sessions the hub made, and only those.
	 */
	public function test_logout() {
		$linked = self::factory()->user->create( array( 'role' => 'editor' ) );
		$gone   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$local  = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_user_meta( $linked, Accounts::META_SUB, self::SUB );
		update_user_meta( $gone, Accounts::META_SUB, 'uahu_01jfakeperson000000000000b' );
		$before = self::NOW - 10;
		// The site's own clock (sso) is an hour out, which doesn't matter.
		$mark = array(
			'sso' => self::NOW + 3600,
			'sub' => self::SUB,
		);
		$hub  = static function ( $iat ) use ( $mark ) {
			return array( Sessions::KEY => array_merge( $mark, array( 'iat' => $iat ) ) );
		};
		update_user_meta(
			$linked,
			'session_tokens',
			array(
				'before'  => $hub( $before - 1 ),
				'same'    => $hub( $before ),
				'after'   => $hub( $before + 1 ),
				'unknown' => array( Sessions::KEY => $mark ),
				'glass'   => array( Sessions::KEY => array( 'break_glass' => self::NOW - 60 ) ),
			)
		);
		update_user_meta( $gone, 'session_tokens', array( 'before' => $hub( $before - 1 ) ) );
		update_user_meta( $local, 'session_tokens', array( 'before' => $hub( $before - 1 ) ) );

		foreach ( array( null, 'soon', 0, -1, 1.5, array(), self::NOW + 3600 ) as $bad ) {
			$this->assertSame( 400, $this->send( 'logout', array( 'before' => $bad ), 'uah-logout+jwt' )->get_status() );
		}
		$this->assertSame( 401, $this->send( 'logout', array( 'before' => $before ), 'uah-notify+jwt' )->get_status() );
		$this->assertFalse( Logouts::covers( 1 ), 'Nothing until the hub says so.' );
		$this->assertFalse( Logouts::covers( null ) );

		$response = $this->send( 'logout', array( 'before' => $before ), 'uah-logout+jwt' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'ended' => 4 ), $response->get_data() );
		$this->assertSame( array( 'after', 'glass' ), array_keys( get_user_meta( $linked, 'session_tokens', true ) ) );
		$this->assertSame( '', get_user_meta( $gone, 'session_tokens', true ) );
		$this->assertSame( array( 'before' ), array_keys( get_user_meta( $local, 'session_tokens', true ) ), "Accounts that aren't linked are left alone." );
		$this->assertSame( array( 'editor' ), get_userdata( $linked )->roles );

		// Repeated and earlier messages end nothing more.
		$this->assertSame( array( 'ended' => 0 ), $this->send( 'logout', array( 'before' => $before ), 'uah-logout+jwt' )->get_data() );
		$this->assertSame( array( 'ended' => 0 ), $this->send( 'logout', array( 'before' => $before - 500 ), 'uah-logout+jwt' )->get_data() );
		$this->assertTrue( Logouts::covers( $before ), "An earlier time doesn't replace a later one." );
		$this->assertTrue( Logouts::covers( null ), "A session that doesn't say when." );
		$this->assertFalse( Logouts::covers( $before + 1 ) );
		// Read from the database, whatever a cache says.
		wp_cache_set( Logouts::OPTION, 1, 'options' );
		$this->assertTrue( Logouts::covers( $before ) );
	}

	/**
	 * Sessions another plugin keeps elsewhere are left to the guard.
	 */
	public function test_logout_other_storage() {
		$other = static function () {
			return 'Some_Other_Session_Tokens';
		};
		add_filter( 'session_token_manager', $other );
		$response = $this->send( 'logout', array( 'before' => self::NOW ), 'uah-logout+jwt' );
		remove_filter( 'session_token_manager', $other );
		$this->assertSame( array( 'ended' => 0 ), $response->get_data() );
		$this->assertTrue( Logouts::covers( self::NOW ) );
	}

	/**
	 * Notifications apply each change once, in version order.
	 */
	public function test_notifications() {
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		update_user_meta( $user, Accounts::META_SUB, self::SUB );
		update_user_meta( $user, Accounts::META_VERSION, 1 );
		$response = $this->send(
			'notifications',
			array(
				'changes' => array(
					array(
						'sub'     => self::SUB,
						'version' => 2,
						'roles'   => array( 'editor' ),
					),
					array(
						'sub'     => self::SUB,
						'version' => 2,
						'roles'   => array( 'author' ),
					),
					array(
						'sub'     => 'uahu_01jnobodyhere0000000000000',
						'version' => 1,
						'blocked' => true,
					),
				),
			),
			'uah-notify+jwt'
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'received' => 3,
				'applied'  => 1,
			),
			$response->get_data()
		);
		$this->assertSame( array( 'editor' ), array_values( get_userdata( $user )->roles ) );

		$this->assertSame( 400, $this->send( 'notifications', array( 'changes' => array( 'a' => array() ) ), 'uah-notify+jwt' )->get_status() );
	}

	/**
	 * The package report: core, active plugins, active theme.
	 */
	public function test_packages() {
		$response = $this->send( 'packages', array(), 'uah-packages+jwt' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'wordpress', $data['platform'] );
		$this->assertSame( get_bloginfo( 'version' ), $data['platform_version'] );
		$this->assertSame( 'core', $data['packages'][0]['type'] );
		$this->assertSame( 'wordpress', $data['packages'][0]['name'] );
		$this->assertContains( 'theme', wp_list_pluck( $data['packages'], 'type' ) );
		foreach ( $data['packages'] as $package ) {
			$this->assertSame( array( 'name', 'type', 'version', 'custom' ), array_keys( $package ) );
		}
	}

	/**
	 * Update URI: only wordpress.org isn't custom; odd versions are sent
	 * as unknown rather than spoiling the report.
	 */
	public function test_custom_and_versions() {
		$this->assertFalse( Packages::custom( '' ) );
		$this->assertFalse( Packages::custom( false ) );
		$this->assertFalse( Packages::custom( 'https://wordpress.org/plugins/akismet/' ) );
		$this->assertFalse( Packages::custom( 'w.org/plugin/akismet' ) );
		$this->assertTrue( Packages::custom( 'https://updates.example.com/my-plugin' ) );
		$this->assertTrue( Packages::custom( 'false' ) );
		$this->assertSame( '1.2.3', Packages::version( ' 1.2.3 ' ) );
		$this->assertNull( Packages::version( 'v1.2' ) );
		$this->assertNull( Packages::version( '' ) );
	}

	/**
	 * Other plugins' REST authentication errors don't apply to this
	 * plugin's endpoints.
	 */
	public function test_authentication_errors() {
		$error                                   = new \WP_Error( 'rest_forbidden', 'No.' );
		$GLOBALS['wp']->query_vars['rest_route'] = '/useraccesshub/v1/roles';
		$this->assertNull( Rest::authentication_errors( $error ) );
		$GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/users';
		$this->assertSame( $error, Rest::authentication_errors( $error ) );
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
	}
}
