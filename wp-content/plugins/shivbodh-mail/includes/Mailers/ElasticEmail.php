<?php
/**
 * Elastic Email API v4.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.elasticemail.com/v4/emails/transactional
 */
class ElasticEmail extends AbstractMailer {

	const API = 'https://api.elasticemail.com/v4';

	/** {@inheritDoc} */
	public static function id() {
		return 'elasticemail';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Elastic Email';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://elasticemail.com/developers/api-documentation/rest-api';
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
			'spf'  => array( '_spf.elasticemail.com' ),
			'dkim' => array( 'api' ),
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

		$recipients = array( 'To' => array_map( array( __CLASS__, 'rfc_address' ), $message->to ) );
		if ( $message->cc ) {
			$recipients['CC'] = array_map( array( __CLASS__, 'rfc_address' ), $message->cc );
		}
		if ( $message->bcc ) {
			$recipients['BCC'] = array_map( array( __CLASS__, 'rfc_address' ), $message->bcc );
		}

		$content = array(
			'From'    => self::rfc_address( array( $message->from_email, $message->from_name ) ),
			'Subject' => $message->subject,
			'Body'    => array(),
		);

		if ( $message->reply_to ) {
			// Plain address: the documented format for this field.
			$content['ReplyTo'] = $message->reply_to[0][0];
		}

		if ( $message->is_html() ) {
			$content['Body'][] = array(
				'ContentType' => 'HTML',
				'Content'     => $message->html,
				'Charset'     => 'utf-8',
			);
		}

		$text = self::text_part( $message );
		if ( '' !== $text ) {
			$content['Body'][] = array(
				'ContentType' => 'PlainText',
				'Content'     => $text,
				'Charset'     => 'utf-8',
			);
		}

		$headers = self::custom_headers( $message );
		if ( $headers ) {
			$content['Headers'] = $headers;
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			$content['Attachments'][] = array(
				'BinaryContent' => $att['b64'],
				'Name'          => $att['name'],
				'ContentType'   => $att['type'],
			);
		}

		$response = Http::post_json(
			self::API . '/emails/transactional',
			array(
				'Recipients' => $recipients,
				'Content'    => $content,
			),
			array( 'X-ElasticEmail-ApiKey' => $this->opt( 'api_key' ) )
		);

		if ( 200 === $response['status'] && ! empty( $response['json']['TransactionID'] ) ) {
			return Result::ok( $response['json']['TransactionID'] );
		}

		return self::http_failure( $response, isset( $response['json']['Error'] ) ? $response['json']['Error'] : '' );
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::request( 'GET', self::API . '/domains', array( 'X-ElasticEmail-ApiKey' => $this->opt( 'api_key' ) ) );

		if ( 200 === $response['status'] ) {
			return Result::ok( '', __( 'API key works.', 'shivbodh-mail' ) );
		}

		return self::http_failure( $response, isset( $response['json']['Error'] ) ? $response['json']['Error'] : '' );
	}
}
