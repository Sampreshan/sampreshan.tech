<?php
/**
 * Small wrapper over the WordPress HTTP API.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Normalised HTTP response.
 */
final class Http {

	/**
	 * Perform a request.
	 *
	 * @param string $method  GET|POST|PUT|DELETE.
	 * @param string $url     URL.
	 * @param array  $headers Headers.
	 * @param mixed  $body    String or array body.
	 * @param int    $timeout Seconds.
	 *
	 * @return array status (0 on network error), body (raw), json (decoded or null), error (string), headers
	 */
	public static function request( $method, $url, array $headers = array(), $body = null, $timeout = 20 ) {
		/**
		 * Rewrite provider endpoints (used by the test suite and for regional gateways).
		 *
		 * @param string $url URL.
		 */
		$url = (string) apply_filters( 'sbm_http_url', $url );

		$args = array(
			'method'      => strtoupper( $method ),
			'headers'     => $headers,
			'timeout'     => max( 3, (int) $timeout ),
			'redirection' => 0,
			'user-agent'  => 'ShivBodh-Mail/' . SBM_VERSION . '; ' . home_url( '/' ),
			'sslverify'   => true,
		);

		if ( null !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 0,
				'body'    => '',
				'json'    => null,
				'error'   => $response->get_error_message(),
				'headers' => array(),
			);
		}

		$raw  = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );

		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'body'    => $raw,
			'json'    => is_array( $json ) ? $json : null,
			'error'   => '',
			'headers' => wp_remote_retrieve_headers( $response ),
		);
	}

	/**
	 * JSON POST.
	 *
	 * @param string $url     URL.
	 * @param array  $payload Payload.
	 * @param array  $headers Headers.
	 * @param int    $timeout Seconds.
	 *
	 * @return array
	 */
	public static function post_json( $url, array $payload, array $headers = array(), $timeout = 20 ) {
		$headers = array_merge(
			array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			$headers
		);

		return self::request( 'POST', $url, $headers, wp_json_encode( $payload ), $timeout );
	}

	/**
	 * Multipart/form-data body builder (for APIs that need file parts).
	 *
	 * @param array $fields List of [name, value] or [name, value, filename, type].
	 *
	 * @return array body string, content type header
	 */
	public static function multipart( array $fields ) {
		$boundary = 'sbm' . wp_generate_password( 24, false );
		$body     = '';

		foreach ( $fields as $field ) {
			$body .= '--' . $boundary . "\r\n";

			if ( isset( $field[2] ) ) {
				$body .= 'Content-Disposition: form-data; name="' . $field[0] . '"; filename="' . str_replace( '"', '', $field[2] ) . "\"\r\n";
				$body .= 'Content-Type: ' . ( isset( $field[3] ) ? $field[3] : 'application/octet-stream' ) . "\r\n\r\n";
			} else {
				$body .= 'Content-Disposition: form-data; name="' . $field[0] . "\"\r\n\r\n";
			}

			$body .= $field[1] . "\r\n";
		}

		$body .= '--' . $boundary . "--\r\n";

		return array( $body, 'multipart/form-data; boundary=' . $boundary );
	}

	/**
	 * Turn a failed HTTP response into a Result.
	 *
	 * @param array  $response Response from request().
	 * @param string $message  Provider error text.
	 * @param string $code     Provider error code.
	 *
	 * @return Result
	 */
	public static function failure( array $response, $message = '', $code = '' ) {
		if ( 0 === $response['status'] ) {
			return Result::fail( Result::TRANSIENT, $response['error'] ? $response['error'] : __( 'Network error.', 'shivbodh-mail' ), 'http_request_failed' );
		}

		if ( '' === $message ) {
			$message = $response['body'] ? $response['body'] : sprintf( 'HTTP %d', $response['status'] );
		}

		return Result::fail( Result::class_for_http( $response['status'] ), $message, $code, $response['status'] );
	}
}
