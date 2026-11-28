<?php
/**
 * Snapshot of one email, taken from the PHPMailer object WordPress has prepared.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * A Message holds everything needed to deliver the email through any mailer, to
 * store it for a later retry, or to rebuild an equivalent PHPMailer object.
 */
final class Message {

	/** @var string */
	public $from_email = '';

	/** @var string */
	public $from_name = '';

	/** @var string Envelope sender (Return-Path). */
	public $sender = '';

	/** @var array List of [email, name]. */
	public $to = array();

	/** @var array List of [email, name]. */
	public $cc = array();

	/** @var array List of [email, name]. */
	public $bcc = array();

	/** @var array List of [email, name]. */
	public $reply_to = array();

	/** @var string */
	public $subject = '';

	/** @var string HTML body (empty for plain-text email). */
	public $html = '';

	/** @var string Plain-text body or alternative part. */
	public $text = '';

	/** @var string */
	public $content_type = 'text/plain';

	/** @var string */
	public $charset = 'UTF-8';

	/** @var string */
	public $encoding = '8bit';

	/** @var array List of [name, value] custom headers. */
	public $headers = array();

	/**
	 * Attachments: list of arrays with keys path, content (string|null), name, type,
	 * encoding, disposition (attachment|inline), cid.
	 *
	 * @var array
	 */
	public $attachments = array();

	/** @var string RFC 5322 Message-ID including angle brackets. */
	public $message_id = '';

	/** @var string iCalendar part, when set by a booking plugin. */
	public $ical = '';

	/** @var int|null */
	public $priority = null;

	/** @var bool Body already contains its own MIME parts (multipart content type). */
	public $raw_multipart = false;

	/**
	 * Take a snapshot of a PHPMailer object.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $pm PHPMailer.
	 *
	 * @return Message
	 */
	public static function from_phpmailer( $pm ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$m               = new self();
		$m->from_email   = (string) $pm->From;
		$m->from_name    = (string) $pm->FromName;
		$m->sender       = (string) $pm->Sender;
		$m->to           = self::addresses( $pm->getToAddresses() );
		$m->cc           = self::addresses( $pm->getCcAddresses() );
		$m->bcc          = self::addresses( $pm->getBccAddresses() );
		$m->reply_to     = self::addresses( array_values( $pm->getReplyToAddresses() ) );
		$m->subject      = (string) $pm->Subject;
		$m->content_type = strtolower( (string) $pm->ContentType );
		$m->charset      = (string) $pm->CharSet;
		$m->encoding     = (string) $pm->Encoding;
		$m->message_id   = (string) $pm->MessageID;
		$m->ical         = (string) $pm->Ical;
		$m->priority     = null === $pm->Priority ? null : (int) $pm->Priority;

		if ( 'text/plain' === $m->content_type ) {
			$m->text = (string) $pm->Body;
		} else {
			$m->html = (string) $pm->Body;
			$m->text = (string) $pm->AltBody;
		}

		foreach ( (array) $pm->getCustomHeaders() as $header ) {
			if ( ! isset( $header[0], $header[1] ) || '' === trim( (string) $header[0] ) ) {
				continue;
			}

			if ( 0 === strcasecmp( 'Content-Type', trim( $header[0] ) ) && false !== stripos( (string) $header[1], 'multipart' ) ) {
				$m->raw_multipart = true;
			}

			$m->headers[] = array( trim( (string) $header[0] ), (string) $header[1] );
		}

		foreach ( (array) $pm->getAttachments() as $att ) {
			// PHPMailer layout: 0 path|data, 1 filename, 2 name, 3 encoding, 4 type, 5 is string, 6 disposition, 7 cid.
			$is_string       = ! empty( $att[5] );
			$m->attachments[] = array(
				'path'        => $is_string ? '' : (string) $att[0],
				'content'     => $is_string ? (string) $att[0] : null,
				'name'        => (string) ( '' !== (string) $att[2] ? $att[2] : $att[1] ),
				'type'        => (string) $att[4],
				'encoding'    => (string) $att[3],
				'disposition' => 'inline' === $att[6] ? 'inline' : 'attachment',
				'cid'         => (string) $att[7],
			);
		}
		// phpcs:enable

		return $m;
	}

