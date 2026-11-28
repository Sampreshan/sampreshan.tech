<?php
/**
 * Brevo (formerly Sendinblue) transactional email API.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.brevo.com/v3/smtp/email
 */
class Brevo extends AbstractMailer {

	const API = 'https://api.brevo.com/v3';

	/**
	 * Attachment extensions Brevo accepts.
	 *
	 * @var string[]
	 */
	const ALLOWED_EXT = array( 'xlsx', 'xls', 'ods', 'docx', 'docm', 'doc', 'csv', 'pdf', 'txt', 'gif', 'jpg', 'jpeg', 'png', 'tif', 'tiff', 'rtf', 'bmp', 'cgm', 'css', 'shtml', 'html', 'htm', 'zip', 'xml', 'ppt', 'pptx', 'tar', 'ez', 'ics', 'mobi', 'msg', 'pub', 'eps', 'odt', 'mp3', 'm4a', 'm4v', 'wma', 'ogg', 'flac', 'wav', 'aif', 'aifc', 'aiff', 'mp4', 'mov', 'avi', 'mkv', 'mpeg', 'mpg', 'wmv', 'webp' );

	/** {@inheritDoc} */
	public static function id() {
		return 'brevo';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Brevo';
	}

	/** {@inheritDoc} */
	public static function description() {
		return __( 'Brevo (Sendinblue) transactional email API.', 'shivbodh-mail' );
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://developers.brevo.com/docs/send-a-transactional-email';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => false,
			'raw'       => false,
			'max_bytes' => 10 * 1024 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'spf.brevo.com', 'spf.sendinblue.com' ),
			'dkim' => array( 'brevo1', 'brevo2', 'mail' ),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array(
			'api_key' => array(
				'label'    => __( 'API key (v3)', 'shivbodh-mail' ),
				'type'     => 'password',
				'secret'   => true,
				'required' => true,
			),
		);
	}

	/** {@inheritDoc} */
	public function send( $pm, Message $message ) {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$payload = array(
			'sender'  => array_filter(
				array(
					'email' => $message->from_email,
					'name'  => $message->from_name,
				)
			),
			'to'      => self::address_objects( $message->to ),
			'subject' => $message->subject,
		);

		if ( $message->cc ) {
			$payload['cc'] = self::address_objects( $message->cc );
		}
		if ( $message->bcc ) {
			$payload['bcc'] = self::address_objects( $message->bcc );
		}
		if ( $message->reply_to ) {
			$reply              = self::address_objects( array( $message->reply_to[0] ) );
			$payload['replyTo'] = $reply[0];
		}

		if ( $message->is_html() ) {
			$payload['htmlContent'] = $message->html;
			$text                   = self::text_part( $message );
			if ( '' !== $text ) {
				$payload['textContent'] = $text;
			}
		} else {
			$payload['textContent'] = $message->text;
		}

		$headers = self::custom_headers( $message );
		if ( $headers ) {
			$payload['headers'] = $headers;
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			$ext = strtolower( pathinfo( $att['name'], PATHINFO_EXTENSION ) );

			if ( ! in_array( $ext, self::ALLOWED_EXT, true ) ) {
				/* translators: %s: file name */
				return Result::fail( Result::CONTENT, sprintf( __( 'Brevo does not accept this attachment type: %s', 'shivbodh-mail' ), $att['name'] ), 'attachment_type' );
			}

			$payload['attachment'][] = array(
				'name'    => $att['name'],
				'content' => $att['b64'],
			);
		}

		$response = Http::post_json( self::API . '/smtp/email', $payload, array( 'api-key' => $this->opt( 'api_key' ) ) );

		if ( in_array( $response['status'], array( 200, 201, 202 ), true ) && ! empty( $response['json']['messageId'] ) ) {
			return Result::ok( $response['json']['messageId'] );
		}

		return self::http_failure(
			$response,
			isset( $response['json']['message'] ) ? $response['json']['message'] : '',
			isset( $response['json']['code'] ) ? $response['json']['code'] : ''
		);
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::request( 'GET', self::API . '/account', array( 'api-key' => $this->opt( 'api_key' ), 'Accept' => 'application/json' ) );

		if ( 200 === $response['status'] ) {
			$email = isset( $response['json']['email'] ) ? $response['json']['email'] : '';

			/* translators: %s: account email */
			return Result::ok( '', sprintf( __( 'API key works (account %s).', 'shivbodh-mail' ), $email ) );
		}

		return self::http_failure( $response, isset( $response['json']['message'] ) ? $response['json']['message'] : '' );
	}
}
