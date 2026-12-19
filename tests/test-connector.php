<?php
/**
 * Tests for connecting with the Connect button.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Base64url;
use UserAccessHub\Connect_Failed;
use UserAccessHub\Connection;
use UserAccessHub\Connector;
use UserAccessHub\Managed_Roles;
use UserAccessHub\Origins;

/**
 * Connector.
 */
class Test_Connector extends TestCase {

	/**
	 * The hub.
	 *
	 * @var Fake_Hub
	 */
	private $hub;

	/**
	 * The connector under test.
	 *
	 * @var Connector
	 */
	private $connector;

	/**
	 * What the hub got in the last exchange.
	 *
	 * @var array<string, mixed>|null
	 */
	private $exchanged;

	/**
	 * Sets up a hub that accepts one code with the challenge the site sent.
	 */
	public function set_up() {
		parent::set_up();
		$this->hub       = ( new Fake_Hub() )->listen();
		$this->connector = new Connector( Fake_Hub::connection(), new Origins(), new Managed_Roles() );
		$this->exchanged = null;
		update_option( 'blogname', 'Acme & Co' );
	}

	/**
	 * Starting sends the browser to the hub's website with state, PKCE and
	 * the site's name, and remembers the request.
	 *
	 * @return array<string, string> The query sent.
	 */
	private function start() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$url   = $this->connector->start( $admin );
		$this->assertStringStartsWith( Fake_Hub::WWW . '/connect?', $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return $query + array( 'user' => (string) $admin );
	}

	/**
	 * Makes the hub's exchange answer with a code bound to a challenge.
	 *
	 * @param string               $challenge The PKCE challenge the site sent.
	 * @param array<string, mixed> $answer    Fields to change in the answer.
	 * @return void
	 */
	private function accept( $challenge, array $answer = array() ) {
		$this->hub->routes['POST /v1/connect/exchange'] = function ( array $args ) use ( $challenge, $answer ) {
			$body            = json_decode( $args['body'], true );
			$this->exchanged = $body;
			if ( 'uahc_good' !== $body['code'] || Base64url::encode( hash( 'sha256', $body['code_verifier'], true ) ) !== $challenge ) {
				return Fake_Hub::response( 400, '{"error":"invalid-connect-code","detail":"This connect code is wrong, used or expired."}' );
			}
			return Fake_Hub::response(
				200,
				(string) wp_json_encode(
					array_merge(
						array(
							'site'        => Fake_Hub::SITE,
							'environment' => 'uahe_01jfakeenvironment000000',
							'group'       => 'uahg_01jfakegroup000000000000',
							'issuer'      => Fake_Hub::HUB,
							'keys_url'    => Fake_Hub::HUB . '/v1/hub/keys',
							'hub_url'     => Fake_Hub::WWW . '/hub/uahg_01jfakegroup000000000000/sites/' . Fake_Hub::SITE,
						),
						$answer
					)
				)
			);
		};
	}

