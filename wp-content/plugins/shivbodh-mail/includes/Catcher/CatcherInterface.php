<?php
/**
 * Marker interface for our PHPMailer replacements.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Catcher;

defined( 'ABSPATH' ) || exit;

interface CatcherInterface {

	/**
	 * Real PHPMailer transport send (SMTP, mail(), sendmail). Throws on failure.
	 *
	 * @return bool
	 */
	public function sbm_transport_send();

	/**
	 * Full RFC 5322 message as WordPress prepared it.
	 *
	 * @param bool $include_bcc Keep the Bcc header (APIs that read recipients from headers).
	 *
	 * @return string
	 */
	public function sbm_mime( $include_bcc );
}
