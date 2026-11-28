<?php
/**
 * Any SMTP server: the site's own server, Gmail/Workspace, Zoho, Microsoft 365,
 * Brevo, Amazon SES, ZeptoMail and other SMTP relays.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use PHPMailer\PHPMailer\PHPMailer;
use ShivBodh\Mail\Catcher\Factory;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * SMTP mailer using WordPress' bundled PHPMailer.
 */
class Smtp extends AbstractMailer {

	/**
	 * {@inheritDoc}
	 */
	public static function id() {
		return 'smtp';
	}

	/**
	 * {@inheritDoc}
	 */
	public static function label() {
		return __( 'Other SMTP', 'shivbodh-mail' );
	}

	/**
	 * {@inheritDoc}
	 */
	public static function description() {
		return __( 'Any SMTP server, including this server\'s own mail server, Gmail/Google Workspace, Zoho Mail, Microsoft 365 and provider SMTP relays.', 'shivbodh-mail' );
	}

	/**
	 * {@inheritDoc}
	 */
	public static function kind() {
		return 'smtp';
	}

	/**
	 * {@inheritDoc}
	 */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => true,
			'max_bytes' => 0,
		);
	}

	/**
	 * Common SMTP presets (host, port, encryption, auth).
	 *
	 * @return array
	 */
	public static function presets() {
		return array(
			'local'         => array( __( 'This server (localhost:25, no login)', 'shivbodh-mail' ), 'localhost', 25, 'none', false ),
			'gmail'         => array( __( 'Gmail / Google Workspace (app password)', 'shivbodh-mail' ), 'smtp.gmail.com', 587, 'tls', true ),
			'workspace'     => array( __( 'Google Workspace SMTP relay', 'shivbodh-mail' ), 'smtp-relay.gmail.com', 587, 'tls', false ),
			'zoho-in'       => array( __( 'Zoho Mail (India)', 'shivbodh-mail' ), 'smtppro.zoho.in', 465, 'ssl', true ),
			'zoho-com'      => array( __( 'Zoho Mail (Global)', 'shivbodh-mail' ), 'smtppro.zoho.com', 465, 'ssl', true ),
			'office365'     => array( __( 'Microsoft 365 / Outlook', 'shivbodh-mail' ), 'smtp.office365.com', 587, 'tls', true ),
			'brevo'         => array( __( 'Brevo SMTP relay', 'shivbodh-mail' ), 'smtp-relay.brevo.com', 587, 'tls', true ),
			'ses-ap-south'  => array( __( 'Amazon SES SMTP (Mumbai)', 'shivbodh-mail' ), 'email-smtp.ap-south-1.amazonaws.com', 587, 'tls', true ),
			'ses-us-east'   => array( __( 'Amazon SES SMTP (N. Virginia)', 'shivbodh-mail' ), 'email-smtp.us-east-1.amazonaws.com', 587, 'tls', true ),
			'zeptomail-in'  => array( __( 'ZeptoMail SMTP (India)', 'shivbodh-mail' ), 'smtp.zeptomail.in', 587, 'tls', true ),
			'zeptomail-com' => array( __( 'ZeptoMail SMTP (Global)', 'shivbodh-mail' ), 'smtp.zeptomail.com', 587, 'tls', true ),
			'mailgun'       => array( __( 'Mailgun SMTP', 'shivbodh-mail' ), 'smtp.mailgun.org', 587, 'tls', true ),
			'sendgrid'      => array( __( 'SendGrid SMTP', 'shivbodh-mail' ), 'smtp.sendgrid.net', 587, 'tls', true ),
			'postmark'      => array( __( 'Postmark SMTP', 'shivbodh-mail' ), 'smtp.postmarkapp.com', 587, 'tls', true ),
			'resend'        => array( __( 'Resend SMTP', 'shivbodh-mail' ), 'smtp.resend.com', 465, 'ssl', true ),
			'smtp2go'       => array( __( 'SMTP2GO', 'shivbodh-mail' ), 'mail.smtp2go.com', 2525, 'tls', true ),
			'mailjet'       => array( __( 'Mailjet SMTP', 'shivbodh-mail' ), 'in-v3.mailjet.com', 587, 'tls', true ),
			'hostinger'     => array( __( 'Hostinger email', 'shivbodh-mail' ), 'smtp.hostinger.com', 465, 'ssl', true ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public static function fields() {
		return array(
			'host'        => array(
				'label'    => __( 'SMTP host', 'shivbodh-mail' ),
				'type'     => 'text',
				'required' => true,
				'default'  => 'localhost',
			),
			'port'        => array(
				'label'   => __( 'Port', 'shivbodh-mail' ),
				'type'    => 'number',
				'default' => 587,
			),
			'encryption'  => array(
				'label'   => __( 'Encryption', 'shivbodh-mail' ),
				'type'    => 'select',
				'default' => 'tls',
				'options' => array(
					'none' => __( 'None', 'shivbodh-mail' ),
					'ssl'  => __( 'SSL (implicit, usually port 465)', 'shivbodh-mail' ),
					'tls'  => __( 'TLS / STARTTLS (usually port 587)', 'shivbodh-mail' ),
				),
			),
			'autotls'     => array(
				'label'   => __( 'Use STARTTLS automatically when the server offers it', 'shivbodh-mail' ),
				'type'    => 'checkbox',
				'default' => true,
				'help'    => __( 'Only used when Encryption is "None".', 'shivbodh-mail' ),
			),
			'auth'        => array(
				'label'   => __( 'Server requires login', 'shivbodh-mail' ),
				'type'    => 'checkbox',
				'default' => true,
			),
			'user'        => array(
				'label' => __( 'Username', 'shivbodh-mail' ),
				'type'  => 'text',
			),
			'pass'        => array(
				'label'  => __( 'Password / app password / SMTP key', 'shivbodh-mail' ),
				'type'   => 'password',
				'secret' => true,
			),
			'timeout'     => array(
				'label'   => __( 'Timeout (seconds)', 'shivbodh-mail' ),
				'type'    => 'number',
				'default' => 20,
			),
			'helo'        => array(
				'label' => __( 'HELO/EHLO host name (optional)', 'shivbodh-mail' ),
				'type'  => 'text',
				'help'  => __( 'Leave empty to use the site domain.', 'shivbodh-mail' ),
			),
			'verify_peer' => array(
				'label'   => __( 'Verify the server\'s TLS certificate', 'shivbodh-mail' ),
				'type'    => 'checkbox',
				'default' => true,
				'help'    => __( 'Turn off only for a local server with a self-signed certificate.', 'shivbodh-mail' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public static function dns_hints() {
		return array(
			'spf'  => array(),
			'dkim' => array( 'default', 'mail', 'dkim', 'x', 'google', 'selector1', 'selector2', 'zmail', 'k1' ),
		);
	}

	/**
	 * Apply this connection's server settings to a PHPMailer object.
	 *
	 * @param PHPMailer $pm PHPMailer.
	 */
	protected function configure( $pm ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$encryption = (string) $this->opt( 'encryption', 'tls' );

		$pm->isSMTP();
		$pm->Host        = (string) $this->opt( 'host', 'localhost' );
		$pm->Port        = (int) $this->opt( 'port', 587 );
		$pm->SMTPSecure  = in_array( $encryption, array( 'ssl', 'tls' ), true ) ? $encryption : '';
		$pm->SMTPAutoTLS = 'none' === $encryption ? (bool) $this->opt( 'autotls', true ) : true;
		$pm->Timeout     = max( 5, (int) $this->opt( 'timeout', 20 ) );
		$pm->SMTPAuth    = (bool) $this->opt( 'auth', true );

		if ( $pm->SMTPAuth ) {
			$pm->Username = (string) $this->opt( 'user' );
			$pm->Password = (string) $this->connection->get( 'pass', '' );
		} else {
			$pm->Username = '';
			$pm->Password = '';
		}

		$helo = (string) $this->opt( 'helo' );
		if ( '' === $helo ) {
			$helo = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		$pm->Helo = $helo;

		$pm->SMTPOptions = $this->opt( 'verify_peer', true ) ? array() : array(
			'ssl' => array(
				'verify_peer'       => false,
				'verify_peer_name'  => false,
				'allow_self_signed' => true,
			),
		);
		// phpcs:enable
	}

	/**
	 * {@inheritDoc}
	 */
	public function send( $pm, Message $message ) {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$this->configure( $pm );

		return self::transport( $pm );
	}

	/**
	 * Run the PHPMailer transport and turn the outcome into a Result.
	 *
	 * @param PHPMailer $pm PHPMailer (catcher).
	 *
	 * @return Result
	 */
	protected static function transport( $pm ) {
		try {
			$pm->sbm_transport_send();

			$result             = Result::ok( $pm->sbm_smtp_id() );
			$result->transcript = $pm->sbm_transcript();

			return $result;
		} catch ( \Throwable $e ) {
			return self::failure_from( $pm, $e );
		}
	}

	/**
	 * Build a failed (or partial) Result from a PHPMailer exception.
	 *
	 * @param PHPMailer  $pm PHPMailer.
	 * @param \Throwable $e  Exception.
	 *
	 * @return Result
	 */
	protected static function failure_from( $pm, $e ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$message = $e->getMessage();
		$code    = '';
		$detail  = '';

		if ( 'smtp' === $pm->Mailer ) {
			$smtp  = $pm->getSMTPInstance();
			$error = $smtp->getError();

			$code   = isset( $error['smtp_code'] ) ? (string) $error['smtp_code'] : '';
			$detail = isset( $error['detail'] ) ? trim( (string) $error['detail'] ) : '';

			if ( '' !== $detail && false === strpos( $message, $detail ) ) {
				$message .= ' ' . $detail;
			}
		}

		$accepted = array_keys( array_filter( $pm->sbm_recipient_results() ) );
		$refused  = array_keys( array_diff_key( $pm->sbm_recipient_results(), array_flip( $accepted ) ) );

		if ( $accepted && $refused ) {
			// The server took the message for some recipients: never send it again elsewhere.
			$result                    = Result::fail( Result::RECIPIENT, $message, $code );
			$result->partial           = true;
			$result->failed_recipients = $refused;
			$result->provider_id       = $pm->sbm_smtp_id();
		} else {
			$class = Result::class_for_smtp( $code, $message );

			// Every recipient refused at RCPT: PHPMailer has already sent QUIT, so the
			// SMTP error code is gone. Classify from the RCPT replies instead.
			if ( ! $accepted ) {
				$rcpt = self::rcpt_failure( $pm->sbm_transcript_lines() );
				if ( $rcpt ) {
					$class = $rcpt[0];
					$code  = '' !== $code ? $code : $rcpt[1];
				}
			}

			$result = Result::fail( $class, $message, $code );
		}

		$result->transcript = $pm->sbm_transcript();
		// phpcs:enable

		return $result;
	}

	/**
	 * Error class from refused RCPT TO replies in the SMTP conversation.
	 *
	 * - any 4xx reply (mailbox full, greylisting, rate limit) -> transient
	 * - 5.7.x policy/relay refusal                             -> config (try a backup)
	 * - other 5xx (5.1.x unknown user, bad address)            -> recipient (no retry)
	 *
	 * @param string[] $lines Transcript lines.
	 *
	 * @return array|null [class, code] or null when no RCPT was refused.
	 */
	protected static function rcpt_failure( array $lines ) {
		$codes     = array();
		$after_rcpt = false;

		foreach ( $lines as $line ) {
			if ( 0 === stripos( $line, 'CLIENT -> SERVER: RCPT TO:' ) ) {
				$after_rcpt = true;
				continue;
			}

			if ( $after_rcpt && preg_match( '/^SERVER -> CLIENT: ([245]\d\d)(?:[ -](\d\.\d{1,3}\.\d{1,3}))?/', $line, $m ) ) {
				$after_rcpt = false;
				if ( (int) $m[1] >= 400 ) {
					$codes[] = array( (int) $m[1], isset( $m[2] ) ? $m[2] : '' );
				}
			}
		}

		if ( ! $codes ) {
			return null;
		}

		$class = Result::RECIPIENT;

		foreach ( $codes as $code ) {
			if ( $code[0] < 500 ) {
				return array( Result::TRANSIENT, (string) $code[0] );
			}
			if ( 0 === strpos( $code[1], '5.7.' ) ) {
				$class = Result::CONFIG;
			}
		}

		return array( $class, (string) $codes[0][0] );
	}

	/**
	 * Connect and log in without sending.
	 *
	 * @return Result
	 */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$pm = Factory::create( true );
		$this->configure( $pm );

		try {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$pm->SMTPDebug   = 3;
			$pm->Debugoutput = array( $pm, 'sbm_debug_line' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

			$connected = $pm->smtpConnect();
			$pm->smtpClose();

			if ( ! $connected ) {
				$result             = Result::fail( Result::TRANSIENT, __( 'Could not connect to the SMTP server.', 'shivbodh-mail' ) );
				$result->transcript = $pm->sbm_transcript();

				return $result;
			}

			$result             = Result::ok( '', __( 'Connected and logged in successfully.', 'shivbodh-mail' ) );
			$result->transcript = $pm->sbm_transcript();

			return $result;
		} catch ( \Throwable $e ) {
			$pm->smtpClose();

			return self::failure_from( $pm, $e );
		}
	}
}
