<?php
/**
 * Sign_In_Refused
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A login through the hub that this site refused. The login page shows the
 * reason's message; the exception's own message is for the log.
 */
final class Sign_In_Refused extends \RuntimeException {

	/**
	 * Why, as one of Login_Page::messages()'s keys.
	 *
	 * @var string
	 */
	public $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason  Why.
	 * @param string $message What happened, for the log.
	 */
	public function __construct( $reason, $message = '' ) {
		parent::__construct( '' === $message ? $reason : $message );
		$this->reason = $reason;
	}
}
