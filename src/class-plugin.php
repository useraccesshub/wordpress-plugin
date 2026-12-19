<?php
/**
 * Plugin
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Starts the plugin: upgrades its stored data and adds its hooks.
 */
final class Plugin {

	/**
	 * The version of the plugin's stored data.
	 *
	 * @var int
	 */
	const SCHEMA = 2;

	/**
	 * The option that holds the stored data's version.
	 *
	 * @var string
	 */
	const OPTION_SCHEMA = 'useraccesshub_schema';

	/**
	 * Options version 1 kept, none of which version 2 uses.
	 *
	 * @var string[]
	 */
	const V1_OPTIONS = array(
		'useraccesshub_allow_local',
		'useraccesshub_api_key',
		'useraccesshub_authentication',
		'useraccesshub_default_role',
		'useraccesshub_enabled',
		'useraccesshub_handshake_enabled',
		'useraccesshub_public_key',
		'useraccesshub_redirect',
		'useraccesshub_roles',
		'useraccesshub_settings',
		'useraccesshub_site_id',
	);

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Adds the plugin's hooks. Runs once, when the plugin file loads.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_action( 'plugins_loaded', array( self::class, 'upgrade' ), 1 );
	}

	/**
	 * Brings the stored data up to the current version.
	 *
	 * Version 1 sites connected with an API key and a handshake, and kept
	 * a private key. Version 2 stores none of that, so it's all removed:
	 * the site starts at "Not connected".
	 *
	 * @return void
	 */
	public static function upgrade() {
		$schema = (int) get_option( self::OPTION_SCHEMA, 0 );
		if ( $schema >= self::SCHEMA ) {
			return;
		}
		// Every site below 2 ran version 1.
		foreach ( self::V1_OPTIONS as $option ) {
			delete_option( $option );
		}
		// Version 1 served its endpoints through a rewrite rule.
		delete_option( 'rewrite_rules' );
		update_option( self::OPTION_SCHEMA, self::SCHEMA );
	}
}
