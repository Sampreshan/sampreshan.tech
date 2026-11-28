<?php
/**
 * Test emails and connection checks (admin and WP-CLI).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

use ShivBodh\Mail\Mailers\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Test sends always go synchronously through exactly one connection, skip the
 * queue and the breaker, and keep the SMTP conversation for diagnosis.
 */
final class Tester {

	/**
	 * Send a test email.
	 *
	 * @param string $to            Recipient.
	 * @param string $connection_id Connection id ('' = normal chain).
	 * @param bool   $html          HTML or plain text.
	 *
	 * @return array ok, attempts ([name, Result]), log_id
	 */
	public static function send( $to, $connection_id = '', $html = true ) {
		$connection = '' !== $connection_id ? Connections::get( $connection_id ) : null;
		$name       = $connection ? $connection->name() : Connections::primary()->name();

		$message          = new Message();
		$message->to      = array( array( sanitize_email( $to ), '' ) );
		$message->subject = sprintf(
			/* translators: 1: site name, 2: connection */
			__( 'ShivBodh Mail test — %1$s (%2$s)', 'shivbodh-mail' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$name
		);

		if ( $html ) {
			$message->html         = Templates::test_email( $name );
			$message->text         = Text::from_html( $message->html );
			$message->content_type = 'text/html';
		} else {
			$message->text         = wp_strip_all_tags( Text::from_html( Templates::test_email( $name ) ) );
			$message->content_type = 'text/plain';
		}

		$from                = sanitize_email( (string) Settings::get( 'from_email', '' ) );
		$message->from_email = '' !== $from ? $from : Engine::wp_default_from();
		$message->from_name  = (string) Settings::get( 'from_name', '' );
		if ( '' === $message->from_name ) {
			$message->from_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		}

		$ok = Engine::instance()->send_message(
			$message,
			array(
				'is_test'    => true,
				'connection' => $connection ? $connection->id : '',
				'source'     => 'shivbodh-mail',
				'tag'        => 'shivbodh-mail:test',
				'no_queue'   => true,
			)
		);

		return array(
			'ok'       => $ok,
			'attempts' => Engine::instance()->last_attempts(),
			'log_id'   => Engine::instance()->last_log_id(),
		);
	}

	/**
	 * Verify a connection without sending.
	 *
	 * @param Connection $connection Connection.
	 *
	 * @return Result
	 */
	public static function check( Connection $connection ) {
		$mailer = Registry::make( $connection );

		if ( ! $mailer ) {
			return Result::fail( Result::CONFIG, __( 'Unknown mailer.', 'shivbodh-mail' ) );
		}

		try {
			$result = $mailer->check();
		} catch ( \Throwable $e ) {
			$result = Result::fail( Result::TRANSIENT, $e->getMessage() );
		}

		if ( null === $result ) {
			return Result::ok( '', __( 'This provider has no credential check; send a test email instead.', 'shivbodh-mail' ) );
		}

		if ( ! $result->ok ) {
			Log::event( 'check', $result->summary(), 0, $connection->id );
		} else {
			Limits::reset( $connection->id );
		}

		return $result;
	}
}
