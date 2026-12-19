<?php
/**
 * Admin
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings › User Access Hub: the Connection, Managed roles and Login tabs,
 * and the notices outside them. Administrators only (manage_options).
 */
final class Admin {

	const PAGE       = 'useraccesshub';
	const CAPABILITY = 'manage_options';
	const FLASH      = 'useraccesshub_flash_';
	const PENDING    = 'useraccesshub_roles_pending_';

	/**
	 * Adds the admin hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'styles' ) );
		add_action( 'admin_post_useraccesshub_connect', array( self::class, 'handle_connect' ) );
		add_action( 'admin_post_' . Connector::CALLBACK_ACTION, array( self::class, 'handle_callback' ) );
		add_action( 'admin_post_useraccesshub_run_checks', array( self::class, 'handle_run_checks' ) );
		add_action( 'admin_post_useraccesshub_roles', array( self::class, 'handle_roles' ) );
		add_action( 'admin_post_useraccesshub_login', array( self::class, 'handle_login' ) );
		add_action( 'admin_post_useraccesshub_disconnect', array( self::class, 'handle_disconnect' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( USERACCESSHUB_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * Adds the page under Settings.
	 *
	 * @return void
	 */
	public static function menu() {
		add_options_page(
			__( 'User Access Hub', 'useraccesshub' ),
			__( 'User Access Hub', 'useraccesshub' ),
			self::CAPABILITY,
			self::PAGE,
			array( self::class, 'render' )
		);
	}

	/**
	 * Adds the page's styles.
	 *
	 * @param string $hook The admin page.
	 * @return void
	 */
	public static function styles( $hook ) {
		if ( in_array( $hook, array( 'settings_page_' . self::PAGE, 'users.php' ), true ) ) {
			wp_enqueue_style( 'useraccesshub-admin', plugins_url( 'includes/css/admin.css', USERACCESSHUB_FILE ), array(), USERACCESSHUB_VERSION );
		}
	}

	/**
	 * The address of a tab.
	 *
	 * @param string                $tab  The tab.
	 * @param array<string, string> $args More query arguments.
	 * @return string
	 */
	public static function url( $tab = 'connection', array $args = array() ) {
		$args = array_merge( array( 'page' => self::PAGE ), 'connection' === $tab ? array() : array( 'tab' => $tab ), $args );
		return add_query_arg( $args, admin_url( 'options-general.php' ) );
	}

