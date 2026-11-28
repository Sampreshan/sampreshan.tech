<?php
/**
 * Microsoft 365 / Outlook.com through Microsoft Graph (OAuth 2.0).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://graph.microsoft.com/v1.0/me/sendMail with a base64 MIME body.
 */
class Outlook extends OAuthMailer {

	const GRAPH = 'https://graph.microsoft.com/v1.0';

	/** {@inheritDoc} */
	public static function id() {
		return 'outlook';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Microsoft 365 / Outlook';
	}

	/** {@inheritDoc} */
	public static function description() {
		return __( 'Sends through a Microsoft 365 or Outlook.com mailbox with Microsoft Graph. Needs an app registration in Microsoft Entra ID.', 'shivbodh-mail' );
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://learn.microsoft.com/en-us/graph/outlook-send-mime-message';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => true,
			// Graph accepts requests up to 4 MB; base64 adds a third.
			'max_bytes' => 2900 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'spf.protection.outlook.com' ),
			'dkim' => array( 'selector1', 'selector2' ),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array_merge(
			self::client_fields(),
			array(
				'tenant' => array(
					'label'   => __( 'Tenant', 'shivbodh-mail' ),
					'type'    => 'text',
					'default' => 'common',
					'help'    => __( '"common" for most setups, "consumers" for personal Outlook.com, or your directory (tenant) ID. A copy of each email stays in Sent Items.', 'shivbodh-mail' ),
				),
			)
		);
	}

	/**
	 * Login host path.
	 *
	 * @return string
	 */
	private function login_base() {
		$tenant = preg_replace( '/[^A-Za-z0-9.\-]/', '', (string) $this->opt( 'tenant', 'common' ) );

		return 'https://login.microsoftonline.com/' . ( '' !== $tenant ? $tenant : 'common' ) . '/oauth2/v2.0';
	}

	/** {@inheritDoc} */
	protected function authorize_endpoint() {
		return $this->login_base() . '/authorize';
	}

	/** {@inheritDoc} */
	protected function token_endpoint() {
		return $this->login_base() . '/token';
	}

	/** {@inheritDoc} */
	protected function scopes() {
		return 'offline_access openid email https://graph.microsoft.com/Mail.Send https://graph.microsoft.com/User.Read';
	}

	/** {@inheritDoc} */
	protected function extra_authorize_params() {
		return array(
			'response_mode' => 'query',
			'prompt'        => 'select_account',
		);
	}

	/** {@inheritDoc} */
	protected function refresh_extra_params() {
		return array( 'scope' => $this->scopes() );
	}

	/** {@inheritDoc} */
	protected function after_connect( array $tokens ) {
		$response = Http::request( 'GET', self::GRAPH . '/me?$select=mail,userPrincipalName', array( 'Authorization' => 'Bearer ' . $tokens['access_token'] ) );

		if ( 200 === $response['status'] ) {
			$email = ! empty( $response['json']['mail'] ) ? $response['json']['mail'] : ( isset( $response['json']['userPrincipalName'] ) ? $response['json']['userPrincipalName'] : '' );
			$this->connection->set( 'account_email', sanitize_email( $email ) );
		}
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

		$mime = self::mime( $pm, true );
		if ( $mime instanceof Result ) {
			return $mime;
		}

		$response = Http::request(
			'POST',
			self::GRAPH . '/me/sendMail',
			array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'text/plain',
			),
			base64_encode( $mime ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			45
		);

		if ( 202 === $response['status'] ) {
			$request_id = isset( $response['headers']['request-id'] ) ? (string) $response['headers']['request-id'] : '';

			return Result::ok( $request_id );
		}

		$error  = isset( $response['json']['error'] ) && is_array( $response['json']['error'] ) ? $response['json']['error'] : array();
		$code   = isset( $error['code'] ) ? (string) $error['code'] : '';
		$result = self::http_failure( $response, isset( $error['message'] ) ? $error['message'] : '', $code );

		if ( in_array( $code, array( 'ErrorSendAsDenied', 'MailboxNotEnabledForRESTAPI', 'InvalidAuthenticationToken', 'ErrorAccessDenied' ), true ) ) {
			$result->class = Result::CONFIG;
		} elseif ( in_array( $code, array( 'ErrorExceededMessageLimit', 'ApplicationThrottled', 'MailboxConcurrency' ), true ) ) {
			$result->class = Result::TRANSIENT;
		}

		return $result;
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

		$response = Http::request( 'GET', self::GRAPH . '/me?$select=mail,userPrincipalName', array( 'Authorization' => 'Bearer ' . $token ) );

		if ( 200 === $response['status'] ) {
			$email = ! empty( $response['json']['mail'] ) ? $response['json']['mail'] : ( isset( $response['json']['userPrincipalName'] ) ? $response['json']['userPrincipalName'] : '' );

			/* translators: %s: mailbox */
			return Result::ok( '', sprintf( __( 'Microsoft access works (mailbox %s).', 'shivbodh-mail' ), $email ) );
		}

		return self::http_failure( $response );
	}
}
