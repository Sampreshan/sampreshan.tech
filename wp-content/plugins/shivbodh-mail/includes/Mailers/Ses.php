<?php
/**
 * Amazon SES (API v2, raw MIME, Signature Version 4).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Http;
use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * POST https://email.{region}.amazonaws.com/v2/email/outbound-emails
 */
class Ses extends AbstractMailer {

	/** {@inheritDoc} */
	public static function id() {
		return 'ses';
	}

	/** {@inheritDoc} */
	public static function label() {
		return 'Amazon SES';
	}

	/** {@inheritDoc} */
	public static function description() {
		return __( 'Amazon Simple Email Service API. Sends the exact message WordPress built (raw MIME).', 'shivbodh-mail' );
	}

	/** {@inheritDoc} */
	public static function docs_url() {
		return 'https://docs.aws.amazon.com/ses/latest/dg/send-email-api.html';
	}

	/** {@inheritDoc} */
	public static function capabilities() {
		return array(
			'inline'    => true,
			'raw'       => true,
			'max_bytes' => 40 * 1024 * 1024,
		);
	}

	/** {@inheritDoc} */
	public static function dns_hints() {
		return array(
			'spf'  => array( 'amazonses.com' ),
			'dkim' => array(),
		);
	}

	/**
	 * Regions where SES is available.
	 *
	 * @return array
	 */
	public static function regions() {
		return array(
			'ap-south-1'     => 'Asia Pacific (Mumbai)',
			'ap-south-2'     => 'Asia Pacific (Hyderabad)',
			'ap-southeast-1' => 'Asia Pacific (Singapore)',
			'ap-southeast-2' => 'Asia Pacific (Sydney)',
			'ap-northeast-1' => 'Asia Pacific (Tokyo)',
			'us-east-1'      => 'US East (N. Virginia)',
			'us-east-2'      => 'US East (Ohio)',
			'us-west-2'      => 'US West (Oregon)',
			'ca-central-1'   => 'Canada (Central)',
			'eu-west-1'      => 'Europe (Ireland)',
			'eu-west-2'      => 'Europe (London)',
			'eu-central-1'   => 'Europe (Frankfurt)',
			'me-central-1'   => 'Middle East (UAE)',
			'sa-east-1'      => 'South America (São Paulo)',
		);
	}