	/**
	 * Normalise PHPMailer address lists to [email, name] pairs.
	 *
	 * @param array $list Address list.
	 *
	 * @return array
	 */
	private static function addresses( $list ) {
		$out = array();

		foreach ( (array) $list as $item ) {
			if ( is_array( $item ) && isset( $item[0] ) && '' !== $item[0] ) {
				$out[] = array( (string) $item[0], isset( $item[1] ) ? (string) $item[1] : '' );
			}
		}

		return $out;
	}

	/**
	 * Is this an HTML email?
	 *
	 * @return bool
	 */
	public function is_html() {
		return '' !== $this->html;
	}

	/**
	 * All envelope recipients (lowercase, unique).
	 *
	 * @return string[]
	 */
	public function recipients() {
		$out = array();

		foreach ( array( $this->to, $this->cc, $this->bcc ) as $group ) {
			foreach ( $group as $address ) {
				$out[ strtolower( $address[0] ) ] = $address[0];
			}
		}

		return array_values( $out );
	}

	/**
	 * Domains of all recipients.
	 *
	 * @return string[]
	 */
	public function recipient_domains() {
		$domains = array();

		foreach ( $this->recipients() as $email ) {
			$at = strrpos( $email, '@' );
			if ( false !== $at ) {
				$domains[ strtolower( substr( $email, $at + 1 ) ) ] = true;
			}
		}

		return array_keys( $domains );
	}

	/**
	 * Value of a custom header (first match, case-insensitive).
	 *
	 * @param string $name Header name.
	 *
	 * @return string|null
	 */
	public function header( $name ) {
		foreach ( $this->headers as $header ) {
			if ( 0 === strcasecmp( $header[0], $name ) ) {
				return $header[1];
			}
		}

		return null;
	}

