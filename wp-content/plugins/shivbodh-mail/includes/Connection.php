<?php
/**
 * One configured sending connection (a mailer plus its credentials and limits).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

use ShivBodh\Mail\Mailers\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Value object for a connection. Secret settings are kept encrypted in memory and
 * decrypted only when a mailer asks for them through get().
 */
final class Connection {

	/** @var string */
	public $id = '';

	/** @var string */
	public $label = '';

	/** @var string Mailer id, e.g. "smtp", "brevo", "ses". */
	public $mailer = '';

	/** @var bool */
	public $enabled = true;

	/** @var array Mailer settings (secrets encrypted). */
	public $settings = array();

	/** @var array Sending limits: minute, hour, day (0 = no limit). */
	public $limits = array(
		'minute' => 0,
		'hour'   => 0,
		'day'    => 0,
	);

	/** @var string Optional From address used only by this connection. */
	public $from_email = '';

	/** @var string Optional From name used only by this connection. */
	public $from_name = '';

	/** @var bool Always use this connection's From address. */
	public $force_from = false;

	/** @var bool Virtual connection created when nothing is configured. */
	public $virtual = false;

	/**
	 * Build from the stored array.
	 *
	 * @param array $data Stored data.
	 *
	 * @return Connection
	 */
	public static function from_array( array $data ) {
		$c             = new self();
		$c->id         = isset( $data['id'] ) ? (string) $data['id'] : '';
		$c->label      = isset( $data['label'] ) ? (string) $data['label'] : '';
		$c->mailer     = isset( $data['mailer'] ) ? (string) $data['mailer'] : '';
		$c->enabled    = ! isset( $data['enabled'] ) || (bool) $data['enabled'];
		$c->settings   = isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array();
		$c->from_email = isset( $data['from_email'] ) ? (string) $data['from_email'] : '';
		$c->from_name  = isset( $data['from_name'] ) ? (string) $data['from_name'] : '';
		$c->force_from = ! empty( $data['force_from'] );

		if ( isset( $data['limits'] ) && is_array( $data['limits'] ) ) {
			foreach ( array( 'minute', 'hour', 'day' ) as $window ) {
				$c->limits[ $window ] = isset( $data['limits'][ $window ] ) ? max( 0, (int) $data['limits'][ $window ] ) : 0;
			}
		}

		return $c;
	}

	/**
	 * Array for storage.
	 *
	 * @return array
	 */
	public function to_array() {
		return array(
			'id'         => $this->id,
			'label'      => $this->label,
			'mailer'     => $this->mailer,
			'enabled'    => $this->enabled,
			'settings'   => $this->settings,
			'limits'     => $this->limits,
			'from_email' => $this->from_email,
			'from_name'  => $this->from_name,
			'force_from' => $this->force_from,
		);
	}

	/**
	 * Human label.
	 *
	 * @return string
	 */
	public function name() {
		if ( '' !== $this->label ) {
			return $this->label;
		}

		$class = Registry::get( $this->mailer );

		return $class ? $class::label() : $this->mailer;
	}

	/**
	 * Name of the wp-config.php constant that can override a setting.
	 * Example: connection "brevo-main", field "api_key" -> SBM_BREVO_MAIN_API_KEY.
	 *
	 * @param string $key Setting key.
	 *
	 * @return string
	 */
	public function constant_name( $key ) {
		return 'SBM_' . strtoupper( preg_replace( '/[^A-Za-z0-9]+/', '_', $this->id . '_' . $key ) );
	}

	/**
	 * Is the setting supplied by a constant or environment variable?
	 *
	 * @param string $key Setting key.
	 *
	 * @return bool
	 */
	public function is_external( $key ) {
		$name = $this->constant_name( $key );

		return defined( $name ) || false !== getenv( $name );
	}

	/**
	 * Get a setting (decrypted). Constants and environment variables win.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 *
	 * @return mixed
	 */
	public function get( $key, $default = '' ) {
		$name = $this->constant_name( $key );

		if ( defined( $name ) ) {
			return constant( $name );
		}

		$env = getenv( $name );
		if ( false !== $env ) {
			return $env;
		}

		if ( ! array_key_exists( $key, $this->settings ) ) {
			return $default;
		}

		$value = $this->settings[ $key ];

		return is_string( $value ) ? Crypto::decrypt( $value ) : $value;
	}

	/**
	 * Does a secret setting have a value (without decrypting it for display)?
	 *
	 * @param string $key Setting key.
	 *
	 * @return bool
	 */
	public function has( $key ) {
		if ( $this->is_external( $key ) ) {
			return true;
		}

		return isset( $this->settings[ $key ] ) && '' !== $this->settings[ $key ] && array() !== $this->settings[ $key ];
	}

	/**
	 * Set a runtime value (used for OAuth tokens). Secret fields are encrypted.
	 *
	 * @param string $key    Setting key.
	 * @param mixed  $value  Value.
	 * @param bool   $secret Encrypt.
	 */
	public function set( $key, $value, $secret = false ) {
		$this->settings[ $key ] = ( $secret && is_string( $value ) ) ? Crypto::encrypt( $value ) : $value;
	}
}