	/** {@inheritDoc} */
	public static function fields() {
		return array(
			'region'            => array(
				'label'   => __( 'Region', 'shivbodh-mail' ),
				'type'    => 'select',
				'default' => 'ap-south-1',
				'options' => self::regions(),
			),
			'access_key_id'     => array(
				'label'    => __( 'Access key ID', 'shivbodh-mail' ),
				'type'     => 'text',
				'required' => true,
			),
			'secret_access_key' => array(
				'label'    => __( 'Secret access key', 'shivbodh-mail' ),
				'type'     => 'password',
				'secret'   => true,
				'required' => true,
			),
			'configuration_set' => array(
				'label' => __( 'Configuration set (optional)', 'shivbodh-mail' ),
				'type'  => 'text',
				'help'  => __( 'Needed for delivery/bounce events through Amazon SNS.', 'shivbodh-mail' ),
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
			'FromEmailAddress' => $message->from_email,
			'Destination'      => array_filter(
				array(
					'ToAddresses'  => wp_list_pluck( $message->to, 0 ),
					'CcAddresses'  => wp_list_pluck( $message->cc, 0 ),
					'BccAddresses' => wp_list_pluck( $message->bcc, 0 ),
				)
			),
			'Content'          => array(
				'Raw' => array(
					'Data' => base64_encode( $mime ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				),
			),
		);

		$set = (string) $this->opt( 'configuration_set' );
		if ( '' !== $set ) {
			$payload['ConfigurationSetName'] = $set;
		}

		$response = $this->call( 'POST', '/v2/email/outbound-emails', wp_json_encode( $payload ) );

		if ( 200 === $response['status'] && ! empty( $response['json']['MessageId'] ) ) {
			return Result::ok( $response['json']['MessageId'] );
		}

		return $this->failure( $response );
	}

	/** {@inheritDoc} */
	public function check() {
		$missing = $this->missing_setting();
		if ( '' !== $missing ) {
			return self::missing( $missing );
		}

		$response = $this->call( 'GET', '/v2/email/account', '' );

		if ( 200 !== $response['status'] ) {
			return $this->failure( $response );
		}

		$json  = (array) $response['json'];
		$quota = isset( $json['SendQuota'] ) ? (array) $json['SendQuota'] : array();
		$note  = sprintf(
			/* translators: 1: yes/no, 2: daily quota, 3: sent in last 24h */
			__( 'Credentials work. Production access: %1$s. Daily quota: %2$s, sent in last 24 hours: %3$s.', 'shivbodh-mail' ),
			! empty( $json['ProductionAccessEnabled'] ) ? __( 'yes', 'shivbodh-mail' ) : __( 'no (sandbox: only verified recipients)', 'shivbodh-mail' ),
			isset( $quota['Max24HourSend'] ) ? (string) $quota['Max24HourSend'] : '?',
			isset( $quota['SentLast24Hours'] ) ? (string) $quota['SentLast24Hours'] : '?'
		);

		if ( isset( $json['SendingEnabled'] ) && ! $json['SendingEnabled'] ) {
			return Result::fail( Result::CONFIG, __( 'Sending is paused for this AWS account.', 'shivbodh-mail' ) . ' ' . $note );
		}

		return Result::ok( '', $note );
	}

	/**
	 * Map an SES error response.
	 *
	 * @param array $response Response.
	 *
	 * @return Result
	 */
	private function failure( array $response ) {
		$type    = '';
		$headers = $response['headers'];

		if ( is_object( $headers ) && isset( $headers['x-amzn-errortype'] ) ) {
			$type = (string) $headers['x-amzn-errortype'];
		} elseif ( is_array( $headers ) && isset( $headers['x-amzn-errortype'] ) ) {
			$type = (string) $headers['x-amzn-errortype'];
		}

		$type    = strtok( $type, ':' );
		$message = isset( $response['json']['message'] ) ? $response['json']['message'] : ( isset( $response['json']['Message'] ) ? $response['json']['Message'] : '' );
		$result  = self::http_failure( $response, $message, (string) $type );

		if ( in_array( $type, array( 'MailFromDomainNotVerifiedException', 'AccountSuspendedException', 'SendingPausedException', 'NotFoundException' ), true ) ) {
			$result->class = Result::CONFIG;
		} elseif ( 'MessageRejected' === $type && false !== stripos( $message, 'not verified' ) ) {
			// Sandbox accounts may only send to verified identities.
			$result->class = Result::CONFIG;
		} elseif ( in_array( $type, array( 'TooManyRequestsException', 'LimitExceededException' ), true ) ) {
			$result->class = Result::TRANSIENT;
		}

		return $result;
	}

	/**
	 * Signed request to the SES API.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path.
	 * @param string $body   Body.
	 *
	 * @return array
	 */
	private function call( $method, $path, $body ) {
		$region  = preg_replace( '/[^a-z0-9-]/', '', (string) $this->opt( 'region', 'ap-south-1' ) );
		$host    = 'email.' . $region . '.amazonaws.com';
		$headers = self::sign(
			$method,
			$host,
			$path,
			$body,
			$region,
			'ses',
			(string) $this->opt( 'access_key_id' ),
			(string) $this->connection->get( 'secret_access_key', '' )
		);

		return Http::request( $method, 'https://' . $host . $path, $headers, '' === $body ? null : $body, 25 );
	}

	/**
	 * AWS Signature Version 4 headers.
	 *
	 * @param string   $method  Method.
	 * @param string   $host    Host.
	 * @param string   $path    Canonical path.
	 * @param string   $body    Body.
	 * @param string   $region  Region.
	 * @param string   $service Service.
	 * @param string   $key_id  Access key id.
	 * @param string   $secret  Secret key.
	 * @param int|null $time    Timestamp (tests).
	 *
	 * @return array
	 */
	public static function sign( $method, $host, $path, $body, $region, $service, $key_id, $secret, $time = null ) {
		$time         = null === $time ? time() : (int) $time;
		$amz_date     = gmdate( 'Ymd\THis\Z', $time );
		$date         = gmdate( 'Ymd', $time );
		$payload_hash = hash( 'sha256', (string) $body );
		$content_type = 'application/json';

		$canonical_headers = 'content-type:' . $content_type . "\n" . 'host:' . $host . "\n" . 'x-amz-content-sha256:' . $payload_hash . "\n" . 'x-amz-date:' . $amz_date . "\n";
		$signed_headers    = 'content-type;host;x-amz-content-sha256;x-amz-date';

		$canonical_request = implode(
			"\n",
			array(
				strtoupper( $method ),
				$path,
				'',
				$canonical_headers,
				$signed_headers,
				$payload_hash,
			)
		);

		$scope          = $date . '/' . $region . '/' . $service . '/aws4_request';
		$string_to_sign = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );

		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $secret, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $service, $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );
		$signature = hash_hmac( 'sha256', $string_to_sign, $k_signing );

		return array(
			'Content-Type'         => $content_type,
			'X-Amz-Date'           => $amz_date,
			'X-Amz-Content-Sha256' => $payload_hash,
			'Authorization'        => 'AWS4-HMAC-SHA256 Credential=' . $key_id . '/' . $scope . ', SignedHeaders=' . $signed_headers . ', Signature=' . $signature,
		);
	}
}
