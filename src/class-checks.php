<?php
/**
 * Checks
 *
 * @package useraccesshub
 */

namespace UserAccessHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The site's checks of its own connection, run hourly on WP-Cron and from
 * Run checks now.
 *
 * Running them only fetches the hub's keys and notes the time. The results
 * are worked out from what's stored whenever they're shown, so the
 * Connection tab and the Dashboard notice always agree.
 */
final class Checks {

	const CRON_HOOK       = 'useraccesshub_checks';
	const CLOCK_LIMIT     = 30;
	const MESSAGE_LIMIT   = 2 * DAY_IN_SECONDS;
	const OPTION_RAN      = 'useraccesshub_checks_ran';
	const OPTION_MESSAGE  = 'useraccesshub_last_message';
	const OPTION_VERIFIED = 'useraccesshub_verified';
	const FIREWALL_DOCS   = 'https://docs.useraccesshub.com/guides/firewalls/';

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * The hub's keys.
	 *
	 * @var Key_Set
	 */
	private $key_set;

	/**
	 * The addresses seen registered.
	 *
	 * @var Origins
	 */
	private $origins;

	/**
	 * Constructor.
	 *
	 * @param Connection $connection The connection.
	 * @param Key_Set    $key_set    The hub's keys.
	 * @param Origins    $origins    The addresses seen registered.
	 */
	public function __construct( Connection $connection, Key_Set $key_set, Origins $origins ) {
		$this->connection = $connection;
		$this->key_set    = $key_set;
		$this->origins    = $origins;
	}

	/**
	 * Runs the checks: fetches the keys when connected.
	 *
	 * @return void
	 */
	public function run() {
		if ( $this->connection->is_connected() ) {
			$this->key_set->refresh();
		}
		update_option( self::OPTION_RAN, Clock::now(), false );
	}

	/**
	 * When the checks last ran.
	 *
	 * @return int|null
	 */
	public function last_run() {
		$ran = get_option( self::OPTION_RAN );
		return is_numeric( $ran ) ? (int) $ran : null;
	}

	/**
	 * Notes a signed message from the hub. The verify request also says the
	 * hub reached this address.
	 *
	 * @param string      $type   What it was, in plain words.
	 * @param string|null $origin The address it reached, for a verify request.
	 * @return void
	 */
	public function record_message( $type, $origin = null ) {
		$now = Clock::now();
		update_option(
			self::OPTION_MESSAGE,
			array(
				'time' => $now,
				'type' => $type,
			),
			false
		);
		if ( null !== $origin ) {
			$verified                          = get_option( self::OPTION_VERIFIED, array() );
			$verified                          = is_array( $verified ) ? $verified : array();
			$verified[ strtolower( $origin ) ] = $now;
			update_option( self::OPTION_VERIFIED, array_slice( $verified, -Origins::MAX, null, true ), false );
		}
	}

	/**
	 * When the hub last reached an address.
	 *
	 * @param string $origin The address.
	 * @return int|null
	 */
	public function verified( $origin ) {
		$verified = get_option( self::OPTION_VERIFIED, array() );
		$origin   = strtolower( $origin );
		return is_array( $verified ) && isset( $verified[ $origin ] ) && is_numeric( $verified[ $origin ] ) ? (int) $verified[ $origin ] : null;
	}

	/**
	 * Forgets what the checks and messages recorded.
	 *
	 * @return void
	 */
	public function clear() {
		delete_option( self::OPTION_RAN );
		delete_option( self::OPTION_MESSAGE );
		delete_option( self::OPTION_VERIFIED );
	}

	/**
	 * The results, keyed by check.
	 *
	 * @return array<string, array{level: string, title: string, value: string, description: string|null}>
	 */
	public function results() {
		$fetch   = $this->key_set->last_fetch();
		$results = array(
			'keys'     => $this->keys_result( $fetch ),
			'clock'    => $this->clock_result( $fetch ),
			'https'    => $this->https_result(),
			'messages' => $this->messages_result(),
		);
		$folder  = Site::subfolder();
		if ( '' !== $folder ) {
			$results = array( 'address' => self::address_result( $folder ) ) + $results;
		}
		return $results;
	}

