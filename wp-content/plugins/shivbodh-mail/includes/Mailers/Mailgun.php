<?php
/**
 * Mailgun (raw MIME endpoint).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://api.mailgun.net/v3/{domain}/messages.mime
 */
class Mailgun extends AbstractMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'mailgun';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Mailgun';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://documentation.mailgun.com/docs/mailgun/api-reference/';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => true,
			'max_bytes' => 25 * 1024 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'mailgun.org' ),
			'dkim' => array( 'k1', 'mx', 'smtp', 'pic', 'mailo', 'krs' ),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array(
			'api_key' => array(
				'label'    => __( 'Private API key', 'shivbodh-mail' ),
				'type'     => 'password',
				'secret'   => true,
				'required' => true,
			),
			'domain'  => array(
				'label'    => __( 'Sending domain', 'shivbodh-mail' ),
				'type'     => 'text',
				'required' => true,
				'help'     => __( 'For example mg.example.com', 'shivbodh-mail' ),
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
		return 'eu' === $this->opt( 'region', 'us' ) ? 'https://api.eu.mailgun.net/v3' : 'https://api.mailgun.net/v3';
	}

	/**
	 * Auth header.
	 *
	 * @return array
	 */
	private function auth() {
		return array( 'Authorization' => 'Basic ' . base64_encode( 'api:' . $this->connection->get( 'api_key', '' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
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

		$fields = array( array( 'to', implode( ',', $message->recipients() ) ) );
		$fields[] = array( 'message', $mime, 'message.mime', 'message/rfc822' );

		list( $body, $type ) = Http::multipart( $fields );

		$domain   = rawurlencode( (string) $this->opt( 'domain' ) );
		$response = Http::request( 'POST', $this->base() . '/' . $domain . '/messages.mime', array_merge( $this->auth(), array( 'Content-Type' => $type ) ), $body, 30 );

		if ( 200 === $response['status'] && ! empty( $response['json']['id'] ) ) {
			return Result::ok( trim( $response['json']['id'], '<>' ) );
		}

		return self::http_failure( $response, isset( $response['json']['message'] ) ? $response['json']['message'] : $response['body'] );
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$domain   = rawurlencode( (string) $this->opt( 'domain' ) );
		$response = Http::request( 'GET', $this->base() . '/domains/' . $domain, $this->auth() );

		if ( 200 === $response['status'] ) {
			$state = isset( $response['json']['domain']['state'] ) ? $response['json']['domain']['state'] : '';

			/* translators: %s: domain state */
			return Result::ok( '', sprintf( __( 'API key works. Domain state: %s.', 'shivbodh-mail' ), $state ) );
		}

		return self::http_failure( $response, isset( $response['json']['message'] ) ? $response['json']['message'] : '' );
	}
}
