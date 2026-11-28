<?php
/**
 * SMTP2GO email API.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.smtp2go.com/v3/email/send
 */
class Smtp2go extends AbstractMailer {

	const API = 'https://api.smtp2go.com/v3';

	/** {@inheritDoc} */
	public static function id() {
		return 'smtp2go';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'SMTP2GO';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://developers.smtp2go.com/docs/send-an-email';
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'spf.smtp2go.com' ),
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
			'sender'  => self::rfc_address( array( $message->from_email, $message->from_name ) ),
			'to'      => array_map( array( __CLASS__, 'rfc_address' ), $message->to ),
			'subject' => $message->subject,
		);

		if ( $message->cc ) {
			$payload['cc'] = array_map( array( __CLASS__, 'rfc_address' ), $message->cc );
		}
		if ( $message->bcc ) {
			$payload['bcc'] = array_map( array( __CLASS__, 'rfc_address' ), $message->bcc );
		}

		if ( $message->is_html() ) {
			$payload['html_body'] = $message->html;
			$text                 = self::text_part( $message );
			if ( '' !== $text ) {
				$payload['text_body'] = $text;
			}
		} else {
			$payload['text_body'] = $message->text;
		}

		$headers = self::custom_headers( $message );
		if ( $message->reply_to ) {
			$headers['Reply-To'] = implode( ', ', array_map( array( __CLASS__, 'rfc_address' ), $message->reply_to ) );
		}
		foreach ( $headers as $name => $value ) {
			$payload['custom_headers'][] = array(
				'header' => $name,
				'value'  => $value,
			);
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			$inline = 'inline' === $att['disposition'] && '' !== $att['cid'];
			$item   = array(
				// Inline images are referenced by file name: <img src="cid:NAME">.
				'filename' => $inline ? $att['cid'] : $att['name'],
				'fileblob' => $att['b64'],
				'mimetype' => $att['type'],
			);

			$payload[ $inline ? 'inlines' : 'attachments' ][] = $item;
		}

		$response = Http::post_json( self::API . '/email/send', $payload, array( 'X-Smtp2go-Api-Key' => $this->opt( 'api_key' ) ) );
		$data     = isset( $response['json']['data'] ) && is_array( $response['json']['data'] ) ? $response['json']['data'] : array();

		if ( 200 === $response['status'] && ! empty( $data['email_id'] ) ) {
			return Result::ok( $data['email_id'] );
		}

		$text = isset( $data['error'] ) ? $data['error'] : '';
		if ( ! empty( $data['failures'] ) ) {
			$text .= ' ' . implode( ', ', (array) $data['failures'] );
		}

		return self::http_failure( $response, trim( $text ), isset( $data['error_code'] ) ? $data['error_code'] : '' );
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::post_json( self::API . '/stats/email_summary', array(), array( 'X-Smtp2go-Api-Key' => $this->opt( 'api_key' ) ) );

		if ( 200 === $response['status'] ) {
			return Result::ok( '', __( 'API key works.', 'shivbodh-mail' ) );
		}

		return self::http_failure( $response, isset( $response['json']['data']['error'] ) ? $response['json']['data']['error'] : '' );
	}
}
