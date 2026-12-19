<?php
/**
 * The base test case for WordPress before 5.9, whose test suite has
 * neither set_up() and tear_down() nor the PHPUnit Polyfills.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use Yoast\PHPUnitPolyfills\Polyfills\AssertClosedResource;
use Yoast\PHPUnitPolyfills\Polyfills\AssertEqualsSpecializations;
use Yoast\PHPUnitPolyfills\Polyfills\AssertFileDirectory;
use Yoast\PHPUnitPolyfills\Polyfills\AssertIsType;
use Yoast\PHPUnitPolyfills\Polyfills\AssertionRenames;
use Yoast\PHPUnitPolyfills\Polyfills\AssertObjectProperty;
use Yoast\PHPUnitPolyfills\Polyfills\AssertStringContains;
use Yoast\PHPUnitPolyfills\Polyfills\ExpectException;
use Yoast\PHPUnitPolyfills\Polyfills\ExpectExceptionMessageMatches;
use Yoast\PHPUnitPolyfills\Polyfills\ExpectExceptionObject;

/**
 * Calls set_up() and tear_down() from PHPUnit's setUp() and tearDown(),
 * as WordPress 5.9 and later do.
 */
abstract class TestCase_Base extends \WP_UnitTestCase {

	use AssertClosedResource;
	use AssertEqualsSpecializations;
	use AssertFileDirectory;
	use AssertIsType;
	use AssertionRenames;
	use AssertObjectProperty;
	use AssertStringContains;
	use ExpectException;
	use ExpectExceptionMessageMatches;
	use ExpectExceptionObject;

	/**
	 * Runs WordPress's setUp(), then the test's set_up().
	 */
	public function setUp() {
		parent::setUp();
		$this->set_up();
	}

	/**
	 * Runs the test's tear_down(), then WordPress's tearDown().
	 */
	public function tearDown() {
		$this->tear_down();
		parent::tearDown();
	}

	/**
	 * Sets up a test.
	 */
	public function set_up() {
	}

	/**
	 * Cleans up after a test.
	 */
	public function tear_down() {
	}
}
