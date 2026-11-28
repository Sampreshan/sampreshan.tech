<?php
/**
 * Import settings from WP Mail SMTP (Lite or Pro).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the "wp_mail_smtp" option (and WPMS_* constants) and creates matching
 * ShivBodh Mail connections. Nothing in WP Mail SMTP is changed, so switching back
 * stays possible.
 */
final class Importer {

	/**
	 * WP Mail SMTP mailer => [our mailer, field map (theirs => ours)].
	 *
	 * @return array
	 */
	private static function map() {
		return array(
			'smtp'         => array( 'smtp', array() ),
			'mail'         => array( 'phpmail', array() ),
			'sendinblue'   => array( 'brevo', array( 'api_key' => 'api_key' ) ),
			'mailgun'      => array(
				'mailgun',
				array(
					'api_key' => 'api_key',
					'domain'  => 'domain',
					'region'  => 'region',
				),
			),
			'sendgrid'     => array( 'sendgrid', array( 'api_key' => 'api_key' ) ),
			'postmark'     => array(
				'postmark',
				array(
					'server_api_token' => 'server_token',
					'message_stream'   => 'message_stream',
				),
			),
			'resend'       => array( 'resend', array( 'api_key' => 'api_key' ) ),
			'smtp2go'      => array( 'smtp2go', array( 'api_key' => 'api_key' ) ),
			'mailjet'      => array(
				'mailjet',
				array(
					'api_key'    => 'api_key',
					'secret_key' => 'secret_key',
				),
			),
			'sparkpost'    => array(
				'sparkpost',
				array(
					'api_key' => 'api_key',
					'region'  => 'region',
				),
			),
			'elasticemail' => array( 'elasticemail', array( 'api_key' => 'api_key' ) ),
			'mailersend'   => array(
				'mailersend',
				array(
					'api_key'      => 'api_key',
					'has_pro_plan' => 'custom_headers',
				),
			),
			'mandrill'     => array( 'mandrill', array( 'api_key' => 'api_key' ) ),
			'sendlayer'    => array( 'sendlayer', array( 'api_key' => 'api_key' ) ),
			'smtpcom'      => array(
				'smtpcom',
				array(
					'api_key' => 'api_key',
					'channel' => 'channel',
				),
			),
			'amazonses'    => array(
				'ses',
				array(
					'client_id'     => 'access_key_id',
					'client_secret' => 'secret_access_key',
					'region'        => 'region',
				),
			),
			'gmail'        => array( 'gmail', array() ),
			'outlook'      => array( 'outlook', array() ),
			'zoho'         => array( 'zoho', array() ),
		);
	}

	/**
	 * Is there something to import?
	 *
	 * @return bool
	 */
	public static function available() {
		$options = get_option( 'wp_mail_smtp' );

		return is_array( $options ) && ! empty( $options['mail'] );
	}

	/**
	 * Preview what an import would create (no secrets).
	 *
	 * @return array active, from, connections (list of [mailer, label, complete])
	 */
	public static function preview() {
		$plan = self::plan();
		$out  = array(
			'active'      => $plan['active'],
			'from'        => $plan['from'],
			'connections' => array(),
		);

		foreach ( $plan['connections'] as $item ) {
			$out['connections'][] = array( $item['mailer'], $item['label'], $item['complete'], $item['primary'] );
		}

		return $out;
	}

	/**
	 * Import.
	 *
	 * @param bool $make_primary Make the imported active mailer the primary connection.
	 *
	 * @return array created connection ids
	 */
	public static function run( $make_primary = true ) {
		$plan    = self::plan();
		$created = array();

		foreach ( $plan['connections'] as $item ) {
			$connection          = new Connection();
			$connection->id      = Connections::new_id( 'wpms-' . $item['mailer'] );
			$connection->label   = $item['label'];
			$connection->mailer  = $item['mailer'];
			$connection->enabled = $item['primary'] || $item['complete'];

			foreach ( $item['settings'] as $key => $value ) {
				$connection->set( $key, $value, in_array( $key, $item['secrets'], true ) );
			}

			Connections::save( $connection );
			$created[] = $connection->id;

			if ( $item['primary'] && $make_primary ) {
				Settings::update( array( 'primary' => $connection->id ) );
			}
		}

		$patch = array();
		foreach ( $plan['from'] as $key => $value ) {
			$patch[ $key ] = $value;
		}
		if ( $patch ) {
			Settings::update( $patch );
		}

		Log::event( 'import', sprintf( 'Imported %d connection(s) from WP Mail SMTP.', count( $created ) ) );

		return $created;
	}

