<?php
/**
 * Connection
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the site stores about its connection: three values that aren't
 * secret, the same in every environment of the site.
 *
 * A deployment script can connect a site without the Connect button:
 *
 *     wp option update useraccesshub_site_id uahs_…
 *     wp option update useraccesshub_issuer https://api.useraccesshub.com
 *
 * Developers point a site at a non-production hub in wp-config.php with
 * UAH_HUB_URL, and optionally UAH_KEYS_URL and UAH_WWW_URL.
 */
final class Connection {

	const PRODUCTION_HUB  = 'https://api.useraccesshub.com';
	const PRODUCTION_KEYS = 'https://keys.useraccesshub.com/v1/keys.json';
	const PRODUCTION_WWW  = 'https://www.useraccesshub.com';

	const OPTION_SITE_ID  = 'useraccesshub_site_id';
	const OPTION_ISSUER   = 'useraccesshub_issuer';
	const OPTION_KEYS_URL = 'useraccesshub_keys_url';

	/**
	 * A site ID counts only in this format, so anything else, such as a
	 * version 1 numeric ID, reads as "not connected".
	 *
	 * @var string
	 */
	const SITE_ID_PATTERN = '/^uahs_[0-9A-Za-z]{26}$/';

	/**
	 * Addresses from wp-config.php constants: hub, keys and www.
	 *
	 * @var array<string, string>
	 */
	private $overrides;

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $overrides Keyed hub, keys or www.
	 */
	public function __construct( array $overrides = array() ) {
		$this->overrides = $overrides;
	}

	/**
	 * A connection with the addresses set in wp-config.php.
	 *
	 * @return self
	 */
	public static function from_constants() {
		$overrides = array();
		$constants = array(
			'hub'  => 'UAH_HUB_URL',
			'keys' => 'UAH_KEYS_URL',
			'www'  => 'UAH_WWW_URL',
		);
		foreach ( $constants as $key => $constant ) {
			$value = defined( $constant ) ? constant( $constant ) : null;
			if ( is_string( $value ) && '' !== $value ) {
				$overrides[ $key ] = rtrim( $value, '/' );
			}
		}
		return new self( $overrides );
	}

	/**
	 * The site ID, or null when the site isn't connected.
	 *
	 * @return string|null
	 */
	public function site_id() {
		$id = self::option( self::OPTION_SITE_ID );
		return preg_match( self::SITE_ID_PATTERN, $id ) ? $id : null;
	}

	/**
	 * Whether the site has a site ID.
	 *
	 * @return bool
	 */
	public function is_connected() {
		return null !== $this->site_id();
	}

	/**
	 * The hub's API.
	 *
	 * @return string
	 */
	public function hub_url() {
		return isset( $this->overrides['hub'] ) ? $this->overrides['hub'] : self::PRODUCTION_HUB;
	}

	/**
	 * The issuer tokens must name: the one recorded when the site
	 * connected, or else the hub's API.
	 *
	 * @return string
	 */
	public function issuer() {
		$issuer = rtrim( self::option( self::OPTION_ISSUER ), '/' );
		return '' !== $issuer ? $issuer : $this->hub_url();
	}

	/**
	 * Where the hub's public keys are published.
	 *
	 * @return string
	 */
	public function keys_url() {
		if ( isset( $this->overrides['keys'] ) ) {
			return $this->overrides['keys'];
		}
		$recorded = self::option( self::OPTION_KEYS_URL );
		if ( '' !== $recorded ) {
			return $recorded;
		}
		return $this->is_production_hub() ? self::PRODUCTION_KEYS : $this->hub_url() . '/v1/hub/keys';
	}

	/**
	 * The hub's website, where browsers go to connect and log in.
	 *
	 * @return string
	 */
	public function www_url() {
		if ( isset( $this->overrides['www'] ) ) {
			return $this->overrides['www'];
		}
		if ( $this->is_production_hub() ) {
			return self::PRODUCTION_WWW;
		}
		return (string) preg_replace( '#^(https?://)api\.#', '$1', $this->hub_url() );
	}

	/**
	 * Whether the site uses the production hub.
	 *
	 * @return bool
	 */
	public function is_production_hub() {
		return self::PRODUCTION_HUB === $this->hub_url();
	}

	/**
	 * Stores what the connect exchange returned.
	 *
	 * @param string $site_id  The site ID.
	 * @param string $issuer   The hub's issuer.
	 * @param string $keys_url Where the hub's keys are.
	 * @return void
	 */
	public function save( $site_id, $issuer, $keys_url ) {
		update_option( self::OPTION_SITE_ID, $site_id );
		update_option( self::OPTION_ISSUER, $issuer );
		update_option( self::OPTION_KEYS_URL, $keys_url );
	}

	/**
	 * Forgets the site ID, which disconnects the site. The issuer and keys
	 * address go too: the next connection records its own.
	 *
	 * @return void
	 */
	public function forget() {
		delete_option( self::OPTION_SITE_ID );
		delete_option( self::OPTION_ISSUER );
		delete_option( self::OPTION_KEYS_URL );
	}

	/**
	 * A stored value, trimmed, or '' when there's none.
	 *
	 * @param string $name The option.
	 * @return string
	 */
	private static function option( $name ) {
		$value = get_option( $name, '' );
		return is_string( $value ) ? trim( $value ) : '';
	}
}
