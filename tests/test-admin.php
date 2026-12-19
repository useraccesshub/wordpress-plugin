<?php
/**
 * Tests for Settings › User Access Hub.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Admin;
use UserAccessHub\Connection;
use UserAccessHub\Connector;
use UserAccessHub\Managed_Roles;
use UserAccessHub\Origins;
use UserAccessHub\Plugin;
use UserAccessHub\Settings;

/**
 * Admin.
 */
class Test_Admin extends TestCase {

	/**
	 * The hub.
	 *
	 * @var Fake_Hub
	 */
	private $hub;

	/**
	 * Uses a fake hub and registers the admin hooks.
	 */
	public function set_up() {
		parent::set_up();
		$this->hub = ( new Fake_Hub() )->listen();
		Plugin::replace( array( 'connection' => Fake_Hub::connection() ) );
		Admin::register();
		set_current_screen( 'settings_page_useraccesshub' );
	}

	/**
	 * Renders a tab.
	 *
	 * @param string $tab The tab.
	 * @return string
	 */
	private function render( $tab = 'connection' ) {
		$_GET['tab'] = $tab;
		ob_start();
		try {
			Admin::render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * The four states of the Connection tab.
	 */
	public function test_connection_states() {
		$admin = $this->log_in_admin();
		$html  = $this->render();
		$this->assertStringContainsString( 'Connect to User Access Hub', $html );
		$this->assertStringContainsString( 'non-production hub, https://api.hub.test', $html );

		$location = $this->post_form( 'useraccesshub_connect' );
		$this->assertStringStartsWith( Fake_Hub::WWW . '/connect?', $location );
		$html = $this->render();
		$this->assertStringContainsString( 'Waiting for approval', $html );
		$this->assertStringContainsString( 'Continue in User Access Hub', $html );

		Plugin::connector()->forget();
		Fake_Hub::connect();
		$html = $this->render();
		$this->assertStringContainsString( 'Connect this environment', $html );
		$this->assertStringContainsString( Fake_Hub::SITE, $html );

		( new Origins() )->add( 'http://example.org' );
		$html = $this->render();
		$this->assertStringContainsString( 'Run checks now', $html );
		$this->assertStringContainsString( 'Not yet. The hub checks that it can reach this address.', $html );
		$this->assertSame( $admin, get_current_user_id() );
	}

	/**
	 * The callback connects, and the next page says so once.
	 */
	public function test_callback() {
		$admin = $this->log_in_admin();
		$url   = Plugin::connector()->start( $admin );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->hub->routes['POST /v1/connect/exchange'] = static function () {
			return Fake_Hub::response(
				200,
				(string) wp_json_encode(
					array(
						'site'        => Fake_Hub::SITE,
						'environment' => 'uahe_x',
						'group'       => 'uahg_x',
						'issuer'      => Fake_Hub::HUB,
						'keys_url'    => Fake_Hub::HUB . '/v1/hub/keys',
						'hub_url'     => Fake_Hub::WWW . '/hub/uahg_x/sites/' . Fake_Hub::SITE,
					)
				)
			);
		};
		$_GET     = array(
			'action' => Connector::CALLBACK_ACTION,
			'code'   => 'uahc_good',
			'state'  => $query['state'],
		);
		$location = $this->redirect_from(
			static function () {
				do_action( 'admin_post_' . Connector::CALLBACK_ACTION );
			}
		);
		$this->assertSame( Admin::url(), $location );
		$this->assertSame( Fake_Hub::SITE, get_option( Connection::OPTION_SITE_ID ) );
		// The checks ran straight away.
		$this->assertCount( 1, $this->hub->requests_to( '/v1/hub/keys' ) );

		$html = $this->render();
		$this->assertStringContainsString( 'Give people access in User Access Hub', $html );
		$this->assertStringNotContainsString( 'Give people access in User Access Hub', $this->render() );
	}

	/**
	 * Ticking administrator asks first.
	 */
	public function test_roles_confirmation() {
		$this->log_in_admin();
		$location = $this->post_form( 'useraccesshub_roles', array( 'roles' => array( 'editor', 'administrator' ) ) );
		$this->assertStringContainsString( 'confirm=administrator', $location );
		$this->assertNotContains( 'administrator', Plugin::managed_roles()->ids() );
		$_GET['confirm'] = 'administrator';
		$this->assertStringContainsString( 'Save anyway', $this->render( 'roles' ) );

		$this->post_form(
			'useraccesshub_roles',
			array(
				'roles'   => array( 'editor', 'administrator' ),
				'confirm' => '1',
			)
		);
		$this->assertSame( array( 'administrator', 'editor' ), Plugin::managed_roles()->ids() );

		// Unticking needs no confirmation, nor does keeping it ticked.
		$this->post_form( 'useraccesshub_roles', array( 'roles' => array( 'administrator' ) ) );
		$this->assertSame( array( 'administrator' ), Plugin::managed_roles()->ids() );
		$this->post_form( 'useraccesshub_roles', array() );
		$this->assertSame( array(), Plugin::managed_roles()->ids() );
		$this->assertSame( array(), get_option( Managed_Roles::OPTION ) );
	}

	/**
	 * The Login tab keeps only valid values.
	 */
	public function test_login_settings() {
		$this->log_in_admin();
		$this->post_form(
			'useraccesshub_login',
			array(
				'session_lifetime' => (string) DAY_IN_SECONDS,
				'redirect'         => '/members/',
			)
		);
		$this->assertSame( DAY_IN_SECONDS, Settings::session_lifetime() );
		$this->assertSame( '/members/', Settings::redirect() );

		foreach ( array( '//evil.test/', 'https://evil.test/', '/\\evil.test', 'members' ) as $redirect ) {
			$this->post_form(
				'useraccesshub_login',
				array(
					'session_lifetime' => (string) HOUR_IN_SECONDS,
					'redirect'         => $redirect,
				)
			);
			$this->assertSame( '/members/', Settings::redirect(), $redirect );
		}
		$this->post_form(
			'useraccesshub_login',
			array(
				'session_lifetime' => '12345',
				'redirect'         => '/',
			)
		);
		$this->assertSame( DAY_IN_SECONDS, Settings::session_lifetime() );
		$this->assertStringContainsString( 'wp uah login-link', $this->render( 'login' ) );
	}

	/**
	 * Only administrators get in, and forms need their nonce.
	 */
	public function test_access() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( \WPDieException::class );
		$this->render();
	}

	/**
	 * A form without its nonce is refused.
	 */
	public function test_nonce() {
		$this->log_in_admin();
		$_POST    = array(
			'action'   => 'useraccesshub_roles',
			'_wpnonce' => 'wrong',
			'roles'    => array( 'administrator' ),
		);
		$_REQUEST = $_POST;
		try {
			do_action( 'admin_post_useraccesshub_roles' );
			$this->fail( 'A form without its nonce was accepted.' );
		} catch ( \WPDieException $e ) {
			$this->assertNotContains( 'administrator', Plugin::managed_roles()->ids() );
		}
	}

	/**
	 * The Dashboard says to connect until connected, then shows failing
	 * checks.
	 */
	public function test_dashboard_notices() {
		$this->log_in_admin();
		set_current_screen( 'dashboard' );
		ob_start();
		Admin::notices();
		$this->assertStringContainsString( 'Connect to User Access Hub', (string) ob_get_clean() );

		Fake_Hub::connect();
		ob_start();
		Admin::notices();
		$this->assertStringContainsString( 'checks need attention', (string) ob_get_clean() );
	}
}
