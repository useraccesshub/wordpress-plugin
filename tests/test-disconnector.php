<?php
/**
 * Tests for disconnecting, deactivating and deleting.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Accounts;
use UserAccessHub\Admin;
use UserAccessHub\Break_Glass;
use UserAccessHub\Disconnector;
use UserAccessHub\Log;
use UserAccessHub\Managed_Roles;
use UserAccessHub\Origins;
use UserAccessHub\Plugin;
use UserAccessHub\Settings;

/**
 * Disconnector, the Disconnect page and uninstalling.
 */
class Test_Disconnector extends TestCase {

	/**
	 * The admin doing it (linked), two linked editors, a blocked account
	 * and a local account.
	 *
	 * @var array<string, int>
	 */
	private $users;

	/**
	 * Connects and links accounts.
	 */
	public function set_up() {
		parent::set_up();
		Fake_Hub::connect();
		( new Origins() )->add( 'http://example.org' );
		$this->users = array(
			'admin'   => $this->log_in_admin(),
			'alex'    => self::factory()->user->create( array( 'role' => 'editor' ) ),
			'dana'    => self::factory()->user->create( array( 'role' => 'editor' ) ),
			'chris'   => self::factory()->user->create( array( 'role' => '' ) ),
			'webshop' => self::factory()->user->create( array( 'role' => 'author' ) ),
		);
		foreach ( array( 'admin', 'alex', 'dana', 'chris' ) as $n => $name ) {
			update_user_meta( $this->users[ $name ], Accounts::META_SUB, 'uahu_01jfakeperson00000000000' . $n . 'a' );
		}
		update_user_meta( $this->users['chris'], Accounts::META_BLOCKED, self::NOW );
		self::factory()->post->create( array( 'post_author' => $this->users['alex'] ) );
	}

	/**
	 * Whether the site still has its connection.
	 *
	 * @return void
	 */
	private function assertForgotten() {
		$this->assertFalse( Plugin::connection()->is_connected() );
		$this->assertSame( array(), ( new Origins() )->all() );
		$this->assertSame( array(), Plugin::accounts()->all() );
		// Managed roles and login settings stay.
		$this->assertSame( array( 'editor', 'author', 'contributor', 'subscriber' ), ( new Managed_Roles() )->ids() );
	}

	/**
	 * Keep: normal accounts with their roles.
	 */
	public function test_keep() {
		$counts = Plugin::disconnector()->disconnect( 'keep', null, $this->users['admin'] );
		$this->assertSame( 4, $counts['kept'] );
		$this->assertForgotten();
		$this->assertSame( array( 'editor' ), get_userdata( $this->users['alex'] )->roles );
		$this->assertSame( array( 'administrator' ), get_userdata( $this->users['admin'] )->roles );
		$this->assertStringContainsString( 'kept as normal accounts', Log::find( 'settings', '', 1 )['entries'][0]->message );
	}

	/**
	 * Remove roles: every role, sessions ended; never the admin doing it.
	 */
	public function test_remove_roles() {
		\WP_Session_Tokens::get_instance( $this->users['alex'] )->create( time() + HOUR_IN_SECONDS );
		$counts = Plugin::disconnector()->disconnect( 'remove-roles', null, $this->users['admin'] );
		$this->assertSame( 3, $counts['removed_roles'] );
		$this->assertSame( 1, $counts['kept'] );
		$this->assertSame( array(), get_userdata( $this->users['alex'] )->roles );
		$this->assertSame( array(), \WP_Session_Tokens::get_instance( $this->users['alex'] )->get_all() );
		$this->assertSame( array( 'administrator' ), get_userdata( $this->users['admin'] )->roles );
		$this->assertSame( array( 'author' ), get_userdata( $this->users['webshop'] )->roles );
		$this->assertForgotten();
	}

	/**
	 * Delete: content to the account chosen, which can't be one being
	 * deleted.
	 */
	public function test_delete() {
		foreach ( array( null, $this->users['alex'], 999999 ) as $reassign ) {
			try {
				Plugin::disconnector()->disconnect( 'delete', $reassign, $this->users['admin'] );
				$this->fail( 'Deleting needs an account for the content.' );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertTrue( Plugin::connection()->is_connected() );
			}
		}
		$counts = Plugin::disconnector()->disconnect( 'delete', $this->users['webshop'], $this->users['admin'] );
		$this->assertSame( 3, $counts['deleted'] );
		$this->assertFalse( get_userdata( $this->users['alex'] ) );
		$this->assertFalse( get_userdata( $this->users['chris'] ) );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $this->users['admin'] ) );
		$this->assertSame( 1, (int) count_user_posts( $this->users['webshop'] ) );
		$this->assertForgotten();
	}

	/**
	 * Deactivating without the question keeps the accounts and says so.
	 */
	public function test_deactivated() {
		Disconnector::deactivated();
		$this->assertForgotten();
		$this->assertSame( array( 'editor' ), get_userdata( $this->users['alex'] )->roles );
		$this->assertStringContainsString( 'deactivated without choosing', Log::find( 'settings', '', 1 )['entries'][0]->message );
	}

	/**
	 * The page's form: Disconnect and deactivate deactivates after.
	 */
	public function test_page() {
		Admin::register();
		$_GET['tab']        = 'disconnect';
		$_GET['deactivate'] = '1';
		ob_start();
		Admin::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Disconnect and deactivate', $html );
		$this->assertStringContainsString( 'What should happen to the 4 accounts linked to the hub?', $html );

		$links = Admin::action_links( array( 'deactivate' => '<a href="plugins.php?action=deactivate">Deactivate</a>' ) );
		$this->assertStringContainsString( 'tab=disconnect', $links['deactivate'] );

		$to = $this->post_form(
			'useraccesshub_disconnect',
			array(
				'accounts'   => 'keep',
				'deactivate' => '1',
			)
		);
		$this->assertStringContainsString( 'plugins.php?deactivate=true', $to );
		$this->assertForgotten();
	}

	/**
	 * Deleting the plugin removes its settings, log, tables and links.
	 */
	public function test_uninstall() {
		update_option( Settings::OPTION_SESSION_LIFETIME, DAY_IN_SECONDS );
		update_user_meta( $this->users['alex'], Break_Glass::META, array( 'hash' => 'x' ) );
		set_transient( 'useraccesshub_test', 'x', 60 );
		Log::add( 'settings', 'Something.' );
		Plugin::uninstall();
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%useraccesshub%'" ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE 'uah\\_%'" ) );
		// The test suite makes DROP TABLE temporary, so the tables can't be checked here.
	}
}
