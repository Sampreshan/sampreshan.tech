<?php
/**
 * PHPMailer replacement built on WordPress' own WP_PHPMailer (WordPress 6.8+).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Catcher;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps WP_PHPMailer behaviour (translated PHPMailer messages) and adds ours.
 */
class WpCatcher extends \WP_PHPMailer implements CatcherInterface {
	use CatcherTrait;
}
