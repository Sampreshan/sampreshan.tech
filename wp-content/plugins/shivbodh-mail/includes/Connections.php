<?php
/**
 * Storage and ordering of connections.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

use ShivBodh\Mail\Mailers\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Connections are stored in a non-autoloaded option keyed by id.
 */
final class Connections {

	const OPTION = 'sbm_connections';

	/** @var Connection[]|null */
	private static $cache = null;

	/**
	 * All connections keyed by id.
	 *
	 * @return Connection[]
	 */
	public static function all() {
		if ( null === self::$cache ) {
			self::$cache = array();
			$stored      = get_option( self::OPTION, array() );

			if ( is_array( $stored ) ) {
				foreach ( $stored as $id => $data ) {
					if ( ! is_array( $data ) ) {
						continue;
					}
					$data['id']          = (string) $id;
					self::$cache[ $id ] = Connection::from_array( $data );
				}
			}
		}

		return self::$cache;
	}

	/**
	 * One connection.
	 *
	 * @param string $id Id.
	 *
	 * @return Connection|null
	 */
	public static function get( $id ) {
		$all = self::all();

		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Save (insert or update).
	 *
	 * @param Connection $connection Connection.
	 */
	public static function save( Connection $connection ) {
		if ( '' === $connection->id ) {
			$connection->id = self::new_id( $connection->mailer );
		}

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$stored[ $connection->id ] = $connection->to_array();

		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $stored, '', false );
		} else {
			update_option( self::OPTION, $stored, false );
		}

		self::$cache = null;

		// The first connection becomes primary automatically.
		if ( '' === (string) Settings::get( 'primary' ) ) {
			Settings::update( array( 'primary' => $connection->id ) );
		}
	}

	/**
	 * Delete.
	 *
	 * @param string $id Id.
	 */
	public static function delete( $id ) {
		$stored = get_option( self::OPTION, array() );

		if ( is_array( $stored ) && isset( $stored[ $id ] ) ) {
			unset( $stored[ $id ] );
			update_option( self::OPTION, $stored, false );
		}

		self::$cache = null;

		if ( Settings::get( 'primary' ) === $id ) {
			$remaining = array_keys( self::all() );
			Settings::update( array( 'primary' => $remaining ? (string) $remaining[0] : '' ) );
		}

		$backups = array_values( array_diff( (array) Settings::get( 'backups', array() ), array( $id ) ) );
		Settings::replace( 'backups', $backups );

		$rules = (array) Settings::get( 'routing', array() );
		foreach ( $rules as $i => $rule ) {
			if ( isset( $rule['connection'] ) && $rule['connection'] === $id ) {
				$rules[ $i ]['enabled'] = false;
			}
		}
		Settings::replace( 'routing', array_values( $rules ) );
	}

	/**
	 * Unique slug-like id.
	 *
	 * @param string $mailer Mailer id.
	 *
	 * @return string
	 */
	public static function new_id( $mailer ) {
		$base = sanitize_key( $mailer ? $mailer : 'connection' );
		$id   = $base;
		$i    = 2;

		while ( null !== self::get( $id ) ) {
			$id = $base . '-' . $i;
			++$i;
		}

		return $id;
	}

	/**
	 * Primary connection, or a virtual PHP mail() connection when nothing is configured.
	 *
	 * @return Connection
	 */
	public static function primary() {
		$primary = self::get( (string) Settings::get( 'primary' ) );

		if ( $primary && $primary->enabled ) {
			return $primary;
		}

		foreach ( self::all() as $connection ) {
			if ( $connection->enabled ) {
				return $connection;
			}
		}

		return self::virtual_default();
	}

	/**
	 * Default delivery chain: primary first, then backups in order.
	 *
	 * @return Connection[]
	 */
	public static function default_chain() {
		$chain = array( self::primary() );

		foreach ( (array) Settings::get( 'backups', array() ) as $id ) {
			$connection = self::get( (string) $id );
			if ( $connection && $connection->enabled ) {
				$chain[] = $connection;
			}
		}

		return self::unique( $chain );
	}

	/**
	 * Remove duplicates while keeping order.
	 *
	 * @param Connection[] $chain Chain.
	 *
	 * @return Connection[]
	 */
	public static function unique( array $chain ) {
		$seen = array();
		$out  = array();

		foreach ( $chain as $connection ) {
			if ( ! $connection instanceof Connection || isset( $seen[ $connection->id ] ) ) {
				continue;
			}
			$seen[ $connection->id ] = true;
			$out[]                   = $connection;
		}

		return $out;
	}

	/**
	 * Built-in connection that uses PHP mail(), the same transport WordPress uses.
	 *
	 * @return Connection
	 */
	public static function virtual_default() {
		$c          = new Connection();
		$c->id      = '__default';
		$c->label   = __( 'WordPress default (PHP mail)', 'shivbodh-mail' );
		$c->mailer  = 'phpmail';
		$c->virtual = true;

		return $c;
	}

	/**
	 * Role of a connection in the default chain, for display.
	 *
	 * @param string $id Id.
	 *
	 * @return string primary|backup|''
	 */
	public static function role( $id ) {
		if ( (string) Settings::get( 'primary' ) === $id ) {
			return 'primary';
		}

		return in_array( $id, (array) Settings::get( 'backups', array() ), true ) ? 'backup' : '';
	}

	/**
	 * Is the mailer of a connection known?
	 *
	 * @param Connection $connection Connection.
	 *
	 * @return bool
	 */
	public static function is_valid( Connection $connection ) {
		return null !== Registry::get( $connection->mailer );
	}

	/**
	 * Forget the cache.
	 */
	public static function flush() {
		self::$cache = null;
	}
}