	/**
	 * A date and time in the site's formats and time zone.
	 *
	 * @param int         $time A Unix time.
	 * @param string|null $format A date format, or the site's date and time.
	 * @return string
	 */
	public static function date( $time, $format = null ) {
		$format = null === $format ? get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) : $format;
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( $format, $time );
		}
		return date_i18n( $format, $time + (int) ( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
	}

	/**
	 * Adds Settings to the plugin's links on the Plugins page.
	 *
	 * @param string[] $links The links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'useraccesshub' ) . '</a>' );
		// Deactivating disconnects, so it asks about the linked accounts first.
		if ( isset( $links['deactivate'] ) && current_user_can( self::CAPABILITY ) && self::has_connection() ) {
			$links['deactivate'] = '<a href="' . esc_url( self::url( 'disconnect', array( 'deactivate' => '1' ) ) ) . '">' . esc_html__( 'Deactivate', 'useraccesshub' ) . '</a>';
		}
		return $links;
	}

	/**
	 * Notices outside the settings: connect after installing, and checks
	 * that need attention, on the Dashboard and the Plugins page.
	 *
	 * @return void
	 */
	public static function notices() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return;
		}
		if ( ! Plugin::connection()->is_connected() ) {
			printf(
				'<div class="notice notice-info"><p>%s</p><p><a class="button button-primary" href="%s">%s</a></p></div>',
				esc_html__( 'User Access Hub is installed. Connect this site so the people in your group can log in here with their hub account.', 'useraccesshub' ),
				esc_url( self::url() ),
				esc_html__( 'Connect to User Access Hub', 'useraccesshub' )
			);
			return;
		}
		$failing = Checks::failing( Plugin::checks()->results() );
		if ( $failing > 0 ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				/* translators: %d: how many checks. */
				esc_html( sprintf( _n( 'User Access Hub: %d check needs attention.', 'User Access Hub: %d checks need attention.', $failing, 'useraccesshub' ), $failing ) ),
				esc_url( self::url() ),
				esc_html__( 'See the checks', 'useraccesshub' )
			);
		}
	}

	/**
	 * The settings page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage options for this site.', 'useraccesshub' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the tab.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection';
		$tabs = array(
			'connection' => __( 'Connection', 'useraccesshub' ),
			'roles'      => __( 'Managed roles', 'useraccesshub' ),
			'login'      => __( 'Login', 'useraccesshub' ),
			'log'        => __( 'Log', 'useraccesshub' ),
		);
		if ( 'disconnect' === $tab && self::has_connection() ) {
			echo '<div class="wrap useraccesshub">';
			self::show_flash();
			self::disconnect_page();
			echo '</div>';
			return;
		}
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'connection';

		echo '<div class="wrap useraccesshub">';
		echo '<h1>' . esc_html__( 'User Access Hub', 'useraccesshub' ) . '</h1>';
		$connection = Plugin::connection();
		if ( ! $connection->is_production_hub() ) {
			self::notice(
				'warning',
				/* translators: %s: the hub's address. */
				esc_html( sprintf( __( 'This site uses a non-production hub, %s, set with UAH_HUB_URL in wp-config.php. Remove it before going live.', 'useraccesshub' ), $connection->hub_url() ) )
			);
		}
		self::show_flash();

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $id => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url( self::url( $id ) ),
				$id === $tab ? ' nav-tab-active' : '',
				$id === $tab ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		if ( 'roles' === $tab ) {
			self::roles_tab();
		} elseif ( 'login' === $tab ) {
			self::login_tab();
		} elseif ( 'log' === $tab ) {
			self::log_tab();
		} else {
			self::connection_tab();
		}
		echo '</div>';
	}

	/**
	 * Whether there's anything to disconnect: a site ID, or accounts still
	 * linked.
	 *
	 * @return bool
	 */
	private static function has_connection() {
		return Plugin::connection()->is_connected() || array() !== Plugin::accounts()->all();
	}

	/**
	 * Disconnect, or Disconnect and deactivate: what happens to the linked
	 * accounts.
	 *
	 * @return void
	 */
	private static function disconnect_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the wording.
		$deactivate = isset( $_GET['deactivate'] );
		$accounts   = Plugin::accounts();
		$linked     = array();
		$blocked    = array();
		foreach ( $accounts->all() as $user_id ) {
			$user = get_userdata( $user_id );
			if ( $user instanceof \WP_User ) {
				$name = $user->display_name !== $user->user_login ? $user->user_login . ' (' . $user->display_name . ')' : $user->user_login;
				if ( $accounts->is_blocked( $user_id ) ) {
					$blocked[] = $name;
				} else {
					$linked[] = $name;
				}
			}
		}
		$site = Connector::site_name();
		if ( $deactivate ) {
			echo '<h1>' . esc_html__( 'Deactivate User Access Hub', 'useraccesshub' ) . '</h1>';
			/* translators: %s: the site's name. */
			echo '<h2>' . esc_html( sprintf( __( 'Deactivating disconnects %s from User Access Hub', 'useraccesshub' ), $site ) ) . '</h2>';
			echo '<p>' . esc_html__( 'Once the plugin is off, nothing makes linked accounts log in through the hub, so it disconnects first.', 'useraccesshub' ) . '</p>';
		} else {
			echo '<h1>' . esc_html__( 'User Access Hub', 'useraccesshub' ) . '</h1>';
			/* translators: %s: the site's name. */
			echo '<h2>' . esc_html( sprintf( __( 'Disconnect %s from User Access Hub?', 'useraccesshub' ), $site ) ) . '</h2>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'useraccesshub_disconnect' );
		echo '<input type="hidden" name="action" value="useraccesshub_disconnect">';
		if ( $deactivate ) {
			echo '<input type="hidden" name="deactivate" value="1">';
		}
		$count = count( $linked ) + count( $blocked );
		if ( 0 === $count ) {
			echo '<p>' . esc_html__( 'No accounts are linked to the hub.', 'useraccesshub' ) . '</p><input type="hidden" name="accounts" value="keep">';
		} else {
			echo '<fieldset><legend><strong>';
			/* translators: %s: a number of accounts. */
			echo esc_html( sprintf( _n( 'What should happen to the %s account linked to the hub?', 'What should happen to the %s accounts linked to the hub?', $count, 'useraccesshub' ), number_format_i18n( $count ) ) );
			echo '</strong></legend>';
			$choices = array(
				'keep'         => array( __( 'Keep them as normal accounts', 'useraccesshub' ), __( 'They keep their roles and content. Their passwords are random, so each person uses Lost your password? on the login page to set one.', 'useraccesshub' ) ),
				'remove-roles' => array( __( 'Remove their roles', 'useraccesshub' ), __( "They keep their content but can't do anything here until an administrator gives them a role. WordPress has no blocked status, so this is the closest.", 'useraccesshub' ) ),
				'delete'       => array( __( 'Delete them', 'useraccesshub' ), __( 'Their posts and pages are kept and given to the account you choose below.', 'useraccesshub' ) ),
			);
			foreach ( $choices as $value => $choice ) {
				printf(
					'<p><label><input type="radio" name="accounts" value="%s"%s> <strong>%s</strong></label><br><span class="description">%s</span></p>',
					esc_attr( $value ),
					checked( 'keep', $value, false ),
					esc_html( $choice[0] ),
					esc_html( $choice[1] )
				);
			}
			echo '<p><label for="useraccesshub-reassign">' . esc_html__( 'Give their content to', 'useraccesshub' ) . '</label> ';
			wp_dropdown_users(
				array(
					'name'    => 'reassign',
					'id'      => 'useraccesshub-reassign',
					'exclude' => array_diff( $accounts->all(), array( get_current_user_id() ) ),
					'show'    => 'display_name_with_login',
				)
			);
			echo '</p></fieldset>';
			if ( array() !== $linked ) {
				/* translators: %s: a number of accounts. */
				echo '<details><summary>' . esc_html( sprintf( _n( 'Show the %s account', 'Show the %s accounts', count( $linked ), 'useraccesshub' ), number_format_i18n( count( $linked ) ) ) ) . '</summary><p>' . esc_html( implode( ', ', $linked ) ) . '</p></details>';
			}
			if ( array() !== $blocked ) {
				/* translators: %s: account names. */
				echo '<p>' . esc_html( sprintf( __( '%s, which the hub blocked, already has no managed role. It\'s deleted if you choose Delete them; otherwise it stays as it is.', 'useraccesshub' ), implode( ', ', $blocked ) ) ) . '</p>';
			}
			echo '<p class="description">' . esc_html__( "Your own account is never removed or deleted here; if it's linked, it's kept as a normal account.", 'useraccesshub' ) . '</p>';
		}
		echo '<ul class="ul-disc">';
		echo '<li>' . esc_html__( 'The site ID is removed, so nobody can log in through the hub here.', 'useraccesshub' ) . '</li>';
		echo '<li>' . esc_html__( 'Managed roles and login settings are kept in case you connect again. Deleting the plugin removes them, with its log.', 'useraccesshub' ) . '</li>';
		echo '<li>' . esc_html__( 'The hub notices at its next check and shows the site as disconnected. To stop paying for it, a group owner removes it in User Access Hub.', 'useraccesshub' ) . '</li>';
		echo '</ul><p>';
		submit_button( $deactivate ? __( 'Disconnect and deactivate', 'useraccesshub' ) : __( 'Disconnect', 'useraccesshub' ), 'useraccesshub-danger', 'submit', false );
		echo ' <a class="button" href="' . esc_url( $deactivate ? admin_url( 'plugins.php' ) : self::url() ) . '">' . esc_html__( 'Cancel', 'useraccesshub' ) . '</a></p></form>';
	}

	/**
	 * The Log tab: what the plugin did in the last 90 days, 25 a page.
	 *
	 * @return void
	 */
	private static function log_tab() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only filters what's shown.
		$group   = isset( $_GET['event'] ) ? sanitize_key( wp_unslash( $_GET['event'] ) ) : '';
		$account = isset( $_GET['account'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['account'] ) ) ) : '';
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$result = Log::find( $group, $account, $paged );
		$pages  = max( 1, (int) ceil( $result['total'] / Log::PER_PAGE ) );

		echo '<p>' . esc_html__( 'What User Access Hub did on this site in the last 90 days. Times are in the site\'s time zone.', 'useraccesshub' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'options-general.php' ) ) . '"><div class="tablenav top"><div class="alignleft actions">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="tab" value="log">';
		echo '<label for="useraccesshub-event" class="screen-reader-text">' . esc_html__( 'Event', 'useraccesshub' ) . '</label><select id="useraccesshub-event" name="event"><option value="">' . esc_html__( 'All events', 'useraccesshub' ) . '</option>';
		foreach ( Log::groups() as $id => $info ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $group, $id, false ) . '>' . esc_html( $info[0] ) . '</option>';
		}
		echo '</select> <label for="useraccesshub-account" class="screen-reader-text">' . esc_html__( 'Account or email', 'useraccesshub' ) . '</label>';
		echo '<input type="search" id="useraccesshub-account" name="account" value="' . esc_attr( $account ) . '" placeholder="' . esc_attr__( 'Account or email', 'useraccesshub' ) . '"> ';
		echo '<input type="submit" class="button" value="' . esc_attr__( 'Filter', 'useraccesshub' ) . '"></div>';
		echo '<div class="tablenav-pages"><span class="displaying-num">';
		/* translators: %s: a number of entries. */
		echo esc_html( sprintf( _n( '%s item', '%s items', $result['total'], 'useraccesshub' ), number_format_i18n( $result['total'] ) ) ) . '</span> ';
		echo wp_kses_post(
			(string) paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%' ),
					'format'    => '',
					'current'   => min( $paged, $pages ),
					'total'     => $pages,
					'prev_text' => '&lsaquo;',
					'next_text' => '&rsaquo;',
				)
			)
		);
		echo '</div><br class="clear"></div></form>';

		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Time', 'useraccesshub' ) . '</th><th scope="col">' . esc_html__( 'Event', 'useraccesshub' ) . '</th><th scope="col">' . esc_html__( 'Account', 'useraccesshub' ) . '</th><th scope="col">' . esc_html__( 'Details', 'useraccesshub' ) . '</th></tr></thead><tbody>';
		if ( array() === $result['entries'] ) {
			echo '<tr><td colspan="4">' . esc_html__( 'Nothing logged.', 'useraccesshub' ) . '</td></tr>';
		}
		foreach ( $result['entries'] as $entry ) {
			$label = esc_html( Log::label( (string) $entry->event ) );
			if ( in_array( $entry->event, array( 'refused', 'break_glass', 'blocked' ), true ) ) {
				$label = '<strong>' . $label . '</strong>';
			}
			$user = (int) $entry->user_id > 0 ? get_userdata( (int) $entry->user_id ) : false;
			if ( $user instanceof \WP_User ) {
				$who = esc_html( $user->display_name !== $user->user_login ? $user->user_login . ' (' . $user->display_name . ')' : $user->user_login );
				if ( current_user_can( 'edit_user', $user->ID ) ) {
					$who = '<a href="' . esc_url( get_edit_user_link( $user->ID ) ) . '">' . $who . '</a>';
				}
			} else {
				$who = '' === (string) $entry->account ? '—' : esc_html( (string) $entry->account );
			}
			echo '<tr><td>' . esc_html( self::date( (int) $entry->time ) ) . '</td><td>' . $label . '</td><td>' . $who . '</td><td>' . esc_html( (string) $entry->message ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		}
		echo '</tbody></table>';
	}

	/**
	 * The Connection tab, in one of its four states.
	 *
	 * @return void
	 */
	private static function connection_tab() {
		$connector = Plugin::connector();
		$origin    = Site::origin();
		$status    = $connector->status( $origin );
		if ( 'connected' === $status ) {
			self::connected( $origin );
			return;
		}
		$pending = $connector->pending( $origin );
		if ( null !== $pending ) {
			self::waiting( $pending );
			return;
		}
		if ( 'unregistered' === $status ) {
			self::unregistered( $origin );
			return;
		}
		self::not_connected( $origin );
	}

	/**
	 * Not connected: what connecting does, and the Connect button.
	 *
	 * @param string $origin This address.
	 * @return void
	 */
	private static function not_connected( $origin ) {
		echo '<h2>' . esc_html__( 'Connect this site', 'useraccesshub' ) . '</h2>';
		echo '<p>' . esc_html__( 'User Access Hub lets the people in your group log in here with their hub account, with the roles you choose. Nobody can log in through the hub until a group owner approves the connection and gives them access.', 'useraccesshub' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%s</th><td>%s <a href="%s">%s</a><p class="description">%s</p></td></tr>',
			esc_html__( 'Site name', 'useraccesshub' ),
			esc_html( Connector::site_name() ),
			esc_url( admin_url( 'options-general.php' ) ),
			esc_html__( 'Change', 'useraccesshub' ),
			esc_html__( 'From Settings › General › Site Title. The owner can change it in the hub.', 'useraccesshub' )
		);
		printf( '<tr><th scope="row">%s</th><td><code>%s</code></td></tr>', esc_html__( 'This address', 'useraccesshub' ), esc_html( $origin ) );
		echo '</tbody></table>';
		if ( ! self::folder_ok() ) {
			return;
		}
		self::connect_button( __( 'Connect to User Access Hub', 'useraccesshub' ), true );
		$after = __( "You'll go to User Access Hub, where a group owner logs in and approves. No passwords or keys are stored on this site.", 'useraccesshub' );
		printf(
			'<p>%s %s <a href="%s">%s</a>.</p>',
			esc_html( $after ),
			esc_html__( 'Before you connect, check which roles the hub may give on', 'useraccesshub' ),
			esc_url( self::url( 'roles' ) ),
			esc_html__( 'Managed roles', 'useraccesshub' )
		);
		printf(
			'<p class="description">%s <a href="%s">%s</a> (<code>wp option update useraccesshub_site_id …</code>).</p>',
			esc_html__( 'Setting up sites from a deployment script?', 'useraccesshub' ),
			esc_url( 'https://docs.useraccesshub.com/guides/install/#connecting-from-a-deployment-script' ),
			esc_html__( 'Connect with the API instead', 'useraccesshub' )
		);
	}

	/**
	 * Waiting for approval, or declined.
	 *
	 * @param array{state: string, url: string, origin: string, started: int, expires: int, declined: bool} $pending The request.
	 * @return void
	 */
	private static function waiting( array $pending ) {
		if ( $pending['declined'] ) {
			self::notice( 'error', esc_html__( 'The connection was declined in User Access Hub.', 'useraccesshub' ) );
			self::connect_button( __( 'Start again', 'useraccesshub' ), true );
			return;
		}
		self::notice( 'info', esc_html__( "This site isn't connected yet.", 'useraccesshub' ) );
		echo '<h2>' . esc_html__( 'Waiting for approval', 'useraccesshub' ) . '</h2>';
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: when the request started, 2: when it expires. */
					__( "A connection request was started %1\$s. A group owner needs to log in to User Access Hub and approve it. It works until %2\$s, so there's time to buy credits first.", 'useraccesshub' ),
					self::date( $pending['started'] ),
					self::date( $pending['expires'] )
				)
			)
		);
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'useraccesshub_connect' );
		echo '<input type="hidden" name="action" value="useraccesshub_connect">';
		printf(
			'<p><a class="button button-primary" href="%s">%s</a> <button type="submit" class="button">%s</button></p>',
			esc_url( $pending['url'] ),
			esc_html__( 'Continue in User Access Hub', 'useraccesshub' ),
			esc_html__( 'Start again', 'useraccesshub' )
		);
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'After that the request expires and you start again. Nothing is changed on this site until the owner approves.', 'useraccesshub' ) . '</p>';
	}

	/**
	 * This address isn't connected: the site ID came with a copy.
	 *
	 * @param string $origin This address.
	 * @return void
	 */
	private static function unregistered( $origin ) {
		self::notice( 'warning', esc_html__( "This address isn't connected to User Access Hub. Logins through the hub are refused here.", 'useraccesshub' ) );
		echo '<h2>' . esc_html__( 'Connect this environment', 'useraccesshub' ) . '</h2>';
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: the site ID, 2: this address. */
					__( "This site has a User Access Hub site ID (%1\$s), probably from a copy of its database, but %2\$s isn't one of its environments. Logins through the hub are refused here until it is.", 'useraccesshub' ),
					(string) Plugin::connection()->site_id(),
					$origin
				)
			)
		);
		if ( ! self::folder_ok() ) {
			return;
		}
		self::connect_button( __( 'Connect this environment', 'useraccesshub' ), true );
		$after = __( "A group owner or one of the site's managers approves it in User Access Hub. Environments use no credits.", 'useraccesshub' );
		if ( Site::is_local( $origin ) ) {
			$after .= ' ' . __( 'Local addresses like this one are never contacted by the hub.', 'useraccesshub' );
		}
		echo '<p>' . esc_html( $after ) . '</p>';
		echo '<h2>' . esc_html__( 'Is this a different site?', 'useraccesshub' ) . '</h2>';
		echo '<p>' . esc_html__( "If this isn't a copy of the connected site, disconnect it and connect it as a new site.", 'useraccesshub' ) . '</p>';
		self::disconnect_link();
	}

	/**
	 * Connected: the connection's details and the checks.
	 *
	 * @param string $origin This address.
	 * @return void
	 */
	private static function connected( $origin ) {
		$connected = Plugin::connector()->connected();
		$checks    = Plugin::checks();
		$verified  = $checks->verified( $origin );
		if ( null !== $verified ) {
			/* translators: %s: a date and time. */
			$verification = sprintf( __( 'Verified: the hub reached this address %s.', 'useraccesshub' ), self::date( $verified ) );
		} elseif ( Site::is_local( $origin ) ) {
			$verification = __( 'Local addresses are never contacted by the hub.', 'useraccesshub' );
		} else {
			$verification = __( 'Not yet. The hub checks that it can reach this address.', 'useraccesshub' );
		}

		echo '<h2>' . esc_html__( 'Connection', 'useraccesshub' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html__( 'Status', 'useraccesshub' ), esc_html__( 'Connected', 'useraccesshub' ) );
		printf(
			'<tr><th scope="row">%s</th><td><code id="useraccesshub-site-id">%s</code> <button type="button" class="button button-small" data-useraccesshub-copy="useraccesshub-site-id" hidden>%s</button><p class="description">%s</p></td></tr>',
			esc_html__( 'Site ID', 'useraccesshub' ),
			esc_html( (string) Plugin::connection()->site_id() ),
			esc_html__( 'Copy', 'useraccesshub' ),
			esc_html__( 'Not a secret. Support may ask for it.', 'useraccesshub' )
		);
		printf( '<tr><th scope="row">%s</th><td><code>%s</code></td></tr>', esc_html__( 'This address', 'useraccesshub' ), esc_html( $origin ) );
		printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html__( 'Verified', 'useraccesshub' ), esc_html( $verification ) );
		if ( null !== $connected['connected'] ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html__( 'Connected', 'useraccesshub' ), esc_html( self::date( $connected['connected'] ) ) );
		}
		echo '</tbody></table>';
		if ( null !== $connected['hub_url'] ) {
			printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( $connected['hub_url'] ), esc_html__( 'Open this site in User Access Hub', 'useraccesshub' ) );
		}

		echo '<h2>' . esc_html__( 'Checks', 'useraccesshub' ) . '</h2>';
		$ran = $checks->last_run();
		printf(
			'<p>%s %s</p>',
			esc_html__( 'This site checks its own connection every hour.', 'useraccesshub' ),
			/* translators: %s: a date and time. */
			esc_html( null === $ran ? __( 'They have not run yet.', 'useraccesshub' ) : sprintf( __( 'Last run %s.', 'useraccesshub' ), self::date( $ran ) ) )
		);
		echo '<table class="form-table useraccesshub-checks" role="presentation"><tbody>';
		foreach ( $checks->results() as $name => $result ) {
			printf(
				'<tr class="useraccesshub-check-%s"><th scope="row">%s</th><td><strong class="useraccesshub-%s">%s</strong>%s</td></tr>',
				esc_attr( $name ),
				esc_html( $result['title'] ),
				esc_attr( $result['level'] ),
				esc_html( $result['value'] ),
				null === $result['description'] ? '' : '<p class="description">' . esc_html( $result['description'] ) . '</p>'
			);
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'useraccesshub_run_checks' );
		echo '<input type="hidden" name="action" value="useraccesshub_run_checks">';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Run checks now', 'useraccesshub' ) . '</button></p>';
		echo '</form>';

		echo '<h2>' . esc_html__( 'Disconnect from User Access Hub', 'useraccesshub' ) . '</h2>';
		echo '<p>' . esc_html__( 'Removes the site ID from this site, so nobody can log in through the hub here until you connect again. You choose what happens to the accounts linked to the hub. Deactivating the plugin does the same and asks the same question.', 'useraccesshub' ) . '</p>';
		self::disconnect_link();
		self::copy_script();
	}

	/**
	 * The Managed roles tab.
	 *
	 * @return void
	 */
	private static function roles_tab() {
		$managed = Plugin::managed_roles();
		$ticked  = $managed->ids();
		$user_id = get_current_user_id();
		$confirm = get_transient( self::PENDING . $user_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows the confirmation.
		$confirm   = isset( $_GET['confirm'] ) && is_array( $confirm ) ? array_values( array_filter( $confirm, 'is_string' ) ) : null;
		$available = Managed_Roles::available();

		if ( null !== $confirm ) {
			echo '<div class="notice notice-warning"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'useraccesshub_roles' );
			echo '<input type="hidden" name="action" value="useraccesshub_roles"><input type="hidden" name="confirm" value="1">';
			foreach ( $confirm as $role ) {
				echo '<input type="hidden" name="roles[]" value="' . esc_attr( $role ) . '">';
			}
			printf(
				'<p>%s</p><p><button type="submit" class="button button-primary">%s</button> <a class="button" href="%s">%s</a></p>',
				/* translators: %s: the site's name. */
				esc_html( sprintf( __( 'The hub will be able to make people administrators of %s. Save anyway?', 'useraccesshub' ), Connector::site_name() ) ),
				esc_html__( 'Save anyway', 'useraccesshub' ),
				esc_url( self::url( 'roles' ) ),
				esc_html__( 'Cancel', 'useraccesshub' )
			);
			echo '</form></div>';
			$ticked = $confirm;
		}

		echo '<p>' . esc_html__( "The hub can only give the roles ticked here, and only this site can change the list. Someone who takes over a hub account still can't give themselves a role that isn't ticked.", 'useraccesshub' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'useraccesshub_roles' );
		echo '<input type="hidden" name="action" value="useraccesshub_roles">';
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'Roles the hub may give', 'useraccesshub' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Managed roles', 'useraccesshub' ) . '</legend>';
		$roles = $available;
		if ( isset( $roles[ Managed_Roles::ADMIN_LEVEL ] ) ) {
			// Administrator last, with its warning.
			$admin = $roles[ Managed_Roles::ADMIN_LEVEL ];
			unset( $roles[ Managed_Roles::ADMIN_LEVEL ] );
			$roles[ Managed_Roles::ADMIN_LEVEL ] = $admin;
		}
		foreach ( $roles as $id => $label ) {
			$admin_level = Managed_Roles::ADMIN_LEVEL === $id;
			printf(
				'<label><input type="checkbox" name="roles[]" value="%s"%s> %s <code>%s</code>%s</label>%s<br>',
				esc_attr( $id ),
				checked( in_array( $id, $ticked, true ), true, false ),
				esc_html( $label ),
				esc_html( $id ),
				$admin_level ? ' <span class="useraccesshub-admin-level">' . esc_html__( 'Admin-level', 'useraccesshub' ) . '</span>' : '',
				$admin_level ? '<p class="description">' . esc_html__( 'Anyone given this role can change this list and every other setting. Only tick it if the hub should be able to make people administrators here.', 'useraccesshub' ) . '</p>' : ''
			);
		}
		echo '</fieldset>';
		$read = $managed->last_read();
		printf(
			'<p class="description">%s %s %s</p>',
			esc_html__( 'Changes apply here straight away. The hub reads this list once a day, or when someone clicks Read roles now in the hub', 'useraccesshub' ),
			/* translators: %s: a date and time. */
			esc_html( null === $read ? __( '(not read yet).', 'useraccesshub' ) : sprintf( __( '(last read %s).', 'useraccesshub' ), self::date( $read ) ) ),
			esc_html__( 'People who already have a role you untick keep it on this site; the hub just stops giving it.', 'useraccesshub' )
		);
		echo '</td></tr></tbody></table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * The Login tab.
	 *
	 * @return void
	 */
	private static function login_tab() {
		echo '<h2>' . esc_html__( 'Logging in through the hub', 'useraccesshub' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'useraccesshub_login' );
		echo '<input type="hidden" name="action" value="useraccesshub_login">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="useraccesshub-session-lifetime">' . esc_html__( 'Longest login session', 'useraccesshub' ) . '</label></th><td><select id="useraccesshub-session-lifetime" name="session_lifetime">';
		$lifetime = Settings::session_lifetime();
		foreach ( Settings::lifetime_options() as $seconds => $label ) {
			printf( '<option value="%d"%s>%s</option>', (int) $seconds, selected( $lifetime, $seconds, false ), esc_html( $label ) );
		}
		echo '</select><p class="description">' . esc_html__( "People are logged out after this and log in through the hub again. It's also the longest someone removed in the hub could stay logged in if the hub can't reach this site.", 'useraccesshub' ) . '</p></td></tr>';
		printf(
			'<tr><th scope="row"><label for="useraccesshub-redirect">%s</label></th><td><input type="text" class="regular-text code" id="useraccesshub-redirect" name="redirect" value="%s" required maxlength="255"><p class="description">%s</p></td></tr>',
			esc_html__( 'After logging in, go to', 'useraccesshub' ),
			esc_attr( Settings::redirect() ),
			esc_html__( 'A path on this site, starting with /. Used when someone logs in from the login page or from Open site in the hub; logging in from a particular page goes back to that page.', 'useraccesshub' )
		);
		echo '</tbody></table>';
		submit_button();
		echo '</form>';

		echo '<h2>' . esc_html__( 'The login page', 'useraccesshub' ) . '</h2>';
		printf(
			'<p>%s <a href="%s">%s</a></p>',
			esc_html__( 'The login page shows Log in with User Access Hub above the username and password form. Accounts linked to the hub can only log in through the hub; other accounts log in with their password as before.', 'useraccesshub' ),
			esc_url( wp_login_url() ),
			esc_html__( 'See the login page', 'useraccesshub' )
		);
		echo '<h2>' . esc_html__( "If the hub can't be used", 'useraccesshub' ) . '</h2>';
		echo '<p>' . esc_html__( 'An administrator with command-line access can create a one-time login link for any account:', 'useraccesshub' ) . '</p>';
		$user = wp_get_current_user();
		echo '<pre><code>wp uah login-link ' . esc_html( $user->user_login ) . '</code></pre>';
		echo '<p>' . esc_html__( 'The link works once, within 15 minutes. The session it starts lasts at most 1 hour and is marked in the log. It works even when the hub is down or the group is paused.', 'useraccesshub' ) . '</p>';
	}

	/**
	 * Starts connecting.
	 *
	 * @return void
	 */
	public static function handle_connect() {
		self::guard();
		check_admin_referer( 'useraccesshub_connect' );
		if ( '' !== Site::subfolder() ) {
			self::redirect( self::url() );
		}
		$url = Plugin::connector()->start( get_current_user_id() );
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The hub's website, from the plugin's own settings.
		wp_redirect( $url );
		exit;
	}

	/**
	 * The hub sends the browser back here after approval. The state, tied
	 * to this administrator, stands in for a nonce.
	 *
	 * @return void
	 */
	public static function handle_callback() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The state is checked instead.
		$query = wp_unslash( $_GET );
		try {
			$result = Plugin::connector()->finish( get_current_user_id(), $query );
			// Fetch the keys and check the clock straight away.
			Plugin::checks()->run();
			$link = ' <a href="' . esc_url( $result['hub_url'] ) . '">';
			self::flash(
				'success',
				$result['environment']
					? esc_html__( 'This environment is connected. People assigned to the site can log in here.', 'useraccesshub' ) . $link . esc_html__( 'Open this site in User Access Hub →', 'useraccesshub' ) . '</a>'
					: esc_html__( "Connected. Nobody can log in through the hub until they're given access.", 'useraccesshub' ) . $link . esc_html__( 'Give people access in User Access Hub →', 'useraccesshub' ) . '</a>'
			);
		} catch ( Connect_Failed $e ) {
			self::flash( 'error', esc_html( $e->getMessage() ) );
		}
		self::redirect( self::url() );
	}

	/**
	 * Run checks now.
	 *
	 * @return void
	 */
	public static function handle_run_checks() {
		self::guard();
		check_admin_referer( 'useraccesshub_run_checks' );
		$checks = Plugin::checks();
		$checks->run();
		$worst = Checks::worst( $checks->results() );
		if ( 'ok' === $worst ) {
			self::flash( 'success', esc_html__( 'All checks passed.', 'useraccesshub' ) );
		} elseif ( 'warning' === $worst ) {
			self::flash( 'warning', esc_html__( 'The checks finished with warnings.', 'useraccesshub' ) );
		} else {
			self::flash( 'error', esc_html__( 'Some checks failed.', 'useraccesshub' ) );
		}
		self::redirect( self::url() );
	}

	/**
	 * Saves the managed roles, asking first when administrator is newly
	 * ticked.
	 *
	 * @return void
	 */
	public static function handle_roles() {
		self::guard();
		check_admin_referer( 'useraccesshub_roles' );
		$managed = Plugin::managed_roles();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each is sanitized below.
		$posted  = isset( $_POST['roles'] ) && is_array( $_POST['roles'] ) ? wp_unslash( $_POST['roles'] ) : array();
		$roles   = array_values( array_map( 'sanitize_key', array_filter( $posted, 'is_string' ) ) );
		$before  = $managed->ids();
		$user_id = get_current_user_id();
		$newly   = in_array( Managed_Roles::ADMIN_LEVEL, $roles, true ) && ! in_array( Managed_Roles::ADMIN_LEVEL, $before, true );
		if ( $newly && empty( $_POST['confirm'] ) ) {
			set_transient( self::PENDING . $user_id, $roles, HOUR_IN_SECONDS );
			self::redirect( self::url( 'roles', array( 'confirm' => 'administrator' ) ) );
		}
		delete_transient( self::PENDING . $user_id );
		$saved = $managed->save( $roles );
		if ( $saved !== $before ) {
			Log::add(
				'settings',
				/* translators: %s: role machine names, or "none". */
				sprintf( __( 'Changed the managed roles to: %s.', 'useraccesshub' ), array() === $saved ? __( 'none', 'useraccesshub' ) : implode( ', ', $saved ) ),
				$user_id
			);
		}
		self::flash( 'success', esc_html__( 'Settings saved.', 'useraccesshub' ) );
		self::redirect( self::url( 'roles' ) );
	}

	/**
	 * Saves the Login tab.
	 *
	 * @return void
	 */
	public static function handle_login() {
		self::guard();
		check_admin_referer( 'useraccesshub_login' );
		$lifetime = isset( $_POST['session_lifetime'] ) ? (int) $_POST['session_lifetime'] : 0;
		$redirect = isset( $_POST['redirect'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['redirect'] ) ) ) : '';
		if ( ! in_array( $lifetime, Settings::LIFETIMES, true ) ) {
			self::flash( 'error', esc_html__( 'Choose one of the session lengths.', 'useraccesshub' ) );
			self::redirect( self::url( 'login' ) );
		}
		if ( ! Settings::is_local_path( $redirect ) ) {
			self::flash( 'error', esc_html__( 'After logging in, go to: enter a path on this site, starting with /, such as /wp-admin/.', 'useraccesshub' ) );
			self::redirect( self::url( 'login' ) );
		}
		$changed = Settings::session_lifetime() !== $lifetime || Settings::redirect() !== $redirect;
		update_option( Settings::OPTION_SESSION_LIFETIME, $lifetime );
		update_option( Settings::OPTION_REDIRECT, $redirect );
		if ( $changed ) {
			Log::add(
				'settings',
				/* translators: 1: a session length, 2: a path. */
				sprintf( __( 'Changed the login settings: sessions last at most %1$s; after logging in, go to %2$s.', 'useraccesshub' ), Settings::lifetime_options()[ $lifetime ], $redirect ),
				get_current_user_id()
			);
		}
		self::flash( 'success', esc_html__( 'Settings saved.', 'useraccesshub' ) );
		self::redirect( self::url( 'login' ) );
	}

	/**
	 * Disconnect, and Disconnect and deactivate.
	 *
	 * @return void
	 */
	public static function handle_disconnect() {
		self::guard();
		check_admin_referer( 'useraccesshub_disconnect' );
		$mode       = isset( $_POST['accounts'] ) ? sanitize_key( wp_unslash( $_POST['accounts'] ) ) : 'keep';
		$reassign   = isset( $_POST['reassign'] ) ? absint( $_POST['reassign'] ) : 0;
		$deactivate = ! empty( $_POST['deactivate'] );
		$back       = self::url( 'disconnect', $deactivate ? array( 'deactivate' => '1' ) : array() );
		try {
			Plugin::disconnector()->disconnect( $mode, 'delete' === $mode ? $reassign : null, get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			self::flash( 'error', esc_html( $e->getMessage() ) );
			self::redirect( $back );
			return;
		}
		if ( $deactivate ) {
			if ( ! function_exists( 'deactivate_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			deactivate_plugins( plugin_basename( USERACCESSHUB_FILE ) );
			self::redirect( add_query_arg( 'deactivate', 'true', admin_url( 'plugins.php' ) ) );
			return;
		}
		self::flash( 'success', esc_html__( 'Disconnected from User Access Hub.', 'useraccesshub' ) );
		self::redirect( self::url() );
	}

	/**
	 * The Connect button, posted with a nonce.
	 *
	 * @param string $label   The button's label.
	 * @param bool   $primary Whether it's the primary button.
	 * @return void
	 */
	private static function connect_button( $label, $primary ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'useraccesshub_connect' );
		echo '<input type="hidden" name="action" value="useraccesshub_connect">';
		printf( '<p><button type="submit" class="button%s">%s</button></p>', $primary ? ' button-primary' : '', esc_html( $label ) );
		echo '</form>';
	}

	/**
	 * The link to the Disconnect page.
	 *
	 * @return void
	 */
	private static function disconnect_link() {
		printf(
			'<p><a class="button useraccesshub-danger" href="%s">%s</a></p>',
			esc_url( self::url( 'disconnect' ) ),
			esc_html__( 'Disconnect…', 'useraccesshub' )
		);
	}

	/**
	 * Says why Connect is unavailable when WordPress is in a folder.
	 *
	 * @return bool Whether the address has no folder.
	 */
	private static function folder_ok() {
		$folder = Site::subfolder();
		if ( '' === $folder ) {
			return true;
		}
		self::notice(
			'error',
			esc_html(
				sprintf(
					/* translators: %s: a folder, such as /blog. */
					__( "This site's address has a folder (%s). User Access Hub reaches WordPress at the root of its address, so this site can't be connected until its Site Address (URL) in Settings › General has no folder.", 'useraccesshub' ),
					$folder
				)
			)
		);
		return false;
	}

	/**
	 * Shows the Copy button and makes it copy.
	 *
	 * @return void
	 */
	private static function copy_script() {
		?>
		<script>
		document.querySelectorAll( '[data-useraccesshub-copy]' ).forEach( function ( button ) {
			if ( ! navigator.clipboard ) {
				return;
			}
			button.hidden = false;
			button.addEventListener( 'click', function () {
				var text = document.getElementById( button.getAttribute( 'data-useraccesshub-copy' ) ).textContent;
				navigator.clipboard.writeText( text ).then( function () {
					button.textContent = <?php echo wp_json_encode( __( 'Copied', 'useraccesshub' ) ); ?>;
				} );
			} );
		} );
		</script>
		<?php
	}

	/**
	 * Prints a notice.
	 *
	 * @param string $type error, warning, success or info.
	 * @param string $html The message, already escaped.
	 * @return void
	 */
	private static function notice( $type, $html ) {
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller.
	}

	/**
	 * Keeps a notice for the administrator's next page.
	 *
	 * @param string $type error, warning, success or info.
	 * @param string $html The message, already escaped.
	 * @return void
	 */
	private static function flash( $type, $html ) {
		set_transient(
			self::FLASH . get_current_user_id(),
			array(
				'type' => $type,
				'html' => $html,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Shows the kept notice, once.
	 *
	 * @return void
	 */
	private static function show_flash() {
		$key   = self::FLASH . get_current_user_id();
		$flash = get_transient( $key );
		if ( is_array( $flash ) && isset( $flash['type'], $flash['html'] ) ) {
			delete_transient( $key );
			self::notice( (string) $flash['type'], wp_kses_post( (string) $flash['html'] ) );
		}
	}

	/**
	 * Refuses anyone but an administrator.
	 *
	 * @return void
	 */
	private static function guard() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage options for this site.', 'useraccesshub' ), 403 );
		}
	}

	/**
	 * Redirects to a page of this site, and stops.
	 *
	 * @param string $url The address.
	 * @return void
	 */
	private static function redirect( $url ) {
		wp_safe_redirect( $url );
		exit;
	}
}
