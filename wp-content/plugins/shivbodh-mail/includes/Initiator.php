<?php
/**
 * Works out which plugin, theme or core feature sent an email.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the call stack once per wp_mail() call (no arguments are copied).
 */
final class Initiator {

	/**
	 * Core functions that send well-known notifications.
	 *
	 * @var array
	 */
	const CORE_FUNCTIONS = array(
		'retrieve_password'                     => 'password_reset',
		'wp_new_user_notification'              => 'new_user',
		'wp_password_change_notification'       => 'password_change_admin',
		'wp_notify_postauthor'                  => 'comment_author',
		'wp_notify_moderator'                   => 'comment_moderation',
		'wp_send_user_request'                  => 'privacy_request',
		'_wp_privacy_send_request_confirmation_notification' => 'privacy_request_confirmed',
		'wp_privacy_send_personal_data_export_email' => 'privacy_export',
		'_wp_privacy_send_erasure_fulfillment_notification' => 'privacy_erasure',
		'wp_site_admin_email_change_notification' => 'admin_email_changed',
		'update_option_new_admin_email'         => 'admin_email_change_request',
		'send_confirmation_on_profile_email'    => 'email_change_request',
		'wp_update_user'                        => 'user_updated',
		'wpmu_signup_user_notification'         => 'signup',
		'wpmu_welcome_user_notification'        => 'welcome',
	);

	/**
	 * Tags whose content must not be kept in the log (login links, reset links, codes).
	 *
	 * @var array
	 */
	const SENSITIVE_TAGS = array(
		'wordpress:password_reset',
		'wordpress:new_user',
		'wordpress:privacy_request',
		'wordpress:admin_email_change_request',
		'wordpress:email_change_request',
		'wordpress:recovery_mode',
		'wordpress:signup',
		'two-factor',
	);

	/**
	 * Detect the initiator of the current wp_mail() call.
	 *
	 * @param array $atts wp_mail() arguments (subject is used for OTP detection).
	 *
	 * @return array source, tag, file, sensitive
	 */
	public static function detect( array $atts = array() ) {
		$frames = debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 60 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.debug_backtrace

		$plugin_dir = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		$mu_dir     = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/';
		$theme_dir  = wp_normalize_path( get_theme_root() ) . '/';
		$abspath    = wp_normalize_path( ABSPATH );
		$self       = wp_normalize_path( SBM_DIR );

		$out = array(
			'source'    => 'unknown',
			'tag'       => '',
			'file'      => '',
			'sensitive' => false,
		);

		$found_wp_mail = false;

		foreach ( $frames as $frame ) {
			$function = isset( $frame['function'] ) ? $frame['function'] : '';
			$class    = isset( $frame['class'] ) ? $frame['class'] : '';
			$object   = isset( $frame['object'] ) ? $frame['object'] : null;

			// Tags from well-known senders, wherever they are in the stack.
			if ( '' === $out['tag'] ) {
				$out['tag'] = self::tag_from_frame( $function, $class, $object );
			}

			// The wp_mail() frame carries the file and line of its caller.
			if ( ! $found_wp_mail ) {
				if ( 'wp_mail' !== $function || '' !== $class ) {
					continue;
				}
				$found_wp_mail = true;
			}

			if ( '' !== $out['file'] || empty( $frame['file'] ) ) {
				continue;
			}

			$file = wp_normalize_path( $frame['file'] );

			if ( 0 === strpos( $file, $self ) ) {
				continue;
			}

			$out['file'] = self::short_path( $file, $abspath ) . ( isset( $frame['line'] ) ? ':' . (int) $frame['line'] : '' );

			if ( 0 === strpos( $file, $plugin_dir ) ) {
				$slug          = strtok( substr( $file, strlen( $plugin_dir ) ), '/' );
				$out['source'] = 'plugin:' . $slug;
			} elseif ( 0 === strpos( $file, $mu_dir ) ) {
				$rest          = substr( $file, strlen( $mu_dir ) );
				$slug          = false !== strpos( $rest, '/' ) ? strtok( $rest, '/' ) : preg_replace( '/\.php$/', '', $rest );
				$out['source'] = 'mu-plugin:' . $slug;
			} elseif ( 0 === strpos( $file, $theme_dir ) ) {
				$slug          = strtok( substr( $file, strlen( $theme_dir ) ), '/' );
				$out['source'] = 'theme:' . $slug;
			} elseif ( 0 === strpos( $file, $abspath ) ) {
				$out['source'] = 'wordpress';
			}
		}

		$out['sensitive'] = self::is_sensitive( $out, $atts );

		return $out;
	}