	/**
	 * The whole flow: start, approve, exchange.
	 */
	public function test_connects() {
		$query = $this->start();
		$this->assertSame( 'http://example.org', $query['origin'] );
		$this->assertSame( '/wp-admin/admin-post.php?action=useraccesshub_connect_callback', $query['callback'] );
		$this->assertSame( 'S256', $query['code_challenge_method'] );
		$this->assertSame( 'Acme & Co', $query['name'] );
		$this->assertArrayNotHasKey( 'site', $query );
		$this->assertNotNull( $this->connector->pending( 'http://example.org' ) );
		$this->assertSame( 'not_connected', $this->connector->status( 'http://example.org' ) );

		$this->accept( $query['code_challenge'] );
		$result = $this->connector->finish(
			(int) $query['user'],
			array(
				'code'  => 'uahc_good',
				'state' => $query['state'],
			)
		);
		$this->assertSame( Fake_Hub::SITE, $result['site'] );
		$this->assertFalse( $result['environment'] );
		$this->assertSame( Fake_Hub::SITE, get_option( Connection::OPTION_SITE_ID ) );
		$this->assertSame( 'connected', $this->connector->status( 'http://example.org' ) );
		$this->assertNull( $this->connector->pending( 'http://example.org' ) );
		$this->assertSame( self::NOW, $this->connector->connected()['connected'] );

		// The exchange reported the platform and the managed roles only.
		$this->assertSame( 'wordpress', $this->exchanged['platform'] ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText
		$names = array_column( $this->exchanged['roles'], 'machine_name' );
		$this->assertContains( 'editor', $names );
		$this->assertNotContains( 'administrator', $names );

		// The state works once.
		$this->expectException( Connect_Failed::class );
		$this->connector->finish(
			(int) $query['user'],
			array(
				'code'  => 'uahc_good',
				'state' => $query['state'],
			)
		);
	}

	/**
	 * Connect this environment sends the site ID, and says it added one.
	 */
	public function test_connects_an_environment() {
		Fake_Hub::connect();
		$this->assertSame( 'unregistered', $this->connector->status( 'http://example.org' ) );
		$query = $this->start();
		$this->assertSame( Fake_Hub::SITE, $query['site'] );
		$this->accept( $query['code_challenge'] );
		$result = $this->connector->finish(
			(int) $query['user'],
			array(
				'code'  => 'uahc_good',
				'state' => $query['state'],
			)
		);
		$this->assertTrue( $result['environment'] );
		$this->assertSame( 'connected', $this->connector->status( 'http://example.org' ) );
	}

	/**
	 * Another administrator's browser, an unknown state, a declined
	 * request, and the hub's refusals.
	 */
	public function test_failures() {
		$query = $this->start();
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertFailure(
			'expired',
			$other,
			array(
				'code'  => 'uahc_good',
				'state' => $query['state'],
			)
		);
		$this->assertFailure(
			'expired',
			(int) $query['user'],
			array(
				'code'  => 'uahc_good',
				'state' => 'unknown',
			)
		);

		$query = $this->start();
		$this->assertFailure(
			'declined',
			(int) $query['user'],
			array(
				'error' => 'access_denied',
				'state' => $query['state'],
			)
		);
		$this->assertTrue( $this->connector->pending( 'http://example.org' )['declined'] );

		$query = $this->start();
		$this->accept( $query['code_challenge'] );
		$failure = $this->assertFailure(
			'refused',
			(int) $query['user'],
			array(
				'code'  => 'uahc_wrong',
				'state' => $query['state'],
			)
		);
		$this->assertSame( 'This connect code is wrong, used or expired.', $failure->getMessage() );

		$query = $this->start();
		$this->accept( $query['code_challenge'], array( 'site' => 'not-a-site' ) );
		$this->assertFailure(
			'refused',
			(int) $query['user'],
			array(
				'code'  => 'uahc_good',
				'state' => $query['state'],
			)
		);

		$query = $this->start();
		$this->hub->routes['POST /v1/connect/exchange'] = static function () {
			return new \WP_Error( 'http_request_failed', 'cURL error 28' );
		};
		$this->assertFailure(
			'unreachable',
			(int) $query['user'],
			array(
				'code'  => 'uahc_good',
				'state' => $query['state'],
			)
		);
		$this->assertFalse( get_option( Connection::OPTION_SITE_ID ) );
	}

	/**
	 * The request waiting expires after an hour, and Start again replaces
	 * it.
	 */
	public function test_pending_expires_and_restarts() {
		$first = $this->start();
		$this->advance( HOUR_IN_SECONDS );
		$this->assertNull( $this->connector->pending( 'http://example.org' ) );
		$second = $this->start();
		$this->assertNotSame( $first['state'], $second['state'] );
		$this->assertSame( $second['state'], $this->connector->pending( 'http://example.org' )['state'] );
		$this->assertFailure(
			'expired',
			(int) $first['user'],
			array(
				'code'  => 'uahc_good',
				'state' => $first['state'],
			)
		);
	}

	/**
	 * Asserts finishing fails, and why.
	 *
	 * @param string               $reason  The reason expected.
	 * @param int                  $user_id The administrator.
	 * @param array<string, mixed> $query   The callback's query.
	 * @return Connect_Failed
	 */
	private function assertFailure( $reason, $user_id, array $query ) {
		try {
			$this->connector->finish( $user_id, $query );
		} catch ( Connect_Failed $e ) {
			$this->assertSame( $reason, $e->reason, $e->getMessage() );
			return $e;
		}
		$this->fail( "Connecting should have failed ($reason)." );
	}
}
