<?php
/**
 * Resend email API.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.resend.com/emails
 */
class Resend extends AbstractMailer {

	const API = 'https://api.resend.com';

	/** {@inheritDoc} */
	public static function id() {
		return 'resend';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Resend';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://resend.com/docs/api-reference/emails/send-email';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => false,
			'max_bytes' => 40 * 1024 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'amazonses.com' ),
			'dkim' => array( 'resend' ),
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
			'from'    => self::rfc_address( array( $message->from_email, $message->from_name ) ),
			'to'      => array_map( array( __CLASS__, 'rfc_address' ), $message->to ),
			'subject' => $message->subject,
		);

		if ( $message->cc ) {
			$payload['cc'] = array_map( array( __CLASS__, 'rfc_address' ), $message->cc );
		}
		if ( $message->bcc ) {
			$payload['bcc'] = array_map( array( __CLASS__, 'rfc_address' ), $message->bcc );
		}
		if ( $message->reply_to ) {
			// Plain addresses: the documented format for this field.
			$payload['reply_to'] = array_column( $message->reply_to, 0 );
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

		$headers = self::custom_headers( $message );
		if ( $headers ) {
			$payload['headers'] = $headers;
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			$item = array(
				'filename'     => $att['name'],
				'content'      => $att['b64'],
				'content_type' => $att['type'],
			);
			if ( 'inline' === $att['disposition'] && '' !== $att['cid'] ) {
				$item['content_id'] = $att['cid'];
			}
			$payload['attachments'][] = $item;
		}

		$response = Http::post_json( self::API . '/emails', $payload, array( 'Authorization' => 'Bearer ' . $this->opt( 'api_key' ) ) );

		if ( 200 === $response['status'] && ! empty( $response['json']['id'] ) ) {
			return Result::ok( $response['json']['id'] );
		}

		$name   = isset( $response['json']['name'] ) ? (string) $response['json']['name'] : '';
		$result = self::http_failure( $response, isset( $response['json']['message'] ) ? $response['json']['message'] : '', $name );

		if ( in_array( $name, array( 'invalid_api_key', 'restricted_api_key', 'invalid_from_address', 'missing_api_key' ), true ) ) {
			$result->class = Result::CONFIG;
		} elseif ( in_array( $name, array( 'rate_limit_exceeded', 'daily_quota_exceeded' ), true ) ) {
			$result->class = Result::TRANSIENT;
		}

		return $result;
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::request( 'GET', self::API . '/domains', array( 'Authorization' => 'Bearer ' . $this->opt( 'api_key' ) ) );

		if ( 200 === $response['status'] ) {
			return Result::ok( '', __( 'API key works.', 'shivbodh-mail' ) );
		}

		// A "sending access" key cannot list domains, but it is a valid key.
		if ( isset( $response['json']['name'] ) && 'restricted_api_key' === $response['json']['name'] ) {
			return Result::ok( '', __( 'API key works (sending access only).', 'shivbodh-mail' ) );
		}

		return self::http_failure( $response, isset( $response['json']['message'] ) ? $response['json']['message'] : '' );
	}
}
