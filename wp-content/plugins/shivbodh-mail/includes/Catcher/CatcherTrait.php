<?php
/**
 * Shared behaviour of our PHPMailer replacements.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Catcher;

use PHPMailer\PHPMailer\Exception;
use ShivBodh\Mail\Engine;
use ShivBodh\Mail\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * wp_mail() builds the message on the global PHPMailer object and then calls send().
 * We only replace send(): everything WordPress, WooCommerce, Elementor and other
 * plugins do to the object (headers, attachments, embeds, phpmailer_init) stays intact.
 */
trait CatcherTrait {

	/**
	 * Per-message context passed from the Engine (log id, flags). Reset after use.
	 *
	 * @var array|null
	 */
	public $sbm_context = null;

	/**
	 * Recipient => accepted flag, collected from PHPMailer callbacks during SMTP sends.
	 *
	 * @var array
	 */
	protected $sbm_rcpt = array();

	/**
	 * Queue id the SMTP server returned ("250 Ok: queued as ...").
	 *
	 * @var string
	 */
	protected $sbm_smtp_id = '';

	/**
	 * Debug lines of the current SMTP conversation.
	 *
	 * @var array
	 */
	protected $sbm_transcript = array();

	/**
	 * Inside the DATA part of the SMTP conversation (content lines are not kept).
	 *
	 * @var bool
	 */
	protected $sbm_in_data = false;

	/**
	 * Deliver through ShivBodh Mail.
	 *
	 * @throws Exception When delivery fails and exceptions are enabled.
	 *
	 * @return bool
	 */
	public function send() {
		// Delivery switched off while this object is still the global mailer (long
		// WP-CLI jobs, settings changed mid-request): behave exactly like core.
		// Our own sends (tests, retries, alerts) carry a context and still go through.
		if ( null === $this->sbm_context && ! Settings::is_on() ) {
			return parent::send();
		}

		return Engine::instance()->dispatch( $this );
	}

	/**
	 * Real PHPMailer transport send. Always throws on failure so the caller gets details.
	 *
	 * @throws Exception On failure.
	 *
	 * @return bool
	 */
	public function sbm_transport_send() {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->sbm_rcpt       = array();
		$this->sbm_transcript = array();
		$this->sbm_in_data    = false;
		$this->sbm_smtp_id    = '';

		$exceptions       = $this->exceptions;
		$this->exceptions = true;

		$debug_level  = $this->SMTPDebug;
		$debug_output = $this->Debugoutput;

		$this->SMTPDebug   = 3;
		$this->Debugoutput = array( $this, 'sbm_debug_line' );

		try {
			if ( ! $this->preSend() ) {
				throw new Exception( $this->ErrorInfo );
			}

			if ( ! $this->postSend() ) {
				throw new Exception( $this->ErrorInfo );
			}

			return true;
		} finally {
			$this->exceptions  = $exceptions;
			$this->SMTPDebug   = $debug_level;
			$this->Debugoutput = $debug_output;
		}
		// phpcs:enable
	}

	/**
	 * Collect SMTP debug output without message content or credentials.
	 *
	 * @param string $line  Debug line.
	 * @param int    $level Level.
	 */
	public function sbm_debug_line( $line, $level ) {
		$line = rtrim( (string) $line );

		if ( '' === $line || count( $this->sbm_transcript ) > 120 ) {
			return;
		}

		if ( $this->sbm_in_data ) {
			if ( 'CLIENT -> SERVER: .' === $line ) {
				$this->sbm_in_data      = false;
				$this->sbm_transcript[] = 'CLIENT -> SERVER: [message content]';
				$this->sbm_transcript[] = $line;
			}

			return;
		}

		if ( 0 === strpos( $line, 'SERVER -> CLIENT: 354' ) ) {
			$this->sbm_in_data = true;
		}

		// Never keep login secrets (AUTH PLAIN / XOAUTH2 carry them inline).
		$line = preg_replace( '/(AUTH\s+(?:PLAIN|XOAUTH2|LOGIN|CRAM-MD5))\s+\S+/i', '$1 [credentials hidden]', $line );

		$this->sbm_transcript[] = substr( $line, 0, 400 );
	}

