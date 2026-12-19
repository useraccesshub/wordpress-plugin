<?php
/**
 * Tests for linked accounts on WordPress's user screens, and the Log tab.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Accounts;
use UserAccessHub\Admin;
use UserAccessHub\Log;
use UserAccessHub\User_Screens;

/**
 * User_Screens and the Log tab.
 */
class Test_User_Screens extends TestCase {

	/**
	 * A linked, a blocked and a local account.
	 *
	 * @var array<string, int>
	 */
	private $users;

	/**
	 * Makes the accounts.
	 */
	public function set_up() {
		parent::set_up();
		$this->users = array(
			'linked'  => self::factory()->user->create( array( 'user_login' => 'alex' ) ),
			'blocked' => self::factory()->user->create( array( 'user_login' => 'chris' ) ),
			'local'   => self::factory()->user->create( array( 'user_login' => 'sam' ) ),
		);
		update_user_meta( $this->users['linked'], Accounts::META_SUB, 'uahu_01jfakeperson000000000000a' );
		update_user_meta( $this->users['blocked'], Accounts::META_SUB, 'uahu_01jfakeperson000000000000b' );
		update_user_meta( $this->users['blocked'], Accounts::META_BLOCKED, self::NOW );
	}

	/**
	 * The column, the views and the filtered list.
	 */
	public function test_users_list() {
		$this->assertStringContainsString( 'Linked', User_Screens::column( '', 'useraccesshub', $this->users['linked'] ) );
		$this->assertStringContainsString( 'Blocked', User_Screens::column( '', 'useraccesshub', $this->users['blocked'] ) );
		$this->assertStringContainsString( 'Not linked', User_Screens::column( '', 'useraccesshub', $this->users['local'] ) );
		$this->assertSame( 'other', User_Screens::column( 'other', 'email', $this->users['linked'] ) );

		$this->assertSame( 1, User_Screens::count( 'linked' ) );
		$this->assertSame( 1, User_Screens::count( 'blocked' ) );
		$views = User_Screens::views( array( 'all' => '<a href="users.php" class="current" aria-current="page">All</a>' ) );
		$this->assertStringContainsString( 'Hub: linked <span class="count">(1)</span>', $views['useraccesshub-linked'] );

		$_GET['useraccesshub'] = 'blocked';
		$views                 = User_Screens::views( array( 'all' => '<a href="users.php" class="current" aria-current="page">All</a>' ) );
		$this->assertStringNotContainsString( 'current', $views['all'] );
		$this->assertStringContainsString( 'current', $views['useraccesshub-blocked'] );
		$query = new \WP_User_Query( User_Screens::query_args( array( 'fields' => 'ID' ) ) );
		$this->assertSame( array( $this->users['blocked'] ), array_map( 'intval', $query->get_results() ) );
	}

	/**
	 * A linked account's profile: no password fields, the email kept, the
	 * hub section.
	 */
	public function test_profile() {
		$linked = get_userdata( $this->users['linked'] );
		$this->assertFalse( User_Screens::show_password_fields( true, $linked ) );
		$this->assertTrue( User_Screens::show_password_fields( true, get_userdata( $this->users['local'] ) ) );

		$data = (object) array(
			'ID'         => $linked->ID,
			'user_email' => 'changed@example.com',
		);
		User_Screens::keep_email( new \WP_Error(), true, $data );
		$this->assertSame( $linked->user_email, $data->user_email );

		update_user_meta( $linked->ID, Accounts::META_LINKED, self::NOW );
		ob_start();
		User_Screens::section( $linked );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'uahu_01jfakeperson000000000000a', $html );
		$this->assertStringContainsString( Admin::date( self::NOW ), $html );

		ob_start();
		User_Screens::section( get_userdata( $this->users['local'] ) );
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * The log: newest first, by event group and account, 25 a page.
	 */
	public function test_log() {
		for ( $i = 0; $i < 30; $i++ ) {
			Log::add( 'login', "Login $i", $this->users['linked'] );
		}
		$this->advance( 1 );
		Log::add( 'refused', 'Tried a password.', $this->users['local'] );
		Log::add( 'settings', 'Managed roles changed.' );

		$page = Log::find( '', '', 1 );
		$this->assertSame( 32, $page['total'] );
		$this->assertCount( Log::PER_PAGE, $page['entries'] );
		$this->assertSame( 'Managed roles changed.', $page['entries'][0]->message );
		$this->assertCount( 7, Log::find( '', '', 2 )['entries'] );

		$this->assertSame( 1, Log::find( 'refused', '', 1 )['total'] );
		$this->assertSame( 30, Log::find( 'logins', '', 1 )['total'] );
		$this->assertSame( 1, Log::find( '', 'sam', 1 )['total'] );
		$this->assertSame( 30, Log::find( '', get_userdata( $this->users['linked'] )->user_email, 1 )['total'] );
		$this->assertSame( 0, Log::find( 'refused', 'alex', 1 )['total'] );
	}
}