	/**
	 * The worst level among results: error, warning or ok.
	 *
	 * @param array<string, array{level: string, title: string, value: string, description: string|null}> $results The results.
	 * @return string
	 */
	public static function worst( array $results ) {
		$levels = array_column( $results, 'level' );
		if ( in_array( 'error', $levels, true ) ) {
			return 'error';
		}
		return in_array( 'warning', $levels, true ) ? 'warning' : 'ok';
	}

	/**
	 * How many results need attention.
	 *
	 * @param array<string, array{level: string, title: string, value: string, description: string|null}> $results The results.
	 * @return int
	 */
	public static function failing( array $results ) {
		return count(
			array_filter(
				$results,
				static function ( $result ) {
					return 'ok' !== $result['level'];
				}
			)
		);
	}

	/**
	 * WordPress in a subfolder: the hub reaches sites at the root of their
	 * address only.
	 *
	 * @param string $folder The folder, such as /blog.
	 * @return array{level: string, title: string, value: string, description: string|null}
	 */
	private static function address_result( $folder ) {
		return array(
			'level'       => 'error',
			'title'       => __( 'Site Address', 'useraccesshub' ),
			/* translators: %s: a folder, such as /blog. */
			'value'       => sprintf( __( 'In a folder (%s)', 'useraccesshub' ), $folder ),
			'description' => __( 'User Access Hub reaches WordPress at the root of its address, so logins through the hub need the Site Address (URL) in Settings › General to have no folder.', 'useraccesshub' ),
		);
	}

	/**
	 * The keys check.
	 *
	 * @param array{url: string, fetched: int, date: int|null, etag: string, error: string|null, count: int}|null $fetch The last fetch.
	 * @return array{level: string, title: string, value: string, description: string|null}
	 */
	private function keys_result( $fetch ) {
		$title = __( "Hub's public keys", 'useraccesshub' );
		if ( null === $fetch ) {
			return array(
				'level'       => 'warning',
				'title'       => $title,
				'value'       => __( 'Not fetched yet', 'useraccesshub' ),
				'description' => __( 'They are fetched when the checks run and when someone logs in.', 'useraccesshub' ),
			);
		}
		if ( null === $fetch['error'] ) {
			return array(
				'level'       => 'ok',
				'title'       => $title,
				/* translators: %s: a date and time. */
				'value'       => sprintf( __( 'Fetched %s', 'useraccesshub' ), Admin::date( $fetch['fetched'] ) ),
				'description' => null,
			);
		}
		$held = $fetch['count'] > 0
			/* translators: %s: a date and time. */
			? sprintf( __( 'This site keeps using the keys fetched %s, so logins still work for now.', 'useraccesshub' ), Admin::date( $fetch['fetched'] ) )
			: __( 'This site has no keys yet, so nobody can log in through the hub.', 'useraccesshub' );
		return array(
			'level'       => $fetch['count'] > 0 ? 'warning' : 'error',
			'title'       => $title,
			'value'       => __( "Couldn't fetch them", 'useraccesshub' ),
			/* translators: 1: the error, 2: the keys address, 3: whether logins still work. */
			'description' => sprintf( __( '%1$s Check that this site can make HTTPS requests to %2$s. %3$s', 'useraccesshub' ), $fetch['error'], $fetch['url'], $held ),
		);
	}

	/**
	 * The clock check: the time of the last successful key fetch against
	 * that response's Date header.
	 *
	 * @param array{url: string, fetched: int, date: int|null, etag: string, error: string|null, count: int}|null $fetch The last fetch.
	 * @return array{level: string, title: string, value: string, description: string|null}
	 */
	private function clock_result( $fetch ) {
		$title = __( 'Server clock', 'useraccesshub' );
		if ( null === $fetch || null === $fetch['date'] || 0 === $fetch['fetched'] ) {
			return array(
				'level'       => 'warning',
				'title'       => $title,
				'value'       => __( 'Not checked yet', 'useraccesshub' ),
				'description' => __( "It's compared with the hub's clock when the keys are fetched.", 'useraccesshub' ),
			);
		}
		$offset  = $fetch['fetched'] - $fetch['date'];
		$seconds = abs( $offset );
		if ( $seconds <= self::CLOCK_LIMIT ) {
			$within = max( 1, $seconds );
			return array(
				'level'       => 'ok',
				'title'       => $title,
				/* translators: %d: seconds. */
				'value'       => sprintf( _n( 'Correct: within %d second of the hub', 'Correct: within %d seconds of the hub', $within, 'useraccesshub' ), $within ),
				'description' => null,
			);
		}
		return array(
			'level'       => 'error',
			'title'       => $title,
			'value'       => $offset > 0
				/* translators: %d: seconds. */
				? sprintf( _n( '%d second fast', '%d seconds fast', $seconds, 'useraccesshub' ), $seconds )
				/* translators: %d: seconds. */
				: sprintf( _n( '%d second slow', '%d seconds slow', $seconds, 'useraccesshub' ), $seconds ),
			'description' => __( 'Logins through the hub only work for 60 seconds, so some will fail. Ask your host to turn on automatic time sync (NTP).', 'useraccesshub' ),
		);
	}

