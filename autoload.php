<?php
/**
 * Loads the plugin's classes: UserAccessHub\Token_Verifier is in
 * src/class-token-verifier.php.
 *
 * @package useraccesshub
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	function ( $name ) {
		$prefix = 'UserAccessHub\\';
		if ( 0 !== strpos( $name, $prefix ) ) {
			return;
		}
		$class = substr( $name, strlen( $prefix ) );
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $class ) ) {
			return;
		}
		$file = __DIR__ . '/src/class-' . str_replace( '_', '-', strtolower( $class ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);
