<?php
/**
 * SparkPost transmissions API (raw RFC 822 content).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.sparkpost.com/api/v1/transmissions
 */
class SparkPost extends AbstractMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'sparkpost';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'SparkPost';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://developers.sparkpost.com/api/transmissions/';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => true,
			'max_bytes' => 20 * 1024 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'sparkpostmail.com' ),
			'dkim' => array( 'scph0123' ),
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
				'default' => 'us',
				'options' => array(
					'us' => 'US',
					'eu' => 'EU',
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
		return 'eu' === $this->opt( 'region', 'us' ) ? 'https://api.eu.sparkpost.com/api/v1' : 'https://api.sparkpost.com/api/v1';
	}

	/** {@inheritDoc} */
	public function send( $pm, Message $message ) {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$mime = self::mime( $pm, false );
		if ( $mime instanceof Result ) {
			return $mime;
		}

		$header_to  = $message->to ? implode( ', ', array_map( array( __CLASS__, 'rfc_address' ), $message->to ) ) : '';
		$recipients = array();

		foreach ( $message->recipients() as $email ) {
			$address = array( 'email' => $email );
			if ( '' !== $header_to ) {
				$address['header_to'] = $header_to;
			}
			$recipients[] = array( 'address' => $address );
		}

		$payload = array(
			'options'    => array(
				'transactional'  => true,
				'open_tracking'  => false,
				'click_tracking' => false,
			),
			'recipients' => $recipients,
			'content'    => array( 'email_rfc822' => $mime ),
		);

		$response = Http::post_json( $this->base() . '/transmissions', $payload, array( 'Authorization' => (string) $this->opt( 'api_key' ) ), 30 );

		if ( 200 === $response['status'] && ! empty( $response['json']['results']['id'] ) ) {
			return Result::ok( (string) $response['json']['results']['id'] );
		}

		$text = '';
		$code = '';
		if ( ! empty( $response['json']['errors'] ) && is_array( $response['json']['errors'] ) ) {
			foreach ( $response['json']['errors'] as $error ) {
				$text .= ( isset( $error['message'] ) ? $error['message'] : '' ) . ( isset( $error['description'] ) ? ': ' . $error['description'] : '' ) . ' ';
				$code  = isset( $error['code'] ) ? (string) $error['code'] : $code;
			}
		}

		return self::http_failure( $response, trim( $text ), $code );
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::request( 'GET', $this->base() . '/sending-domains', array( 'Authorization' => (string) $this->opt( 'api_key' ) ) );

		if ( 200 === $response['status'] ) {
			return Result::ok( '', __( 'API key works.', 'shivbodh-mail' ) );
		}

		return self::http_failure( $response );
	}
}
