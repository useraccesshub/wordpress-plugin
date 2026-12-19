<?php
/**
 * Tests for the connection's stored values and addresses.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Connection;

/**
 * Connection.
 */
class Test_Connection extends TestCase {

	/**
	 * With nothing set, the site uses the production hub and isn't
	 * connected.
	 */
	public function test_production_defaults() {
		$connection = new Connection();
		$this->assertFalse( $connection->is_connected() );
		$this->assertTrue( $connection->is_production_hub() );
		$this->assertSame( 'https://api.useraccesshub.com', $connection->hub_url() );
		$this->assertSame( 'https://api.useraccesshub.com', $connection->issuer() );
		$this->assertSame( 'https://keys.useraccesshub.com/v1/keys.json', $connection->keys_url() );
		$this->assertSame( 'https://www.useraccesshub.com', $connection->www_url() );
	}

	/**
	 * A non-production hub's keys and website follow from its API's
	 * address.
	 */
	public function test_non_production_hub() {
		$connection = new Connection( array( 'hub' => 'https://api.useraccesshub.com.ddev.site' ) );
		$this->assertFalse( $connection->is_production_hub() );
		$this->assertSame( 'https://api.useraccesshub.com.ddev.site/v1/hub/keys', $connection->keys_url() );
		$this->assertSame( 'https://useraccesshub.com.ddev.site', $connection->www_url() );

		$connection = new Connection(
			array(
				'hub'  => 'https://hub.example',
				'keys' => 'https://keys.example/keys.json',
				'www'  => 'https://www.example',
			)
		);
		$this->assertSame( 'https://keys.example/keys.json', $connection->keys_url() );
		$this->assertSame( 'https://www.example', $connection->www_url() );
	}

	/**
	 * Only a uahs_ ID counts; the recorded issuer wins over the hub
	 * address, and a keys constant wins over the recorded keys address.
	 */
	public function test_stored_values() {
		update_option( Connection::OPTION_SITE_ID, '42' );
		$this->assertNull( ( new Connection() )->site_id() );

		$connection = new Connection(
			array(
				'hub'  => 'https://api.other.test',
				'keys' => 'https://keys.other.test',
			)
		);
		$connection->save( Fake_Hub::SITE, 'https://api.hub.test/', 'https://api.hub.test/v1/hub/keys' );
		$this->assertSame( Fake_Hub::SITE, $connection->site_id() );
		$this->assertSame( 'https://api.hub.test', $connection->issuer() );
		$this->assertSame( 'https://keys.other.test', $connection->keys_url() );
		$this->assertSame( 'https://api.hub.test/v1/hub/keys', ( new Connection() )->keys_url() );

		$connection->forget();
		$this->assertFalse( $connection->is_connected() );
		$this->assertSame( 'https://api.other.test', $connection->issuer() );
	}
}
