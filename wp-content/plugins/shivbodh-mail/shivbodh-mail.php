<?php
/**
 * Plugin Name:       ShivBodh Mail
 * Plugin URI:        https://shivbodhtrust.org/
 * Description:       Reliable email delivery for WordPress: SMTP and email-API connections, automatic backup connections, smart routing, retry queue, email log, failure alerts, reports and email controls.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            ShivBodh Trust
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shivbodh-mail
 * Domain Path:       /languages
 *
 * @package ShivBodh\Mail
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'SBM_VERSION' ) ) {
	// Another copy of the plugin is already loaded.
	return;
}

define( 'SBM_VERSION', '1.0.0' );
define( 'SBM_DB_VERSION', 1 );
define( 'SBM_FILE', __FILE__ );
define( 'SBM_DIR', __DIR__ . '/' );

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'ShivBodh\\Mail\\';

		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}

		$relative = substr( $class, strlen( $prefix ) );
		$file     = SBM_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'ShivBodh\\Mail\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ShivBodh\\Mail\\Plugin', 'deactivate' ) );

ShivBodh\Mail\Plugin::boot();
