<?php
/**
 * SMTP.com API v4.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.smtp.com/v4/messages
 */
class SmtpCom extends AbstractMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'smtpcom';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'SMTP.com';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://www.smtp.com/resources/api-documentation/';
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'smtp.com' ),
			'dkim' => array( 'smtpcomcustomers' ),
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
			'channel' => array(
				'label'    => __( 'Sender name (channel)', 'shivbodh-mail' ),
				'type'     => 'text',
				'required' => true,
			),
		);
	}

	/**
	 * SMTP.com address objects.
	 *
	 * @param array $list List.
	 *
	 * @return array
	 */
	private static function objects( array $list ) {
		return self::address_objects( $list, 'address', 'name' );
	}

	/** {@inheritDoc} */
	public function send( $pm, Message $message ) {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$recipients = array( 'to' => self::objects( $message->to ) );
		if ( $message->cc ) {
			$recipients['cc'] = self::objects( $message->cc );
		}
		if ( $message->bcc ) {
			$recipients['bcc'] = self::objects( $message->bcc );
		}

		$originator = array( 'from' => self::objects( array( array( $message->from_email, $message->from_name ) ) )[0] );
		if ( $message->reply_to ) {
			$originator['reply_to'] = self::objects( array( $message->reply_to[0] ) )[0];
		}

		$parts = array();
		$text  = self::text_part( $message );
		if ( '' !== $text ) {
			$parts[] = array(
				'type'    => 'text/plain',
				'charset' => 'UTF-8',
				'content' => $text,
			);
		}
		if ( $message->is_html() ) {
			$parts[] = array(
				'type'    => 'text/html',
				'charset' => 'UTF-8',
				'content' => $message->html,
			);
		}

		$payload = array(
			'channel'    => (string) $this->opt( 'channel' ),
			'recipients' => $recipients,
			'originator' => $originator,
			'subject'    => $message->subject,
			'body'       => array( 'parts' => $parts ),
		);

		$headers = self::custom_headers( $message );
		if ( $headers ) {
			$payload['custom_headers'] = $headers;
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			$item = array(
				'content'     => chunk_split( $att['b64'] ),
				'type'        => $att['type'],
				'encoding'    => 'base64',
				'filename'    => $att['name'],
				'disposition' => 'inline' === $att['disposition'] ? 'inline' : 'attachment',
			);
			if ( '' !== $att['cid'] ) {
				$item['cid'] = $att['cid'];
			}
			$payload['body']['attachments'][] = $item;
		}

		$response = Http::post_json( 'https://api.smtp.com/v4/messages', $payload, array( 'Authorization' => 'Bearer ' . $this->opt( 'api_key' ) ) );

		if ( 200 === $response['status'] && isset( $response['json']['status'] ) && 'success' === $response['json']['status'] ) {
			$id = '';
			if ( ! empty( $response['json']['data']['message'] ) && preg_match( '/msg_id: (\S+)/', (string) $response['json']['data']['message'], $m ) ) {
				$id = $m[1];
			}

			return Result::ok( $id );
		}

		$text = '';
		if ( ! empty( $response['json']['data'] ) && is_array( $response['json']['data'] ) ) {
			foreach ( $response['json']['data'] as $key => $value ) {
				$text .= $key . ': ' . ( is_scalar( $value ) ? $value : wp_json_encode( $value ) ) . ' ';
			}
		}

		return self::http_failure( $response, trim( $text ) );
	}
}