	/**
	 * Transcript of the last SMTP send.
	 *
	 * @return string
	 */
	public function sbm_transcript() {
		return implode( "\n", $this->sbm_transcript );
	}

	/**
	 * Transcript lines of the last SMTP send.
	 *
	 * @return string[]
	 */
	public function sbm_transcript_lines() {
		return $this->sbm_transcript;
	}

	/**
	 * Recipient results of the last SMTP send.
	 *
	 * @return array
	 */
	public function sbm_recipient_results() {
		return $this->sbm_rcpt;
	}

	/**
	 * SMTP queue id of the last send.
	 *
	 * @return string
	 */
	public function sbm_smtp_id() {
		return $this->sbm_smtp_id;
	}

	/**
	 * Track which recipients the SMTP server accepted.
	 *
	 * @param bool   $isSent  Accepted.
	 * @param array  $to      To.
	 * @param array  $cc      Cc.
	 * @param array  $bcc     Bcc.
	 * @param string $subject Subject.
	 * @param string $body    Body.
	 * @param string $from    From.
	 * @param array  $extra   Extra.
	 */
	protected function doCallback( $isSent, $to, $cc, $bcc, $subject, $body, $from, $extra ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		foreach ( array( $to, $cc, $bcc ) as $group ) {
			foreach ( (array) $group as $address ) {
				if ( isset( $address[0] ) ) {
					$this->sbm_rcpt[ strtolower( $address[0] ) ] = (bool) $isSent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
				}
			}
		}

		if ( is_array( $extra ) && ! empty( $extra['smtp_transaction_id'] ) && '' === $this->sbm_smtp_id ) {
			$this->sbm_smtp_id = (string) $extra['smtp_transaction_id'];
		}

		parent::doCallback( $isSent, $to, $cc, $bcc, $subject, $body, $from, $extra ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	}

	/**
	 * Full MIME message for raw-MIME APIs (Gmail, Amazon SES, Microsoft 365, Mailgun...).
	 *
	 * @param bool $include_bcc Keep a Bcc header in the message.
	 *
	 * @throws Exception When the message cannot be prepared.
	 *
	 * @return string
	 */
	public function sbm_mime( $include_bcc ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$mailer     = $this->Mailer;
		$exceptions = $this->exceptions;

		// "mail" keeps Bcc in the headers, "smtp" leaves it out. Both use CRLF on PHP 8.
		$this->Mailer     = $include_bcc ? 'mail' : 'smtp';
		$this->exceptions = true;

		try {
			if ( ! $this->preSend() ) {
				throw new Exception( $this->ErrorInfo );
			}

			$mime = $this->getSentMIMEMessage();
		} finally {
			$this->Mailer     = $mailer;
			$this->exceptions = $exceptions;
		}

		if ( $include_bcc && "\n" === static::$LE ) {
			// PHP 7 builds "mail" messages with LF line endings: normalise for APIs.
			$mime = preg_replace( "/(?<!\r)\n/", "\r\n", $mime );
		}

		return $mime;
		// phpcs:enable
	}

	/**
	 * Restore neutral state after a send so values never leak into the next email.
	 */
	public function sbm_reset() {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->Password    = '';
		$this->Username    = '';
		$this->SMTPAuth    = false;
		$this->AuthType    = '';
		$this->oauth       = null;
		$this->MessageID   = '';
		$this->XMailer     = '';
		$this->sbm_context = null;
		$this->smtpClose();
		$this->isMail();
		// phpcs:enable
	}

	/**
	 * Expose the exceptions flag (protected in PHPMailer).
	 *
	 * @return bool
	 */
	public function sbm_uses_exceptions() {
		return (bool) $this->exceptions;
	}

	/**
	 * Set ErrorInfo from outside the class.
	 *
	 * @param string $message Error.
	 */
	public function sbm_set_error( $message ) {
		$this->setError( (string) $message );
	}
}
