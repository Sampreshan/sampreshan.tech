<?php
/**
 * PHPMailer replacement for WordPress versions without WP_PHPMailer.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Catcher;

defined( 'ABSPATH' ) || exit;

/**
 * Plain PHPMailer subclass.
 */
class BaseCatcher extends \PHPMailer\PHPMailer\PHPMailer implements CatcherInterface {
	use CatcherTrait;
}
