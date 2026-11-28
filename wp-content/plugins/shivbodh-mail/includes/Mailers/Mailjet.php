<?php
/**
 * Mailjet Send API v3.1.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.mailjet.com/v3.1/send
 */
class Mailjet extends AbstractMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'mailjet';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Mailjet';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://dev.mailjet.com/email/guides/send-api-v31/';
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'spf.mailjet.com' ),
			'dkim' => array( 'mailjet' ),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array(
			'api_key'    => array(
				'label'    => __( 'API key', 'shivbodh-mail' ),
				'type'     => 'text',
				'required' => true,
			),
			'secret_key' => array(
				'label'    => __( 'Secret key', 'shivbodh-mail' ),
				'type'     => 'password',
				'secret'   => true,
				'required' => true,
			),
		);
	}

	/**
	 * Basic auth header.
	 *
	 * @return array
	 */
	private function auth() {
		return array( 'Authorization' => 'Basic ' . base64_encode( $this->opt( 'api_key' ) . ':' . $this->connection->get( 'secret_key', '' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** {@inheritDoc} */
	public function send( $pm, Message $message ) {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$msg = array(
			'From'    => self::address_objects( array( array( $message->from_email, $message->from_name ) ), 'Email', 'Name' )[0],
			'To'      => self::address_objects( $message->to, 'Email', 'Name' ),
			'Subject' => $message->subject,
		);

		if ( $message->cc ) {
			$msg['Cc'] = self::address_objects( $message->cc, 'Email', 'Name' );
		}
		if ( $message->bcc ) {
			$msg['Bcc'] = self::address_objects( $message->bcc, 'Email', 'Name' );
		}
		if ( $message->reply_to ) {
			$msg['ReplyTo'] = self::address_objects( array( $message->reply_to[0] ), 'Email', 'Name' )[0];
		}

		if ( $message->is_html() ) {
			$msg['HTMLPart'] = $message->html;
			$text            = self::text_part( $message );
			if ( '' !== $text ) {
				$msg['TextPart'] = $text;
			}
		} else {
			$msg['TextPart'] = $message->text;
		}

		$headers = self::custom_headers( $message );
		if ( $headers ) {
			$msg['Headers'] = $headers;
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			$item = array(
				'ContentType'   => $att['type'],
				'Filename'      => $att['name'],
				'Base64Content' => $att['b64'],
			);

			if ( 'inline' === $att['disposition'] && '' !== $att['cid'] ) {
				$item['ContentID']            = $att['cid'];
				$msg['InlinedAttachments'][] = $item;
			} else {
				$msg['Attachments'][] = $item;
			}
		}

		$response = Http::post_json( 'https://api.mailjet.com/v3.1/send', array( 'Messages' => array( $msg ) ), $this->auth() );
		$first    = isset( $response['json']['Messages'][0] ) ? (array) $response['json']['Messages'][0] : array();

		if ( 200 === $response['status'] && isset( $first['Status'] ) && 'success' === $first['Status'] ) {
			$id = isset( $first['To'][0]['MessageID'] ) ? (string) $first['To'][0]['MessageID'] : '';

			return Result::ok( $id );
		}

		$text = '';
		if ( ! empty( $first['Errors'] ) && is_array( $first['Errors'] ) ) {
			foreach ( $first['Errors'] as $error ) {
				$text .= ( isset( $error['ErrorMessage'] ) ? $error['ErrorMessage'] : '' ) . ' ';
			}
		} elseif ( isset( $response['json']['ErrorMessage'] ) ) {
			$text = $response['json']['ErrorMessage'];
		}

		return self::http_failure( $response, trim( $text ) );
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::request( 'GET', 'https://api.mailjet.com/v3/REST/sender?Limit=1', $this->auth() );

		if ( 200 === $response['status'] ) {
			return Result::ok( '', __( 'API keys work.', 'shivbodh-mail' ) );
		}

		return self::http_failure( $response, isset( $response['json']['ErrorMessage'] ) ? $response['json']['ErrorMessage'] : '' );
	}
}
