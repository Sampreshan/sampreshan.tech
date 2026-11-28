<?php
/**
 * Instant alerts: email, Slack, Microsoft Teams, Discord, Telegram, Twilio SMS,
 * WhatsApp (Cloud API) and custom webhooks.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Alerts are collected during the request and sent on shutdown, so a failing
 * email never waits for alert delivery. Repeats of the same problem are
 * throttled; the next alert reports how many were held back.
 */
final class Alerts {

	const THROTTLE_OPTION = 'sbm_alert_throttle';

	/** @var array Pending alerts of this request. */
	private static $pending = array();

	/** @var bool */
	private static $hooked = false;

	/**
	 * Event types.
	 *
	 * @return array
	 */
	public static function events() {
		return array(
			'failure'  => __( 'An email could not be delivered (after all retries)', 'shivbodh-mail' ),
			'failover' => __( 'The primary connection failed and a backup delivered the email', 'shivbodh-mail' ),
			'retry'    => __( 'An email is waiting for a retry', 'shivbodh-mail' ),
			'breaker'  => __( 'A connection was paused after repeated failures', 'shivbodh-mail' ),
			'backlog'  => __( 'Emails have been waiting in the retry queue for over an hour', 'shivbodh-mail' ),
		);
	}

	/**
	 * Channels.
	 *
	 * @return array
	 */
	public static function channels() {
		return array(
			'email'    => __( 'Email', 'shivbodh-mail' ),
			'slack'    => 'Slack',
			'teams'    => 'Microsoft Teams',
			'discord'  => 'Discord',
			'telegram' => 'Telegram',
			'twilio'   => __( 'SMS (Twilio)', 'shivbodh-mail' ),
			'whatsapp' => __( 'WhatsApp (Cloud API)', 'shivbodh-mail' ),
			'webhook'  => __( 'Custom webhook', 'shivbodh-mail' ),
		);
	}

