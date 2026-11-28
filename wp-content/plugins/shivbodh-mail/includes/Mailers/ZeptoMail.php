<?php
/**
 * Zoho ZeptoMail transactional email API.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.zeptomail.{dc}/v1.1/email
 */
class ZeptoMail extends AbstractMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'zeptomail';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Zoho ZeptoMail';
	}

	/** {@inheritDoc} */
	public static function description() {
		return __( 'Transactional email service by Zoho, with an India data centre.', 'shivbodh-mail' );
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://www.zoho.com/zeptomail/help/api/email-sending.html';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => false,
			'max_bytes' => 15 * 1024 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'zeptomail.net', 'zeptomail.in', 'zoho.in', 'zoho.com' ),
			'dkim' => array(),
		);
	}

	/**
	 * Data centres.
	 *
	 * @return array
	 */
	public static function regions() {
		return array(
			'in'     => __( 'India (zeptomail.in)', 'shivbodh-mail' ),
			'com'    => __( 'United States (zeptomail.com)', 'shivbodh-mail' ),
			'eu'     => __( 'Europe (zeptomail.eu)', 'shivbodh-mail' ),
			'com.au' => __( 'Australia (zeptomail.com.au)', 'shivbodh-mail' ),
			'jp'     => __( 'Japan (zeptomail.jp)', 'shivbodh-mail' ),
			'ca'     => __( 'Canada (zeptomail.ca)', 'shivbodh-mail' ),
			'sa'     => __( 'Saudi Arabia (zeptomail.sa)', 'shivbodh-mail' ),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array(
			'region'         => array(
				'label'   => __( 'Data centre', 'shivbodh-mail' ),
				'type'    => 'select',
				'default' => 'in',
				'options' => self::regions(),
			),
			'token'          => array(
				'label'    => __( 'Send Mail token', 'shivbodh-mail' ),
				'type'     => 'password',
				'secret'   => true,
				'required' => true,
				'help'     => __( 'From the Mail Agent > SMTP/API page. The "Zoho-enczapikey" prefix is optional.', 'shivbodh-mail' ),
			),
			'bounce_address' => array(
				'label' => __( 'Bounce address (optional)', 'shivbodh-mail' ),
				'type'  => 'text',
			),
		);
	}

	/**
	 * API base.
	 *
	 * @return string
	 */
	private function base() {
		$region = (string) $this->opt( 'region', 'in' );
		$region = array_key_exists( $region, self::regions() ) ? $region : 'in';

		return 'https://api.zeptomail.' . $region . '/v1.1';
	}

	/**
	 * Authorization header value.
	 *
	 * @return string
	 */
	private function auth() {
		$token = trim( (string) $this->connection->get( 'token', '' ) );

		return 0 === stripos( $token, 'Zoho-enczapikey' ) ? $token : 'Zoho-enczapikey ' . $token;
	}

	/**
	 * ZeptoMail address object.
	 *
	 * @param array $list Address list.
	 *
	 * @return array
	 */
	private static function recipients( array $list ) {
		$out = array();

		foreach ( $list as $address ) {
			$item = array( 'address' => $address[0] );
			if ( '' !== $address[1] ) {
				$item['name'] = $address[1];
			}
			$out[] = array( 'email_address' => $item );
		}

		return $out;
	}

	/** {@inheritDoc} */
	public function send( $pm, Message $message ) {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$payload = array(
			'from'    => array_filter(
				array(
					'address' => $message->from_email,
					'name'    => $message->from_name,
				)
			),
			'to'      => self::recipients( $message->to ),
			'subject' => $message->subject,
		);

		if ( $message->cc ) {
			$payload['cc'] = self::recipients( $message->cc );
		}
		if ( $message->bcc ) {
			$payload['bcc'] = self::recipients( $message->bcc );
		}
		foreach ( $message->reply_to as $address ) {
			$payload['reply_to'][] = array_filter(
				array(
					'address' => $address[0],
					'name'    => $address[1],
				)
			);
		}

		if ( $message->is_html() ) {
			$payload['htmlbody'] = $message->html;
			$text                = self::text_part( $message );
			if ( '' !== $text ) {
				$payload['textbody'] = $text;
			}
		} else {
			$payload['textbody'] = $message->text;
		}

		$bounce = (string) $this->opt( 'bounce_address' );
		if ( '' !== $bounce ) {
			$payload['bounce_address'] = $bounce;
		}

		$headers = self::custom_headers( $message );
		if ( $headers ) {
			$payload['mime_headers'] = $headers;
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( self::attachments( $message ) as $att ) {
			if ( 'inline' === $att['disposition'] && '' !== $att['cid'] ) {
				$payload['inline_images'][] = array(
					'content'   => $att['b64'],
					'mime_type' => $att['type'],
					'cid'       => $att['cid'],
				);
			} else {
				$payload['attachments'][] = array(
					'content'   => $att['b64'],
					'mime_type' => $att['type'],
					'name'      => $att['name'],
				);
			}
		}

		$response = Http::post_json( $this->base() . '/email', $payload, array( 'Authorization' => $this->auth() ) );

		if ( in_array( $response['status'], array( 200, 201, 202 ), true ) ) {
			$id = isset( $response['json']['request_id'] ) ? $response['json']['request_id'] : '';

			return Result::ok( $id );
		}

		$error   = isset( $response['json']['error'] ) && is_array( $response['json']['error'] ) ? $response['json']['error'] : array();
		$details = '';

		if ( ! empty( $error['details'] ) && is_array( $error['details'] ) ) {
			foreach ( $error['details'] as $detail ) {
				if ( isset( $detail['message'] ) ) {
					$details .= ' ' . $detail['message'] . ( isset( $detail['target'] ) ? ' (' . $detail['target'] . ')' : '' );
				}
			}
		}

		$result = self::http_failure(
			$response,
			( isset( $error['message'] ) ? $error['message'] : '' ) . $details,
			isset( $error['code'] ) ? $error['code'] : ''
		);

		// Unverified sender domain / suspended agent: credentials or account problem.
		if ( isset( $error['code'] ) && preg_match( '/^TM_(3201|3301|3501|4001|5001)/', (string) $error['code'] ) ) {
			$result->class = Result::CONFIG;
		}

		return $result;
	}
}
