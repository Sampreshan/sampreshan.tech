<?php
/**
 * Statistics, charts data, the weekly summary email and the dashboard widget.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Report queries read the log tables only.
 */
final class Reports {

	/**
	 * Totals between two UTC datetimes.
	 *
	 * @param string $from UTC datetime.
	 * @param string $to   UTC datetime.
	 *
	 * @return array
	 */
	public static function totals( $from, $to ) {
		global $wpdb;

		$table = Log::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total,
					SUM(status IN ('sent','delivered','partial')) AS sent,
					SUM(status = 'delivered' OR delivered_at IS NOT NULL) AS delivered,
					SUM(status IN ('failed','bounced')) AS failed,
					SUM(status IN ('retrying','queued')) AS waiting,
					SUM(status = 'blocked') AS blocked,
					SUM(status IN ('sent','delivered') AND error IS NOT NULL AND error <> '') AS failover,
					SUM(opens > 0) AS opened,
					SUM(clicks > 0) AS clicked
				FROM {$table} WHERE created_at >= %s AND created_at < %s AND tag NOT LIKE %s",
				$from,
				$to,
				'shivbodh-mail:%'
			),
			ARRAY_A
		);

		$out = array();
		foreach ( array( 'total', 'sent', 'delivered', 'failed', 'waiting', 'blocked', 'failover', 'opened', 'clicked' ) as $key ) {
			$out[ $key ] = isset( $row[ $key ] ) ? (int) $row[ $key ] : 0;
		}

		return $out;
	}

	/**
	 * Per-day series in the site's timezone.
	 *
	 * @param int $days Days back.
	 *
	 * @return array list of [date, total, sent, failed, opened, clicked]
	 */
	public static function daily( $days ) {
		global $wpdb;

		$days   = max( 1, min( 365, (int) $days ) );
		$table  = Log::table();
		$offset = (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
		$since  = Log::now( -$days * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) AS day,
					COUNT(*) AS total,
					SUM(status IN ('sent','delivered','partial')) AS sent,
					SUM(status IN ('failed','bounced')) AS failed,
					SUM(opens > 0) AS opened,
					SUM(clicks > 0) AS clicked
				FROM {$table} WHERE created_at >= %s AND tag NOT LIKE %s GROUP BY day ORDER BY day ASC",
				$offset,
				$since,
				'shivbodh-mail:%'
			),
			ARRAY_A
		);

		$by_day = array();
		foreach ( (array) $rows as $row ) {
			$by_day[ $row['day'] ] = $row;
		}

		$out = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$day   = wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
			$row   = isset( $by_day[ $day ] ) ? $by_day[ $day ] : array();
			$out[] = array(
				'day'     => $day,
				'total'   => isset( $row['total'] ) ? (int) $row['total'] : 0,
				'sent'    => isset( $row['sent'] ) ? (int) $row['sent'] : 0,
				'failed'  => isset( $row['failed'] ) ? (int) $row['failed'] : 0,
				'opened'  => isset( $row['opened'] ) ? (int) $row['opened'] : 0,
				'clicked' => isset( $row['clicked'] ) ? (int) $row['clicked'] : 0,
			);
		}

		return $out;
	}

	/**
	 * Most frequent subjects.
	 *
	 * @param string $from  UTC datetime.
	 * @param string $to    UTC datetime.
	 * @param int    $limit Rows.
	 *
	 * @return array
	 */
	public static function top_subjects( $from, $to, $limit = 5 ) {
		global $wpdb;

		$table = Log::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT LEFT(subject, 120) AS subject, COUNT(*) AS total, SUM(status IN ('failed','bounced')) AS failed, SUM(opens > 0) AS opened, SUM(clicks > 0) AS clicked
				FROM {$table} WHERE created_at >= %s AND created_at < %s AND tag NOT LIKE %s AND is_sensitive = 0
				GROUP BY LEFT(subject, 120) ORDER BY total DESC LIMIT %d",
				$from,
				$to,
				'shivbodh-mail:%',
				max( 1, (int) $limit )
			),
			ARRAY_A
		);

		return array_map(
			static function ( $row ) {
				return array(
					'subject' => (string) $row['subject'],
					'total'   => (int) $row['total'],
					'failed'  => (int) $row['failed'],
					'opened'  => (int) $row['opened'],
					'clicked' => (int) $row['clicked'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Per-connection numbers (from attempts).
	 *
	 * @param string $from UTC datetime.
	 * @param string $to   UTC datetime.
	 *
	 * @return array
	 */
	public static function connections( $from, $to ) {
		global $wpdb;

		$table = Log::attempts_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT connection_id, SUM(ok = 1) AS sent, SUM(ok = 0 AND message NOT LIKE %s) AS failed, ROUND(AVG(CASE WHEN ok = 1 THEN duration_ms END)) AS avg_ms
				FROM {$table} WHERE created_at >= %s AND created_at < %s GROUP BY connection_id ORDER BY sent DESC",
				'skipped:%',
				$from,
				$to
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$connection = Connections::get( $row['connection_id'] );
			$out[]      = array(
				'id'     => (string) $row['connection_id'],
				'name'   => $connection ? $connection->name() : ( '__default' === $row['connection_id'] ? __( 'WordPress default (PHP mail)', 'shivbodh-mail' ) : (string) $row['connection_id'] ),
				'sent'   => (int) $row['sent'],
				'failed' => (int) $row['failed'],
				'avg_ms' => (int) $row['avg_ms'],
			);
		}

		return $out;
	}

	/**
	 * Per-source numbers.
	 *
	 * @param string $from UTC datetime.
	 * @param string $to   UTC datetime.
	 *
	 * @return array
	 */
	public static function sources( $from, $to ) {
		global $wpdb;

		$table = Log::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source, COUNT(*) AS total, SUM(status IN ('failed','bounced')) AS failed FROM {$table}
				WHERE created_at >= %s AND created_at < %s AND tag NOT LIKE %s GROUP BY source ORDER BY total DESC LIMIT 20",
				$from,
				$to,
				'shivbodh-mail:%'
			),
			ARRAY_A
		);

		return array_map(
			static function ( $row ) {
				return array(
					'source' => (string) $row['source'],
					'name'   => Initiator::source_name( (string) $row['source'] ),
					'total'  => (int) $row['total'],
					'failed' => (int) $row['failed'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Most common errors.
	 *
	 * @param string $from UTC datetime.
	 * @param int    $limit Rows.
	 *
	 * @return array
	 */
	public static function top_errors( $from, $limit = 8 ) {
		global $wpdb;

		$table = Log::attempts_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT connection_id, LEFT(message, 200) AS message, COUNT(*) AS n, MAX(created_at) AS last_at FROM {$table}
				WHERE ok = 0 AND created_at >= %s AND message NOT LIKE %s GROUP BY connection_id, LEFT(message, 200) ORDER BY n DESC LIMIT %d",
				$from,
				'skipped:%',
				max( 1, (int) $limit )
			),
			ARRAY_A
		);

		return (array) $rows;
	}

	/**
	 * Data for the weekly summary.
	 *
	 * @return array
	 */
	public static function summary() {
		// "+1 s" so that emails logged in the current second are included.
		$to      = Log::now( 1 );
		$from    = Log::now( -7 * DAY_IN_SECONDS );
		$prev    = Log::now( -14 * DAY_IN_SECONDS );
		$totals  = self::totals( $from, $to );
		$before  = self::totals( $prev, $from );

		return array(
			'totals'      => $totals,
			'previous'    => $before,
			'top'         => self::top_subjects( $from, $to, 5 ),
			'connections' => self::connections( $from, $to ),
			'from_label'  => wp_date( 'j M', time() - 7 * DAY_IN_SECONDS ),
			'to_label'    => wp_date( 'j M Y' ),
		);
	}

	/**
	 * Send the weekly summary (cron).
	 *
	 * @param bool $force Send even when disabled (preview from the admin).
	 *
	 * @return bool
	 */
	public static function send_summary( $force = false ) {
		if ( ! $force && ( ! Settings::get( 'summary.enabled', true ) || ( defined( 'SBM_SUMMARY_DISABLED' ) && SBM_SUMMARY_DISABLED ) ) ) {
			return false;
		}

		$data = self::summary();

		if ( ! $force && 0 === $data['totals']['total'] ) {
			return false;
		}

		$to = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) Settings::get( 'summary.to', '' ) ) ) ) );
		if ( ! $to ) {
			$to = array( get_option( 'admin_email' ) );
		}

		$message          = new Message();
		$message->to      = array_map(
			static function ( $email ) {
				return array( $email, '' );
			},
			$to
		);
		$message->subject = sprintf(
			/* translators: %s: site name */
			__( 'Weekly email summary — %s', 'shivbodh-mail' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		$message->html         = Templates::summary_email( $data );
		$message->text         = Text::from_html( $message->html );
		$message->content_type = 'text/html';

		$from                = sanitize_email( (string) Settings::get( 'from_email', '' ) );
		$message->from_email = '' !== $from ? $from : Engine::wp_default_from();
		$message->from_name  = (string) Settings::get( 'from_name', get_bloginfo( 'name' ) );

		return Engine::instance()->send_message(
			$message,
			array(
				'source' => 'shivbodh-mail',
				'tag'    => 'shivbodh-mail:summary',
			)
		);
	}
}
