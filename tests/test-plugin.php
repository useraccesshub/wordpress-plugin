<?php
/**
 * Tests for starting and upgrading the plugin.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Plugin;

/**
 * Upgrading from version 1.
 */
class Test_Plugin extends TestCase {

	/**
	 * Version 1's settings are removed, and the upgrade runs once.
	 */
	public function test_upgrade_removes_version_1_settings() {
		delete_option( Plugin::OPTION_SCHEMA );
		update_option( 'useraccesshub_api_key', 'v1-key' );
		update_option( 'useraccesshub_site_id', '42' );
		update_option( 'useraccesshub_enabled', '1' );

		Plugin::upgrade();

		$this->assertFalse( get_option( 'useraccesshub_api_key' ) );
		$this->assertFalse( get_option( 'useraccesshub_site_id' ) );
		$this->assertFalse( get_option( 'useraccesshub_enabled' ) );
		$this->assertSame( Plugin::SCHEMA, (int) get_option( Plugin::OPTION_SCHEMA ) );

		// Values written after the upgrade, by a deployment script say, stay.
		update_option( 'useraccesshub_site_id', 'uahs_kept' );
		Plugin::upgrade();
		$this->assertSame( 'uahs_kept', get_option( 'useraccesshub_site_id' ) );
	}
}
