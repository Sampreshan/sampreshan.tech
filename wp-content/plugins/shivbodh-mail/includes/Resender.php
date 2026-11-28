<?php
/**
 * Resend an email from the log.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Rebuilds the message from the log columns (and stored attachment copies) and
 * sends it as a new log entry linked to the original.
 */
final class Resender {

	/**
	 * Can this row be resent?
	 *
	 * @param object $row Log row.
	 *
	 * @return bool
	 */
	public static function possible( $row ) {
		return $row && ( null !== $row->body_html || null !== $row->body_text ) && ! $row->is_sensitive;
	}

	/**
	 * Resend.
	 *
	 * @param int    $id            Log id.
	 * @param string $to            Optional new recipient (replaces all recipients).
	 * @param string $connection_id Optional connection.
	 *
	 * @return array ok, log_id, error, missing_attachments
	 */
	public static function resend( $id, $to = '', $connection_id = '' ) {
		$row = Log::get( (int) $id );

		if ( ! self::possible( $row ) ) {
			return array(
				'ok'                  => false,
				'log_id'              => 0,
				'error'               => __( 'The content of this email was not stored, so it cannot be resent.', 'shivbodh-mail' ),
				'missing_attachments' => array(),
			);
		}

		$message               = new Message();
		$message->from_email   = (string) $row->from_email;
		$message->from_name    = (string) $row->from_name;
		$message->subject      = (string) $row->subject;
		$message->content_type = '' !== (string) $row->content_type ? (string) $row->content_type : 'text/html';
		$message->html         = 'text/plain' === $message->content_type ? '' : (string) $row->body_html;
		$message->text         = (string) $row->body_text;

		$recipients = json_decode( (string) $row->recipients, true );
		$reply_to   = json_decode( (string) $row->reply_to, true );
		$headers    = json_decode( (string) $row->headers, true );

		if ( '' !== $to ) {
			$message->to = array( array( sanitize_email( $to ), '' ) );
		} else {
			$message->to  = isset( $recipients['to'] ) ? (array) $recipients['to'] : array();
			$message->cc  = isset( $recipients['cc'] ) ? (array) $recipients['cc'] : array();
			$message->bcc = isset( $recipients['bcc'] ) ? (array) $recipients['bcc'] : array();
		}

		$message->reply_to = is_array( $reply_to ) ? $reply_to : array();

		foreach ( is_array( $headers ) ? $headers : array() as $header ) {
			// Drop the old Content-Type boundary header; PHPMailer builds a new one.
			if ( isset( $header[0], $header[1] ) && 0 !== strcasecmp( 'Content-Type', $header[0] ) ) {
				$message->headers[] = array( (string) $header[0], (string) $header[1] );
			}
		}

		$missing = array();
		foreach ( (array) json_decode( (string) $row->attachments, true ) as $att ) {
			if ( ! empty( $att['file'] ) && Storage::owns( $att['file'] ) && is_readable( $att['file'] ) ) {
				$message->attachments[] = array(
					'path'        => (string) $att['file'],
					'content'     => null,
					'name'        => (string) $att['name'],
					'type'        => (string) $att['type'],
					'encoding'    => 'base64',
					'disposition' => ! empty( $att['inline'] ) ? 'inline' : 'attachment',
					'cid'         => isset( $att['cid'] ) ? (string) $att['cid'] : '',
				);
			} else {
				$missing[] = (string) $att['name'];
			}
		}

		$ok = Engine::instance()->send_message(
			$message,
			array(
				'source'     => (string) $row->source,
				'tag'        => (string) $row->tag,
				'file'       => (string) $row->source_file,
				'parent_id'  => (int) $row->id,
				'connection' => (string) $connection_id,
			)
		);

		$attempts = Engine::instance()->last_attempts();
		$last     = $attempts ? $attempts[ count( $attempts ) - 1 ][1] : null;

		return array(
			'ok'                  => $ok,
			'log_id'              => Engine::instance()->last_log_id(),
			'error'               => $ok || ! $last ? '' : $last->summary(),
			'missing_attachments' => $missing,
		);
	}
}
