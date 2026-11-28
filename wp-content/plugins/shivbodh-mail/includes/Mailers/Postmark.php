<?php
/**
 * Postmark email API.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.postmarkapp.com/email
 */
class Postmark extends AbstractMailer {

	const API = 'https://api.postmarkapp.com';

	/** {@inheritDoc} */
	public static function id() {
		return 'postmark';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Postmark';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://postmarkapp.com/developer/api/email-api';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => false,
			'max_bytes' => 10 * 1024 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'spf.mtasv.net' ),
			'dkim' => array(),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array(
			'server_token'   => array(
				'label'    => __( 'Server API token', 'shivbodh-mail' ),
				'type'     => 'password',
				'secret'   => true,
				'required' => true,
			),
			'message_stream' => array(
				'label'   => __( 'Message stream', 'shivbodh-mail' ),
				'type'    => 'text',
				'default' => 'outbound',
			),
		);
	}

	/**
	 * Comma separated address list.
	 *
	 * @param array $list List.
	 *
	 * @return string
	 */
	private static function joined( array $list ) {
		return implode( ', ', array_map( array( __CLASS__, 'rfc_address' ), $list ) );
	}

	/** {@inheritDoc} */
	public function send( $pm, Message $message ) {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$payload = array(
			'From'          => self::rfc_address( array( $message->from_email, $message->from_name ) ),
			'To'            => self::joined( $message->to ),
			'Subject'       => $message->subject,
			'MessageStream' => (string) $this->opt( 'message_stream', 'outbound' ),
		);

		if ( $message->cc ) {
			$payload['Cc'] = self::joined( $message->cc );
		}
		if ( $message->bcc ) {
			$payload['Bcc'] = self::joined( $message->bcc );
		}
		if ( $message->reply_to ) {
			// Plain addresses: the documented format for this field.
			$payload['ReplyTo'] = implode( ', ', array_column( $message->reply_to, 0 ) );
		}

		if ( $message->is_html() ) {
			$payload['HtmlBody'] = $message->html;
			$text                = self::text_part( $message );
			if ( '' !== $text ) {
				$payload['TextBody'] = $text;
			}
		} else {
			$payload['TextBody'] = $message->text;
		}

		foreach ( self::custom_headers( $message ) as $name => $value ) {
			$payload['Headers'][] = array(
				'Name'  => $name,
				'Value' => $value,
			);
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			$item = array(
				'Name'        => $att['name'],
				'Content'     => $att['b64'],
				'ContentType' => $att['type'],
			);
			if ( 'inline' === $att['disposition'] && '' !== $att['cid'] ) {
				$item['ContentID'] = 'cid:' . $att['cid'];
			}
			$payload['Attachments'][] = $item;
		}

		$response = Http::post_json( self::API . '/email', $payload, array( 'X-Postmark-Server-Token' => $this->opt( 'server_token' ) ) );

		if ( 200 === $response['status'] && isset( $response['json']['ErrorCode'] ) && 0 === (int) $response['json']['ErrorCode'] ) {
			return Result::ok( isset( $response['json']['MessageID'] ) ? $response['json']['MessageID'] : '' );
		}

		$code   = isset( $response['json']['ErrorCode'] ) ? (string) $response['json']['ErrorCode'] : '';
		$result = self::http_failure( $response, isset( $response['json']['Message'] ) ? $response['json']['Message'] : '', $code );

		// 10 = bad token, 400 = sender signature not confirmed, 412 = account pending approval.
		if ( in_array( $code, array( '10', '400', '401', '405', '412' ), true ) ) {
			$result->class = Result::CONFIG;
		} elseif ( in_array( $code, array( '300', '406' ), true ) ) {
			// Invalid / inactive recipient.
			$result->class = Result::RECIPIENT;
		}

		return $result;
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::request(
			'GET',
			self::API . '/server',
			array(
				'X-Postmark-Server-Token' => $this->opt( 'server_token' ),
				'Accept'                  => 'application/json',
			)
		);

		if ( 200 === $response['status'] ) {
			$name = isset( $response['json']['Name'] ) ? $response['json']['Name'] : '';

			/* translators: %s: server name */
			return Result::ok( '', sprintf( __( 'Token works (server "%s").', 'shivbodh-mail' ), $name ) );
		}

		return self::http_failure( $response, isset( $response['json']['Message'] ) ? $response['json']['Message'] : '' );
	}
}
