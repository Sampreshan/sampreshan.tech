<?php
/**
 * Open and click tracking.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Off by default. Never applied to sensitive emails (login codes, password resets).
 * Tracking URLs are signed; click redirects only go to URLs stored for that email,
 * so they cannot be abused as an open redirect.
 */
final class Tracking {

	/**
	 * Should this email be tracked?
	 *
	 * @param array   $ctx     Context.
	 * @param Message $message Message.
	 *
	 * @return bool
	 */
	public static function enabled_for( array $ctx, Message $message ) {
		if ( ! Settings::get( 'tracking.opens', false ) && ! Settings::get( 'tracking.clicks', false ) ) {
			return false;
		}

		if ( ! $message->is_html() || $message->raw_multipart || ! empty( $ctx['sensitive'] ) || ! empty( $ctx['is_test'] ) || ! empty( $ctx['is_alert'] ) ) {
			return false;
		}

		/**
		 * Filter whether an email is tracked.
		 *
		 * @param bool    $track   Track.
		 * @param Message $message Message.
		 * @param array   $ctx     Context.
		 */
		return (bool) apply_filters( 'sbm_track_email', true, $message, $ctx );
	}

	/**
	 * Add the open pixel and rewrite links.
	 *
	 * @param int    $log_id Log id.
	 * @param string $html   HTML.
	 *
	 * @return string
	 */
	public static function inject( $log_id, $html ) {
		$links = array();

		if ( Settings::get( 'tracking.clicks', false ) ) {
			$html = preg_replace_callback(
				'#<a\b([^>]*?)\bhref\s*=\s*(["\'])(https?://[^"\']+)\2([^>]*)>#i',
				static function ( $m ) use ( $log_id, &$links ) {
					$attrs = $m[1] . ' ' . $m[4];
					$url   = html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' );

					if ( false !== stripos( $attrs, 'data-sbm-notrack' ) || preg_match( '/unsubscribe|optout|opt-out/i', $url ) ) {
						return $m[0];
					}

					$index           = count( $links );
					$links[ $index ] = $url;
					$tracked         = add_query_arg( 'sbm_c', $log_id . '.' . $index . '.' . Crypto::sign( 'c' . $log_id . '.' . $index, 16 ), home_url( '/' ) );

					return '<a' . $m[1] . 'href=' . $m[2] . esc_url( $tracked ) . $m[2] . $m[4] . '>';
				},
				$html
			);
		}

		if ( Settings::get( 'tracking.opens', false ) ) {
			$pixel = '<img src="' . esc_url( add_query_arg( 'sbm_o', $log_id . '.' . Crypto::sign( 'o' . $log_id, 16 ), home_url( '/' ) ) ) . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;margin:0;padding:0;" />';

			if ( false !== stripos( $html, '</body>' ) ) {
				$html = preg_replace( '#</body>#i', $pixel . '</body>', $html, 1 );
			} else {
				$html .= $pixel;
			}
		}

		if ( $links ) {
			Log::update( $log_id, array( 'links' => wp_json_encode( $links ) ) );
		}

		return $html;
	}

	/**
	 * Handle tracking requests (runs early on "init").
	 */
	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- signed public tracking URLs.
		if ( isset( $_GET['sbm_o'] ) ) {
			self::open( sanitize_text_field( wp_unslash( $_GET['sbm_o'] ) ) );
		} elseif ( isset( $_GET['sbm_c'] ) ) {
			self::click( sanitize_text_field( wp_unslash( $_GET['sbm_c'] ) ) );
		}
		// phpcs:enable
	}

	/**
	 * No caching for tracking responses.
	 */
	private static function no_cache() {
		do_action( 'litespeed_control_set_nocache', 'shivbodh-mail tracking' );
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}

	/**
	 * Open pixel.
	 *
	 * @param string $token Token "id.sig".
	 */
	private static function open( $token ) {
		global $wpdb;

		$parts = explode( '.', $token );

		if ( 2 === count( $parts ) && ctype_digit( $parts[0] ) && Crypto::verify( 'o' . $parts[0], $parts[1], 16 ) ) {
			$id    = (int) $parts[0];
			$table = Log::table();

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET opens = opens + 1, opened_at = COALESCE(opened_at, %s) WHERE id = %d", Log::now(), $id ) );

			if ( 1 === (int) $wpdb->rows_affected ) {
				$row = Log::get( $id );
				if ( $row && 1 === (int) $row->opens ) {
					Log::event( 'opened', __( 'Email opened', 'shivbodh-mail' ), $id, (string) $row->connection_id );
				}
			}
		}

		self::no_cache();
		header( 'Content-Type: image/gif' );
		echo base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		exit;
	}

	/**
	 * Click redirect.
	 *
	 * @param string $token Token "id.index.sig".
	 */
	private static function click( $token ) {
		global $wpdb;

		$parts = explode( '.', $token );
		$url   = '';

		if ( 3 === count( $parts ) && ctype_digit( $parts[0] ) && ctype_digit( $parts[1] ) && Crypto::verify( 'c' . $parts[0] . '.' . $parts[1], $parts[2], 16 ) ) {
			$id  = (int) $parts[0];
			$row = Log::get( $id );

			if ( $row ) {
				$links = json_decode( (string) $row->links, true );
				$index = (int) $parts[1];

				if ( is_array( $links ) && isset( $links[ $index ] ) && preg_match( '#^https?://#i', $links[ $index ] ) ) {
					$url   = $links[ $index ];
					$table = Log::table();

					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET clicks = clicks + 1, clicked_at = COALESCE(clicked_at, %s), opens = GREATEST(opens, 1), opened_at = COALESCE(opened_at, %s) WHERE id = %d", Log::now(), Log::now(), $id ) );

					if ( 0 === (int) $row->clicks ) {
						Log::event( 'clicked', $url, $id, (string) $row->connection_id );
					}
				}
			}
		}

		self::no_cache();

		if ( '' === $url ) {
			wp_safe_redirect( home_url( '/' ), 302 );
			exit;
		}

		// The target was stored by us when the email was sent; it is not taken from the request.
		wp_redirect( $url, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}
}
