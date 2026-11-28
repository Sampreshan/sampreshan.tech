<?php
/**
 * Delivery engine: routing, failover, limits, retry queue, logging and alerts.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use ShivBodh\Mail\Catcher\Factory;
use ShivBodh\Mail\Mailers\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * One email goes through:
 * prepare -> snapshot -> log row -> (async queue) -> routing chain -> attempts with
 * failover -> success | partial | retry later | final failure.
 */
final class Engine {

	/** @var Engine|null */
	private static $instance = null;

	/**
	 * Context of the current wp_mail() call.
	 *
	 * @var array|null
	 */
	private $context = null;

	/**
	 * Attempts of the last dispatch: list of [Connection, Result].
	 *
	 * @var array
	 */
	private $last = array();

	/**
	 * Log id of the last dispatch.
	 *
	 * @var int
	 */
	private $last_log_id = 0;

	/**
	 * Singleton.
	 *
	 * @return Engine
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Default context.
	 *
	 * @return array
	 */
	public static function default_context() {
		return array(
			'source'        => 'unknown',
			'tag'           => '',
			'file'          => '',
			'sensitive'     => false,
			'log_id'        => 0,
			'round'         => 0,
			'from_queue'    => false,
			'is_test'       => false,
			'is_alert'      => false,
			'connection'    => '',
			'no_queue'      => false,
			'parent_id'     => 0,
			'original_from' => '',
			'original_name' => '',
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * WordPress hooks
	 * ------------------------------------------------------------------
	 */

	/**
	 * "wp_mail" filter: runs at the start of every wp_mail() call.
	 *
	 * @param array $atts wp_mail() arguments.
	 *
	 * @return array Unchanged.
	 */
	public static function on_wp_mail( $atts ) {
		if ( ! Settings::is_on() ) {
			return $atts;
		}

		$installed = Factory::install();

		if ( true !== $installed ) {
			Conflicts::remember_runtime( $installed );
			self::instance()->context = null;

			return $atts;
		}

		$info = Initiator::detect( is_array( $atts ) ? $atts : array() );

		self::instance()->context = array_merge( self::default_context(), $info );

		return $atts;
	}

	/**
	 * "pre_wp_mail" filter (last): when another plugin short-circuits wp_mail()
	 * (debounce, opt-out lists...), forget the context so it never leaks into the
	 * next email. The value is passed through unchanged.
	 *
	 * @param null|bool $return Short-circuit value.
	 *
	 * @return null|bool
	 */
	public static function on_pre_wp_mail( $return ) {
		if ( null !== $return ) {
			self::instance()->context = null;
		}

		return $return;
	}

	/**
	 * "wp_mail_from" filter.
	 *
	 * @param string $email From address WordPress or a plugin chose.
	 *
	 * @return string
	 */
	public static function filter_from_email( $email ) {
		if ( ! Settings::is_on() ) {
			return $email;
		}

		$engine = self::instance();
		if ( is_array( $engine->context ) ) {
			$engine->context['original_from'] = (string) $email;
		}

		$configured = sanitize_email( (string) Settings::get( 'from_email', '' ) );

		if ( '' === $configured ) {
			return $email;
		}

		if ( Settings::get( 'force_from_email' ) || '' === (string) $email || self::wp_default_from() === strtolower( (string) $email ) ) {
			return $configured;
		}

		return $email;
	}

	/**
	 * "wp_mail_from_name" filter.
	 *
	 * @param string $name From name.
	 *
	 * @return string
	 */
	public static function filter_from_name( $name ) {
		if ( ! Settings::is_on() ) {
			return $name;
		}

		$configured = (string) Settings::get( 'from_name', '' );

		$engine = self::instance();
		if ( is_array( $engine->context ) ) {
			$engine->context['original_name'] = (string) $name;
		}

		if ( '' !== $configured && ( Settings::get( 'force_from_name' ) || '' === (string) $name || 'WordPress' === $name ) ) {
			return $configured;
		}

		return $name;
	}

	/**
	 * The From address WordPress uses when nobody sets one.
	 *
	 * @return string
	 */
	public static function wp_default_from() {
		$site = wp_parse_url( network_home_url(), PHP_URL_HOST );

		if ( is_string( $site ) && 0 === strpos( $site, 'www.' ) ) {
			$site = substr( $site, 4 );
		}

		return strtolower( 'wordpress@' . (string) $site );
	}

	/*
	 * ------------------------------------------------------------------
	 * Sending
	 * ------------------------------------------------------------------
	 */

	/**
	 * Called by the catcher's send().
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $pm PHPMailer (catcher).
	 *
	 * @throws PHPMailerException On final failure when the object uses exceptions.
	 *
	 * @return bool
	 */
	public function dispatch( $pm ) {
		if ( is_array( $pm->sbm_context ) ) {
			$ctx = array_merge( self::default_context(), $pm->sbm_context );
		} elseif ( is_array( $this->context ) ) {
			$ctx = $this->context;
		} else {
			$ctx = array_merge( self::default_context(), Initiator::detect() );
		}

		$this->context   = null;
		$pm->sbm_context = null;
		$this->last      = array();

		try {
			$outcome = $this->deliver( $pm, $ctx );
		} catch ( \Throwable $e ) {
			// Never let our own bug break the site: report it as a failed send.
			Log::event( 'error', 'Internal error: ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
			$outcome = array( false, $e->getMessage() );
		}

		$exceptions = $pm->sbm_uses_exceptions();
		$pm->sbm_reset();

		if ( true === $outcome[0] ) {
			return true;
		}

		$pm->sbm_set_error( $outcome[1] );

		if ( $exceptions ) {
			throw new PHPMailerException( $outcome[1] );
		}

		return false;
	}

	/**
	 * Deliver one email.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $pm  PHPMailer.
	 * @param array                          $ctx Context.
	 *
	 * @return array [bool success, string error]
	 */
	private function deliver( $pm, array $ctx ) {
		$this->prepare( $pm, $ctx );

		$message = Message::from_phpmailer( $pm );

		if ( ! $message->recipients() ) {
			return array( false, __( 'You must provide at least one recipient email address.', 'shivbodh-mail' ) );
		}

		if ( Settings::get( 'block_all' ) && ! $ctx['is_test'] ) {
			$this->last_log_id = Log::insert( $message, $ctx, Log::STATUS_BLOCKED );

			/**
			 * Fires when an email was blocked by the "block all emails" setting.
			 *
			 * @param Message $message Message.
			 * @param array   $ctx     Context.
			 */
			do_action( 'sbm_email_blocked', $message, $ctx );

			return array( true, '' );
		}

		$log_id = (int) $ctx['log_id'];
		if ( ! $log_id ) {
			$log_id = Log::insert( $message, $ctx );
		}
		$this->last_log_id = $log_id;

		// Optimized sending: hand the email to the background queue.
		if ( $log_id && ! $ctx['from_queue'] && $this->should_defer( $ctx ) ) {
			$stored = $this->persist( $log_id, $message );

			if ( true === $stored ) {
				Queue::defer( $log_id );

				return array( true, '' );
			}
		}

		$outgoing = clone $message;

		if ( $log_id && Tracking::enabled_for( $ctx, $message ) ) {
			$outgoing->html = Tracking::inject( $log_id, $message->html );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$pm->Body = $outgoing->html;
		}

		$route = Router::chain( $message, $ctx );
		$chain = $this->order_by_fit( $route['chain'], $outgoing );

		/**
		 * Filter the delivery chain for one email.
		 *
		 * @param Connection[] $chain   Connections in order.
		 * @param Message      $message Message.
		 * @param array        $ctx     Context.
		 */
		$chain = (array) apply_filters( 'sbm_delivery_chain', $chain, $message, $ctx );

		$round   = (int) $ctx['round'] + 1;
		$failed  = array();
		$waits   = array();
		$cooling = array();
		$tried   = 0;

		foreach ( $chain as $connection ) {
			if ( ! $connection instanceof Connection ) {
				continue;
			}

			if ( ! $ctx['is_test'] ) {
				$cool = Limits::cooling( $connection );
				if ( $cool > 0 ) {
					/* translators: %d: seconds */
					$skip = Result::skip( sprintf( __( 'paused for %d s after repeated failures', 'shivbodh-mail' ), $cool ) );
					Log::attempt( $log_id, $connection, $skip );
					$this->last[] = array( $connection, $skip );
					$cooling[]    = $connection;
					continue;
				}

				$over = Limits::over_limit( $connection );
				if ( $over ) {
					/* translators: 1: limit, 2: window */
					$skip = Result::skip( sprintf( __( 'sending limit %1$d per %2$s reached', 'shivbodh-mail' ), $over[1], $over[0] ) );
					Log::attempt( $log_id, $connection, $skip );
					$this->last[] = array( $connection, $skip );
					$waits[]      = $over[2];
					continue;
				}
			}

			$result = $this->attempt( $pm, $message, $outgoing, $connection, $log_id, $ctx );
			++$tried;

			if ( $result->ok ) {
				$this->succeeded( $log_id, $message, $ctx, $connection, $result, $round, $failed );

				return array( true, '' );
			}

			if ( $result->partial ) {
				$this->partial( $log_id, $message, $ctx, $connection, $result, $round );

				return array( true, '' );
			}

			$failed[] = array( $connection, $result );

			if ( ! $result->allows_failover() ) {
				break;
			}
		}

		// Everything was paused by the breaker: probe the first paused connection anyway.
		if ( 0 === $tried && $cooling && ! $waits ) {
			$connection = $cooling[0];
			$result     = $this->attempt( $pm, $message, $outgoing, $connection, $log_id, $ctx );

			if ( $result->ok ) {
				$this->succeeded( $log_id, $message, $ctx, $connection, $result, $round, $failed );

				return array( true, '' );
			}

			if ( $result->partial ) {
				$this->partial( $log_id, $message, $ctx, $connection, $result, $round );

				return array( true, '' );
			}

			$failed[] = array( $connection, $result );
		}

		return $this->failed( $log_id, $message, $ctx, $failed, $waits, $round );
	}

	/**
	 * One attempt through one connection.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $pm         PHPMailer.
	 * @param Message                        $original   Original message.
	 * @param Message                        $outgoing   Message to send (tracking applied).
	 * @param Connection                     $connection Connection.
	 * @param int                            $log_id     Log id.
	 * @param array                          $ctx        Context.
	 *
	 * @return Result
	 */
	private function attempt( $pm, Message $original, Message $outgoing, Connection $connection, $log_id, array $ctx ) {
		$mailer = Registry::make( $connection );

		if ( ! $mailer ) {
			/* translators: %s: mailer id */
			$result = Result::fail( Result::CONFIG, sprintf( __( 'Unknown mailer "%s".', 'shivbodh-mail' ), $connection->mailer ) );
		} else {
			$message = $this->identity( $pm, $original, $outgoing, $connection );
			$start   = microtime( true );

			try {
				$result = $mailer->send( $pm, $message );
			} catch ( \Throwable $e ) {
				$result = Result::fail( Result::TRANSIENT, $e->getMessage(), 'exception' );
			}

			$result->duration_ms = (int) round( ( microtime( true ) - $start ) * 1000 );
		}

		Log::attempt( $log_id, $connection, $result, ! $result->ok || $ctx['is_test'] || Settings::get( 'debug' ) );
		$this->last[] = array( $connection, $result );

		if ( ! $ctx['is_test'] && Limits::record( $connection, $result ) ) {
			Alerts::queue_alert( 'breaker', $connection, $result, $log_id, $original );
		}

		/**
		 * Fires after every delivery attempt.
		 *
		 * @param Result     $result     Result.
		 * @param Connection $connection Connection.
		 * @param Message    $message    Message.
		 * @param int        $log_id     Log id.
		 */
		do_action( 'sbm_attempt', $result, $connection, $original, $log_id );

		return $result;
	}

	/**
	 * Restore identity fields and apply per-connection From settings.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $pm         PHPMailer.
	 * @param Message                        $original   Original.
	 * @param Message                        $outgoing   Outgoing.
	 * @param Connection                     $connection Connection.
	 *
	 * @return Message Message for this attempt.
	 */
	private function identity( $pm, Message $original, Message $outgoing, Connection $connection ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$message = clone $outgoing;

		$pm->From     = $original->from_email;
		$pm->FromName = $original->from_name;
		$pm->clearReplyTos();
		foreach ( $original->reply_to as $address ) {
			$pm->addReplyTo( $address[0], $address[1] );
		}

		$from = sanitize_email( $connection->from_email );

		if ( '' !== $from && ( $connection->force_from || strtolower( $original->from_email ) === self::wp_default_from() ) ) {
			if ( strtolower( $from ) !== strtolower( $original->from_email ) && ! $original->reply_to && Settings::get( 'reply_to_original_from', true ) ) {
				$pm->addReplyTo( $original->from_email, $original->from_name );
			}

			$pm->From = $from;
			if ( '' !== $connection->from_name ) {
				$pm->FromName = $connection->from_name;
			}
		}

		$pm->Sender = Settings::get( 'return_path', true ) ? $pm->From : $original->sender;

		$message->from_email = $pm->From;
		$message->from_name  = $pm->FromName;
		$message->sender     = $pm->Sender;
		$message->reply_to   = array();
		foreach ( $pm->getReplyToAddresses() as $address ) {
			$message->reply_to[] = array( (string) $address[0], (string) $address[1] );
		}
		// phpcs:enable

		return $message;
	}

	/**
	 * Normalise the PHPMailer object before the snapshot.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $pm  PHPMailer.
	 * @param array                          $ctx Context.
	 */
	private function prepare( $pm, array $ctx ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( '' === (string) $pm->MessageID || ! preg_match( '/^<[^<>@\s]+@[^<>@\s]+>$/', (string) $pm->MessageID ) ) {
			$domain = '';
			if ( Settings::get( 'message_id_domain', true ) ) {
				$at     = strrpos( (string) $pm->From, '@' );
				$domain = false !== $at ? strtolower( substr( (string) $pm->From, $at + 1 ) ) : '';
			}
			if ( '' === $domain || ! preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain ) ) {
				$domain = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			}

			$pm->MessageID = sprintf( '<%s.%s@%s>', bin2hex( random_bytes( 8 ) ), base_convert( (string) time(), 10, 36 ), $domain );
		}

		// No "X-Mailer: PHPMailer ..." fingerprint.
		$pm->XMailer = ' ';

		// Add the text/plain alternative that spam filters expect next to HTML.
		$is_html = 'text/plain' !== strtolower( (string) $pm->ContentType ) && false === stripos( (string) $pm->ContentType, 'multipart' );
		if ( $is_html && Settings::get( 'auto_text', true ) && '' === trim( (string) $pm->AltBody ) && '' !== trim( (string) $pm->Body ) ) {
			$pm->AltBody = Text::from_html( $pm->Body );
		}

		// Keep the visitor's address when a forced From replaced it (contact forms).
		$original = isset( $ctx['original_from'] ) ? sanitize_email( $ctx['original_from'] ) : '';
		if ( '' !== $original && strtolower( $original ) !== strtolower( (string) $pm->From ) && strtolower( $original ) !== self::wp_default_from() && ! $pm->getReplyToAddresses() && Settings::get( 'reply_to_original_from', true ) ) {
			$name = isset( $ctx['original_name'] ) ? trim( (string) $ctx['original_name'] ) : '';
			if ( 'WordPress' === $name || $name === (string) $pm->FromName ) {
				$name = '';
			}
			$pm->addReplyTo( $original, $name );
		}
		// phpcs:enable
	}

	/**
	 * Move connections that cannot carry this message faithfully to the end.
	 *
	 * @param Connection[] $chain   Chain.
	 * @param Message      $message Message.
	 *
	 * @return Connection[]
	 */
	private function order_by_fit( array $chain, Message $message ) {
		$fit  = array();
		$rest = array();
		$size = strlen( $message->html ) + strlen( $message->text ) + $message->attachments_size();

		foreach ( $chain as $connection ) {
			$class = Registry::get( $connection->mailer );

			if ( ! $class ) {
				$rest[] = $connection;
				continue;
			}

			$ok = true;

			if ( $message->has_inline() && ! $class::can( 'inline' ) ) {
				$ok = false;
			}
			if ( ( $message->raw_multipart || '' !== $message->ical ) && ! $class::can( 'raw' ) ) {
				$ok = false;
			}
			if ( $message->reply_to && ! $class::can( 'reply_to' ) ) {
				$ok = false;
			}
			if ( null !== $message->header( 'List-Unsubscribe' ) && ! $class::can( 'headers' ) ) {
				$ok = false;
			}
			$max = (int) $class::can( 'max_bytes' );
			if ( $max > 0 && $size > $max ) {
				$ok = false;
			}

			if ( $ok ) {
				$fit[] = $connection;
			} else {
				$rest[] = $connection;
			}
		}

		return array_merge( $fit, $rest );
	}

	/**
	 * Send in the background instead of now?
	 *
	 * @param array $ctx Context.
	 *
	 * @return bool
	 */
	private function should_defer( array $ctx ) {
		if ( ! Settings::get( 'queue.async', false ) || $ctx['is_test'] || $ctx['is_alert'] || $ctx['sensitive'] || $ctx['no_queue'] ) {
			return false;
		}

		/**
		 * Filter whether an email is sent in the background.
		 *
		 * @param bool  $defer Defer.
		 * @param array $ctx   Context.
		 */
		return (bool) apply_filters( 'sbm_defer_email', true, $ctx );
	}

	/**
	 * Store the message (attachments, optionally the full snapshot) for a later attempt
	 * or a resend.
	 *
	 * @param int     $log_id        Log id.
	 * @param Message $message       Message.
	 * @param bool    $with_snapshot Also save the full snapshot (needed by the retry queue).
	 *
	 * @return true|string
	 */
	private function persist( $log_id, Message $message, $with_snapshot = true ) {
		$copy   = clone $message;
		$stored = Storage::persist( $log_id, $copy );

		if ( true !== $stored ) {
			return $stored;
		}

		$fields = array( 'attachments' => wp_json_encode( Log::attachment_meta( $copy ) ) );
		if ( $with_snapshot ) {
			$fields['snapshot'] = wp_json_encode( $copy->to_array() );
		}

		Log::update( $log_id, $fields );

		return true;
	}

	/**
	 * Keep attachment copies after sending (for resend from the log)?
	 *
	 * @param array $ctx Context.
	 *
	 * @return bool
	 */
	private static function keeps_attachments( array $ctx ) {
		return Log::should_store_content( $ctx ) && Settings::get( 'log.save_attachments', false ) && Settings::get( 'log.enabled', true );
	}

	/**
	 * Success.
	 *
	 * @param int        $log_id     Log id.
	 * @param Message    $message    Message.
	 * @param array      $ctx        Context.
	 * @param Connection $connection Connection.
	 * @param Result     $result     Result.
	 * @param int        $round      Round.
	 * @param array      $failed     Earlier failed attempts.
	 */
	private function succeeded( $log_id, Message $message, array $ctx, Connection $connection, Result $result, $round, array $failed ) {
		$fields = array(
			'status'          => Log::STATUS_SENT,
			'connection_id'   => $connection->id,
			'mailer'          => $connection->mailer,
			'provider_id'     => substr( $result->provider_id, 0, 255 ),
			'attempts'        => $round,
			'next_attempt_at' => null,
			'error'           => $failed ? self::failure_text( $failed ) : null,
			'error_class'     => '',
			'snapshot'        => null,
		);

		if ( ! Log::should_store_content( $ctx ) ) {
			$fields['body_html'] = null;
			$fields['body_text'] = null;
		}

		Log::update( $log_id, $fields );

		if ( self::keeps_attachments( $ctx ) && $message->attachments ) {
			if ( ! $ctx['from_queue'] ) {
				$this->persist( $log_id, $message, false );
			}
		} else {
			Storage::remove( $log_id );
		}

		if ( ! Settings::get( 'log.enabled', true ) && ! $ctx['is_test'] ) {
			// Logging disabled: the row was only needed while sending.
			Log::update(
				$log_id,
				array(
					'subject'    => '',
					'to_display' => '',
					'recipients' => null,
					'headers'    => null,
					'reply_to'   => null,
				)
			);
		}

		if ( $failed && ! $ctx['is_test'] && ! $ctx['is_alert'] ) {
			Alerts::queue_alert( 'failover', $connection, $failed[ count( $failed ) - 1 ][1], $log_id, $message, $failed );
		}

		/**
		 * Fires after an email was accepted by a connection.
		 *
		 * @param int        $log_id     Log id.
		 * @param Message    $message    Message.
		 * @param Connection $connection Connection.
		 * @param Result     $result     Result.
		 */
		do_action( 'sbm_email_sent', $log_id, $message, $connection, $result );
	}

	/**
	 * Delivered to some recipients only.
	 *
	 * @param int        $log_id     Log id.
	 * @param Message    $message    Message.
	 * @param array      $ctx        Context.
	 * @param Connection $connection Connection.
	 * @param Result     $result     Result.
	 * @param int        $round      Round.
	 */
	private function partial( $log_id, Message $message, array $ctx, Connection $connection, Result $result, $round ) {
		Log::update(
			$log_id,
			array(
				'status'          => Log::STATUS_PARTIAL,
				'connection_id'   => $connection->id,
				'mailer'          => $connection->mailer,
				'provider_id'     => substr( $result->provider_id, 0, 255 ),
				'attempts'        => $round,
				'next_attempt_at' => null,
				/* translators: %s: addresses */
				'error'           => sprintf( __( 'Refused recipients: %s', 'shivbodh-mail' ), implode( ', ', $result->failed_recipients ) ) . ' — ' . $result->summary(),
				'error_class'     => Result::RECIPIENT,
			)
		);
		Storage::remove( $log_id );

		if ( ! $ctx['is_test'] && ! $ctx['is_alert'] ) {
			Alerts::queue_alert( 'failure', $connection, $result, $log_id, $message );
		}
	}

	/**
	 * All attempts failed: retry later or give up.
	 *
	 * @param int     $log_id  Log id.
	 * @param Message $message Message.
	 * @param array   $ctx     Context.
	 * @param array   $failed  [Connection, Result] pairs.
	 * @param int[]   $waits   Seconds until a limited connection frees up.
	 * @param int     $round   Round.
	 *
	 * @return array
	 */
	private function failed( $log_id, Message $message, array $ctx, array $failed, array $waits, $round ) {
		$text = $failed ? self::failure_text( $failed ) : __( 'All connections are paused or at their sending limit.', 'shivbodh-mail' );

		$retryable = (bool) $waits || ! $failed;
		foreach ( $failed as $pair ) {
			if ( $pair[1]->retryable() ) {
				$retryable = true;
			}
		}

		$last  = $failed ? $failed[ count( $failed ) - 1 ] : null;
		$class = $last ? $last[1]->class : Result::TRANSIENT;
		$max   = max( 1, (int) Settings::get( 'queue.max_attempts', 10 ) );

		$can_queue = $log_id && $retryable && Settings::get( 'queue.enabled', true ) && ! $ctx['is_test'] && ! $ctx['is_alert'] && ! $ctx['no_queue'] && $round < $max;

		if ( $can_queue ) {
			$stored = $ctx['from_queue'] ? true : $this->persist( $log_id, $message );

			if ( true === $stored ) {
				$delay = Queue::backoff( $round );
				if ( $waits ) {
					$delay = max( $delay, min( $waits ) );
				}

				Log::update(
					$log_id,
					array(
						'status'          => Log::STATUS_RETRYING,
						'attempts'        => $round,
						'next_attempt_at' => Log::now( $delay ),
						'error'           => $text,
						'error_class'     => $class,
						'connection_id'   => $last ? $last[0]->id : '',
						'mailer'          => $last ? $last[0]->mailer : '',
					)
				);

				Queue::schedule( time() + $delay );

				if ( $last ) {
					Alerts::queue_alert( 'retry', $last[0], $last[1], $log_id, $message, $failed );
				}

				return array( true, '' );
			}

			$text .= ' ' . $stored;
		}

		Log::update(
			$log_id,
			array(
				'status'          => Log::STATUS_FAILED,
				'attempts'        => $round,
				'next_attempt_at' => null,
				'error'           => $text,
				'error_class'     => $class,
				'connection_id'   => $last ? $last[0]->id : '',
				'mailer'          => $last ? $last[0]->mailer : '',
				'snapshot'        => null,
			)
		);

		if ( Log::should_store_content( $ctx ) && ! $ctx['is_test'] && $log_id ) {
			// Keep the attachments so the email can be resent from the log after fixing the cause.
			if ( ! $ctx['from_queue'] && $message->attachments ) {
				$this->persist( $log_id, $message, false );
			}
		} else {
			Storage::remove( $log_id );
			Log::update(
				$log_id,
				array(
					'body_html' => null,
					'body_text' => null,
				)
			);
		}

		if ( ! $ctx['is_test'] && ! $ctx['is_alert'] && $last ) {
			Alerts::queue_alert( 'failure', $last[0], $last[1], $log_id, $message, $failed );
		}

		/**
		 * Fires when an email finally failed.
		 *
		 * @param int     $log_id  Log id.
		 * @param Message $message Message.
		 * @param array   $failed  [Connection, Result] pairs.
		 */
		do_action( 'sbm_email_failed', $log_id, $message, $failed );

		/* translators: %s: error details */
		return array( false, sprintf( __( 'Email could not be sent. %s', 'shivbodh-mail' ), $text ) );
	}

	/**
	 * "Brevo: [HTTP 401] Key not found; Local server: Could not connect".
	 *
	 * @param array $failed [Connection, Result] pairs.
	 *
	 * @return string
	 */
	public static function failure_text( array $failed ) {
		$parts = array();

		foreach ( $failed as $pair ) {
			$parts[] = $pair[0]->name() . ': ' . $pair[1]->summary();
		}

		return implode( '; ', $parts );
	}

	/*
	 * ------------------------------------------------------------------
	 * Programmatic sending (test emails, alerts, queue, resend)
	 * ------------------------------------------------------------------
	 */

	/**
	 * Send a Message through a fresh PHPMailer object (never the global one).
	 *
	 * @param Message $message Message.
	 * @param array   $ctx     Context.
	 *
	 * @return bool
	 */
	public function send_message( Message $message, array $ctx ) {
		$pm = Factory::create( true );

		try {
			$message->apply_to( $pm );
		} catch ( \Throwable $e ) {
			$this->last = array();

			if ( ! empty( $ctx['log_id'] ) ) {
				Log::update(
					(int) $ctx['log_id'],
					array(
						'status'          => Log::STATUS_FAILED,
						'next_attempt_at' => null,
						'error'           => $e->getMessage(),
						'error_class'     => Result::CONTENT,
					)
				);
			}

			return false;
		}

		$pm->sbm_context = array_merge( self::default_context(), $ctx );

		try {
			return (bool) $pm->send();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Attempts of the last dispatch.
	 *
	 * @return array [Connection, Result] pairs.
	 */
	public function last_attempts() {
		return $this->last;
	}

	/**
	 * Log id of the last dispatch.
	 *
	 * @return int
	 */
	public function last_log_id() {
		return $this->last_log_id;
	}
}
