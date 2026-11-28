<?php
/**
 * Base class of every mailer (SMTP, PHP mail and email APIs).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Connection;
use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * A mailer turns a prepared message into one delivery attempt and returns a Result.
 */
abstract class AbstractMailer {

	/**
	 * Headers the APIs set themselves and that must not be passed as custom headers.
	 *
	 * @var string[]
	 */
	const RESERVED_HEADERS = array(
		'from',
		'to',
		'cc',
		'bcc',
		'reply-to',
		'subject',
		'content-type',
		'content-transfer-encoding',
		'mime-version',
		'date',
		'message-id',
		'return-path',
		'sender',
		'x-mailer',
	);

	/** @var Connection */
	protected $connection;

	/**
	 * Constructor.
	 *
	 * @param Connection $connection Connection.
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Mailer id.
	 *
	 * @return string
	 */
	abstract public static function id();

	/**
	 * Name shown in the admin.
	 *
	 * @return string
	 */
	abstract public static function label();

	/**
	 * Short description.
	 *
	 * @return string
	 */
	public static function description() {
		return '';
	}

	/**
	 * smtp | api | oauth.
	 *
	 * @return string
	 */
	public static function kind() {
		return 'api';
	}

	/**
	 * Setup documentation URL (provider's own docs).
	 *
	 * @return string
	 */
	public static function docs_url() {
		return '';
	}

	/**
	 * Settings schema: key => [label, type, default, options, secret, help, required, placeholder].
	 *
	 * @return array
	 */
	public static function fields() {
		return array();
	}

