<?php
/**
 * Base class for the plugin's tests.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Clock;
use UserAccessHub\Plugin;

/**
 * What every test shares: a fixed clock, and fresh shared objects.
 */
abstract class TestCase extends TestCase_Base {

	/**
	 * A time to start each test at.
	 *
	 * @var int
	 */
	const NOW = 1800000000;

	/**
	 * Sets the clock and forgets the shared objects.
	 */
	public function set_up() {
		parent::set_up();
		Clock::set( self::NOW );
		Plugin::replace();
	}

	/**
	 * Puts the clock back.
	 */
	public function tear_down() {
		Clock::set( null );
		Plugin::replace();
		parent::tear_down();
	}

	/**
	 * Moves the clock on.
	 *
	 * @param int $seconds How far.
	 * @return void
	 */
	protected function advance( $seconds ) {
		Clock::set( Clock::now() + $seconds );
	}
}