	/**
	 * The HTTPS check, on every registered address except local ones:
	 * cron has no request to look at.
	 *
	 * @return array{level: string, title: string, value: string, description: string|null}
	 */
	private function https_result() {
		$origins   = $this->origins->all();
		$origins[] = Site::origin();
		$plain     = array_unique(
			array_filter(
				$origins,
				static function ( $origin ) {
					return 0 !== strpos( $origin, 'https://' ) && ! Site::is_local( $origin );
				}
			)
		);
		if ( array() === $plain ) {
			return array(
				'level'       => 'ok',
				'title'       => __( 'HTTPS', 'useraccesshub' ),
				'value'       => __( 'On', 'useraccesshub' ),
				'description' => null,
			);
		}
		return array(
			'level'       => 'error',
			'title'       => __( 'HTTPS', 'useraccesshub' ),
			'value'       => __( 'Off', 'useraccesshub' ),
			/* translators: %s: addresses. */
			'description' => sprintf( __( '%s must use HTTPS. The hub only sends logins to HTTPS addresses, except local ones.', 'useraccesshub' ), implode( ', ', $plain ) ),
		);
	}

	/**
	 * The messages check: a warning after 2 days without one.
	 *
	 * @return array{level: string, title: string, value: string, description: string|null}
	 */
	private function messages_result() {
		$title    = __( 'Messages from the hub', 'useraccesshub' );
		$last     = get_option( self::OPTION_MESSAGE );
		$now      = Clock::now();
		$firewall = __( "If this site is behind a firewall or a password, allow the hub's addresses and let requests to /?rest_route=/useraccesshub/v1/ through. Until then, removals reach this site only when someone logs in, or when their session ends.", 'useraccesshub' );
		if ( ! is_array( $last ) || ! isset( $last['time'] ) || ! is_numeric( $last['time'] ) ) {
			$connected = get_option( Connector::OPTION_CONNECTED );
			$since     = is_array( $connected ) && isset( $connected['connected'] ) ? (int) $connected['connected'] : null;
			$overdue   = null !== $since && $now - $since > self::MESSAGE_LIMIT;
			return array(
				'level'       => $overdue ? 'warning' : 'ok',
				'title'       => $title,
				'value'       => __( 'None yet', 'useraccesshub' ),
				'description' => $overdue ? $firewall : __( 'The hub sends at least one a day.', 'useraccesshub' ),
			);
		}
		$time = (int) $last['time'];
		$age  = $now - $time;
		if ( $age <= self::MESSAGE_LIMIT ) {
			return array(
				'level'       => 'ok',
				'title'       => $title,
				'value'       => __( 'Arriving', 'useraccesshub' ),
				/* translators: 1: a date and time, 2: what it was. */
				'description' => sprintf( __( 'Last one %1$s (%2$s).', 'useraccesshub' ), Admin::date( $time ), isset( $last['type'] ) ? (string) $last['type'] : '' ),
			);
		}
		$days = intdiv( $age, DAY_IN_SECONDS );
		return array(
			'level'       => 'warning',
			'title'       => $title,
			/* translators: %d: days. */
			'value'       => sprintf( _n( 'None for %d day', 'None for %d days', $days, 'useraccesshub' ), $days ),
			/* translators: 1: a date and time, 2: what to do about it. */
			'description' => sprintf( __( 'The last one arrived %1$s. %2$s', 'useraccesshub' ), Admin::date( $time ), $firewall ),
		);
	}
}
