<?php
/**
 * Outcome of one delivery attempt.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Error classes decide what happens next:
 * - transient: network trouble, timeouts, 4xx SMTP replies, HTTP 429/5xx -> try backup, retry later.
 * - config:    bad credentials, unverified sender, suspended account   -> try backup, retry later, alert.
 * - content:   the provider refused this message (size, format)        -> try backup, no retry.
 * - recipient: recipient address refused                               -> stop, no retry.
 */
final class Result {

	const TRANSIENT = 'transient';
	const CONFIG    = 'config';
	const CONTENT   = 'content';
	const RECIPIENT = 'recipient';

	/** @var bool */
	public $ok = false;

	/** @var string Error class (see constants). */
	public $class = '';

	/** @var string Provider or SMTP error code. */
	public $code = '';

	/** @var string Human message. */
	public $message = '';

	/** @var int HTTP status (API mailers). */
	public $http_status = 0;

	/** @var string Provider message id, or SMTP queue id. */
	public $provider_id = '';

	/** @var bool Delivered to some recipients only (no failover to avoid duplicates). */
	public $partial = false;

	/** @var string[] Recipients refused during a partial delivery. */
	public $failed_recipients = array();

	/** @var string SMTP conversation (test emails and failures only). */
	public $transcript = '';

	/** @var int Milliseconds. */
	public $duration_ms = 0;

	/** @var string Why a connection was skipped without an attempt (limit, cooling). */
	public $skipped = '';

	/**
	 * Success.
	 *
	 * @param string $provider_id Provider id.
	 * @param string $message     Optional note.
	 *
	 * @return Result
	 */
	public static function ok( $provider_id = '', $message = '' ) {
		$r              = new self();
		$r->ok          = true;
		$r->provider_id = (string) $provider_id;
		$r->message     = (string) $message;

		return $r;
	}

	/**
	 * Failure.
	 *
	 * @param string $class   Error class.
	 * @param string $message Message.
	 * @param string $code    Code.
	 * @param int    $http    HTTP status.
	 *
	 * @return Result
	 */
	public static function fail( $class, $message, $code = '', $http = 0 ) {
		$r              = new self();
		$r->ok          = false;
		$r->class       = in_array( $class, array( self::TRANSIENT, self::CONFIG, self::CONTENT, self::RECIPIENT ), true ) ? $class : self::TRANSIENT;
		$r->message     = self::clean( $message );
		$r->code        = (string) $code;
		$r->http_status = (int) $http;

		return $r;
	}

	/**
	 * Skipped without an attempt.
	 *
	 * @param string $why Reason.
	 *
	 * @return Result
	 */
	public static function skip( $why ) {
		$r          = self::fail( self::TRANSIENT, $why );
		$r->skipped = $why;

		return $r;
	}

	/**
	 * Classify an HTTP status.
	 *
	 * @param int $status HTTP status.
	 *
	 * @return string
	 */
	public static function class_for_http( $status ) {
		$status = (int) $status;

		if ( 0 === $status || 408 === $status || 409 === $status || 425 === $status || 429 === $status || $status >= 500 ) {
			return self::TRANSIENT;
		}

		if ( 401 === $status || 403 === $status || 402 === $status ) {
			return self::CONFIG;
		}

		return self::CONTENT;
	}

	/**
	 * Classify an SMTP reply code / PHPMailer message.
	 *
	 * @param string $code    SMTP code (e.g. "550").
	 * @param string $message Error text.
	 *
	 * @return string
	 */
	public static function class_for_smtp( $code, $message ) {
		$code = (int) $code;
		$text = strtolower( (string) $message );

		$auth_failed = false !== strpos( $text, 'authenticate' ) || false !== strpos( $text, 'authentication' );

		if ( $auth_failed || in_array( $code, array( 530, 534, 535, 538 ), true ) ) {
			return self::CONFIG;
		}

		if ( $code >= 400 && $code < 500 ) {
			return self::TRANSIENT;
		}

		if ( 550 === $code || 551 === $code || 553 === $code || 501 === $code ) {
			if ( preg_match( '/(user unknown|no such user|does not exist|mailbox unavailable|recipient|5\.1\.[0-9])/', $text ) ) {
				return self::RECIPIENT;
			}

			return self::CONFIG;
		}

		if ( 552 === $code || 554 === $code ) {
			return self::CONTENT;
		}

		// No SMTP code: connection problems (DNS, refused, timeout, TLS).
		return self::TRANSIENT;
	}

	/**
	 * Should the email be retried later from the queue?
	 *
	 * @return bool
	 */
	public function retryable() {
		return ! $this->ok && in_array( $this->class, array( self::TRANSIENT, self::CONFIG ), true );
	}

	/**
	 * May the next connection in the chain be tried?
	 *
	 * @return bool
	 */
	public function allows_failover() {
		return ! $this->ok && ! $this->partial && self::RECIPIENT !== $this->class;
	}

	/**
	 * One line for logs and alerts.
	 *
	 * @return string
	 */
	public function summary() {
		$parts = array();

		if ( $this->http_status ) {
			$parts[] = 'HTTP ' . $this->http_status;
		}
		if ( '' !== $this->code ) {
			$parts[] = $this->code;
		}

		$prefix = $parts ? '[' . implode( ' ', $parts ) . '] ' : '';

		return $prefix . $this->message;
	}

	/**
	 * Remove secrets that some servers echo back and limit length.
	 *
	 * @param string $message Message.
	 *
	 * @return string
	 */
	public static function clean( $message ) {
		$message = wp_strip_all_tags( (string) $message );
		$message = preg_replace( '/(api[_-]?key|token|password|secret|authorization)(["\']?\s*[:=]\s*["\']?)[^\s"\',;]+/i', '$1$2***', $message );
		$message = preg_replace( '/\s+/', ' ', $message );

		return trim( function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 1000 ) : substr( $message, 0, 1000 ) );
	}
}
