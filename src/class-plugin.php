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
	 * The shared objects, built when first asked for, keyed by their
	 * getter's name.
	 *
	 * @var array{connection?: Connection, origins?: Origins, key_set?: Key_Set, token_verifier?: Token_Verifier}
	 */
	private static $services = array();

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
		register_activation_hook( USERACCESSHUB_FILE, array( self::class, 'upgrade' ) );
		add_action( 'plugins_loaded', array( self::class, 'upgrade' ), 1 );
	}

	/**
	 * The connection, with the addresses set in wp-config.php.
	 *
	 * @return Connection
	 */
	public static function connection() {
		if ( ! isset( self::$services['connection'] ) ) {
			self::$services['connection'] = Connection::from_constants();
		}
		return self::$services['connection'];
	}

	/**
	 * The addresses seen registered in the hub.
	 *
	 * @return Origins
	 */
	public static function origins() {
		if ( ! isset( self::$services['origins'] ) ) {
			self::$services['origins'] = new Origins();
		}
		return self::$services['origins'];
	}

	/**
	 * The hub's public keys.
	 *
	 * @return Key_Set
	 */
	public static function key_set() {
		if ( ! isset( self::$services['key_set'] ) ) {
			self::$services['key_set'] = new Key_Set( self::connection() );
		}
		return self::$services['key_set'];
	}

	/**
	 * Checks messages from the hub.
	 *
	 * @return Token_Verifier
	 */
	public static function token_verifier() {
		if ( ! isset( self::$services['token_verifier'] ) ) {
			self::$services['token_verifier'] = new Token_Verifier( self::connection(), self::key_set(), self::origins() );
		}
		return self::$services['token_verifier'];
	}

	/**
	 * Uses other objects instead of the shared ones, for tests. Called with
	 * nothing, forgets them all.
	 *
	 * @param array{connection?: Connection, origins?: Origins, key_set?: Key_Set, token_verifier?: Token_Verifier} $services Keyed by the getter's name.
	 * @return void
	 */
	public static function replace( array $services = array() ) {
		self::$services = $services;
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
		Schema::install();
		update_option( self::OPTION_SCHEMA, self::SCHEMA );
	}
}
