<?php
/**
 * Tests for fetching and keeping the hub's keys.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Key_Set;

/**
 * Key_Set.
 */
class Test_Key_Set extends TestCase {

	/**
	 * The hub.
	 *
	 * @var Fake_Hub
	 */
	private $hub;

	/**
	 * The keys under test.
	 *
	 * @var Key_Set
	 */
	private $keys;

	/**
	 * Connects the site to a fake hub.
	 */
	public function set_up() {
		parent::set_up();
		$this->hub = ( new Fake_Hub() )->listen();
		Fake_Hub::connect();
		$this->keys = new Key_Set( Fake_Hub::connection() );
	}

	/**
	 * Keys are fetched once, kept 5 minutes, then asked for again with the
	 * ETag, and a 304 keeps them.
	 */
	public function test_cached_then_fetched_conditionally() {
		$this->assertNotNull( $this->keys->key( $this->hub->kid ) );
		$this->assertNotNull( $this->keys->key( $this->hub->kid ) );
		$this->assertCount( 1, $this->hub->requests_to( '/v1/hub/keys' ) );

		$this->advance( Key_Set::MAX_AGE );
		$this->assertNotNull( $this->keys->key( $this->hub->kid ) );
		$requests = $this->hub->requests_to( '/v1/hub/keys' );
		$this->assertCount( 2, $requests );
		$this->assertSame( '"keys-1"', $requests[1]['args']['headers']['If-None-Match'] );
		$this->assertSame( 0, $requests[1]['args']['redirection'] );
		$fetch = $this->keys->last_fetch();
		$this->assertSame( self::NOW + Key_Set::MAX_AGE, $fetch['fetched'] );
		$this->assertSame( 1, $fetch['count'] );
		$this->assertSame( self::NOW + Key_Set::MAX_AGE, $fetch['date'] );
	}

	/**
	 * An unknown kid fetches again, at most once a minute.
	 */
	public function test_unknown_kid_refetches_once_a_minute() {
		$this->keys->key( $this->hub->kid );
		$this->advance( 1 );
		$this->assertNull( $this->keys->key( 'other' ) );
		$this->assertNull( $this->keys->key( 'another' ) );
		$this->assertCount( 2, $this->hub->requests_to( '/v1/hub/keys' ) );

		$this->advance( Key_Set::REFETCH_INTERVAL );
		$this->assertNull( $this->keys->key( 'other' ) );
		$this->assertCount( 3, $this->hub->requests_to( '/v1/hub/keys' ) );
	}

	/**
	 * When the hub can't be reached, the last good keys stay, and fetching
	 * is retried at most once a minute.
	 */
	public function test_failure_keeps_the_last_good_keys() {
		$this->keys->key( $this->hub->kid );
		$this->hub->routes['GET /v1/hub/keys'] = static function () {
			return new \WP_Error( 'http_request_failed', 'Connection timed out' );
		};

		$this->advance( Key_Set::MAX_AGE );
		$this->assertNotNull( $this->keys->key( $this->hub->kid ) );
		$this->assertNotNull( $this->keys->key( $this->hub->kid ) );
		$this->assertCount( 2, $this->hub->requests_to( '/v1/hub/keys' ) );
		$fetch = $this->keys->last_fetch();
		$this->assertSame( 'Connection timed out', $fetch['error'] );
		$this->assertSame( self::NOW, $fetch['fetched'] );

		$this->advance( Key_Set::REFETCH_INTERVAL );
		$this->keys->key( $this->hub->kid );
		$this->assertCount( 3, $this->hub->requests_to( '/v1/hub/keys' ) );
	}

	/**
	 * Unusable keys are left out of a set; anything else isn't a set.
	 */
	public function test_parse() {
		$keys = Key_Set::parse(
			(string) wp_json_encode(
				array(
					'keys' => array(
						array(
							'kty' => 'RSA',
							'kid' => 'a',
							'n'   => 'AQAB',
							'e'   => 'AQAB',
						),
						array(
							'kty' => 'EC',
							'kid' => 'b',
						),
						array(
							'kty' => 'RSA',
							'kid' => 'c',
							'alg' => 'RS512',
							'n'   => 'AQAB',
							'e'   => 'AQAB',
						),
						array(
							'kty' => 'RSA',
							'kid' => 'd',
							'use' => 'enc',
							'n'   => 'AQAB',
							'e'   => 'AQAB',
						),
					),
				)
			)
		);
		$this->assertSame( array( 'a' ), array_keys( $keys ) );

		$this->expectException( \UnexpectedValueException::class );
		Key_Set::parse( '{"keys": "none"}' );
	}

	/**
	 * The production hub's keys must come over HTTPS.
	 */
	public function test_production_keys_need_https() {
		update_option( 'useraccesshub_keys_url', 'http://keys.example/keys.json' );
		$keys = new Key_Set( new \UserAccessHub\Connection() );
		$this->assertFalse( $keys->refresh() );
		$this->assertSame( 'The keys URL must use HTTPS.', $keys->last_fetch()['error'] );
		$this->assertSame( array(), $this->hub->requests );
	}
}
