<?php
/**
 * Registry of available mailers.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * Maps mailer ids to classes.
 */
final class Registry {

	/** @var array|null */
	private static $mailers = null;

	/**
	 * All mailers: id => class name, in display order.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$mailers ) {
			$classes = array(
				Smtp::class,
				ZeptoMail::class,
				Brevo::class,
				Ses::class,
				Gmail::class,
				Outlook::class,
				Zoho::class,
				Mailgun::class,
				SendGrid::class,
				Postmark::class,
				Resend::class,
				Smtp2go::class,
				Mailjet::class,
				SparkPost::class,
				ElasticEmail::class,
				MailerSend::class,
				Mandrill::class,
				SendLayer::class,
				SmtpCom::class,
				PhpMail::class,
			);

			$map = array();
			foreach ( $classes as $class ) {
				$map[ $class::id() ] = $class;
			}

			/**
			 * Add or replace mailers. Classes must extend AbstractMailer.
			 *
			 * @param array $map id => class.
			 */
			$map = (array) apply_filters( 'sbm_mailers', $map );

			self::$mailers = array_filter(
				$map,
				static function ( $class ) {
					return is_string( $class ) && class_exists( $class ) && is_subclass_of( $class, AbstractMailer::class );
				}
			);
		}

		return self::$mailers;
	}

	/**
	 * Class for an id.
	 *
	 * @param string $id Mailer id.
	 *
	 * @return string|null
	 */
	public static function get( $id ) {
		$all = self::all();

		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Mailer instance for a connection.
	 *
	 * @param Connection $connection Connection.
	 *
	 * @return AbstractMailer|null
	 */
	public static function make( Connection $connection ) {
		$class = self::get( $connection->mailer );

		return $class ? new $class( $connection ) : null;
	}
}