	/**
	 * Work out connections and settings.
	 *
	 * @return array
	 */
	private static function plan() {
		$options = get_option( 'wp_mail_smtp' );
		$options = is_array( $options ) ? $options : array();
		$mail    = isset( $options['mail'] ) ? (array) $options['mail'] : array();
		$active  = self::constant( 'WPMS_MAILER', isset( $mail['mailer'] ) ? (string) $mail['mailer'] : '' );
		$map     = self::map();
		$plan    = array(
			'active'      => $active,
			'from'        => array(),
			'connections' => array(),
		);

		$from_email = self::constant( 'WPMS_MAIL_FROM', isset( $mail['from_email'] ) ? (string) $mail['from_email'] : '' );
		if ( '' !== $from_email ) {
			$plan['from']['from_email']       = sanitize_email( $from_email );
			$plan['from']['force_from_email'] = (bool) self::constant( 'WPMS_MAIL_FROM_FORCE', ! empty( $mail['from_email_force'] ) );
		}

		$from_name = self::constant( 'WPMS_MAIL_FROM_NAME', isset( $mail['from_name'] ) ? (string) $mail['from_name'] : '' );
		if ( '' !== $from_name ) {
			$plan['from']['from_name']       = sanitize_text_field( $from_name );
			$plan['from']['force_from_name'] = (bool) self::constant( 'WPMS_MAIL_FROM_NAME_FORCE', ! empty( $mail['from_name_force'] ) );
		}

		$plan['from']['return_path'] = (bool) self::constant( 'WPMS_SET_RETURN_PATH', ! empty( $mail['return_path'] ) );

		foreach ( $map as $theirs => $info ) {
			$group    = isset( $options[ $theirs ] ) && is_array( $options[ $theirs ] ) ? $options[ $theirs ] : array();
			$is_main  = $theirs === $active;
			$settings = array();
			$secrets  = array();

			switch ( $theirs ) {
				case 'smtp':
					$host = (string) self::constant( 'WPMS_SMTP_HOST', isset( $group['host'] ) ? $group['host'] : '' );
					if ( '' === $host ) {
						break;
					}
					$encryption = (string) self::constant( 'WPMS_SSL', isset( $group['encryption'] ) ? $group['encryption'] : 'none' );
					$settings   = array(
						'host'        => $host,
						'port'        => (int) self::constant( 'WPMS_SMTP_PORT', isset( $group['port'] ) ? $group['port'] : 25 ),
						'encryption'  => in_array( $encryption, array( 'ssl', 'tls' ), true ) ? $encryption : 'none',
						'autotls'     => (bool) self::constant( 'WPMS_SMTP_AUTOTLS', ! empty( $group['autotls'] ) ),
						'auth'        => (bool) self::constant( 'WPMS_SMTP_AUTH', ! empty( $group['auth'] ) ),
						'user'        => (string) self::constant( 'WPMS_SMTP_USER', isset( $group['user'] ) ? $group['user'] : '' ),
						'timeout'     => 20,
						'verify_peer' => ! in_array( strtolower( $host ), array( 'localhost', '127.0.0.1', '::1' ), true ),
					);
					$pass       = defined( 'WPMS_SMTP_PASS' ) ? (string) WPMS_SMTP_PASS : self::decrypt( isset( $group['pass'] ) ? (string) $group['pass'] : '' );
					if ( '' !== $pass && $settings['auth'] ) {
						$settings['pass'] = $pass;
						$secrets[]        = 'pass';
					}
					break;

				case 'mail':
					if ( $is_main ) {
						$settings = array( 'transport' => 'mail' );
					}
					break;

				case 'gmail':
				case 'outlook':
				case 'zoho':
					if ( empty( $group['client_id'] ) || empty( $group['client_secret'] ) ) {
						break;
					}
					$settings = array(
						'client_id'     => (string) $group['client_id'],
						'client_secret' => (string) $group['client_secret'],
					);
					$secrets  = array( 'client_secret', 'access_token', 'refresh_token' );

					$access = isset( $group['access_token'] ) ? $group['access_token'] : array();
					if ( is_array( $access ) && ! empty( $access['access_token'] ) ) {
						$settings['access_token'] = (string) $access['access_token'];
						$created                  = isset( $access['created'] ) ? (int) $access['created'] : 0;
						$expires                  = isset( $access['expires_in'] ) ? (int) $access['expires_in'] : 0;
						$settings['expires_at']   = $created && $expires ? $created + $expires : 0;
					}

					$refresh = isset( $group['refresh_token'] ) ? $group['refresh_token'] : ( is_array( $access ) && isset( $access['refresh_token'] ) ? $access['refresh_token'] : '' );
					if ( is_string( $refresh ) && '' !== $refresh ) {
						$settings['refresh_token'] = $refresh;
					}

					$user = isset( $group['user_details'] ) && is_array( $group['user_details'] ) ? $group['user_details'] : array();
					if ( ! empty( $user['email'] ) ) {
						$settings['account_email'] = sanitize_email( $user['email'] );
					}

					if ( 'zoho' === $theirs ) {
						$settings['region'] = isset( $group['domain'] ) ? (string) $group['domain'] : 'in';
						if ( ! empty( $user['account_id'] ) ) {
							$settings['account_id'] = (string) $user['account_id'];
						}
					}
					break;

				default:
					foreach ( $info[1] as $their_key => $our_key ) {
						$const = 'WPMS_' . strtoupper( $theirs ) . '_' . strtoupper( $their_key );
						$value = self::constant( $const, isset( $group[ $their_key ] ) ? $group[ $their_key ] : '' );

						if ( 'region' === $our_key ) {
							$value = strtolower( (string) $value );
						}

						if ( '' !== $value && null !== $value ) {
							$settings[ $our_key ] = is_bool( $value ) ? $value : (string) $value;
						}
					}
					foreach ( array( 'api_key', 'secret_key', 'server_token', 'secret_access_key' ) as $secret ) {
						if ( isset( $settings[ $secret ] ) ) {
							$secrets[] = $secret;
						}
					}
					// WP Mail SMTP keeps default values (region, plan flags) for every mailer.
					// Without a credential such a section was never set up: skip it unless
					// it is the active mailer (then the owner sees what is missing).
					if ( ( ! $secrets && ! $is_main ) || count( $settings ) === 0 || ( 1 === count( $settings ) && isset( $settings['region'] ) ) ) {
						$settings = array();
					}
			}

			if ( ! $settings ) {
				continue;
			}

			$class = Mailers\Registry::get( $info[0] );

			$plan['connections'][] = array(
				'mailer'   => $info[0],
				/* translators: %s: mailer name */
				'label'    => sprintf( __( '%s (imported)', 'shivbodh-mail' ), $class ? $class::label() : $info[0] ),
				'settings' => $settings,
				'secrets'  => $secrets,
				'primary'  => $is_main,
				'complete' => self::complete( $info[0], $settings ),
			);
		}

		// Active mailer first.
		usort(
			$plan['connections'],
			static function ( $a, $b ) {
				return (int) $b['primary'] - (int) $a['primary'];
			}
		);

		return $plan;
	}

