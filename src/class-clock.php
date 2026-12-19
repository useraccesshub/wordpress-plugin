<?php
/**
 * Clock
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The current time, which tests can set.
 */
final class Clock {

	/**
	 * The time tests set, or null for the real time.
	 *
	 * @var int|null
	 */
	private static $now = null;

	/**
	 * The current Unix time.
	 *
	 * @return int
	 */
	public static function now() {
		return null === self::$now ? time() : self::$now;
	}

	/**
	 * Sets the time, for tests. Null goes back to the real time.
	 *
	 * @param int|null $now The Unix time.
	 * @return void
	 */
	public static function set( $now ) {
		self::$now = $now;
	}
}
