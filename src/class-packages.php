<?php
/**
 * Packages
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The package report the hub asks the primary address for: WordPress
 * itself, the active plugins and the active theme (and its parent), each
 * with its installed version. Nothing else about the site is sent.
 *
 * A plugin or theme whose Update URI points somewhere other than
 * wordpress.org is marked custom, so it isn't matched to a wordpress.org
 * project that happens to share its slug.
 */
final class Packages {

	const NAME_PATTERN    = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';
	const VERSION_PATTERN = '/^[0-9][0-9A-Za-z.+_-]{0,63}$/';

	/**
	 * The report.
	 *
	 * @return array<int, array{name: string, type: string, version: string|null, custom: bool}>
	 */
	public static function report() {
		$packages = array(
			array(
				'name'    => 'wordpress',
				'type'    => 'core',
				'version' => self::version( get_bloginfo( 'version' ) ),
				'custom'  => false,
			),
		);
		$plugins  = array();
		foreach ( self::active_plugins() as $file ) {
			$path = WP_PLUGIN_DIR . '/' . $file;
			if ( ! is_file( $path ) ) {
				continue;
			}
			$slug = '.' === dirname( $file ) ? basename( $file, '.php' ) : dirname( $file );
			if ( ! preg_match( self::NAME_PATTERN, $slug ) ) {
				continue;
			}
			$headers          = get_file_data(
				$path,
				array(
					'version'    => 'Version',
					'update_uri' => 'Update URI',
				)
			);
			$plugins[ $slug ] = array(
				'name'    => $slug,
				'type'    => 'plugin',
				'version' => self::version( $headers['version'] ),
				'custom'  => self::custom( $headers['update_uri'] ),
			);
		}
		ksort( $plugins );
		$themes = array();
		$theme  = wp_get_theme();
		while ( $theme instanceof \WP_Theme && $theme->exists() && ! isset( $themes[ $theme->get_stylesheet() ] ) ) {
			$slug = $theme->get_stylesheet();
			if ( preg_match( self::NAME_PATTERN, $slug ) ) {
				$themes[ $slug ] = array(
					'name'    => $slug,
					'type'    => 'theme',
					'version' => self::version( $theme->get( 'Version' ) ),
					'custom'  => self::custom( $theme->get( 'UpdateURI' ) ),
				);
			}
			$theme = $theme->parent();
		}
		ksort( $themes );
		return array_merge( $packages, array_values( $plugins ), array_values( $themes ) );
	}

	/**
	 * Whether an Update URI header points away from wordpress.org.
	 *
	 * @param mixed $update_uri The header, or false when WordPress doesn't read it.
	 * @return bool
	 */
	public static function custom( $update_uri ) {
		if ( ! is_string( $update_uri ) || '' === trim( $update_uri ) ) {
			return false;
		}
		$host = wp_parse_url( trim( $update_uri ), PHP_URL_HOST );
		if ( ! is_string( $host ) ) {
			// "w.org/plugin/slug" has no scheme, so no host.
			$host = strtok( trim( $update_uri ), '/' );
		}
		return ! in_array( strtolower( (string) $host ), array( 'wordpress.org', 'w.org' ), true );
	}

	/**
	 * A version the hub can read, or null.
	 *
	 * @param mixed $version The version header.
	 * @return string|null
	 */
	public static function version( $version ) {
		$version = is_string( $version ) ? trim( $version ) : '';
		return preg_match( self::VERSION_PATTERN, $version ) ? $version : null;
	}

	/**
	 * The active plugins' files, network-activated ones included.
	 *
	 * @return string[]
	 */
	private static function active_plugins() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_values( array_unique( array_filter( $active, 'is_string' ) ) );
	}
}
