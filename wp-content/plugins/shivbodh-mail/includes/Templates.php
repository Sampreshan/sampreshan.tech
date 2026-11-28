<?php
/**
 * HTML for the emails the plugin itself sends (test, alerts, weekly summary).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Single-column layout with inline styles only, so it reads the same on a 320 px
 * phone with or without <style> support, in light and dark mail apps.
 */
final class Templates {

	/**
	 * Wrap content.
	 *
	 * @param string $title Title (plain text).
	 * @param string $inner Inner HTML (already escaped).
	 *
	 * @return string
	 */
	public static function layout( $title, $inner ) {
		$site = esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );

		return '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light only"><title>' . esc_html( $title ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f4f1ea;-webkit-text-size-adjust:100%;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;background:#f4f1ea;">'
			. '<tr><td align="center" style="padding:16px 10px;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border:1px solid #e3dccd;border-radius:10px;">'
			. '<tr><td style="padding:18px 18px 6px 18px;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:18px;color:#7a5c1e;text-transform:uppercase;letter-spacing:.5px;">' . $site . '</td></tr>'
			. '<tr><td style="padding:0 18px 4px 18px;font-family:Arial,Helvetica,sans-serif;font-size:21px;line-height:28px;font-weight:bold;color:#1f1a14;word-break:break-word;overflow-wrap:anywhere;">' . self::breakable( $title ) . '</td></tr>'
			. '<tr><td style="padding:8px 18px 18px 18px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:24px;color:#2b2620;word-break:break-word;overflow-wrap:anywhere;">' . $inner . '</td></tr>'
			. '<tr><td style="padding:12px 18px 16px 18px;border-top:1px solid #eee6d6;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:18px;color:#6b6459;">' . esc_html__( 'Sent by ShivBodh Mail on', 'shivbodh-mail' ) . ' ' . self::breakable( home_url( '/' ) ) . '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	/**
	 * Escape text and add <wbr> break points inside long unbroken runs (URLs, email
	 * addresses, error tokens) so they wrap on phones even in mail apps that drop CSS.
	 *
	 * @param string $text Plain text.
	 *
	 * @return string HTML.
	 */
	public static function breakable( $text ) {
		$out = '';

		foreach ( preg_split( '/(\s+)/u', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE ) as $part ) {
			if ( strlen( $part ) <= 20 ) {
				$out .= esc_html( $part );
				continue;
			}

			$pieces = preg_split( '/(?<=[\/.@_\-:?&=;,])/u', $part, -1, PREG_SPLIT_NO_EMPTY );
			$html   = array();
			foreach ( (array) $pieces as $piece ) {
				preg_match_all( '/.{1,16}/us', $piece, $chunks );
				$html[] = implode( '<wbr>', array_map( 'esc_html', $chunks[0] ) );
			}

			$out .= implode( '<wbr>', $html );
		}

		return $out;
	}

	/**
	 * Paragraph.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	public static function p( $text ) {
		return '<p style="margin:0 0 12px 0;">' . self::breakable( $text ) . '</p>';
	}

	/**
	 * Label / value rows that stay readable on narrow screens.
	 *
	 * @param array $rows label => value.
	 *
	 * @return string
	 */
	public static function rows( array $rows ) {
		$html = '';

		foreach ( $rows as $label => $value ) {
			$html .= '<div style="margin:0 0 10px 0;padding:10px 12px;background:#faf7f0;border:1px solid #efe7d6;border-radius:8px;">'
				. '<div style="font-size:13px;line-height:18px;color:#6b6459;">' . esc_html( $label ) . '</div>'
				. '<div style="font-size:16px;line-height:22px;color:#1f1a14;font-weight:bold;word-break:break-word;overflow-wrap:anywhere;">' . self::breakable( (string) $value ) . '</div>'
				. '</div>';
		}

		return $html;
	}

	/**
	 * Button link.
	 *
	 * @param string $url  URL.
	 * @param string $text Label.
	 *
	 * @return string
	 */
	public static function button( $url, $text ) {
		return '<p style="margin:16px 0 4px 0;"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:12px 18px;background:#8a2c0d;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;font-size:16px;line-height:20px;">' . esc_html( $text ) . '</a></p>';
	}

	/**
	 * Alert email.
	 *
	 * @param string $title Title.
	 * @param array  $lines Lines ("Label: value").
	 *
	 * @return string
	 */
	public static function alert_email( $title, array $lines ) {
		$rows  = array();
		$notes = '';
		$link  = '';

		foreach ( $lines as $line ) {
			$parts = explode( ':', $line, 2 );

			if ( 2 === count( $parts ) && false !== strpos( $parts[1], 'page=shivbodh-mail-log' ) ) {
				$link = trim( $parts[1] );
				continue;
			}

			if ( 2 === count( $parts ) && strlen( $parts[0] ) < 30 && false === strpos( $parts[0], '(' ) ) {
				$rows[ trim( $parts[0] ) ] = trim( $parts[1] );
			} else {
				// Lines without a "Label: value" shape are shown as plain notes.
				$notes .= self::p( $line );
			}
		}

		$inner = self::rows( $rows ) . $notes;
		if ( '' !== $link ) {
			$inner .= self::button( $link, __( 'Open the email log', 'shivbodh-mail' ) );
		}

		return self::layout( $title, $inner );
	}

	/**
	 * Test email.
	 *
	 * @param string $connection Connection name.
	 *
	 * @return string
	 */
	public static function test_email( $connection ) {
		$inner  = self::p( __( 'Congratulations! This test email was delivered by ShivBodh Mail. If you are reading it, the connection below works.', 'shivbodh-mail' ) );
		$inner .= self::rows(
			array(
				__( 'Connection', 'shivbodh-mail' ) => $connection,
				__( 'Sent at', 'shivbodh-mail' )    => wp_date( 'j M Y, H:i:s T' ),
				__( 'Website', 'shivbodh-mail' )    => home_url( '/' ),
			)
		);
		$inner .= self::p( __( 'Tip: check that this email arrived in the inbox (not spam) and that "mailed-by" / "signed-by" show your own domain.', 'shivbodh-mail' ) );

		return self::layout( __( 'Test email from ShivBodh Mail', 'shivbodh-mail' ), $inner );
	}

	/**
	 * Weekly summary email.
	 *
	 * @param array $data Report data from Reports::summary().
	 *
	 * @return string
	 */
	public static function summary_email( array $data ) {
		$t = $data['totals'];
		$p = $data['previous'];

		$change = static function ( $now, $before ) {
			if ( $before <= 0 ) {
				return (string) $now;
			}
			$pct = round( ( $now - $before ) / $before * 100 );

			return sprintf( '%d (%s%d%%)', $now, $pct >= 0 ? '+' : '', $pct );
		};

		$inner  = self::p(
			sprintf(
				/* translators: 1: start date, 2: end date */
				__( 'Email delivery from %1$s to %2$s, compared with the week before.', 'shivbodh-mail' ),
				$data['from_label'],
				$data['to_label']
			)
		);
		$inner .= self::rows(
			array(
				__( 'Total emails', 'shivbodh-mail' )           => $change( $t['total'], $p['total'] ),
				__( 'Sent', 'shivbodh-mail' )                   => $change( $t['sent'], $p['sent'] ),
				__( 'Delivered (confirmed)', 'shivbodh-mail' )  => $change( $t['delivered'], $p['delivered'] ),
				__( 'Failed', 'shivbodh-mail' )                 => $change( $t['failed'], $p['failed'] ),
				__( 'Sent by a backup connection', 'shivbodh-mail' ) => (string) $t['failover'],
				__( 'Opened / clicked', 'shivbodh-mail' )       => $t['opened'] . ' / ' . $t['clicked'],
			)
		);

		if ( ! empty( $data['top'] ) ) {
			$inner .= '<p style="margin:18px 0 8px 0;font-weight:bold;">' . esc_html__( 'Most sent emails', 'shivbodh-mail' ) . '</p>';
			$rows   = array();
			foreach ( $data['top'] as $item ) {
				$rows[ $item['subject'] ] = sprintf(
					/* translators: 1: count, 2: failed */
					__( '%1$d sent, %2$d failed', 'shivbodh-mail' ),
					$item['total'],
					$item['failed']
				);
			}
			$inner .= self::rows( $rows );
		}

		if ( ! empty( $data['connections'] ) ) {
			$inner .= '<p style="margin:18px 0 8px 0;font-weight:bold;">' . esc_html__( 'Connections', 'shivbodh-mail' ) . '</p>';
			$rows   = array();
			foreach ( $data['connections'] as $item ) {
				$rows[ $item['name'] ] = sprintf(
					/* translators: 1: sent, 2: failed attempts */
					__( '%1$d sent, %2$d failed attempts', 'shivbodh-mail' ),
					$item['sent'],
					$item['failed']
				);
			}
			$inner .= self::rows( $rows );
		}

		$inner .= self::button( admin_url( 'admin.php?page=shivbodh-mail-reports' ), __( 'Open email reports', 'shivbodh-mail' ) );

		return self::layout( __( 'Weekly email summary', 'shivbodh-mail' ), $inner );
	}
}
