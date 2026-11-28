<?php
/**
 * Twilio SendGrid v3 Mail Send API.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.sendgrid.com/v3/mail/send
 */
class SendGrid extends AbstractMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'sendgrid';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'SendGrid';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://www.twilio.com/docs/sendgrid/api-reference/mail-send/mail-send';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => false,
			'max_bytes' => 20 * 1024 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'sendgrid.net' ),
			'dkim' => array( 's1', 's2' ),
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
			'region'  => array(
				'label'   => __( 'Region', 'shivbodh-mail' ),
				'type'    => 'select',
				'default' => 'global',
				'options' => array(
					'global' => __( 'Global', 'shivbodh-mail' ),
					'eu'     => __( 'EU (regional subuser)', 'shivbodh-mail' ),
				),
			),
		);
	}

	/**
	 * API base.
	 *
	 * @return string
	 */
	private function base() {
		return 'eu' === $this->opt( 'region', 'global' ) ? 'https://api.eu.sendgrid.com/v3' : 'https://api.sendgrid.com/v3';
	}

	/** {@inheritDoc} */
	public function send( $pm, Message $message ) {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$personalization = array( 'to' => self::address_objects( $message->to ) );
		if ( $message->cc ) {
			$personalization['cc'] = self::address_objects( $message->cc );
		}
		if ( $message->bcc ) {
			$personalization['bcc'] = self::address_objects( $message->bcc );
		}

		$payload = array(
			'personalizations' => array( $personalization ),
			'from'             => self::address_objects( array( array( $message->from_email, $message->from_name ) ) )[0],
			'subject'          => $message->subject,
			'content'          => array(),
		);

		if ( 1 === count( $message->reply_to ) ) {
			$payload['reply_to'] = self::address_objects( $message->reply_to )[0];
		} elseif ( count( $message->reply_to ) > 1 ) {
			$payload['reply_to_list'] = self::address_objects( $message->reply_to );
		}

		// text/plain must come before text/html.
		$text = self::text_part( $message );
		if ( '' !== $text ) {
			$payload['content'][] = array(
				'type'  => 'text/plain',
				'value' => $text,
			);
		}
		if ( $message->is_html() ) {
			$payload['content'][] = array(
				'type'  => 'text/html',
				'value' => $message->html,
			);
		}
		if ( ! $payload['content'] ) {
			$payload['content'][] = array(
				'type'  => 'text/plain',
				'value' => ' ',
			);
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
				'content'     => $att['b64'],
				'type'        => $att['type'],
				'filename'    => $att['name'],
				'disposition' => 'inline' === $att['disposition'] ? 'inline' : 'attachment',
			);
			if ( 'inline' === $att['disposition'] && '' !== $att['cid'] ) {
				$item['content_id'] = $att['cid'];
			}
			$payload['attachments'][] = $item;
		}

		$response = Http::post_json( $this->base() . '/mail/send', $payload, array( 'Authorization' => 'Bearer ' . $this->opt( 'api_key' ) ) );

		if ( 202 === $response['status'] || 200 === $response['status'] ) {
			$headers = $response['headers'];
			$id      = isset( $headers['x-message-id'] ) ? (string) $headers['x-message-id'] : '';

			return Result::ok( $id );
		}

		$message_text = '';
		if ( ! empty( $response['json']['errors'] ) && is_array( $response['json']['errors'] ) ) {
			foreach ( $response['json']['errors'] as $error ) {
				$message_text .= ( isset( $error['message'] ) ? $error['message'] : '' ) . ( ! empty( $error['field'] ) ? ' (' . $error['field'] . ') ' : ' ' );
			}
		}

		return self::http_failure( $response, trim( $message_text ) );
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::request( 'GET', $this->base() . '/scopes', array( 'Authorization' => 'Bearer ' . $this->opt( 'api_key' ) ) );

		if ( 200 === $response['status'] ) {
			$scopes = isset( $response['json']['scopes'] ) ? (array) $response['json']['scopes'] : array();

			if ( ! in_array( 'mail.send', $scopes, true ) ) {
				return Result::fail( Result::CONFIG, __( 'The API key works but has no "Mail Send" permission.', 'shivbodh-mail' ) );
			}

			return Result::ok( '', __( 'API key works and may send mail.', 'shivbodh-mail' ) );
		}

		return self::http_failure( $response );
	}
}
