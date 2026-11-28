<?php
/**
 * Sending limits and the circuit breaker.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * - Limits count successful sends per connection in the attempts table.
 * - The breaker skips a connection for a few minutes after repeated failures so that
 *   page loads (checkout, forms) do not wait for a dead server on every email.
 */
final class Limits {

	const BREAKER_OPTION   = 'sbm_breaker';
	const FAILS_TO_OPEN    = 3;
	const FAIL_WINDOW      = 600;
	const COOLDOWN_SECONDS = 300;
	const MAX_COOLDOWN     = 1800;

	/**
	 * Windows in seconds.
	 *
	 * @var array
	 */
	const WINDOWS = array(
		'minute' => 60,
		'hour'   => 3600,
		'day'    => 86400,
	);

	/**
	 * Is a connection over one of its limits?
	 *
	 * @param Connection $connection Connection.
	 *
	 * @return array|false [window, limit, seconds until a slot frees] or false.
	 */
	public static function over_limit( Connection $connection ) {
		global $wpdb;

		$table = Log::attempts_table();

		foreach ( self::WINDOWS as $window => $seconds ) {
			$limit = isset( $connection->limits[ $window ] ) ? (int) $connection->limits[ $window ] : 0;

			if ( $limit <= 0 ) {
				continue;
			}

			$since = Log::now( -$seconds );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE connection_id = %s AND ok = 1 AND created_at >= %s", $connection->id, $since ) );

			if ( $count >= $limit ) {
				// The oldest send inside the window decides when a slot frees up.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$oldest = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(created_at) FROM {$table} WHERE connection_id = %s AND ok = 1 AND created_at >= %s", $connection->id, $since ) );
				$wait   = $oldest ? max( 30, strtotime( $oldest . ' UTC' ) + $seconds - time() ) : $seconds;

				return array( $window, $limit, (int) $wait );
			}
		}

		return false;
	}

	/**
	 * Breaker state of all connections.
	 *
	 * @return array
	 */
	private static function state() {
		$state = get_option( self::BREAKER_OPTION, array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Is the breaker open (connection cooling down)?
	 *
	 * @param Connection $connection Connection.
	 *
	 * @return int Seconds left, 0 when closed.
	 */
	public static function cooling( Connection $connection ) {
		$state = self::state();

		if ( empty( $state[ $connection->id ]['open_until'] ) ) {
			return 0;
		}

		return max( 0, (int) $state[ $connection->id ]['open_until'] - time() );
	}

	/**
	 * Record the outcome of an attempt.
	 *
	 * @param Connection $connection Connection.
	 * @param Result     $result     Result.
	 *
	 * @return bool True when this attempt opened the breaker.
	 */
	public static function record( Connection $connection, Result $result ) {
		$state = self::state();
		$entry = isset( $state[ $connection->id ] ) ? (array) $state[ $connection->id ] : array();
		$now   = time();

		if ( $result->ok || $result->partial ) {
			if ( $entry ) {
				unset( $state[ $connection->id ] );
				update_option( self::BREAKER_OPTION, $state, false );
			}

			return false;
		}

		// Only connection-level problems count, not refusals of one message or recipient.
		if ( ! in_array( $result->class, array( Result::TRANSIENT, Result::CONFIG ), true ) ) {
			return false;
		}

		if ( empty( $entry['first'] ) || $now - (int) $entry['first'] > self::FAIL_WINDOW ) {
			$entry = array(
				'first' => $now,
				'fails' => 0,
				'trips' => isset( $entry['trips'] ) ? (int) $entry['trips'] : 0,
			);
		}

		$entry['fails']      = (int) $entry['fails'] + 1;
		$entry['last_error'] = substr( $result->summary(), 0, 300 );
		$opened              = false;

		if ( $entry['fails'] >= self::FAILS_TO_OPEN ) {
			$entry['trips']      = (int) $entry['trips'] + 1;
			$cooldown            = min( self::MAX_COOLDOWN, self::COOLDOWN_SECONDS * (int) pow( 2, max( 0, $entry['trips'] - 1 ) ) );
			$entry['open_until'] = $now + $cooldown;
			$entry['fails']      = 0;
			$entry['first']      = $now;
			$opened              = true;
		}

		$state[ $connection->id ] = $entry;
		update_option( self::BREAKER_OPTION, $state, false );

		return $opened;
	}

	/**
	 * Close the breaker manually.
	 *
	 * @param string $id Connection id.
	 */
	public static function reset( $id ) {
		$state = self::state();
		unset( $state[ $id ] );
		update_option( self::BREAKER_OPTION, $state, false );
	}

	/**
	 * Usage numbers for the admin.
	 *
	 * @param Connection $connection Connection.
	 *
	 * @return array window => count
	 */
	public static function usage( Connection $connection ) {
		global $wpdb;

		$table = Log::attempts_table();
		$out   = array();

		foreach ( self::WINDOWS as $window => $seconds ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$out[ $window ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE connection_id = %s AND ok = 1 AND created_at >= %s", $connection->id, Log::now( -$seconds ) ) );
		}

		return $out;
	}
}
