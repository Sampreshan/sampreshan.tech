<?php
/**
 * Retry queue and background ("optimized") sending.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Emails that could not be delivered are kept with a snapshot and retried with
 * growing delays. Runs on WP-Cron (or the server cron that calls wp-cron.php).
 */
final class Queue {

	const HOOK      = 'sbm_queue_run';
	const LOCK      = 'sbm_queue_lock';
	const LOCK_TTL  = 300;
	const BATCH     = 30;
	const TIME_LIMIT = 40;

	/**
	 * Delays in seconds after round 1, 2, 3...
	 *
	 * @var int[]
	 */
	const BACKOFF = array( 60, 300, 900, 1800, 3600, 7200, 14400, 28800, 43200, 86400 );

	/**
	 * Delay after a failed round.
	 *
	 * @param int $round Rounds done so far (1 = first attempt).
	 *
	 * @return int
	 */
	public static function backoff( $round ) {
		$index = max( 0, min( count( self::BACKOFF ) - 1, (int) $round - 1 ) );

		/**
		 * Filter the retry delay.
		 *
		 * @param int $seconds Delay.
		 * @param int $round   Round.
		 */
		return (int) apply_filters( 'sbm_retry_delay', self::BACKOFF[ $index ], (int) $round );
	}

	/**
	 * Make sure a queue run happens at (or soon after) a time.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function schedule( $timestamp ) {
		$timestamp = max( time(), (int) $timestamp );
		$bucket    = (int) ( ceil( $timestamp / 60 ) * 60 );

		if ( ! wp_next_scheduled( self::HOOK, array( $bucket ) ) ) {
			wp_schedule_single_event( $bucket, self::HOOK, array( $bucket ) );
		}
	}

	/**
	 * Put a stored email into the background queue.
	 *
	 * @param int $log_id Log id.
	 */
	public static function defer( $log_id ) {
		Log::update(
			$log_id,
			array(
				'status'          => Log::STATUS_QUEUED,
				'next_attempt_at' => Log::now(),
			)
		);

		self::schedule( time() );
	}

	/**
	 * Process due emails.
	 *
	 * @param int $limit Max emails.
	 *
	 * @return array processed, sent, failed
	 */
	public static function run( $limit = self::BATCH ) {
		global $wpdb;

		$stats = array(
			'processed' => 0,
			'sent'      => 0,
			'waiting'   => 0,
		);

		if ( ! self::lock() ) {
			return $stats;
		}

		$start = time();

		try {
			self::recover_stuck();

			$table = Log::table();

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status IN ('retrying','queued') AND next_attempt_at <= %s ORDER BY next_attempt_at ASC, id ASC LIMIT %d", Log::now(), max( 1, (int) $limit ) ) );

			foreach ( (array) $ids as $id ) {
				if ( time() - $start > self::TIME_LIMIT ) {
					break;
				}

				$outcome = self::process( (int) $id );
				++$stats['processed'];

				if ( 'sent' === $outcome ) {
					++$stats['sent'];
				} elseif ( 'waiting' === $outcome ) {
					++$stats['waiting'];
				}
			}

			// Anything still due (big backlog) gets another run soon.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$next = $wpdb->get_var( "SELECT MIN(next_attempt_at) FROM {$table} WHERE status IN ('retrying','queued')" );
			if ( $next ) {
				self::schedule( strtotime( $next . ' UTC' ) );
			}
		} finally {
			self::unlock();
		}

		return $stats;
	}

