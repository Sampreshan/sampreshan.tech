<?php
/**
 * Plugin settings: defaults, storage and lookups.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * All non-connection settings live in one option. Connections are stored separately
 * (see Connections) so that secrets never sit in an autoloaded option.
 */
final class Settings {

	const OPTION = 'sbm_settings';

	/**
	 * Per-request cache.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Alert channel fields that hold secrets and are stored encrypted.
	 *
	 * @var array
	 */
	const SECRET_PATHS = array(
		'alerts.channels.telegram.token',
		'alerts.channels.twilio.token',
		'alerts.channels.whatsapp.token',
		'alerts.channels.webhook.secret',
		'alerts.channels.slack.url',
		'alerts.channels.discord.url',
		'alerts.channels.teams.url',
	);

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// off = WordPress sends mail itself; on = ShivBodh Mail delivers all mail.
			'mode'                   => 'off',
			'primary'                => '',
			'backups'                => array(),
			'from_email'             => '',
			'from_name'              => '',
			'force_from_email'       => false,
			'force_from_name'        => false,
			'return_path'            => true,
			'reply_to_original_from' => true,
			'auto_text'              => true,
			'message_id_domain'      => true,
			'routing'                => array(),
			'queue'                  => array(
				'enabled'      => true,
				'max_attempts' => 10,
				'async'        => false,
			),
			'log'                    => array(
				'enabled'          => true,
				'store_content'    => true,
				'save_attachments' => false,
				'retention_days'   => 90,
				'content_days'     => 30,
			),
			'alerts'                 => array(
				'enabled'  => false,
				'throttle' => 30,
				'events'   => array(
					'failure'  => true,
					'failover' => true,
					'retry'    => false,
					'breaker'  => true,
					'backlog'  => true,
				),
				'channels' => array(
					'email'    => array(
						'enabled' => false,
						'to'      => '',
					),
					'telegram' => array(
						'enabled' => false,
						'token'   => '',
						'chat_id' => '',
					),
					'slack'    => array(
						'enabled' => false,
						'url'     => '',
					),
					'discord'  => array(
						'enabled' => false,
						'url'     => '',
					),
					'teams'    => array(
						'enabled' => false,
						'url'     => '',
					),
					'twilio'   => array(
						'enabled' => false,
						'sid'     => '',
						'token'   => '',
						'from'    => '',
						'to'      => '',
					),
					'whatsapp' => array(
						'enabled'  => false,
						'token'    => '',
						'phone_id' => '',
						'to'       => '',
						'template' => '',
						'language' => 'en',
					),
					'webhook'  => array(
						'enabled' => false,
						'url'     => '',
						'secret'  => '',
					),
				),
			),
			'summary'                => array(
				'enabled' => true,
				'to'      => '',
			),
			'controls'               => array(),
			'tracking'               => array(
				'opens'  => false,
				'clicks' => false,
			),
			'block_all'              => false,
			'debug'                  => false,
			'uninstall_remove'       => false,
		);
	}

	/**
	 * Full settings array merged over the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = self::merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}

		return self::$cache;
	}

	/**
	 * Read one value by dotted path, e.g. "queue.max_attempts".
	 *
	 * @param string $path    Dotted path.
	 * @param mixed  $default Fallback.
	 *
	 * @return mixed
	 */
	public static function get( $path, $default = null ) {
		$value = self::all();

		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return $default;
			}
			$value = $value[ $key ];
		}

		if ( in_array( $path, self::SECRET_PATHS, true ) && is_string( $value ) ) {
			$value = Crypto::decrypt( $value );
		}

		return $value;
	}

	/**
	 * Merge a partial array into the stored settings and save.
	 *
	 * @param array $patch Values to change.
	 */
	public static function update( array $patch ) {
		$current = get_option( self::OPTION, array() );
		$current = is_array( $current ) ? $current : array();
		$next    = self::merge( $current, $patch );

		update_option( self::OPTION, $next, true );
		self::$cache = null;
	}

	/**
	 * Replace a list-type value (routing rules, backups) without recursive merging.
	 *
	 * @param string $key   Top-level key.
	 * @param array  $value New value.
	 */
	public static function replace( $key, $value ) {
		$current         = get_option( self::OPTION, array() );
		$current         = is_array( $current ) ? $current : array();
		$current[ $key ] = $value;

		update_option( self::OPTION, $current, true );
		self::$cache = null;
	}

	/**
	 * Store a secret alert field encrypted. An empty value keeps the saved secret.
	 *
	 * @param array  $patch Patch being built (by reference).
	 * @param string $path  Dotted path of the secret.
	 * @param string $value Plain value from the form.
	 * @param bool   $clear Remove the saved secret.
	 */
	public static function patch_secret( array &$patch, $path, $value, $clear = false ) {
		$value = trim( (string) $value );

		if ( '' === $value && ! $clear ) {
			return;
		}

		$stored = $clear ? '' : Crypto::encrypt( $value );
		$ref    = &$patch;

		foreach ( explode( '.', $path ) as $key ) {
			if ( ! isset( $ref[ $key ] ) || ! is_array( $ref[ $key ] ) ) {
				$ref[ $key ] = array();
			}
			$ref = &$ref[ $key ];
		}

		$ref = $stored;
	}

	/**
	 * Whether a secret alert field has a stored value.
	 *
	 * @param string $path Dotted path.
	 *
	 * @return bool
	 */
	public static function has_secret( $path ) {
		$value = self::all();

		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return false;
			}
			$value = $value[ $key ];
		}

		return is_string( $value ) && '' !== $value;
	}

	/**
	 * Is ShivBodh Mail delivering the site's email right now?
	 *
	 * @return bool
	 */
	public static function is_on() {
		if ( defined( 'SBM_MODE' ) ) {
			return 'on' === SBM_MODE;
		}

		return 'on' === self::get( 'mode' );
	}

	/**
	 * Forget the per-request cache (used by tests and after imports).
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Recursive merge where associative arrays merge and lists are replaced.
	 *
	 * @param array $base  Base values.
	 * @param array $patch Overrides.
	 *
	 * @return array
	 */
	public static function merge( array $base, array $patch ) {
		foreach ( $patch as $key => $value ) {
			if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! self::is_list( $value ) && ! self::is_list( $base[ $key ] ) ) {
				$base[ $key ] = self::merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}

		return $base;
	}

	/**
	 * PHP 7.4-safe array_is_list().
	 *
	 * @param array $value Array.
	 *
	 * @return bool
	 */
	private static function is_list( array $value ) {
		if ( array() === $value ) {
			return false;
		}

		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}
}
