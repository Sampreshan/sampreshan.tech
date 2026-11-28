<?php
/**
 * MailerSend email API.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.mailersend.com/v1/email
 */
class MailerSend extends AbstractMailer {

	const API = 'https://api.mailersend.com/v1';

	/** {@inheritDoc} */
	public static function id() {
		return 'mailersend';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'MailerSend';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://developers.mailersend.com/api/v1/email.html';
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( '_spf.mailersend.net' ),
			'dkim' => array( 'mlsend2', 'mlsend' ),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array(
			'api_key'        => array(
				'label'    => __( 'API token', 'shivbodh-mail' ),
				'type'     => 'password',
				'secret'   => true,
				'required' => true,
			),
			'custom_headers' => array(
				'label'   => __( 'Send custom headers (paid plans only)', 'shivbodh-mail' ),
				'type'    => 'checkbox',
				'default' => false,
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
			'from'    => self::address_objects( array( array( $message->from_email, $message->from_name ) ) )[0],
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
			$payload['reply_to'] = self::address_objects( array( $message->reply_to[0] ) )[0];
		}

		if ( $message->is_html() ) {
			$payload['html'] = $message->html;
			$text            = self::text_part( $message );
			if ( '' !== $text ) {
				$payload['text'] = $text;
			}
		} else {
			$payload['text'] = $message->text;
		}

		if ( $this->opt( 'custom_headers', false ) ) {
			foreach ( self::custom_headers( $message ) as $name => $value ) {
				$payload['headers'][] = array(
					'name'  => $name,
					'value' => $value,
				);
			}
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			$item = array(
				'content'     => $att['b64'],
				'filename'    => $att['name'],
				'disposition' => 'inline' === $att['disposition'] ? 'inline' : 'attachment',
			);
			if ( 'inline' === $att['disposition'] && '' !== $att['cid'] ) {
				$item['id'] = $att['cid'];
			}
			$payload['attachments'][] = $item;
		}

		$response = Http::post_json( self::API . '/email', $payload, array( 'Authorization' => 'Bearer ' . $this->opt( 'api_key' ) ) );

		if ( in_array( $response['status'], array( 200, 202 ), true ) ) {
			$headers = $response['headers'];

			return Result::ok( isset( $headers['x-message-id'] ) ? (string) $headers['x-message-id'] : '' );
		}

		$text = isset( $response['json']['message'] ) ? $response['json']['message'] : '';
		if ( ! empty( $response['json']['errors'] ) && is_array( $response['json']['errors'] ) ) {
			foreach ( $response['json']['errors'] as $field => $errors ) {
				$text .= ' ' . $field . ': ' . implode( ' ', (array) $errors );
			}
		}

		return self::http_failure( $response, trim( $text ) );
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::request( 'GET', self::API . '/api-quota', array( 'Authorization' => 'Bearer ' . $this->opt( 'api_key' ) ) );

		if ( 200 === $response['status'] ) {
			$remaining = isset( $response['json']['remaining'] ) ? (string) $response['json']['remaining'] : '?';

			/* translators: %s: remaining requests */
			return Result::ok( '', sprintf( __( 'Token works. Remaining API quota: %s.', 'shivbodh-mail' ), $remaining ) );
		}

		return self::http_failure( $response, isset( $response['json']['message'] ) ? $response['json']['message'] : '' );
	}
}