	/**
	 * Send one queued email now.
	 *
	 * @param int $id Log id.
	 *
	 * @return string sent|waiting|failed|skipped
	 */
	public static function process( $id ) {
		$row = Log::get( $id );

		if ( ! $row || ! in_array( $row->status, array( Log::STATUS_RETRYING, Log::STATUS_QUEUED ), true ) ) {
			return 'skipped';
		}

		$data = json_decode( (string) $row->snapshot, true );

		if ( ! is_array( $data ) ) {
			Log::update(
				$id,
				array(
					'status'          => Log::STATUS_FAILED,
					'next_attempt_at' => null,
					'error'           => __( 'The stored copy of this email is missing, so it cannot be retried.', 'shivbodh-mail' ),
					'error_class'     => Result::CONTENT,
				)
			);

			return 'failed';
		}

		// Claim the row so a parallel run does not send it twice.
		Log::update( $id, array( 'status' => Log::STATUS_SENDING ) );

		$message = Message::from_array( $data );
		$ok      = Engine::instance()->send_message(
			$message,
			array(
				'log_id'     => (int) $row->id,
				'round'      => (int) $row->attempts,
				'from_queue' => true,
				'source'     => (string) $row->source,
				'tag'        => (string) $row->tag,
				'file'       => (string) $row->source_file,
				'sensitive'  => (bool) $row->is_sensitive,
				'parent_id'  => (int) $row->parent_id,
			)
		);

		$after = Log::get( $id );
		if ( $after && Log::STATUS_SENDING === $after->status ) {
			// Should not happen; never leave a row claimed.
			Log::update(
				$id,
				array(
					'status'          => $ok ? Log::STATUS_SENT : Log::STATUS_FAILED,
					'next_attempt_at' => null,
				)
			);
		}

		if ( $after && Log::STATUS_SENT === $after->status ) {
			return 'sent';
		}

		return $after && Log::STATUS_RETRYING === $after->status ? 'waiting' : 'failed';
	}

	/**
	 * Rows left in "sending" by a crashed request.
	 */
	private static function recover_stuck() {
		global $wpdb;

		$table = Log::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, snapshot FROM {$table} WHERE status = 'sending' AND updated_at < %s LIMIT 100", Log::now( -15 * MINUTE_IN_SECONDS ) ) );

		foreach ( (array) $rows as $row ) {
			if ( ! empty( $row->snapshot ) ) {
				// It was a queued email: try again.
				Log::update(
					(int) $row->id,
					array(
						'status'          => Log::STATUS_RETRYING,
						'next_attempt_at' => Log::now(),
					)
				);
			} else {
				Log::update(
					(int) $row->id,
					array(
						'status'      => Log::STATUS_FAILED,
						'error'       => __( 'Sending was interrupted (the request ended before a result). The email may or may not have been sent.', 'shivbodh-mail' ),
						'error_class' => Result::TRANSIENT,
					)
				);
			}
		}
	}

	/**
	 * Emails waiting for a retry.
	 *
	 * @return array count, oldest (UTC datetime or null), next (UTC datetime or null)
	 */
	public static function status() {
		global $wpdb;

		$table = Log::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( "SELECT COUNT(*) AS n, MIN(created_at) AS oldest, MIN(next_attempt_at) AS next_at FROM {$table} WHERE status IN ('retrying','queued')" );

		return array(
			'count'  => $row ? (int) $row->n : 0,
			'oldest' => $row ? $row->oldest : null,
			'next'   => $row ? $row->next_at : null,
		);
	}

	/**
	 * Retry an email now (from the log screen).
	 *
	 * @param int $id Log id.
	 *
	 * @return string
	 */
	public static function retry_now( $id ) {
		Log::update(
			$id,
			array(
				'status'          => Log::STATUS_RETRYING,
				'next_attempt_at' => Log::now(),
			)
		);

		return self::process( $id );
	}

	/**
	 * Take the queue lock.
	 *
	 * @return bool
	 */
	private static function lock() {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}

		$since = (int) get_option( self::LOCK, 0 );

		if ( $since && time() - $since < self::LOCK_TTL ) {
			return false;
		}

		// Stale lock from a crashed run.
		update_option( self::LOCK, time(), false );

		return true;
	}

	/**
	 * Release the lock.
	 */
	private static function unlock() {
		delete_option( self::LOCK );
	}
}
