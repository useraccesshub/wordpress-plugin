<?php
/**
 * Connect_Failed
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connecting didn't work. The message is shown to the administrator.
 */
final class Connect_Failed extends \RuntimeException {

	/**
	 * Why: expired, declined, invalid, refused or unreachable.
	 *
	 * @var string
	 */
	public $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason  Why, as a short code.
	 * @param string $message What to tell the administrator.
	 */
	public function __construct( $reason, $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}
}
