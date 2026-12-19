<?php
/**
 * Managed_Roles
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The roles the hub may give on this site: the ceiling. Only this site
 * changes the list, so someone who takes over a hub account still can't
 * give themselves a role that isn't ticked here.
 *
 * On install every role except administrator is ticked; administrator is
 * admin-level, and an administrator ticks it deliberately.
 */
final class Managed_Roles {

	const OPTION      = 'useraccesshub_managed_roles';
	const OPTION_READ = 'useraccesshub_roles_read';
	const ADMIN_LEVEL = 'administrator';

	/**
	 * Ticks every role except administrator, unless a list was saved.
	 *
	 * @return void
	 */
	public static function install_default() {
		if ( false !== get_option( self::OPTION ) ) {
			return;
		}
		$roles = array_values( array_diff( array_keys( self::available() ), array( self::ADMIN_LEVEL ) ) );
		update_option( self::OPTION, $roles );
	}

	/**
	 * The managed roles that still exist, in the site's order.
	 *
	 * @return string[]
	 */
	public function ids() {
		$managed = get_option( self::OPTION, array() );
		$managed = is_array( $managed ) ? $managed : array();
		return array_values(
			array_filter(
				array_keys( self::available() ),
				static function ( $id ) use ( $managed ) {
					return in_array( $id, $managed, true );
				}
			)
		);
	}

	/**
	 * Whether a role is managed.
	 *
	 * @param string $role A role.
	 * @return bool
	 */
	public function is_managed( $role ) {
		return in_array( $role, $this->ids(), true );
	}

	/**
	 * Saves the list.
	 *
	 * @param string[] $roles Roles to manage; unknown ones are dropped.
	 * @return string[] The roles saved.
	 */
	public function save( array $roles ) {
		$available = array_keys( self::available() );
		$roles     = array_values(
			array_filter(
				$available,
				static function ( $id ) use ( $roles ) {
					return in_array( $id, $roles, true );
				}
			)
		);
		update_option( self::OPTION, $roles );
		return $roles;
	}

	/**
	 * The managed roles among some roles, such as those in a token.
	 *
	 * @param mixed[] $roles Roles.
	 * @return string[]
	 */
	public function filter( array $roles ) {
		$managed = $this->ids();
		return array_values(
			array_unique(
				array_filter(
					$roles,
					static function ( $role ) use ( $managed ) {
						return is_string( $role ) && in_array( $role, $managed, true );
					}
				)
			)
		);
	}

	/**
	 * What the hub is told: only the managed roles, never the others.
	 *
	 * @return array<int, array{machine_name: string, label: string, admin_level: bool}>
	 */
	public function report() {
		$available = self::available();
		$report    = array();
		foreach ( $this->ids() as $id ) {
			$report[] = array(
				'machine_name' => $id,
				'label'        => $available[ $id ],
				'admin_level'  => self::ADMIN_LEVEL === $id,
			);
		}
		return $report;
	}

	/**
	 * Every role on the site, machine name to label.
	 *
	 * @return array<string, string>
	 */
	public static function available() {
		$roles = array();
		foreach ( wp_roles()->get_names() as $id => $name ) {
			$roles[ (string) $id ] = translate_user_role( $name );
		}
		return $roles;
	}

	/**
	 * Notes that the hub read the list.
	 *
	 * @return void
	 */
	public function record_read() {
		update_option( self::OPTION_READ, Clock::now(), false );
	}

	/**
	 * When the hub last read the list.
	 *
	 * @return int|null
	 */
	public function last_read() {
		$read = get_option( self::OPTION_READ );
		return is_numeric( $read ) ? (int) $read : null;
	}
}