	/**
	 * Tag from one stack frame.
	 *
	 * @param string      $function Function.
	 * @param string      $class    Class.
	 * @param object|null $object   Object.
	 *
	 * @return string
	 */
	private static function tag_from_frame( $function, $class, $object ) {
		if ( '' === $class && isset( self::CORE_FUNCTIONS[ $function ] ) ) {
			return 'wordpress:' . self::CORE_FUNCTIONS[ $function ];
		}

		if ( '' === $class ) {
			return '';
		}

		if ( is_object( $object ) && class_exists( 'WC_Email', false ) && $object instanceof \WC_Email && ! empty( $object->id ) ) {
			return 'woocommerce:' . sanitize_key( $object->id );
		}

		if ( 0 === strpos( $class, 'ElementorPro\\Modules\\Forms' ) ) {
			return 'elementor:form';
		}

		if ( 'WP_Automatic_Updater' === $class ) {
			return 'wordpress:auto_update';
		}

		if ( 'WP_Recovery_Mode_Email_Service' === $class ) {
			return 'wordpress:recovery_mode';
		}

		if ( 0 === strpos( $class, 'Two_Factor' ) ) {
			return 'two-factor';
		}

		if ( false !== stripos( $class, 'EmailAuth' ) || false !== stripos( $class, 'OneTimePass' ) || false !== stripos( $class, 'Otp' ) ) {
			return 'login-code';
		}

		return '';
	}

	/**
	 * Should the content of this email stay out of the log?
	 *
	 * @param array $info Detected info.
	 * @param array $atts wp_mail() arguments.
	 *
	 * @return bool
	 */
	private static function is_sensitive( array $info, array $atts ) {
		$sensitive = in_array( $info['tag'], self::SENSITIVE_TAGS, true ) || 'login-code' === $info['tag'];

		if ( ! $sensitive && isset( $atts['subject'] ) ) {
			$subject   = (string) $atts['subject'];
			$sensitive = (bool) preg_match( '/\b(otp|one[\s-]?time|verification code|security code|login code|sign[\s-]?in code|passcode|password reset|reset your password|magic link)\b|ओटीपी|सत्यापन कोड|पासवर्ड/iu', $subject );
		}

		/**
		 * Filter whether an email is sensitive (content not stored in the log).
		 *
		 * @param bool  $sensitive Sensitive.
		 * @param array $info      Source info.
		 * @param array $atts      wp_mail() arguments.
		 */
		return (bool) apply_filters( 'sbm_is_sensitive', $sensitive, $info, $atts );
	}

	/**
	 * Path relative to ABSPATH.
	 *
	 * @param string $file    File.
	 * @param string $abspath ABSPATH.
	 *
	 * @return string
	 */
	private static function short_path( $file, $abspath ) {
		return 0 === strpos( $file, $abspath ) ? substr( $file, strlen( $abspath ) ) : basename( $file );
	}

	/**
	 * Readable name for a source id.
	 *
	 * @param string $source Source id like "plugin:woocommerce".
	 *
	 * @return string
	 */
	public static function source_name( $source ) {
		if ( 'wordpress' === $source ) {
			return 'WordPress';
		}

		if ( 0 === strpos( $source, 'plugin:' ) ) {
			$slug = substr( $source, 7 );

			if ( ! function_exists( 'get_plugins' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			if ( function_exists( 'get_plugins' ) ) {
				$cache = wp_cache_get( 'sbm_plugin_names', 'sbm' );

				if ( ! is_array( $cache ) ) {
					$cache = array();
					foreach ( get_plugins() as $path => $data ) {
						$cache[ strtok( $path, '/' ) ] = $data['Name'];
					}
					wp_cache_set( 'sbm_plugin_names', $cache, 'sbm', HOUR_IN_SECONDS );
				}

				if ( isset( $cache[ $slug ] ) ) {
					return $cache[ $slug ];
				}
			}

			return $slug;
		}

		if ( 0 === strpos( $source, 'theme:' ) ) {
			$theme = wp_get_theme( substr( $source, 6 ) );

			return $theme->exists() ? $theme->get( 'Name' ) : substr( $source, 6 );
		}

		if ( 0 === strpos( $source, 'mu-plugin:' ) ) {
			return substr( $source, 10 ) . ' (must-use)';
		}

		return $source;
	}
}
