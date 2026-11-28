<?php
/**
 * Delivery events from providers (delivered, bounced, complaints, opens, clicks).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Endpoint: /wp-json/shivbodh-mail/v1/events/{connection}?key={secret}
 * The secret is generated per connection and shown on the connection screen.
 */
final class Webhooks {

	const NS = 'shivbodh-mail/v1';

	/**
	 * Mailers that can report delivery events.
	 *
	 * @var string[]
	 */
	const SUPPORTED = array( 'brevo', 'ses', 'sendgrid', 'mailgun', 'postmark', 'resend', 'sparkpost', 'smtp2go', 'mailjet', 'mailersend', 'elasticemail', 'zeptomail' );

	/**
	 * Register the REST route.
	 */
	public static function register() {
		register_rest_route(
			self::NS,
			'/events/(?P<connection>[a-z0-9_-]{1,64})',
			array(
				'methods'             => array( 'POST', 'GET' ),
				'callback'            => array( __CLASS__, 'receive' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);
	}

	/**
	 * Webhook URL for a connection (creates the secret on first use).
	 *
	 * @param Connection $connection Connection.
	 *
	 * @return string
	 */
	public static function url( Connection $connection ) {
		$key = (string) $connection->get( 'webhook_key', '' );

		if ( ! preg_match( '/^[a-f0-9]{32}$/', $key ) ) {
			$key = bin2hex( random_bytes( 16 ) );
			$connection->set( 'webhook_key', $key );
			Connections::save( $connection );
		}

		return add_query_arg( 'key', $key, rest_url( self::NS . '/events/' . $connection->id ) );
	}

	/**
	 * Check the secret.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return bool
	 */
	public static function authorize( $request ) {
		$connection = Connections::get( (string) $request['connection'] );
		$key        = (string) $request->get_param( 'key' );

		if ( ! $connection || '' === $key ) {
			return false;
		}

		$expected = (string) $connection->get( 'webhook_key', '' );

		return '' !== $expected && hash_equals( $expected, $key );
	}

	/**
	 * Handle an event delivery.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response
	 */
	public static function receive( $request ) {
		$connection = Connections::get( (string) $request['connection'] );
		$body       = json_decode( (string) $request->get_body(), true );
		$events     = array();

		if ( 'ses' === $connection->mailer ) {
			$sns = self::sns( $request, $body );
			if ( null !== $sns ) {
				return $sns;
			}
			$events = self::parse_ses( $body );
		} else {
			$method = 'parse_' . $connection->mailer;
			if ( in_array( $connection->mailer, self::SUPPORTED, true ) && method_exists( __CLASS__, $method ) ) {
				$events = self::$method( is_array( $body ) ? $body : array(), $request );
			}
		}

		$applied = 0;
		foreach ( $events as $event ) {
			if ( self::apply( $event, $connection ) ) {
				++$applied;
			}
		}

		return new \WP_REST_Response(
			array(
				'received' => count( $events ),
				'matched'  => $applied,
			),
			200
		);
	}

	/**
	 * Apply one normalised event.
	 *
	 * @param array      $event      type, id, recipient, reason, permanent.
	 * @param Connection $connection Connection.
	 *
	 * @return bool Matched an email.
	 */
	private static function apply( array $event, Connection $connection ) {
		global $wpdb;

		$id = trim( (string) $event['id'], '<> ' );
		if ( '' === $id ) {
			return false;
		}

		$table = Log::table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE connection_id = %s AND (provider_id = %s OR provider_id = %s) ORDER BY id DESC LIMIT 1", $connection->id, $id, '<' . $id . '>' ) );

		if ( ! $row && false !== strpos( $id, '.' ) ) {
			// SendGrid: sg_message_id = "<X-Message-Id>.filterdrecv-...".
			$prefix = strtok( $id, '.' );
			$row    = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE connection_id = %s AND provider_id = %s ORDER BY id DESC LIMIT 1", $connection->id, $prefix ) );
		}
		// phpcs:enable

		if ( ! $row ) {
			return false;
		}

		$log_id = (int) $row->id;
		$note   = trim( $event['recipient'] . ' ' . $event['reason'] );

		switch ( $event['type'] ) {
			case 'delivered':
				if ( in_array( $row->status, array( Log::STATUS_SENT, Log::STATUS_PARTIAL ), true ) ) {
					Log::update(
						$log_id,
						array(
							'status'       => Log::STATUS_DELIVERED,
							'delivered_at' => Log::now(),
						)
					);
				}
				break;
			case 'bounced':
				if ( $event['permanent'] ) {
					Log::update(
						$log_id,
						array(
							'status'      => Log::STATUS_BOUNCED,
							'error'       => __( 'Bounced:', 'shivbodh-mail' ) . ' ' . $note,
							'error_class' => Result::RECIPIENT,
						)
					);
				}
				break;
			case 'opened':
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET opens = opens + 1, opened_at = COALESCE(opened_at, %s) WHERE id = %d", Log::now(), $log_id ) );
				break;
			case 'clicked':
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET clicks = clicks + 1, clicked_at = COALESCE(clicked_at, %s) WHERE id = %d", Log::now(), $log_id ) );
				break;
		}

		Log::event( $event['type'], '' !== $note ? $note : $event['type'], $log_id, $connection->id, array( 'permanent' => (bool) $event['permanent'] ) );

		return true;
	}

	/**
	 * Normalised event.
	 *
	 * @param string $type      delivered|bounced|complained|deferred|opened|clicked|failed.
	 * @param string $id        Provider message id.
	 * @param string $recipient Recipient.
	 * @param string $reason    Reason.
	 * @param bool   $permanent Permanent failure.
	 *
	 * @return array
	 */
	private static function event( $type, $id, $recipient = '', $reason = '', $permanent = false ) {
		return array(
			'type'      => $type,
			'id'        => (string) $id,
			'recipient' => sanitize_text_field( (string) $recipient ),
			'reason'    => substr( sanitize_text_field( (string) $reason ), 0, 400 ),
			'permanent' => (bool) $permanent,
		);
	}

	/**
	 * Map provider event names.
	 *
	 * @param string $name Name.
	 *
	 * @return array [type, permanent]|null
	 */
	private static function map( $name ) {
		$name = strtolower( (string) $name );
		$map  = array(
			'delivered'        => array( 'delivered', false ),
			'delivery'         => array( 'delivered', false ),
			'hard_bounce'      => array( 'bounced', true ),
			'hardbounce'       => array( 'bounced', true ),
			'hard_bounced'     => array( 'bounced', true ),
			'invalid_email'    => array( 'bounced', true ),
			'blocked'          => array( 'bounced', true ),
			'dropped'          => array( 'bounced', true ),
			'bounce'           => array( 'bounced', true ),
			'bounced'          => array( 'bounced', true ),
			'soft_bounce'      => array( 'deferred', false ),
			'softbounce'       => array( 'deferred', false ),
			'soft_bounced'     => array( 'deferred', false ),
			'deferred'         => array( 'deferred', false ),
			'delivery_delayed' => array( 'deferred', false ),
			'spam'             => array( 'complained', false ),
			'spamreport'       => array( 'complained', false ),
			'complaint'        => array( 'complained', false ),
			'complained'       => array( 'complained', false ),
			'spam_complaint'   => array( 'complained', false ),
			'spamcomplaint'    => array( 'complained', false ),
			'open'             => array( 'opened', false ),
			'opened'           => array( 'opened', false ),
			'unique_opened'    => array( 'opened', false ),
			'click'            => array( 'clicked', false ),
			'clicked'          => array( 'clicked', false ),
		);

		return isset( $map[ $name ] ) ? $map[ $name ] : null;
	}

	/**
	 * Brevo.
	 *
	 * @param array $body Body.
	 *
	 * @return array
	 */
	private static function parse_brevo( array $body ) {
		$items = isset( $body['event'] ) ? array( $body ) : $body;
		$out   = array();

		foreach ( (array) $items as $item ) {
			$m = isset( $item['event'] ) ? self::map( $item['event'] ) : null;
			if ( $m && ! empty( $item['message-id'] ) ) {
				$out[] = self::event( $m[0], $item['message-id'], isset( $item['email'] ) ? $item['email'] : '', isset( $item['reason'] ) ? $item['reason'] : '', $m[1] );
			}
		}

		return $out;
	}

	/**
	 * SendGrid (array of events).
	 *
	 * @param array $body Body.
	 *
	 * @return array
	 */
	private static function parse_sendgrid( array $body ) {
		$out = array();

		foreach ( $body as $item ) {
			$m = isset( $item['event'] ) ? self::map( $item['event'] ) : null;
			if ( $m && ! empty( $item['sg_message_id'] ) ) {
				$permanent = $m[1] && ( ! isset( $item['type'] ) || 'blocked' !== $item['type'] );
				$out[]     = self::event( $m[0], $item['sg_message_id'], isset( $item['email'] ) ? $item['email'] : '', isset( $item['reason'] ) ? $item['reason'] : '', $permanent );
			}
		}

		return $out;
	}

	/**
	 * Mailgun.
	 *
	 * @param array $body Body.
	 *
	 * @return array
	 */
	private static function parse_mailgun( array $body ) {
		$data = isset( $body['event-data'] ) ? (array) $body['event-data'] : array();
		$name = isset( $data['event'] ) ? $data['event'] : '';
		$id   = isset( $data['message']['headers']['message-id'] ) ? $data['message']['headers']['message-id'] : '';

		if ( 'failed' === $name ) {
			$permanent = isset( $data['severity'] ) && 'permanent' === $data['severity'];
			$reason    = isset( $data['delivery-status']['message'] ) ? $data['delivery-status']['message'] : ( isset( $data['reason'] ) ? $data['reason'] : '' );

			return array( self::event( $permanent ? 'bounced' : 'deferred', $id, isset( $data['recipient'] ) ? $data['recipient'] : '', $reason, $permanent ) );
		}

		$m = self::map( $name );

		return $m && '' !== $id ? array( self::event( $m[0], $id, isset( $data['recipient'] ) ? $data['recipient'] : '', '', $m[1] ) ) : array();
	}

	/**
	 * Postmark.
	 *
	 * @param array $body Body.
	 *
	 * @return array
	 */
	private static function parse_postmark( array $body ) {
		$type = isset( $body['RecordType'] ) ? $body['RecordType'] : '';
		$id   = isset( $body['MessageID'] ) ? $body['MessageID'] : '';
		$to   = isset( $body['Recipient'] ) ? $body['Recipient'] : ( isset( $body['Email'] ) ? $body['Email'] : '' );

		if ( 'Bounce' === $type ) {
			$permanent = ! isset( $body['Type'] ) || in_array( $body['Type'], array( 'HardBounce', 'BadEmailAddress', 'ManuallyDeactivated', 'SpamNotification', 'Blocked' ), true );

			return array( self::event( $permanent ? 'bounced' : 'deferred', $id, $to, isset( $body['Description'] ) ? $body['Description'] : '', $permanent ) );
		}

		$m = self::map( 'SpamComplaint' === $type ? 'complaint' : $type );

		return $m && '' !== $id ? array( self::event( $m[0], $id, $to, '', $m[1] ) ) : array();
	}

	/**
	 * Resend.
	 *
	 * @param array $body Body.
	 *
	 * @return array
	 */
	private static function parse_resend( array $body ) {
		$type = isset( $body['type'] ) ? str_replace( 'email.', '', (string) $body['type'] ) : '';
		$id   = isset( $body['data']['email_id'] ) ? $body['data']['email_id'] : '';
		$m    = self::map( $type );
		$to   = isset( $body['data']['to'] ) ? implode( ', ', (array) $body['data']['to'] ) : '';

		return $m && '' !== $id ? array( self::event( $m[0], $id, $to, isset( $body['data']['bounce']['message'] ) ? $body['data']['bounce']['message'] : '', $m[1] ) ) : array();
	}

	/**
	 * SparkPost (array of msys events).
	 *
	 * @param array $body Body.
	 *
	 * @return array
	 */
	private static function parse_sparkpost( array $body ) {
		$out = array();

		foreach ( $body as $item ) {
			$msys = isset( $item['msys'] ) ? (array) $item['msys'] : array();
			$data = $msys ? reset( $msys ) : array();
			$type = isset( $data['type'] ) ? $data['type'] : '';
			$m    = self::map( 'out_of_band' === $type ? 'bounce' : ( 'spam_complaint' === $type ? 'complaint' : $type ) );

			if ( $m && ! empty( $data['transmission_id'] ) ) {
				$permanent = 'bounced' === $m[0] && ( ! isset( $data['bounce_class'] ) || in_array( (int) $data['bounce_class'], array( 10, 25, 30, 90 ), true ) );
				$out[]     = self::event( $m[0], $data['transmission_id'], isset( $data['rcpt_to'] ) ? $data['rcpt_to'] : '', isset( $data['reason'] ) ? $data['reason'] : '', $permanent );
			}
		}

		return $out;
	}

	/**
	 * SMTP2GO.
	 *
	 * @param array            $body    Body.
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return array
	 */
	private static function parse_smtp2go( array $body, $request ) {
		if ( ! $body ) {
			$body = $request->get_body_params();
		}

		$m = isset( $body['event'] ) ? self::map( $body['event'] ) : null;
		$id = isset( $body['email_id'] ) ? $body['email_id'] : '';

		return $m && '' !== $id ? array( self::event( $m[0], $id, isset( $body['rcpt'] ) ? $body['rcpt'] : '', isset( $body['bounce'] ) ? $body['bounce'] : '', $m[1] ) ) : array();
	}

	/**
	 * Mailjet (array of events).
	 *
	 * @param array $body Body.
	 *
	 * @return array
	 */
	private static function parse_mailjet( array $body ) {
		$items = isset( $body['event'] ) ? array( $body ) : $body;
		$out   = array();

		foreach ( (array) $items as $item ) {
			$name = isset( $item['event'] ) ? $item['event'] : '';
			$m    = 'sent' === $name ? array( 'delivered', false ) : self::map( $name );
			if ( $m && ! empty( $item['MessageID'] ) ) {
				$permanent = $m[1] && ( ! isset( $item['hard_bounce'] ) || $item['hard_bounce'] );
				$out[]     = self::event( $m[0], (string) $item['MessageID'], isset( $item['email'] ) ? $item['email'] : '', isset( $item['error'] ) ? $item['error'] : '', $permanent );
			}
		}

		return $out;
	}

	/**
	 * MailerSend.
	 *
	 * @param array $body Body.
	 *
	 * @return array
	 */
	private static function parse_mailersend( array $body ) {
		$type = isset( $body['type'] ) ? str_replace( 'activity.', '', (string) $body['type'] ) : '';
		$m    = self::map( $type );
		$id   = isset( $body['data']['email']['message']['id'] ) ? $body['data']['email']['message']['id'] : '';
		$to   = isset( $body['data']['email']['recipient']['email'] ) ? $body['data']['email']['recipient']['email'] : '';

		return $m && '' !== $id ? array( self::event( $m[0], $id, $to, '', $m[1] ) ) : array();
	}

	/**
	 * Elastic Email (query-string notifications).
	 *
	 * @param array            $body    Body.
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return array
	 */
	private static function parse_elasticemail( array $body, $request ) {
		$id     = (string) $request->get_param( 'transaction' );
		$status = strtolower( (string) $request->get_param( 'status' ) );
		$map    = array(
			'sent'        => array( 'delivered', false ),
			'opened'      => array( 'opened', false ),
			'clicked'     => array( 'clicked', false ),
			'bounced'     => array( 'bounced', true ),
			'abusereport' => array( 'complained', false ),
			'error'       => array( 'bounced', true ),
		);

		return isset( $map[ $status ] ) && '' !== $id ? array( self::event( $map[ $status ][0], $id, (string) $request->get_param( 'to' ), (string) $request->get_param( 'category' ), $map[ $status ][1] ) ) : array();
	}

	/**
	 * ZeptoMail (best effort: request_id is reported in event data).
	 *
	 * @param array $body Body.
	 *
	 * @return array
	 */
	private static function parse_zeptomail( array $body ) {
		$out   = array();
		$names = isset( $body['event_name'] ) ? (array) $body['event_name'] : array();

		foreach ( isset( $body['event_message'] ) ? (array) $body['event_message'] : array() as $i => $item ) {
			$name = isset( $names[ $i ] ) ? $names[ $i ] : ( isset( $names[0] ) ? $names[0] : '' );
			$m    = self::map( $name );
			$id   = isset( $item['request_id'] ) ? $item['request_id'] : ( isset( $item['email_info']['request_id'] ) ? $item['email_info']['request_id'] : '' );

			if ( $m && '' !== $id ) {
				$out[] = self::event( $m[0], $id, '', '', $m[1] );
			}
		}

		return $out;
	}

	/**
	 * Amazon SNS envelope: confirm subscriptions, unwrap notifications.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param mixed            $body    Body.
	 *
	 * @return \WP_REST_Response|null Response for control messages, null for notifications.
	 */
	private static function sns( $request, &$body ) {
		$type = (string) $request->get_header( 'x-amz-sns-message-type' );

		if ( 'SubscriptionConfirmation' === $type && is_array( $body ) && ! empty( $body['SubscribeURL'] ) ) {
			$url  = (string) $body['SubscribeURL'];
			$host = (string) wp_parse_url( $url, PHP_URL_HOST );

			// Only ever call Amazon SNS itself (no SSRF through this endpoint).
			if ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && preg_match( '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', $host ) ) {
				$response = Http::request( 'GET', $url, array(), null, 10 );
				Log::event( 'webhook', 'Amazon SNS subscription ' . ( 200 === $response['status'] ? 'confirmed' : 'confirmation failed' ), 0, (string) $request['connection'] );
			}

			return new \WP_REST_Response( array( 'confirmed' => true ), 200 );
		}

		if ( 'Notification' === $type && is_array( $body ) && isset( $body['Message'] ) ) {
			$inner = json_decode( (string) $body['Message'], true );
			$body  = is_array( $inner ) ? $inner : array();
		}

		return null;
	}

	/**
	 * Amazon SES event (from SNS or event destination).
	 *
	 * @param mixed $body Body.
	 *
	 * @return array
	 */
	private static function parse_ses( $body ) {
		if ( ! is_array( $body ) ) {
			return array();
		}

		$type = isset( $body['eventType'] ) ? $body['eventType'] : ( isset( $body['notificationType'] ) ? $body['notificationType'] : '' );
		$id   = isset( $body['mail']['messageId'] ) ? $body['mail']['messageId'] : '';

		if ( 'Bounce' === $type ) {
			$permanent = isset( $body['bounce']['bounceType'] ) && 'Permanent' === $body['bounce']['bounceType'];
			$to        = isset( $body['bounce']['bouncedRecipients'][0]['emailAddress'] ) ? $body['bounce']['bouncedRecipients'][0]['emailAddress'] : '';
			$reason    = isset( $body['bounce']['bouncedRecipients'][0]['diagnosticCode'] ) ? $body['bounce']['bouncedRecipients'][0]['diagnosticCode'] : '';

			return array( self::event( $permanent ? 'bounced' : 'deferred', $id, $to, $reason, $permanent ) );
		}

		$m = self::map( 'Complaint' === $type ? 'complaint' : ( 'DeliveryDelay' === $type ? 'deferred' : $type ) );

		return $m && '' !== $id ? array( self::event( $m[0], $id, '', '', $m[1] ) ) : array();
	}
}
