<?php
/**
 * Zoho Mail through the Zoho Mail API (OAuth 2.0).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://mail.zoho.{dc}/api/accounts/{accountId}/messages
 *
 * The API has no Reply-To or custom-header fields; the Engine prefers another
 * connection for messages that need them.
 */
class Zoho extends OAuthMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'zoho';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Zoho Mail (API)';
	}

	/** {@inheritDoc} */
	public static function description() {
		return __( 'Sends through a Zoho Mail mailbox with the Zoho Mail API. For Zoho\'s transactional service use ZeptoMail instead.', 'shivbodh-mail' );
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://www.zoho.com/mail/help/api/post-send-an-email.html';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => false,
			'raw'       => false,
			'reply_to'  => false,
			'headers'   => false,
			'max_bytes' => 20 * 1024 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'zoho.in', 'zoho.com', 'zoho.eu' ),
			'dkim' => array( 'zmail', 'zoho' ),
		);
	}

	/**
	 * Data centres: key => [accounts host, mail host].
	 *
	 * @return array
	 */
	public static function centres() {
		return array(
			'in'     => array( 'accounts.zoho.in', 'mail.zoho.in', __( 'India (zoho.in)', 'shivbodh-mail' ) ),
			'com'    => array( 'accounts.zoho.com', 'mail.zoho.com', __( 'United States (zoho.com)', 'shivbodh-mail' ) ),
			'eu'     => array( 'accounts.zoho.eu', 'mail.zoho.eu', __( 'Europe (zoho.eu)', 'shivbodh-mail' ) ),
			'com.au' => array( 'accounts.zoho.com.au', 'mail.zoho.com.au', __( 'Australia (zoho.com.au)', 'shivbodh-mail' ) ),
			'jp'     => array( 'accounts.zoho.jp', 'mail.zoho.jp', __( 'Japan (zoho.jp)', 'shivbodh-mail' ) ),
			'ca'     => array( 'accounts.zohocloud.ca', 'mail.zohocloud.ca', __( 'Canada (zohocloud.ca)', 'shivbodh-mail' ) ),
			'sa'     => array( 'accounts.zoho.sa', 'mail.zoho.sa', __( 'Saudi Arabia (zoho.sa)', 'shivbodh-mail' ) ),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		$options = array();
		foreach ( self::centres() as $key => $centre ) {
			$options[ $key ] = $centre[2];
		}

		return array_merge(
			array(
				'region' => array(
					'label'   => __( 'Data centre', 'shivbodh-mail' ),
					'type'    => 'select',
					'default' => 'in',
					'options' => $options,
				),
			),
			self::client_fields()
		);
	}

	/**
	 * Selected data centre.
	 *
	 * @return array
	 */
	private function centre() {
		$centres = self::centres();
		$region  = (string) $this->opt( 'region', 'in' );

		return isset( $centres[ $region ] ) ? $centres[ $region ] : $centres['in'];
	}

	/** {@inheritDoc} */
	protected function authorize_endpoint() {
		return 'https://' . $this->centre()[0] . '/oauth/v2/auth';
	}

	/** {@inheritDoc} */
	protected function token_endpoint() {
		return 'https://' . $this->centre()[0] . '/oauth/v2/token';
	}

	/** {@inheritDoc} */
	protected function scopes() {
		return 'ZohoMail.messages.CREATE,ZohoMail.accounts.READ';
	}

	/** {@inheritDoc} */
	protected function extra_authorize_params() {
		return array(
			'access_type' => 'offline',
			'prompt'      => 'consent',
		);
	}

	/**
	 * Auth header.
	 *
	 * @param string $token Token.
	 *
	 * @return array
	 */
	private static function auth( $token ) {
		return array( 'Authorization' => 'Zoho-oauthtoken ' . $token );
	}

	/** {@inheritDoc} */
	protected function after_connect( array $tokens ) {
		$response = Http::request( 'GET', 'https://' . $this->centre()[1] . '/api/accounts', self::auth( (string) $tokens['access_token'] ) );
		$account  = isset( $response['json']['data'][0] ) ? (array) $response['json']['data'][0] : array();

		if ( ! empty( $account['accountId'] ) ) {
			$this->connection->set( 'account_id', (string) $account['accountId'] );
		}

		$from = array();
		if ( ! empty( $account['primaryEmailAddress'] ) ) {
			$this->connection->set( 'account_email', sanitize_email( $account['primaryEmailAddress'] ) );
			$from[] = strtolower( $account['primaryEmailAddress'] );
		}
		if ( ! empty( $account['sendMailDetails'] ) ) {
			foreach ( (array) $account['sendMailDetails'] as $detail ) {
				if ( ! empty( $detail['fromAddress'] ) ) {
					$from[] = strtolower( $detail['fromAddress'] );
				}
			}
		}
		$this->connection->set( 'aliases', array_values( array_unique( $from ) ) );
	}

	/** {@inheritDoc} */
	public function send( $pm, Message $message ) {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$token = $this->access_token();
		if ( $token instanceof Result ) {
			return $token;
		}

		$account_id = (string) $this->connection->get( 'account_id', '' );
		if ( '' === $account_id ) {
			return Result::fail( Result::CONFIG, __( 'Zoho account ID unknown: click "Connect" again.', 'shivbodh-mail' ), 'not_connected' );
		}

		$base    = 'https://' . $this->centre()[1] . '/api/accounts/' . rawurlencode( $account_id );
		$aliases = (array) $this->connection->get( 'aliases', array() );
		$from    = $message->from_email;

		if ( $aliases && ! in_array( strtolower( $from ), $aliases, true ) ) {
			$from = (string) $this->connection->get( 'account_email', $from );
		}

		$from_header = '' !== $message->from_name ? self::rfc_address( array( $from, $message->from_name ) ) : $from;
		$join        = static function ( array $list ) {
			return implode( ',', wp_list_pluck( $list, 0 ) );
		};

		$payload = array(
			'fromAddress' => $from_header,
			'toAddress'   => $join( $message->to ),
			'subject'     => $message->subject,
			'content'     => $message->is_html() ? $message->html : $message->text,
			'mailFormat'  => $message->is_html() ? 'html' : 'plaintext',
			'askReceipt'  => 'no',
			'encoding'    => 'UTF-8',
		);

		if ( $message->cc ) {
			$payload['ccAddress'] = $join( $message->cc );
		}
		if ( $message->bcc ) {
			$payload['bccAddress'] = $join( $message->bcc );
		}

		$problem = self::attachment_problem( $message );
		if ( $problem ) {
			return $problem;
		}

		foreach ( $message->attachments as $att ) {
			$bytes    = \ShivBodh\Mail\Message::attachment_bytes( $att );
			$name     = '' !== $att['name'] ? $att['name'] : 'attachment';
			$response = Http::request(
				'POST',
				$base . '/messages/attachments?fileName=' . rawurlencode( $name ),
				array_merge( self::auth( $token ), array( 'Content-Type' => 'application/octet-stream' ) ),
				$bytes,
				45
			);

			$data = isset( $response['json']['data'] ) ? (array) $response['json']['data'] : array();
			if ( isset( $data[0] ) && is_array( $data[0] ) ) {
				$data = $data[0];
			}

			if ( 200 !== $response['status'] || empty( $data['storeName'] ) ) {
				return self::http_failure( $response, __( 'Attachment upload to Zoho failed.', 'shivbodh-mail' ) );
			}

			$payload['attachments'][] = array(
				'storeName'      => $data['storeName'],
				'attachmentPath' => isset( $data['attachmentPath'] ) ? $data['attachmentPath'] : '',
				'attachmentName' => isset( $data['attachmentName'] ) ? $data['attachmentName'] : $name,
			);
		}

		$response = Http::post_json( $base . '/messages', $payload, self::auth( $token ), 30 );
		$status   = isset( $response['json']['status']['code'] ) ? (int) $response['json']['status']['code'] : $response['status'];

		if ( 200 === $response['status'] && 200 === $status ) {
			$id = isset( $response['json']['data']['messageId'] ) ? (string) $response['json']['data']['messageId'] : '';

			return Result::ok( $id );
		}

		$text = isset( $response['json']['data']['moreInfo'] ) ? $response['json']['data']['moreInfo'] : ( isset( $response['json']['status']['description'] ) ? $response['json']['status']['description'] : '' );

		return self::http_failure( $response, $text );
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$token = $this->access_token();
		if ( $token instanceof Result ) {
			return $token;
		}

		$response = Http::request( 'GET', 'https://' . $this->centre()[1] . '/api/accounts', self::auth( $token ) );

		if ( 200 === $response['status'] ) {
			return Result::ok( '', __( 'Zoho Mail access works.', 'shivbodh-mail' ) );
		}

		return self::http_failure( $response );
	}
}
