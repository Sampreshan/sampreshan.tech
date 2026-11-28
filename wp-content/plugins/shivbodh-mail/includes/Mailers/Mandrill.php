<?php
/**
 * Mandrill (Mailchimp Transactional), raw message endpoint.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://mandrillapp.com/api/1.0/messages/send-raw
 */
class Mandrill extends AbstractMailer {

	const API = 'https://mandrillapp.com/api/1.0';

	/** {@inheritDoc} */
	public static function id() {
		return 'mandrill';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Mandrill (Mailchimp Transactional)';
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://mailchimp.com/developer/transactional/api/messages/send-mime-message/';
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
			'spf'  => array( 'spf.mandrillapp.com' ),
			'dkim' => array( 'mte1', 'mte2', 'mandrill' ),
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

		$mime = self::mime( $pm, false );
		if ( $mime instanceof Result ) {
			return $mime;
		}

		$payload = array(
			'key'         => (string) $this->connection->get( 'api_key', '' ),
			'raw_message' => $mime,
			'from_email'  => $message->from_email,
			'from_name'   => $message->from_name,
			'to'          => $message->recipients(),
			'async'       => false,
		);

		$response = Http::post_json( self::API . '/messages/send-raw', $payload, array(), 30 );

		if ( 200 === $response['status'] && isset( $response['json'][0] ) && is_array( $response['json'][0] ) ) {
			$first  = $response['json'][0];
			$status = isset( $first['status'] ) ? $first['status'] : '';

			if ( in_array( $status, array( 'sent', 'queued', 'scheduled' ), true ) ) {
				return Result::ok( isset( $first['_id'] ) ? $first['_id'] : '' );
			}

			$reason = isset( $first['reject_reason'] ) ? (string) $first['reject_reason'] : $status;
			$class  = in_array( $reason, array( 'hard-bounce', 'invalid', 'unsub', 'reject', 'spam' ), true ) ? Result::RECIPIENT : Result::CONTENT;

			/* translators: %s: reason */
			return Result::fail( $class, sprintf( __( 'Rejected by Mandrill: %s', 'shivbodh-mail' ), $reason ), $reason );
		}

		$result = self::http_failure( $response, isset( $response['json']['message'] ) ? $response['json']['message'] : '', isset( $response['json']['name'] ) ? $response['json']['name'] : '' );

		if ( isset( $response['json']['name'] ) && in_array( $response['json']['name'], array( 'Invalid_Key', 'PaymentRequired', 'Unknown_Subaccount' ), true ) ) {
			$result->class = Result::CONFIG;
		}

		return $result;
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = Http::post_json( self::API . '/users/ping2', array( 'key' => (string) $this->connection->get( 'api_key', '' ) ) );

		if ( 200 === $response['status'] && isset( $response['json']['PING'] ) ) {
			return Result::ok( '', __( 'API key works.', 'shivbodh-mail' ) );
		}

		return Result::fail( Result::CONFIG, isset( $response['json']['message'] ) ? $response['json']['message'] : __( 'API key was not accepted.', 'shivbodh-mail' ) );
	}
}
