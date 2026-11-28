<?php
/**
 * Creates and installs our PHPMailer replacement.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Catcher;

defined( 'ABSPATH' ) || exit;

/**
 * Factory for catcher objects.
 */
final class Factory {

	/**
	 * Load WordPress' bundled PHPMailer classes exactly like wp_mail() does.
	 */
	public static function load_phpmailer() {
		if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer', false ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		}
		if ( ! class_exists( '\PHPMailer\PHPMailer\SMTP', false ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		}
		if ( ! class_exists( '\PHPMailer\PHPMailer\Exception', false ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		}
		if ( ! class_exists( '\WP_PHPMailer', false ) && is_readable( ABSPATH . WPINC . '/class-wp-phpmailer.php' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
		}
	}

	/**
	 * New catcher object.
	 *
	 * @param bool $exceptions Throw PHPMailer exceptions (WordPress uses true).
	 *
	 * @return \PHPMailer\PHPMailer\PHPMailer|CatcherInterface
	 */
	public static function create( $exceptions = true ) {
		self::load_phpmailer();

		$mailer = class_exists( '\WP_PHPMailer', false ) ? new WpCatcher( $exceptions ) : new BaseCatcher( $exceptions );

		$mailer::$validator = static function ( $email ) {
			return (bool) is_email( $email );
		};

		return $mailer;
	}

	/**
	 * Make sure the global $phpmailer used by wp_mail() is ours.
	 *
	 * @return string|true True when installed, otherwise the class name of a foreign
	 *                     PHPMailer subclass that another plugin installed.
	 */
	public static function install() {
		global $phpmailer;

		if ( $phpmailer instanceof CatcherInterface ) {
			return true;
		}

		if ( is_object( $phpmailer ) && $phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer ) {
			$class = get_class( $phpmailer );

			if ( ! in_array( $class, array( 'PHPMailer\PHPMailer\PHPMailer', 'WP_PHPMailer' ), true ) ) {
				/**
				 * Allow replacing a PHPMailer subclass installed by another plugin.
				 *
				 * @param bool   $replace Replace it. Default false: we never fight another mailer plugin.
				 * @param string $class   Its class name.
				 */
				if ( ! apply_filters( 'sbm_replace_foreign_phpmailer', false, $class ) ) {
					return $class;
				}
			}
		}

		$phpmailer = self::create( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		return true;
	}
}