	/**
	 * Has inline (embedded) images?
	 *
	 * @return bool
	 */
	public function has_inline() {
		foreach ( $this->attachments as $att ) {
			if ( 'inline' === $att['disposition'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Raw bytes of an attachment.
	 *
	 * @param array $att Attachment.
	 *
	 * @return string|false
	 */
	public static function attachment_bytes( array $att ) {
		if ( null !== $att['content'] ) {
			return (string) $att['content'];
		}

		if ( '' === $att['path'] || ! is_readable( $att['path'] ) ) {
			return false;
		}

		return file_get_contents( $att['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * MIME type of an attachment, guessed when missing.
	 *
	 * @param array $att Attachment.
	 *
	 * @return string
	 */
	public static function attachment_type( array $att ) {
		if ( '' !== $att['type'] && 'application/octet-stream' !== $att['type'] ) {
			return $att['type'];
		}

		$check = wp_check_filetype( $att['name'] );

		return ! empty( $check['type'] ) ? $check['type'] : 'application/octet-stream';
	}

	/**
	 * Total attachment size in bytes.
	 *
	 * @return int
	 */
	public function attachments_size() {
		$size = 0;

		foreach ( $this->attachments as $att ) {
			if ( null !== $att['content'] ) {
				$size += strlen( $att['content'] );
			} elseif ( '' !== $att['path'] && is_readable( $att['path'] ) ) {
				$size += (int) filesize( $att['path'] );
			}
		}

		return $size;
	}

	/**
	 * Display form of an address.
	 *
	 * @param array $address [email, name].
	 *
	 * @return string
	 */
	public static function format_address( array $address ) {
		if ( '' === $address[1] ) {
			return $address[0];
		}

		return sprintf( '%s <%s>', $address[1], $address[0] );
	}

	/**
	 * Serializable array (used for queue snapshots and resend).
	 *
	 * @return array
	 */
	public function to_array() {
		$atts = array();

		foreach ( $this->attachments as $att ) {
			// String attachments are written to storage before a snapshot is saved.
			$att['content'] = null;
			$atts[]         = $att;
		}

		return array(
			'v'             => 1,
			'from_email'    => $this->from_email,
			'from_name'     => $this->from_name,
			'sender'        => $this->sender,
			'to'            => $this->to,
			'cc'            => $this->cc,
			'bcc'           => $this->bcc,
			'reply_to'      => $this->reply_to,
			'subject'       => $this->subject,
			'html'          => $this->html,
			'text'          => $this->text,
			'content_type'  => $this->content_type,
			'charset'       => $this->charset,
			'encoding'      => $this->encoding,
			'headers'       => $this->headers,
			'attachments'   => $atts,
			'message_id'    => $this->message_id,
			'ical'          => $this->ical,
			'priority'      => $this->priority,
			'raw_multipart' => $this->raw_multipart,
		);
	}

	/**
	 * Restore from to_array().
	 *
	 * @param array $data Data.
	 *
	 * @return Message
	 */
	public static function from_array( array $data ) {
		$m = new self();

		foreach ( get_object_vars( $m ) as $key => $default ) {
			if ( array_key_exists( $key, $data ) ) {
				$m->$key = $data[ $key ];
			}
		}

		foreach ( $m->attachments as $i => $att ) {
			$m->attachments[ $i ] = array_merge(
				array(
					'path'        => '',
					'content'     => null,
					'name'        => 'attachment',
					'type'        => '',
					'encoding'    => 'base64',
					'disposition' => 'attachment',
					'cid'         => '',
				),
				(array) $att
			);
		}

		return $m;
	}

	/**
	 * Load this message into a (fresh) PHPMailer object.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $pm PHPMailer.
	 */
	public function apply_to( $pm ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$pm->clearAllRecipients();
		$pm->clearAttachments();
		$pm->clearCustomHeaders();
		$pm->clearReplyTos();

		$pm->CharSet  = $this->charset ? $this->charset : 'UTF-8';
		$pm->Encoding = $this->encoding ? $this->encoding : '8bit';
		$pm->setFrom( $this->from_email, $this->from_name, false );
		$pm->Sender = $this->sender;

		foreach ( $this->to as $a ) {
			$pm->addAddress( $a[0], $a[1] );
		}
		foreach ( $this->cc as $a ) {
			$pm->addCC( $a[0], $a[1] );
		}
		foreach ( $this->bcc as $a ) {
			$pm->addBCC( $a[0], $a[1] );
		}
		foreach ( $this->reply_to as $a ) {
			$pm->addReplyTo( $a[0], $a[1] );
		}

		$pm->Subject = $this->subject;

		if ( $this->is_html() ) {
			$pm->isHTML( true );
			$pm->ContentType = $this->content_type ? $this->content_type : 'text/html';
			$pm->Body        = $this->html;
			$pm->AltBody     = $this->text;
		} else {
			$pm->isHTML( false );
			$pm->ContentType = $this->content_type ? $this->content_type : 'text/plain';
			$pm->Body        = $this->text;
			$pm->AltBody     = '';
		}

		foreach ( $this->headers as $h ) {
			$pm->addCustomHeader( $h[0], $h[1] );
		}

		foreach ( $this->attachments as $att ) {
			$bytes = null;
			if ( null !== $att['content'] ) {
				$bytes = (string) $att['content'];
			}

			$encoding = $att['encoding'] ? $att['encoding'] : 'base64';
			$type     = $att['type'] ? $att['type'] : '';

			if ( 'inline' === $att['disposition'] ) {
				if ( null !== $bytes ) {
					$pm->addStringEmbeddedImage( $bytes, $att['cid'], $att['name'], $encoding, $type );
				} else {
					$pm->addEmbeddedImage( $att['path'], $att['cid'], $att['name'], $encoding, $type );
				}
			} elseif ( null !== $bytes ) {
				$pm->addStringAttachment( $bytes, $att['name'], $encoding, $type );
			} else {
				$pm->addAttachment( $att['path'], $att['name'], $encoding, $type );
			}
		}

		$pm->MessageID = $this->message_id;
		$pm->Ical      = $this->ical;
		$pm->Priority  = $this->priority;
		// phpcs:enable
	}
}
