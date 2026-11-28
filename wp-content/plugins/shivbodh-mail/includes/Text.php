<?php
/**
 * HTML to plain text conversion for the text/plain alternative part.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Small, dependency-free converter. Keeps link targets and list/line structure.
 */
final class Text {

	/**
	 * Convert.
	 *
	 * @param string $html HTML.
	 *
	 * @return string
	 */
	public static function from_html( $html ) {
		$html = (string) $html;

		if ( '' === trim( $html ) ) {
			return '';
		}

		// Drop non-content blocks.
		$html = preg_replace( '#<(head|style|script|title|noscript)\b[^>]*>.*?</\1\s*>#is', '', $html );
		$html = preg_replace( '#<!--.*?-->#s', '', $html );

		// Links: "text (url)" unless the text already is the url.
		$html = preg_replace_callback(
			'#<a\b[^>]*href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a\s*>#is',
			static function ( $m ) {
				$url  = html_entity_decode( trim( $m[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$text = trim( wp_strip_all_tags( $m[3] ) );

				if ( '' === $url || 0 === stripos( $url, 'mailto:' ) || 0 === strpos( $url, '#' ) ) {
					return $m[3];
				}

				if ( '' === $text || false !== strpos( $url, $text ) ) {
					return ' ' . $url . ' ';
				}

				return $text . ' ( ' . $url . ' )';
			},
			$html
		);

		$html = preg_replace( '#<br\s*/?>#i', "\n", $html );
		$html = preg_replace( '#<li\b[^>]*>#i', "\n- ", $html );
		$html = preg_replace( '#</(p|div|h[1-6]|tr|table|ul|ol|li|blockquote|section|article|header|footer)\s*>#i', "\n", $html );
		$html = preg_replace( '#<(p|div|h[1-6]|tr|table|blockquote|section|article)\b[^>]*>#i', "\n", $html );
		$html = preg_replace( '#</t[dh]\s*>#i', ' ', $html );

		$text = wp_strip_all_tags( $html );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\xc2\xa0", ' ', $text );

		$lines = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$lines[] = trim( preg_replace( '/[ \t]+/', ' ', $line ) );
		}

		$text = preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) );

		return trim( $text );
	}
}
