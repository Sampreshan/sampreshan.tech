<?php
/**
 * Email controls: switch off individual WordPress core notifications.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Uses only stable core filters that return booleans, so nothing breaks when
 * WordPress changes the notification code itself.
 */
final class Controls {

	/**
	 * Control key => core filter that disables the notification when it returns false.
	 * Kept free of translations so it can be used before "init".
	 *
	 * @var array
	 */
	const FILTERS = array(
		'comment_moderation'  => 'notify_moderator',
		'comment_author'      => 'notify_post_author',
		'new_user_admin'      => 'wp_send_new_user_notification_to_admin',
		'new_user_user'       => 'wp_send_new_user_notification_to_user',
		'password_changed'    => 'send_password_change_email',
		'email_changed'       => 'send_email_change_email',
		'admin_email_changed' => 'send_site_admin_email_change_email',
		'network_admin_email' => 'send_network_admin_email_change_email',
		'auto_update_core'    => 'auto_core_update_send_email',
		'auto_update_plugins' => 'auto_plugin_update_send_email',
		'auto_update_themes'  => 'auto_theme_update_send_email',
		'auto_update_debug'   => 'automatic_updates_send_debug_email',
	);

	/**
	 * Controls for the admin screen: key => [group, label, filter].
	 *
	 * @return array
	 */
	public static function all() {
		$labels = array(
			'comment_moderation'  => array( __( 'Comments', 'shivbodh-mail' ), __( 'Comment awaiting moderation (to admin/moderators)', 'shivbodh-mail' ) ),
			'comment_author'      => array( __( 'Comments', 'shivbodh-mail' ), __( 'New comment on a post (to the post author)', 'shivbodh-mail' ) ),
			'new_user_admin'      => array( __( 'Users', 'shivbodh-mail' ), __( 'New user registered (to admin)', 'shivbodh-mail' ) ),
			'new_user_user'       => array( __( 'Users', 'shivbodh-mail' ), __( 'Welcome / set password email (to the new user)', 'shivbodh-mail' ) ),
			'password_changed'    => array( __( 'Users', 'shivbodh-mail' ), __( 'Password changed (to the user)', 'shivbodh-mail' ) ),
			'email_changed'       => array( __( 'Users', 'shivbodh-mail' ), __( 'Email address changed (to the user)', 'shivbodh-mail' ) ),
			'admin_email_changed' => array( __( 'Site', 'shivbodh-mail' ), __( 'Site admin email changed (to the old address)', 'shivbodh-mail' ) ),
			'network_admin_email' => array( __( 'Site', 'shivbodh-mail' ), __( 'Network admin email changed (multisite)', 'shivbodh-mail' ) ),
			'auto_update_core'    => array( __( 'Updates', 'shivbodh-mail' ), __( 'WordPress core automatic update result', 'shivbodh-mail' ) ),
			'auto_update_plugins' => array( __( 'Updates', 'shivbodh-mail' ), __( 'Plugin automatic update result', 'shivbodh-mail' ) ),
			'auto_update_themes'  => array( __( 'Updates', 'shivbodh-mail' ), __( 'Theme automatic update result', 'shivbodh-mail' ) ),
			'auto_update_debug'   => array( __( 'Updates', 'shivbodh-mail' ), __( 'Automatic update debug email (development versions)', 'shivbodh-mail' ) ),
		);

		$out = array();
		foreach ( self::FILTERS as $key => $filter ) {
			$out[ $key ] = array( $labels[ $key ][0], $labels[ $key ][1], $filter );
		}

		return $out;
	}

	/**
	 * Register filters for disabled notifications.
	 */
	public static function register() {
		$disabled = (array) Settings::get( 'controls', array() );

		foreach ( self::FILTERS as $key => $filter ) {
			if ( ! empty( $disabled[ $key ] ) ) {
				add_filter( $filter, '__return_false', PHP_INT_MAX );
			}
		}
	}
}
