<?php
/**
 * Invalid_Token
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A message from the hub that failed a check. Its message is for logs,
 * never for visitors.
 */
final class Invalid_Token extends \RuntimeException {

	/**
	 * Why, as a short code such as "expired" or "bad_signature".
	 *
	 * @var string
	 */
	public $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason  Why, as a short code.
	 * @param string $message What failed, for logs.
	 */
	public function __construct( $reason, $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}
}
