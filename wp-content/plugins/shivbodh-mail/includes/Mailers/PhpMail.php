<?php
/**
 * PHP mail() / sendmail: what WordPress uses on its own.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Mailers;

use ShivBodh\Mail\Message;
use ShivBodh\Mail\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Hands the message to the server's local mail program.
 */
class PhpMail extends Smtp {

	/**
	 * {@inheritDoc}
	 */
	public static function id() {
		return 'phpmail';
	}

	/**
	 * {@inheritDoc}
	 */
	public static function label() {
		return __( 'PHP mail (server default)', 'shivbodh-mail' );
	}

	/**
	 * {@inheritDoc}
	 */
	public static function description() {
		return __( 'Uses the server\'s own mail program, like WordPress does without a mail plugin. Good as a last backup.', 'shivbodh-mail' );
	}

	/**
	 * {@inheritDoc}
	 */
	public static function kind() {
		return 'smtp';
	}

	/**
	 * {@inheritDoc}
	 */
	public static function fields() {
		return array(
			'transport' => array(
				'label'   => __( 'Program', 'shivbodh-mail' ),
				'type'    => 'select',
				'default' => 'mail',
				'options' => array(
					'mail'     => __( 'PHP mail()', 'shivbodh-mail' ),
					'sendmail' => __( 'sendmail binary', 'shivbodh-mail' ),
				),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public static function dns_hints() {
		return array(
			'spf'  => array(),
			'dkim' => array( 'default', 'mail', 'dkim', 'x' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function send( $pm, Message $message ) {
		if ( 'sendmail' === $this->opt( 'transport', 'mail' ) ) {
			$pm->isSendmail();
		} else {
			$pm->isMail();
		}

		return self::transport( $pm );
	}

	/**
	 * {@inheritDoc}
	 */
	public function check() {
		if ( 'sendmail' === $this->opt( 'transport', 'mail' ) ) {
			$path = (string) ini_get( 'sendmail_path' );
			$bin  = strtok( $path, ' ' );

			if ( '' === $bin || ! is_executable( $bin ) ) {
				/* translators: %s: sendmail path */
				return Result::fail( Result::CONFIG, sprintf( __( 'sendmail program not found (%s).', 'shivbodh-mail' ), $path ) );
			}

			return Result::ok( '', $path );
		}

		if ( ! function_exists( 'mail' ) ) {
			return Result::fail( Result::CONFIG, __( 'PHP mail() is disabled on this server.', 'shivbodh-mail' ) );
		}

		return Result::ok( '', __( 'PHP mail() is available.', 'shivbodh-mail' ) );
	}
}
