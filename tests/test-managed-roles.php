<?php
/**
 * Tests for the managed roles.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Managed_Roles;

/**
 * Managed_Roles.
 */
class Test_Managed_Roles extends TestCase {

	/**
	 * On install every role but administrator is managed; administrator is
	 * the only admin-level role.
	 */
	public function test_default_and_report() {
		delete_option( Managed_Roles::OPTION );
		Managed_Roles::install_default();
		$roles = new Managed_Roles();
		$this->assertSame( array( 'editor', 'author', 'contributor', 'subscriber' ), $roles->ids() );

		// A saved list isn't replaced.
		$roles->save( array( 'editor', 'administrator' ) );
		Managed_Roles::install_default();
		$this->assertSame( array( 'administrator', 'editor' ), $roles->ids() );

		$report = $roles->report();
		$this->assertSame(
			array(
				array(
					'machine_name' => 'administrator',
					'label'        => 'Administrator',
					'admin_level'  => true,
				),
				array(
					'machine_name' => 'editor',
					'label'        => 'Editor',
					'admin_level'  => false,
				),
			),
			$report
		);
	}

	/**
	 * Unknown and deleted roles drop out; filtering keeps managed ones.
	 */
	public function test_filter_and_deleted_roles() {
		add_role( 'translator', 'Translator' );
		$roles = new Managed_Roles();
		$this->assertSame( array( 'editor', 'translator' ), $roles->save( array( 'translator', 'editor', 'made-up' ) ) );
		$this->assertSame( array( 'editor' ), $roles->filter( array( 'editor', 'administrator', 'editor', 42, 'author' ) ) );

		remove_role( 'translator' );
		$this->assertSame( array( 'editor' ), $roles->ids() );
	}
}
