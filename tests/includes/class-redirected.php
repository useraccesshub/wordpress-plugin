<?php
/**
 * Thrown instead of redirecting, in tests.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

/**
 * A redirect the code under test asked for.
 */
class Redirected extends \RuntimeException {

	/**
	 * Where to.
	 *
	 * @var string
	 */
	public $location;

	/**
	 * Constructor.
	 *
	 * @param string $location Where to.
	 */
	public function __construct( $location ) {
		parent::__construct( "Redirected to $location" );
		$this->location = $location;
	}
}
