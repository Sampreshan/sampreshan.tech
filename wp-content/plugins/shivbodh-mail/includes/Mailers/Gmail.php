<?php
/**
 * Gmail / Google Workspace through the Gmail API (OAuth 2.0).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the raw MIME message: POST /upload/gmail/v1/users/me/messages/send.
 */
class Gmail extends OAuthMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'gmail';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Gmail / Google Workspace (API)';
	}

	/** {@inheritDoc} */
	public static function description() {
		return __( 'Sends through your Google account with the Gmail API. Needs a Google Cloud OAuth client (Web application).', 'shivbodh-mail' );
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://developers.google.com/gmail/api/guides/sending';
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
			'spf'  => array( '_spf.google.com' ),
			'dkim' => array( 'google' ),
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array_merge(
			self::client_fields(),
			array(
				'from_account' => array(
					'label'   => __( 'Send From the connected Google address when the From address is not a Gmail alias', 'shivbodh-mail' ),
					'type'    => 'checkbox',
					'default' => true,
					'help'    => __( 'The original From address is kept as Reply-To. Prevents DMARC failures for other domains.', 'shivbodh-mail' ),
				),
			)
		);
	}

	/** {@inheritDoc} */
	protected function authorize_endpoint() {
		return 'https://accounts.google.com/o/oauth2/v2/auth';
	}

	/** {@inheritDoc} */
	protected function token_endpoint() {
		return 'https://oauth2.googleapis.com/token';
	}

	/** {@inheritDoc} */
	protected function scopes() {
		return 'https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/gmail.settings.basic openid email';
	}

	/** {@inheritDoc} */
	protected function extra_authorize_params() {
		return array(
			'access_type'            => 'offline',
			'prompt'                 => 'consent',
			'include_granted_scopes' => 'true',
		);
	}

	/** {@inheritDoc} */
	protected function after_connect( array $tokens ) {
		$claims = isset( $tokens['id_token'] ) ? self::jwt_payload( $tokens['id_token'] ) : array();

		if ( ! empty( $claims['email'] ) ) {
			$this->connection->set( 'account_email', sanitize_email( $claims['email'] ) );
		}

		$this->connection->set( 'aliases', $this->load_aliases( (string) $tokens['access_token'] ) );
	}

	/**
	 * Verified "Send mail as" addresses.
	 *
	 * @param string $token Access token.
	 *
	 * @return string[]
	 */
	private function load_aliases( $token ) {
		$response = Http::request( 'GET', 'https://gmail.googleapis.com/gmail/v1/users/me/settings/sendAs', array( 'Authorization' => 'Bearer ' . $token ) );
		$aliases  = array();

		if ( 200 === $response['status'] && ! empty( $response['json']['sendAs'] ) ) {
			foreach ( (array) $response['json']['sendAs'] as $alias ) {
				$verified = ! isset( $alias['verificationStatus'] ) || 'accepted' === $alias['verificationStatus'] || ! empty( $alias['isPrimary'] );
				if ( ! empty( $alias['sendAsEmail'] ) && $verified ) {
					$aliases[] = strtolower( $alias['sendAsEmail'] );
				}
			}
		}

		return $aliases;
	}

	/** {@inheritDoc} */
	public function send( $pm, Message $message ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$token = $this->access_token();
		if ( $token instanceof Result ) {
			return $token;
		}

		$account = strtolower( (string) $this->connection->get( 'account_email', '' ) );
		$aliases = (array) $this->connection->get( 'aliases', array() );
		$from    = strtolower( $message->from_email );

		if ( $this->opt( 'from_account', true ) && '' !== $account && $from !== $account && ! in_array( $from, $aliases, true ) ) {
			// Gmail would rewrite the From anyway; do it explicitly and keep replies working.
			if ( ! $pm->getReplyToAddresses() ) {
				$pm->addReplyTo( $message->from_email, $message->from_name );
			}
			$pm->From   = $account;
			$pm->Sender = $account;
		}

		$mime = self::mime( $pm, true );
		if ( $mime instanceof Result ) {
			return $mime;
		}

		$response = Http::request(
			'POST',
			'https://gmail.googleapis.com/upload/gmail/v1/users/me/messages/send?uploadType=media',
			array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'message/rfc822',
			),
			$mime,
			45
		);
		// phpcs:enable

		if ( 200 === $response['status'] && ! empty( $response['json']['id'] ) ) {
			return Result::ok( $response['json']['id'] );
		}

		return $this->api_error( $response );
	}

	/**
	 * Map a Gmail API error.
	 *
	 * @param array $response Response.
	 *
	 * @return Result
	 */
	private function api_error( array $response ) {
		$error  = isset( $response['json']['error'] ) && is_array( $response['json']['error'] ) ? $response['json']['error'] : array();
		$reason = isset( $error['errors'][0]['reason'] ) ? (string) $error['errors'][0]['reason'] : ( isset( $error['status'] ) ? (string) $error['status'] : '' );
		$result = self::http_failure( $response, isset( $error['message'] ) ? $error['message'] : '', $reason );

		// Daily sending limit / rate limit are temporary.
		if ( in_array( $reason, array( 'rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'quotaExceeded', 'RESOURCE_EXHAUSTED' ), true ) ) {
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

		$aliases = $this->load_aliases( $token );
		if ( $aliases ) {
			$this->connection->set( 'aliases', $aliases );
			\ShivBodh\Mail\Connections::save( $this->connection );
		}

		$account = (string) $this->connection->get( 'account_email', '' );

		return Result::ok(
			'',
			sprintf(
				/* translators: 1: account, 2: aliases */
				__( 'Google access works. Account: %1$s. Allowed From addresses: %2$s.', 'shivbodh-mail' ),
				'' !== $account ? $account : __( 'unknown', 'shivbodh-mail' ),
				$aliases ? implode( ', ', $aliases ) : __( 'not available', 'shivbodh-mail' )
			)
		);
	}
}