	/**
	 * Required settings present?
	 *
	 * @param string $mailer   Mailer.
	 * @param array  $settings Settings.
	 *
	 * @return bool
	 */
	private static function complete( $mailer, array $settings ) {
		$class = Mailers\Registry::get( $mailer );

		if ( ! $class ) {
			return false;
		}

		foreach ( $class::fields() as $key => $field ) {
			if ( ! empty( $field['required'] ) && ( ! isset( $settings[ $key ] ) || '' === (string) $settings[ $key ] ) ) {
				return false;
			}
		}

		if ( in_array( $mailer, array( 'gmail', 'outlook', 'zoho' ), true ) && empty( $settings['refresh_token'] ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Constant value when WPMS_ON is set.
	 *
	 * @param string $name    Constant.
	 * @param mixed  $default Default.
	 *
	 * @return mixed
	 */
	private static function constant( $name, $default ) {
		if ( defined( 'WPMS_ON' ) && WPMS_ON && defined( $name ) ) {
			return constant( $name );
		}

		return $default;
	}

	/**
	 * Decrypt a WP Mail SMTP secret (libsodium secretbox, key in wp_mail_smtp_mail_key).
	 *
	 * @param string $value Stored value.
	 *
	 * @return string
	 */
	private static function decrypt( $value ) {
		if ( '' === $value ) {
			return '';
		}

		$key = defined( 'WPMS_CRYPTO_KEY' ) ? (string) WPMS_CRYPTO_KEY : '';
		if ( '' === $key ) {
			$stored = get_option( 'wp_mail_smtp_mail_key' );
			$key    = is_string( $stored ) ? (string) base64_decode( $stored ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		}

		$raw = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( '' === $key || false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES || SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== strlen( $key ) ) {
			// Not encrypted (older versions) or no key: use as stored.
			return $value;
		}

		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
		} catch ( \Throwable $e ) {
			return $value;
		}

		return false === $plain ? $value : $plain;
	}
}