	/**
	 * What the mailer can deliver faithfully. Missing keys mean "supported".
	 *
	 * @return array inline (embedded images), raw (pre-built multipart / iCal parts),
	 *               reply_to, headers (custom headers), max_bytes (0 = no limit known)
	 */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => false,
			'max_bytes' => 0,
		);
	}

	/**
	 * One capability with defaults applied.
	 *
	 * @param string $name Capability.
	 *
	 * @return mixed
	 */
	public static function can( $name ) {
		$caps = array_merge(
			array(
				'inline'    => true,
				'raw'       => false,
				'reply_to'  => true,
				'headers'   => true,
				'max_bytes' => 0,
			),
			static::capabilities()
		);

		return isset( $caps[ $name ] ) ? $caps[ $name ] : null;
	}

	/**
	 * DNS hints for the domain checker: spf include domains and DKIM selectors to try.
	 *
	 * @return array spf => string[], dkim => string[]
	 */
	public static function dns_hints() {
		return array(
			'spf'  => array(),
			'dkim' => array(),
		);
	}

	/**
	 * Deliver one message.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $pm      Prepared PHPMailer (our catcher).
	 * @param Message                        $message Snapshot.
	 *
	 * @return Result
	 */
	abstract public function send( $pm, Message $message );

	/**
	 * Verify credentials without sending an email. Null when the provider has no such call.
	 *
	 * @return Result|null
	 */
	public function check() {
		return null;
	}

	/**
	 * Are the required settings filled?
	 *
	 * @return string Empty when complete, otherwise the missing field label.
	 */
	public function missing_setting() {
		foreach ( static::fields() as $key => $field ) {
			if ( ! empty( $field['required'] ) && '' === trim( (string) $this->opt( $key ) ) ) {
				return isset( $field['label'] ) ? $field['label'] : $key;
			}
		}

		return '';
	}

	/**
	 * Setting value.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 *
	 * @return mixed
	 */
	protected function opt( $key, $default = '' ) {
		$fields = static::fields();

		if ( '' === $default && isset( $fields[ $key ]['default'] ) ) {
			$default = $fields[ $key ]['default'];
		}

		$value = $this->connection->get( $key, $default );

		return is_string( $value ) ? trim( $value ) : $value;
	}

	/**
	 * Custom headers that may be passed to an API (assoc name => value).
	 *
	 * @param Message $message Message.
	 *
	 * @return array
	 */
	protected static function custom_headers( Message $message ) {
		$out = array();

		foreach ( $message->headers as $header ) {
			$name = trim( $header[0] );

			if ( '' === $name || in_array( strtolower( $name ), self::RESERVED_HEADERS, true ) ) {
				continue;
			}

			// Header injection guard.
			$out[ preg_replace( '/[^A-Za-z0-9\-]/', '', $name ) ] = trim( str_replace( array( "\r", "\n" ), ' ', (string) $header[1] ) );
		}

		return $out;
	}

	/**
	 * Attachments with base64 content.
	 *
	 * @param Message $message Message.
	 *
	 * @return array list of name, type, b64, disposition, cid, size
	 */
	protected static function attachments( Message $message ) {
		$out = array();

		foreach ( $message->attachments as $att ) {
			$bytes = Message::attachment_bytes( $att );

			if ( false === $bytes ) {
				continue;
			}

			$out[] = array(
				'name'        => '' !== $att['name'] ? $att['name'] : 'attachment',
				'type'        => Message::attachment_type( $att ),
				'b64'         => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'disposition' => $att['disposition'],
				'cid'         => (string) $att['cid'],
				'size'        => strlen( $bytes ),
			);
		}

		return $out;
	}

	/**
	 * Unreadable attachments make the attempt fail instead of silently dropping files.
	 *
	 * @param Message $message Message.
	 *
	 * @return Result|null
	 */
	protected static function attachment_problem( Message $message ) {
		foreach ( $message->attachments as $att ) {
			if ( false === Message::attachment_bytes( $att ) ) {
				/* translators: %s: file name */
				return Result::fail( Result::CONTENT, sprintf( __( 'Attachment could not be read: %s', 'shivbodh-mail' ), $att['name'] ) );
			}
		}

		return null;
	}

	/**
	 * "Name <email>" with RFC 5322 quoting when needed.
	 *
	 * @param array $address [email, name].
	 *
	 * @return string
	 */
	protected static function rfc_address( array $address ) {
		$name = trim( (string) $address[1] );

		if ( '' === $name ) {
			return $address[0];
		}

		if ( preg_match( '/[()<>\[\]:;@\\\\,."]/', $name ) ) {
			$name = '"' . addcslashes( $name, '"\\' ) . '"';
		}

		return $name . ' <' . $address[0] . '>';
	}

	/**
	 * List of {email, name} objects (name omitted when empty).
	 *
	 * @param array  $list       Address list.
	 * @param string $email_key  Email key.
	 * @param string $name_key   Name key.
	 *
	 * @return array
	 */
	protected static function address_objects( array $list, $email_key = 'email', $name_key = 'name' ) {
		$out = array();

		foreach ( $list as $address ) {
			$item = array( $email_key => $address[0] );
			if ( '' !== $address[1] ) {
				$item[ $name_key ] = $address[1];
			}
			$out[] = $item;
		}

		return $out;
	}

	/**
	 * Plain-text version (generated from HTML when the message has none).
	 *
	 * @param Message $message Message.
	 *
	 * @return string
	 */
	protected static function text_part( Message $message ) {
		if ( '' !== $message->text || ! $message->is_html() ) {
			return $message->text;
		}

		return \ShivBodh\Mail\Text::from_html( $message->html );
	}

	/**
	 * Build the MIME message from the prepared PHPMailer object.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $pm          PHPMailer.
	 * @param bool                           $include_bcc Keep Bcc header.
	 *
	 * @return string|Result MIME string, or a failed Result.
	 */
	protected static function mime( $pm, $include_bcc ) {
		try {
			return $pm->sbm_mime( $include_bcc );
		} catch ( \Throwable $e ) {
			return Result::fail( Result::CONTENT, $e->getMessage(), 'mime' );
		}
	}

	/**
	 * Shorthand for a failed HTTP response.
	 *
	 * @param array  $response Response.
	 * @param string $message  Message.
	 * @param string $code     Code.
	 *
	 * @return Result
	 */
	protected static function http_failure( array $response, $message = '', $code = '' ) {
		return Http::failure( $response, $message, $code );
	}

	/**
	 * Missing setting result.
	 *
	 * @param string $label Field label.
	 *
	 * @return Result
	 */
	protected static function missing( $label ) {
		/* translators: %s: setting name */
		return Result::fail( Result::CONFIG, sprintf( __( 'Connection setting missing: %s', 'shivbodh-mail' ), $label ), 'not_configured' );
	}
}
