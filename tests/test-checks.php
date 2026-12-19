<?php
/**
 * Tests for the site's checks of its connection.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Checks;
use UserAccessHub\Connector;
use UserAccessHub\Key_Set;
use UserAccessHub\Origins;

/**
 * Checks.
 */
class Test_Checks extends TestCase {

	/**
	 * The hub.
	 *
	 * @var Fake_Hub
	 */
	private $hub;

	/**
	 * The checks under test.
	 *
	 * @var Checks
	 */
	private $checks;

	/**
	 * Connects the site to a fake hub.
	 */
	public function set_up() {
		parent::set_up();
		$this->hub = ( new Fake_Hub() )->listen();
		Fake_Hub::connect();
		update_option( 'home', 'https://example.org' );
		$connection   = Fake_Hub::connection();
		$this->checks = new Checks( $connection, new Key_Set( $connection ), new Origins() );
	}

	/**
	 * Before anything ran: warnings, not errors.
	 */
	public function test_before_running() {
		$results = $this->checks->results();
		$this->assertSame( 'warning', $results['keys']['level'] );
		$this->assertSame( 'warning', $results['clock']['level'] );
		$this->assertSame( 'ok', $results['messages']['level'] );
		$this->assertNull( $this->checks->last_run() );
		$this->assertArrayNotHasKey( 'address', $results );
	}

	/**
	 * After a good run every check passes; the clock compares the hub's
	 * Date header.
	 */
	public function test_good_run() {
		$this->checks->run();
		$this->assertSame( self::NOW, $this->checks->last_run() );
		$results = $this->checks->results();
		$this->assertSame( 'ok', Checks::worst( $results ), wp_json_encode( $results ) );
		$this->assertSame( 'Correct: within 1 second of the hub', $results['clock']['value'] );
	}

	/**
	 * A clock 47 seconds slow is an error.
	 */
	public function test_slow_clock() {
		$this->hub->routes['GET /v1/hub/keys'] = function () {
			$response                    = Fake_Hub::response( 200, (string) wp_json_encode( $this->hub->key_set() ) );
			$response['headers']['date'] = gmdate( 'D, d M Y H:i:s', self::NOW + 47 ) . ' GMT';
			return $response;
		};
		$this->checks->run();
		$results = $this->checks->results();
		$this->assertSame( 'error', $results['clock']['level'] );
		$this->assertSame( '47 seconds slow', $results['clock']['value'] );
		$this->assertSame( 1, Checks::failing( $results ) );
	}

	/**
	 * Keys that can't be fetched: an error with none held, a warning with
	 * old ones.
	 */
	public function test_keys_failing() {
		$this->hub->routes['GET /v1/hub/keys'] = static function () {
			return Fake_Hub::response( 503, 'down' );
		};
		$this->checks->run();
		$this->assertSame( 'error', $this->checks->results()['keys']['level'] );

		$this->hub->routes['GET /v1/hub/keys'] = function () {
			return Fake_Hub::response( 200, (string) wp_json_encode( $this->hub->key_set() ) );
		};
		$this->advance( Key_Set::REFETCH_INTERVAL );
		$this->checks->run();
		$this->hub->routes['GET /v1/hub/keys'] = static function () {
			return Fake_Hub::response( 503, 'down' );
		};
		$this->advance( Key_Set::REFETCH_INTERVAL );
		$this->checks->run();
		$result = $this->checks->results()['keys'];
		$this->assertSame( 'warning', $result['level'] );
		$this->assertStringContainsString( 'logins still work for now', $result['description'] );
	}

	/**
	 * Plain HTTP on a public address is an error; local addresses are fine.
	 */
	public function test_https() {
		update_option( 'home', 'http://example.org' );
		$this->assertSame( 'error', $this->checks->results()['https']['level'] );
		update_option( 'home', 'https://example.org' );
		$this->assertSame( 'ok', $this->checks->results()['https']['level'] );
		( new Origins() )->add( 'http://acme.ddev.site' );
		$this->assertSame( 'ok', $this->checks->results()['https']['level'] );
		( new Origins() )->add( 'http://staging.acme.com' );
		$this->assertStringContainsString( 'http://staging.acme.com', $this->checks->results()['https']['description'] );
	}

	/**
	 * Messages: none yet is fine for 2 days after connecting, then a
	 * warning; an old last message is a warning too.
	 */
	public function test_messages() {
		update_option( Connector::OPTION_CONNECTED, array( 'connected' => self::NOW ) );
		$this->advance( Checks::MESSAGE_LIMIT + 1 );
		$this->assertSame( 'warning', $this->checks->results()['messages']['level'] );

		$this->checks->record_message( 'verification', 'https://example.org' );
		$result = $this->checks->results()['messages'];
		$this->assertSame( 'ok', $result['level'] );
		$this->assertSame( 'Arriving', $result['value'] );
		$this->assertSame( self::NOW + Checks::MESSAGE_LIMIT + 1, $this->checks->verified( 'https://example.org' ) );

		$this->advance( 3 * DAY_IN_SECONDS );
		$this->assertSame( 'None for 3 days', $this->checks->results()['messages']['value'] );
	}

	/**
	 * WordPress in a folder can't be reached by the hub.
	 */
	public function test_subfolder() {
		update_option( 'home', 'https://example.org/blog' );
		$results = $this->checks->results();
		$this->assertSame( 'error', $results['address']['level'] );
		$this->assertSame( 'In a folder (/blog)', $results['address']['value'] );
	}
}
