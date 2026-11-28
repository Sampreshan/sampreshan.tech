<?php
/**
 * SendLayer email API.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://console.sendlayer.com/api/v1/email
 */
class SendLayer extends AbstractMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'sendlayer';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'SendLayer';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://developers.sendlayer.com/api-reference/email/send-an-email';
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( '_spf.sendlayer.net' ),
			'dkim' => array(),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array(
			'api_key' => array(
				'label'    => __( 'API key', 'shivbodh-mail' ),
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
			'From'    => self::address_objects( array( array( $message->from_email, $message->from_name ) ) )[0],
			'To'      => self::address_objects( $message->to ),
			'Subject' => $message->subject,
		);

		if ( $message->cc ) {
			$payload['CC'] = self::address_objects( $message->cc );
		}
		if ( $message->bcc ) {
			$payload['BCC'] = self::address_objects( $message->bcc );
		}
		if ( $message->reply_to ) {
			$payload['ReplyTo'] = self::address_objects( $message->reply_to );
		}

		if ( $message->is_html() ) {
			$payload['ContentType'] = 'html';
			$payload['HTMLContent'] = $message->html;
			$text                   = self::text_part( $message );
			if ( '' !== $text ) {
				$payload['PlainContent'] = $text;
			}
		} else {
			$payload['ContentType']  = 'plain';
			$payload['PlainContent'] = $message->text;
		}

		$headers = self::custom_headers( $message );
		if ( $headers ) {
			$payload['Headers'] = $headers;
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			$payload['Attachments'][] = array(
				'Content'     => $att['b64'],
				'Type'        => $att['type'],
				'Filename'    => $att['name'],
				'Disposition' => 'inline' === $att['disposition'] ? 'inline' : 'attachment',
				'ContentId'   => (string) $att['cid'],
			);
		}

		$response = Http::post_json( 'https://console.sendlayer.com/api/v1/email', $payload, array( 'Authorization' => 'Bearer ' . $this->opt( 'api_key' ) ) );

		if ( 200 === $response['status'] && ! empty( $response['json']['MessageID'] ) ) {
			return Result::ok( $response['json']['MessageID'] );
		}

		$text = '';
		if ( ! empty( $response['json']['Errors'] ) && is_array( $response['json']['Errors'] ) ) {
			foreach ( $response['json']['Errors'] as $error ) {
				$text .= ( isset( $error['Message'] ) ? $error['Message'] : '' ) . ' ';
			}
		}

		return self::http_failure( $response, trim( $text ) );
	}
}
