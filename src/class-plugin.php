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
	 * @var array{connection?: Connection, origins?: Origins, key_set?: Key_Set, token_verifier?: Token_Verifier, managed_roles?: Managed_Roles, connector?: Connector, checks?: Checks, accounts?: Accounts, sign_in?: Sign_In, disconnector?: Disconnector}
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
		register_deactivation_hook( USERACCESSHUB_FILE, array( Disconnector::class, 'deactivated' ) );
		add_action( 'plugins_loaded', array( self::class, 'upgrade' ), 1 );
		add_action( Checks::CRON_HOOK, array( self::class, 'hourly' ) );
		add_action( 'admin_init', array( self::class, 'schedule' ) );
		add_action( 'rest_api_init', array( Rest::class, 'routes' ) );
		add_filter( 'rest_authentication_errors', array( Rest::class, 'authentication_errors' ), PHP_INT_MAX );
		Login_Page::register();
		Session_Guard::register();
		Break_Glass::register();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'uah', Cli::class );
		}
		if ( is_admin() ) {
			Admin::register();
			User_Screens::register();
		}
	}

	/**
	 * The hourly job: the checks, and forgetting what's no longer needed.
	 *
	 * @return void
	 */
	public static function hourly() {
		self::checks()->run();
		Token_Verifier::purge();
		Log::purge();
	}

	/**
	 * Makes sure the hourly job is scheduled.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( false === wp_next_scheduled( Checks::CRON_HOOK ) ) {
			wp_schedule_event( Clock::now() + MINUTE_IN_SECONDS, 'hourly', Checks::CRON_HOOK );
		}
	}

	/**
	 * The managed roles.
	 *
	 * @return Managed_Roles
	 */
	public static function managed_roles() {
		if ( ! isset( self::$services['managed_roles'] ) ) {
			self::$services['managed_roles'] = new Managed_Roles();
		}
		return self::$services['managed_roles'];
	}

	/**
	 * The Connect button's flow.
	 *
	 * @return Connector
	 */
	public static function connector() {
		if ( ! isset( self::$services['connector'] ) ) {
			self::$services['connector'] = new Connector( self::connection(), self::origins(), self::managed_roles() );
		}
		return self::$services['connector'];
	}

	/**
	 * The site's checks of its connection.
	 *
	 * @return Checks
	 */
	public static function checks() {
		if ( ! isset( self::$services['checks'] ) ) {
			self::$services['checks'] = new Checks( self::connection(), self::key_set(), self::origins() );
		}
		return self::$services['checks'];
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
	 * The linked accounts.
	 *
	 * @return Accounts
	 */
	public static function accounts() {
		if ( ! isset( self::$services['accounts'] ) ) {
			self::$services['accounts'] = new Accounts( self::managed_roles() );
		}
		return self::$services['accounts'];
	}

	/**
	 * Logging in through the hub.
	 *
	 * @return Sign_In
	 */
	public static function sign_in() {
		if ( ! isset( self::$services['sign_in'] ) ) {
			self::$services['sign_in'] = new Sign_In( self::connection(), self::connector(), self::token_verifier(), self::accounts() );
		}
		return self::$services['sign_in'];
	}

	/**
	 * Disconnecting.
	 *
	 * @return Disconnector
	 */
	public static function disconnector() {
		if ( ! isset( self::$services['disconnector'] ) ) {
			self::$services['disconnector'] = new Disconnector( self::accounts() );
		}
		return self::$services['disconnector'];
	}

	/**
	 * Removes everything the plugin stored: options, transients, the
	 * links on accounts, its tables and its scheduled checks. Runs when the
	 * plugin is deleted.
	 *
	 * @return void
	 */
	public static function uninstall() {
		global $wpdb;
		wp_clear_scheduled_hook( Checks::CRON_HOOK );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", 'useraccesshub\\_%', '\\_transient\\_useraccesshub\\_%', '\\_transient\\_timeout\\_useraccesshub\\_%' ) );
		foreach ( array( Accounts::META_SUB, Accounts::META_LINKED, Accounts::META_VERSION, Accounts::META_BLOCKED, Accounts::META_LOGIN, Break_Glass::META ) as $key ) {
			delete_metadata( 'user', 0, $key, '', true );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		wp_cache_flush();
		Schema::uninstall();
	}

	/**
	 * Uses other objects instead of the shared ones, for tests. Called with
	 * nothing, forgets them all.
	 *
	 * @param array{connection?: Connection, origins?: Origins, key_set?: Key_Set, token_verifier?: Token_Verifier, managed_roles?: Managed_Roles, connector?: Connector, checks?: Checks, accounts?: Accounts, sign_in?: Sign_In, disconnector?: Disconnector} $services Keyed by the getter's name.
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
		Managed_Roles::install_default();
		self::schedule();
		update_option( self::OPTION_SCHEMA, self::SCHEMA );
	}
}