	/**
	 * Queue an alert for this request.
	 *
	 * @param string     $event      Event type.
	 * @param Connection $connection Connection involved.
	 * @param Result     $result     Result.
	 * @param int        $log_id     Log id.
	 * @param Message    $message    Message.
	 * @param array      $failed     Failed attempts.
	 */
	public static function queue_alert( $event, Connection $connection, Result $result, $log_id, Message $message, array $failed = array() ) {
		if ( ! Settings::get( 'alerts.enabled', false ) || ! Settings::get( 'alerts.events.' . $event, false ) ) {
			return;
		}

		$key = $event . '|' . $connection->id . '|' . $result->class . '|' . substr( md5( $result->code . $result->http_status ), 0, 8 );

		self::$pending[ $key ] = array(
			'event'      => $event,
			'connection' => $connection->name(),
			'connection_id' => $connection->id,
			'error'      => $failed ? Engine::failure_text( $failed ) : $result->summary(),
			'log_id'     => (int) $log_id,
			'subject'    => $message->subject,
			'to'         => implode( ', ', array_slice( $message->recipients(), 0, 3 ) ),
			'key'        => $key,
		);

		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 99 );
		}
	}

	/**
	 * Send pending alerts (shutdown).
	 */
	public static function flush() {
		$pending       = self::$pending;
		self::$pending = array();

		foreach ( $pending as $alert ) {
			$held = self::throttle( $alert['key'] );

			if ( false === $held ) {
				continue;
			}

			$alert['held'] = $held;
			self::deliver( $alert );
		}
	}

	/**
	 * Throttle repeats of the same alert key.
	 *
	 * @param string $key Key.
	 *
	 * @return int|false Number of held-back repeats to report, or false to hold this one.
	 */
	private static function throttle( $key ) {
		$minutes = max( 0, (int) Settings::get( 'alerts.throttle', 30 ) );
		$state   = get_option( self::THROTTLE_OPTION, array() );
		$state   = is_array( $state ) ? $state : array();
		$now     = time();

		// Forget old keys.
		foreach ( $state as $k => $entry ) {
			if ( $now - (int) $entry['at'] > DAY_IN_SECONDS ) {
				unset( $state[ $k ] );
			}
		}

		if ( $minutes > 0 && isset( $state[ $key ] ) && $now - (int) $state[ $key ]['at'] < $minutes * MINUTE_IN_SECONDS ) {
			$state[ $key ]['held'] = (int) $state[ $key ]['held'] + 1;
			update_option( self::THROTTLE_OPTION, $state, false );

			return false;
		}

		$held          = isset( $state[ $key ] ) ? (int) $state[ $key ]['held'] : 0;
		$state[ $key ] = array(
			'at'   => $now,
			'held' => 0,
		);
		update_option( self::THROTTLE_OPTION, $state, false );

		return $held;
	}

	/**
	 * Plain text of an alert.
	 *
	 * @param array $alert Alert.
	 *
	 * @return array title, lines
	 */
	public static function compose( array $alert ) {
		$site   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$titles = array(
			'failure'  => __( 'Email delivery failed', 'shivbodh-mail' ),
			'failover' => __( 'Backup connection used', 'shivbodh-mail' ),
			'retry'    => __( 'Email waiting for retry', 'shivbodh-mail' ),
			'breaker'  => __( 'Connection paused', 'shivbodh-mail' ),
			'backlog'  => __( 'Emails waiting in the retry queue', 'shivbodh-mail' ),
			'test'     => __( 'Test alert', 'shivbodh-mail' ),
		);

		$title = ( isset( $titles[ $alert['event'] ] ) ? $titles[ $alert['event'] ] : $alert['event'] ) . ' — ' . $site;
		$lines = array();

		if ( ! empty( $alert['connection'] ) ) {
			$lines[] = __( 'Connection:', 'shivbodh-mail' ) . ' ' . $alert['connection'];
		}
		if ( ! empty( $alert['subject'] ) ) {
			$lines[] = __( 'Email:', 'shivbodh-mail' ) . ' ' . $alert['subject'];
		}
		if ( ! empty( $alert['to'] ) ) {
			$lines[] = __( 'To:', 'shivbodh-mail' ) . ' ' . $alert['to'];
		}
		if ( ! empty( $alert['error'] ) ) {
			$lines[] = __( 'Details:', 'shivbodh-mail' ) . ' ' . $alert['error'];
		}
		if ( ! empty( $alert['held'] ) ) {
			/* translators: %d: count */
			$lines[] = sprintf( __( '(%d similar alerts were held back since the last one.)', 'shivbodh-mail' ), (int) $alert['held'] );
		}
		if ( ! empty( $alert['log_id'] ) ) {
			$lines[] = __( 'Log:', 'shivbodh-mail' ) . ' ' . admin_url( 'admin.php?page=shivbodh-mail-log&view=' . (int) $alert['log_id'] );
		}

		$lines[] = __( 'Site:', 'shivbodh-mail' ) . ' ' . home_url( '/' );

		return array( $title, $lines );
	}

	/**
	 * Send one alert through every enabled channel.
	 *
	 * @param array $alert Alert.
	 *
	 * @return array channel => true|error string
	 */
	public static function deliver( array $alert ) {
		list( $title, $lines ) = self::compose( $alert );

		$text    = $title . "\n" . implode( "\n", $lines );
		$results = array();

		foreach ( array_keys( self::channels() ) as $channel ) {
			if ( ! Settings::get( 'alerts.channels.' . $channel . '.enabled', false ) ) {
				continue;
			}

			try {
				$results[ $channel ] = self::send_channel( $channel, $title, $lines, $text, $alert );
			} catch ( \Throwable $e ) {
				$results[ $channel ] = $e->getMessage();
			}

			if ( true !== $results[ $channel ] ) {
				Log::event( 'alert', $channel . ': ' . $results[ $channel ], isset( $alert['log_id'] ) ? (int) $alert['log_id'] : 0 );
			}
		}

		return $results;
	}

	/**
	 * Route to a channel sender.
	 *
	 * @param string $channel Channel.
	 * @param string $title   Title.
	 * @param array  $lines   Lines.
	 * @param string $text    Text.
	 * @param array  $alert   Alert.
	 *
	 * @return true|string
	 */
	private static function send_channel( $channel, $title, array $lines, $text, array $alert ) {
		switch ( $channel ) {
			case 'email':
				return self::send_email( $title, $lines, $text, $alert );
			case 'slack':
				return self::send_slack( $title, $lines, $text );
			case 'teams':
				return self::send_teams( $title, $lines );
			case 'discord':
				return self::send_discord( $title, $lines );
			case 'telegram':
				return self::send_telegram( $title, $lines, $text );
			case 'twilio':
				return self::send_twilio( $title, $lines, $text );
			case 'whatsapp':
				return self::send_whatsapp( $title, $lines, $text );
			case 'webhook':
				return self::send_webhook( $title, $lines, $text, $alert );
		}

		return 'unknown channel';
	}

	/**
	 * Check a webhook response.
	 *
	 * @param array $response Response.
	 *
	 * @return true|string
	 */
	private static function http_ok( array $response ) {
		if ( $response['status'] >= 200 && $response['status'] < 300 ) {
			return true;
		}

		return 0 === $response['status'] ? $response['error'] : 'HTTP ' . $response['status'] . ' ' . substr( wp_strip_all_tags( $response['body'] ), 0, 200 );
	}

	/**
	 * Email alert, sent through every connection except the failing one.
	 *
	 * @param string $title Title.
	 * @param array  $lines Lines.
	 * @param string $text  Text.
	 * @param array  $alert Alert.
	 *
	 * @return true|string
	 */
	private static function send_email( $title, $lines, $text, $alert ) {
		$to = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) Settings::get( 'alerts.channels.email.to', '' ) ) ) ) );

		if ( ! $to ) {
			$to = array( get_option( 'admin_email' ) );
		}

		$message          = new Message();
		$message->to      = array_map(
			static function ( $email ) {
				return array( $email, '' );
			},
			$to
		);
		$message->subject = $title;
		$message->html    = Templates::alert_email( $title, $lines );
		$message->text    = $text;
		$message->content_type = 'text/html';

		$from = sanitize_email( (string) Settings::get( 'from_email', '' ) );
		$message->from_email = '' !== $from ? $from : Engine::wp_default_from();
		$message->from_name  = (string) Settings::get( 'from_name', get_bloginfo( 'name' ) );

		$failing = isset( $alert['connection_id'] ) ? (string) $alert['connection_id'] : '';
		$sent    = false;
		$errors  = array();

		foreach ( Connections::default_chain() as $connection ) {
			if ( $connection->id === $failing && count( Connections::default_chain() ) > 1 ) {
				continue;
			}

			$ok = Engine::instance()->send_message(
				$message,
				array(
					'is_alert'   => true,
					'connection' => $connection->virtual ? '' : $connection->id,
					'source'     => 'shivbodh-mail',
					'tag'        => 'shivbodh-mail:alert',
				)
			);

			if ( $ok ) {
				$sent = true;
				break;
			}

			$errors[] = $connection->name();
		}

		/* translators: %s: connection names */
		return $sent ? true : sprintf( __( 'alert email failed through: %s', 'shivbodh-mail' ), implode( ', ', $errors ) );
	}

	/**
	 * Slack incoming webhook.
	 *
	 * @param string $title Title.
	 * @param array  $lines Lines.
	 * @param string $text  Text.
	 *
	 * @return true|string
	 */
	private static function send_slack( $title, $lines, $text ) {
		$url = (string) Settings::get( 'alerts.channels.slack.url', '' );

		if ( ! self::is_https( $url ) ) {
			return 'missing or invalid webhook URL';
		}

		return self::http_ok( Http::post_json( $url, array( 'text' => '*' . $title . "*\n" . implode( "\n", $lines ) ), array(), 8 ) );
	}

	/**
	 * Microsoft Teams (Workflows / incoming webhook) with an Adaptive Card.
	 *
	 * @param string $title Title.
	 * @param array  $lines Lines.
	 *
	 * @return true|string
	 */
	private static function send_teams( $title, $lines ) {
		$url = (string) Settings::get( 'alerts.channels.teams.url', '' );

		if ( ! self::is_https( $url ) ) {
			return 'missing or invalid webhook URL';
		}

		$body = array(
			array(
				'type'   => 'TextBlock',
				'text'   => $title,
				'weight' => 'Bolder',
				'size'   => 'Medium',
				'wrap'   => true,
			),
		);
		foreach ( $lines as $line ) {
			$body[] = array(
				'type' => 'TextBlock',
				'text' => $line,
				'wrap' => true,
			);
		}

		$payload = array(
			'type'        => 'message',
			'attachments' => array(
				array(
					'contentType' => 'application/vnd.microsoft.card.adaptive',
					'content'     => array(
						'$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
						'type'    => 'AdaptiveCard',
						'version' => '1.4',
						'body'    => $body,
					),
				),
			),
		);

		return self::http_ok( Http::post_json( $url, $payload, array(), 8 ) );
	}

	/**
	 * Discord webhook.
	 *
	 * @param string $title Title.
	 * @param array  $lines Lines.
	 *
	 * @return true|string
	 */
	private static function send_discord( $title, $lines ) {
		$url = (string) Settings::get( 'alerts.channels.discord.url', '' );

		if ( ! self::is_https( $url ) ) {
			return 'missing or invalid webhook URL';
		}

		$content = '**' . $title . "**\n" . implode( "\n", $lines );

		return self::http_ok( Http::post_json( $url, array( 'content' => substr( $content, 0, 1990 ) ), array(), 8 ) );
	}

	/**
	 * Telegram bot message.
	 *
	 * @param string $title Title.
	 * @param array  $lines Lines.
	 * @param string $text  Text.
	 *
	 * @return true|string
	 */
	private static function send_telegram( $title, $lines, $text ) {
		$token = (string) Settings::get( 'alerts.channels.telegram.token', '' );
		$chat  = (string) Settings::get( 'alerts.channels.telegram.chat_id', '' );

		if ( ! preg_match( '/^\d+:[A-Za-z0-9_-]+$/', $token ) || '' === $chat ) {
			return 'bot token or chat id missing';
		}

		$response = Http::post_json(
			'https://api.telegram.org/bot' . $token . '/sendMessage',
			array(
				'chat_id'                  => $chat,
				'text'                     => substr( $text, 0, 4000 ),
				'disable_web_page_preview' => true,
			),
			array(),
			8
		);

		return self::http_ok( $response );
	}

	/**
	 * Twilio SMS.
	 *
	 * @param string $title Title.
	 * @param array  $lines Lines.
	 * @param string $text  Text.
	 *
	 * @return true|string
	 */
	private static function send_twilio( $title, $lines, $text ) {
		$sid   = (string) Settings::get( 'alerts.channels.twilio.sid', '' );
		$token = (string) Settings::get( 'alerts.channels.twilio.token', '' );
		$from  = (string) Settings::get( 'alerts.channels.twilio.from', '' );
		$to    = (string) Settings::get( 'alerts.channels.twilio.to', '' );

		if ( '' === $sid || '' === $token || '' === $from || '' === $to ) {
			return 'Twilio settings incomplete';
		}

		$body = $title . ': ' . ( isset( $lines[0] ) ? $lines[0] : '' );

		$response = Http::request(
			'POST',
			'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode( $sid ) . '/Messages.json',
			array( 'Authorization' => 'Basic ' . base64_encode( $sid . ':' . $token ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			array(
				'From' => $from,
				'To'   => $to,
				'Body' => substr( $body, 0, 320 ),
			),
			8
		);

		return self::http_ok( $response );
	}

	/**
	 * WhatsApp Cloud API (Meta). Uses an approved template with one body parameter,
	 * or a plain text message when no template is set (works inside the 24-hour window).
	 *
	 * @param string $title Title.
	 * @param array  $lines Lines.
	 * @param string $text  Text.
	 *
	 * @return true|string
	 */
	private static function send_whatsapp( $title, $lines, $text ) {
		$token    = (string) Settings::get( 'alerts.channels.whatsapp.token', '' );
		$phone_id = (string) Settings::get( 'alerts.channels.whatsapp.phone_id', '' );
		$to       = preg_replace( '/[^0-9]/', '', (string) Settings::get( 'alerts.channels.whatsapp.to', '' ) );
		$template = (string) Settings::get( 'alerts.channels.whatsapp.template', '' );
		$language = (string) Settings::get( 'alerts.channels.whatsapp.language', 'en' );

		if ( '' === $token || '' === $phone_id || '' === $to ) {
			return 'WhatsApp settings incomplete';
		}

		$summary = $title . ' | ' . implode( ' | ', array_slice( $lines, 0, 3 ) );

		if ( '' !== $template ) {
			$payload = array(
				'messaging_product' => 'whatsapp',
				'to'                => $to,
				'type'              => 'template',
				'template'          => array(
					'name'       => $template,
					'language'   => array( 'code' => '' !== $language ? $language : 'en' ),
					'components' => array(
						array(
							'type'       => 'body',
							'parameters' => array(
								array(
									'type' => 'text',
									'text' => substr( $summary, 0, 1000 ),
								),
							),
						),
					),
				),
			);
		} else {
			$payload = array(
				'messaging_product' => 'whatsapp',
				'to'                => $to,
				'type'              => 'text',
				'text'              => array(
					'preview_url' => false,
					'body'        => substr( $text, 0, 4000 ),
				),
			);
		}

		$response = Http::post_json( 'https://graph.facebook.com/v21.0/' . rawurlencode( $phone_id ) . '/messages', $payload, array( 'Authorization' => 'Bearer ' . $token ), 8 );

		return self::http_ok( $response );
	}

	/**
	 * Custom webhook (JSON, HMAC-SHA256 signature in X-SBM-Signature).
	 *
	 * @param string $title Title.
	 * @param array  $lines Lines.
	 * @param string $text  Text.
	 * @param array  $alert Alert.
	 *
	 * @return true|string
	 */
	private static function send_webhook( $title, $lines, $text, $alert ) {
		$url = (string) Settings::get( 'alerts.channels.webhook.url', '' );

		if ( ! self::is_https( $url, true ) ) {
			return 'missing or invalid webhook URL';
		}

		$payload = array(
			'event'      => $alert['event'],
			'title'      => $title,
			'site'       => home_url( '/' ),
			'time'       => gmdate( 'c' ),
			'connection' => isset( $alert['connection'] ) ? $alert['connection'] : '',
			'subject'    => isset( $alert['subject'] ) ? $alert['subject'] : '',
			'to'         => isset( $alert['to'] ) ? $alert['to'] : '',
			'error'      => isset( $alert['error'] ) ? $alert['error'] : '',
			'log_id'     => isset( $alert['log_id'] ) ? (int) $alert['log_id'] : 0,
			'held'       => isset( $alert['held'] ) ? (int) $alert['held'] : 0,
		);

		$body    = wp_json_encode( $payload );
		$secret  = (string) Settings::get( 'alerts.channels.webhook.secret', '' );
		$headers = array( 'Content-Type' => 'application/json' );

		if ( '' !== $secret ) {
			$headers['X-SBM-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		}

		return self::http_ok( Http::request( 'POST', $url, $headers, $body, 8 ) );
	}

	/**
	 * Validate a webhook URL.
	 *
	 * @param string $url        URL.
	 * @param bool   $allow_http Allow plain http (custom webhooks on a LAN).
	 *
	 * @return bool
	 */
	private static function is_https( $url, $allow_http = false ) {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );

		return '' !== $url && ( 'https' === $scheme || ( $allow_http && 'http' === $scheme ) ) && false !== wp_http_validate_url( $url );
	}

	/**
	 * Daily check for a stuck retry queue.
	 */
	public static function check_backlog() {
		if ( ! Settings::get( 'alerts.enabled', false ) || ! Settings::get( 'alerts.events.backlog', false ) ) {
			return;
		}

		$status = Queue::status();

		if ( $status['count'] > 0 && $status['oldest'] && strtotime( $status['oldest'] . ' UTC' ) < time() - HOUR_IN_SECONDS ) {
			$alert = array(
				'event'  => 'backlog',
				/* translators: %d: count */
				'error'  => sprintf( __( '%d emails are waiting for a retry.', 'shivbodh-mail' ), $status['count'] ),
				'log_id' => 0,
				'key'    => 'backlog',
			);

			$held = self::throttle( 'backlog' );
			if ( false !== $held ) {
				$alert['held'] = $held;
				self::deliver( $alert );
			}
		}
	}

	/**
	 * Send a test alert through all enabled channels.
	 *
	 * @return array channel => true|error
	 */
	public static function test() {
		return self::deliver(
			array(
				'event'   => 'test',
				'error'   => __( 'This is a test alert from ShivBodh Mail. Alerts are working.', 'shivbodh-mail' ),
				'log_id'  => 0,
				'key'     => 'test',
				'subject' => '',
			)
		);
	}
}
