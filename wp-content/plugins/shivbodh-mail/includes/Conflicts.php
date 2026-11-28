<?php
/**
 * Detects other mail plugins that also take over wp_mail().
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Two mail plugins at once lead to unpredictable delivery, so we report them and
 * never fight over the global PHPMailer object.
 */
final class Conflicts {

	const RUNTIME_OPTION = 'sbm_runtime_conflict';

	/**
	 * Known plugins that replace or configure the mailer: file => name.
	 *
	 * @return array
	 */
	public static function known() {
		return array(
			'wp-mail-smtp/wp_mail_smtp.php'                => 'WP Mail SMTP',
			'wp-mail-smtp-pro/wp_mail_smtp.php'            => 'WP Mail SMTP Pro',
			'fluent-smtp/fluent-smtp.php'                  => 'FluentSMTP',
			'post-smtp/postman-smtp.php'                   => 'Post SMTP',
			'easy-wp-smtp/easy-wp-smtp.php'                => 'Easy WP SMTP',
			'smtp-mailer/main.php'                         => 'SMTP Mailer',
			'gmail-smtp/main.php'                          => 'Gmail SMTP',
			'wp-smtp/wp-smtp.php'                          => 'WP SMTP',
			'wp-ses/wp-ses.php'                            => 'WP SES',
			'wp-offload-ses/wp-offload-ses.php'            => 'WP Offload SES',
			'sendgrid-email-delivery-simplified/wpsendgrid.php' => 'SendGrid',
			'mailgun/mailgun.php'                          => 'Mailgun',
			'postmark-approved-wordpress-plugin/postmark.php' => 'Postmark',
			'sparkpost/wordpress-sparkpost.php'            => 'SparkPost',
			'suremails/suremails.php'                      => 'SureMail',
			'gravitysmtp/gravitysmtp.php'                  => 'Gravity SMTP',
			'site-mailer/site-mailer.php'                  => 'Site Mailer',
			'zoho-mail/zohoMail.php'                       => 'Zoho Mail',
			'turbosmtp/turbo-smtp-plugin.php'              => 'turboSMTP',
			'wp-mail-bank/wp-mail-bank.php'                => 'WP Mail Bank',
			'wp-mail-booster/wp-mail-booster.php'          => 'WP Mail Booster',
			'disable-emails/disable-emails.php'            => 'Disable Emails',
		);
	}

	/**
	 * Active conflicting plugins.
	 *
	 * @return array file => name
	 */
	public static function active() {
		$out = array();

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( self::known() as $file => $name ) {
			if ( is_plugin_active( $file ) || ( is_multisite() && is_plugin_active_for_network( $file ) ) ) {
				$out[ $file ] = $name;
			}
		}

		return $out;
	}

	/**
	 * Remember that another plugin's PHPMailer class was in place while sending.
	 *
	 * @param string $class Class name.
	 */
	public static function remember_runtime( $class ) {
		$current = get_option( self::RUNTIME_OPTION );

		if ( ! is_array( $current ) || $current['class'] !== $class || time() - (int) $current['at'] > HOUR_IN_SECONDS ) {
			update_option(
				self::RUNTIME_OPTION,
				array(
					'class' => (string) $class,
					'at'    => time(),
				),
				false
			);
		}
	}

	/**
	 * Runtime conflict seen in the last day.
	 *
	 * @return string Class name or ''.
	 */
	public static function runtime() {
		$current = get_option( self::RUNTIME_OPTION );

		if ( is_array( $current ) && time() - (int) $current['at'] < DAY_IN_SECONDS ) {
			return (string) $current['class'];
		}

		return '';
	}

	/**
	 * Is wp_mail() replaced by a pluggable override?
	 *
	 * @return string File that defines wp_mail(), or '' when it is WordPress' own.
	 */
	public static function pluggable_override() {
		if ( ! function_exists( 'wp_mail' ) ) {
			return '';
		}

		try {
			$file = ( new \ReflectionFunction( 'wp_mail' ) )->getFileName();
		} catch ( \ReflectionException $e ) {
			return '';
		}

		$core = wp_normalize_path( ABSPATH . WPINC . '/pluggable.php' );

		return wp_normalize_path( (string) $file ) === $core ? '' : (string) $file;
	}
}
