<?php
/**
 * Shared OAuth 2.0 handling for Gmail, Microsoft 365 and Zoho Mail.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Connections;
use ShivBodh\Mail\Http;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Authorization-code flow with refresh tokens. Tokens are stored encrypted on the
 * connection. The redirect URI is the plain admin-post.php URL (no query string), which
 * every provider accepts as an exact match.
 */
abstract class OAuthMailer extends AbstractMailer {

	/** {@inheritDoc} */
	public static function kind() {
		return 'oauth';
	}

	/**
	 * Redirect URI to register at the provider.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin-post.php' );
	}

	/**
	 * Authorization endpoint.
	 *
	 * @return string
	 */
	abstract protected function authorize_endpoint();

	/**
	 * Token endpoint.
	 *
	 * @return string
	 */
	abstract protected function token_endpoint();

	/**
	 * Space separated scopes.
	 *
	 * @return string
	 */
	abstract protected function scopes();

	/**
	 * Extra authorization parameters.
	 *
	 * @return array
	 */
	protected function extra_authorize_params() {
		return array();
	}

	/**
	 * Store identity details (account email etc.) after connecting.
	 *
	 * @param array $tokens Token response.
	 */
	protected function after_connect( array $tokens ) {}

	/**
	 * Client credentials present?
	 *
	 * @return bool
	 */
	public function has_client() {
		return '' !== (string) $this->opt( 'client_id' ) && '' !== (string) $this->connection->get( 'client_secret', '' );
	}

	/**
	 * Connected (refresh token stored)?
	 *
	 * @return bool
	 */
	public function is_connected() {
		return '' !== (string) $this->connection->get( 'refresh_token', '' );
	}

	/**
	 * URL that starts the authorization.
	 *
	 * @param string $state Signed state.
	 *
	 * @return string
	 */
	public function authorize_url( $state ) {
		$params = array_merge(
			array(
				'client_id'     => (string) $this->opt( 'client_id' ),
				'redirect_uri'  => self::redirect_uri(),
				'response_type' => 'code',
				'scope'         => $this->scopes(),
				'state'         => $state,
			),
			$this->extra_authorize_params()
		);

		return $this->authorize_endpoint() . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Exchange an authorization code for tokens and save them.
	 *
	 * @param string $code Code.
	 *
	 * @return Result
	 */
	public function exchange_code( $code ) {
		$response = Http::request(
			'POST',
			$this->token_endpoint(),
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => (string) $this->opt( 'client_id' ),
				'client_secret' => (string) $this->connection->get( 'client_secret', '' ),
				'redirect_uri'  => self::redirect_uri(),
			)
		);

		if ( 200 !== $response['status'] || empty( $response['json']['access_token'] ) ) {
			return $this->token_error( $response );
		}

		$this->store_tokens( $response['json'] );
		$this->after_connect( $response['json'] );
		Connections::save( $this->connection );

		return Result::ok( '', __( 'Connected.', 'shivbodh-mail' ) );
	}

	/**
	 * Remove stored tokens.
	 */
	public function disconnect() {
		foreach ( array( 'access_token', 'refresh_token', 'expires_at', 'account_email', 'account_id' ) as $key ) {
			unset( $this->connection->settings[ $key ] );
		}

		Connections::save( $this->connection );
	}

	/**
	 * A valid access token, refreshing it when needed.
	 *
	 * @return string|Result Token or failed Result.
	 */
	protected function access_token() {
		$token   = (string) $this->connection->get( 'access_token', '' );
		$expires = (int) $this->connection->get( 'expires_at', 0 );

		if ( '' !== $token && $expires > time() + 60 ) {
			return $token;
		}

		$refresh = (string) $this->connection->get( 'refresh_token', '' );
		if ( '' === $refresh ) {
			return Result::fail( Result::CONFIG, __( 'Not connected: open the connection and click "Connect".', 'shivbodh-mail' ), 'not_connected' );
		}

		$lock = 'sbm_oauth_lock_' . md5( $this->connection->id );

		if ( get_transient( $lock ) ) {
			// Another request is refreshing: wait briefly and reuse its token.
			for ( $i = 0; $i < 6; $i++ ) {
				usleep( 500000 );
				Connections::flush();
				$fresh = Connections::get( $this->connection->id );

				if ( $fresh && (int) $fresh->get( 'expires_at', 0 ) > time() + 60 ) {
					$this->connection = $fresh;

					return (string) $fresh->get( 'access_token', '' );
				}
			}
		}

		set_transient( $lock, 1, 30 );

		$response = Http::request(
			'POST',
			$this->token_endpoint(),
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			array_merge(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $refresh,
					'client_id'     => (string) $this->opt( 'client_id' ),
					'client_secret' => (string) $this->connection->get( 'client_secret', '' ),
				),
				$this->refresh_extra_params()
			)
		);

		delete_transient( $lock );

		if ( 200 !== $response['status'] || empty( $response['json']['access_token'] ) ) {
			return $this->token_error( $response );
		}

		$this->store_tokens( $response['json'] );
		Connections::save( $this->connection );

		return (string) $response['json']['access_token'];
	}

	/**
	 * Extra refresh parameters (Microsoft wants the scope again).
	 *
	 * @return array
	 */
	protected function refresh_extra_params() {
		return array();
	}

	/**
	 * Save a token response on the connection.
	 *
	 * @param array $tokens Token response.
	 */
	protected function store_tokens( array $tokens ) {
		$this->connection->set( 'access_token', (string) $tokens['access_token'], true );
		$this->connection->set( 'expires_at', time() + ( isset( $tokens['expires_in'] ) ? (int) $tokens['expires_in'] : 3600 ) );

		if ( ! empty( $tokens['refresh_token'] ) ) {
			$this->connection->set( 'refresh_token', (string) $tokens['refresh_token'], true );
		}
	}

	/**
	 * Map a token endpoint error.
	 *
	 * @param array $response Response.
	 *
	 * @return Result
	 */
	protected function token_error( array $response ) {
		$json = (array) $response['json'];
		$code = isset( $json['error'] ) && is_string( $json['error'] ) ? $json['error'] : '';
		$text = isset( $json['error_description'] ) ? $json['error_description'] : $code;

		if ( 0 === $response['status'] ) {
			return Http::failure( $response );
		}

		if ( 'invalid_grant' === $code ) {
			$text = __( 'Access was revoked or expired. Open the connection and click "Connect" again.', 'shivbodh-mail' ) . ' (' . $text . ')';
		}

		$result = Result::fail( $response['status'] >= 500 ? Result::TRANSIENT : Result::CONFIG, $text, $code, $response['status'] );

		return $result;
	}

	/**
	 * Decode the payload of a JWT (id_token) received directly from the provider.
	 *
	 * @param string $jwt Token.
	 *
	 * @return array
	 */
	protected static function jwt_payload( $jwt ) {
		$parts = explode( '.', (string) $jwt );

		if ( count( $parts ) < 2 ) {
			return array();
		}

		$json = base64_decode( strtr( $parts[1], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data = is_string( $json ) ? json_decode( $json, true ) : null;

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Client id / secret fields shared by OAuth mailers.
	 *
	 * @return array
	 */
	protected static function client_fields() {
		return array(
			'client_id'     => array(
				'label'    => __( 'Client ID', 'shivbodh-mail' ),
				'type'     => 'text',
				'required' => true,
			),
			'client_secret' => array(
				'label'    => __( 'Client secret', 'shivbodh-mail' ),
				'type'     => 'password',
				'secret'   => true,
				'required' => true,
			),
		);
	}
}
