<?php
/**
 * Email log, delivery attempts and events (database layer).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Three tables:
 * - sbm_log       one row per email (status, content, source, tracking, retry state)
 * - sbm_attempts  one row per delivery attempt (connection, result, timing)
 * - sbm_events    delivery events from providers and plugin events (errors, OAuth, queue)
 */
final class Log {

	const STATUS_SENDING   = 'sending';
	const STATUS_SENT      = 'sent';
	const STATUS_DELIVERED = 'delivered';
	const STATUS_RETRYING  = 'retrying';
	const STATUS_QUEUED    = 'queued';
	const STATUS_FAILED    = 'failed';
	const STATUS_PARTIAL   = 'partial';
	const STATUS_BLOCKED   = 'blocked';
	const STATUS_BOUNCED   = 'bounced';

	/** Longest body we keep (bytes). */
	const MAX_BODY = 1048576;

	/** @var bool */
	private static $installing = false;

	/**
	 * Table names.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'sbm_log';
	}

	/**
	 * Attempts table.
	 *
	 * @return string
	 */
	public static function attempts_table() {
		global $wpdb;

		return $wpdb->prefix . 'sbm_attempts';
	}

	/**
	 * Events table.
	 *
	 * @return string
	 */
	public static function events_table() {
		global $wpdb;

		return $wpdb->prefix . 'sbm_events';
	}

	/**
	 * Create or update tables.
	 */
	public static function install() {
		global $wpdb;

		if ( self::$installing ) {
			return;
		}
		self::$installing = true;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$log     = self::table();
		$att     = self::attempts_table();
		$evt     = self::events_table();

		dbDelta(
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'sending',
  message_id varchar(255) NOT NULL DEFAULT '',
  subject text NULL,
  from_email varchar(255) NOT NULL DEFAULT '',
  from_name varchar(255) NOT NULL DEFAULT '',
  to_display varchar(512) NOT NULL DEFAULT '',
  recipients text NULL,
  reply_to text NULL,
  content_type varchar(80) NOT NULL DEFAULT '',
  headers longtext NULL,
  body_html longtext NULL,
  body_text longtext NULL,
  attachments text NULL,
  snapshot longtext NULL,
  source varchar(191) NOT NULL DEFAULT '',
  source_file varchar(255) NOT NULL DEFAULT '',
  tag varchar(191) NOT NULL DEFAULT '',
  is_sensitive tinyint(1) NOT NULL DEFAULT 0,
  connection_id varchar(64) NOT NULL DEFAULT '',
  mailer varchar(40) NOT NULL DEFAULT '',
  provider_id varchar(255) NOT NULL DEFAULT '',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  next_attempt_at datetime NULL,
  error text NULL,
  error_class varchar(20) NOT NULL DEFAULT '',
  parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  links text NULL,
  opens int(10) unsigned NOT NULL DEFAULT 0,
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  opened_at datetime NULL,
  clicked_at datetime NULL,
  delivered_at datetime NULL,
  PRIMARY KEY  (id),
  KEY status_next (status,next_attempt_at),
  KEY created_at (created_at),
  KEY connection_created (connection_id,created_at),
  KEY provider_id (provider_id(64)),
  KEY message_id (message_id(64)),
  KEY source (source(64))
) {$charset};

CREATE TABLE {$att} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  log_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  connection_id varchar(64) NOT NULL DEFAULT '',
  mailer varchar(40) NOT NULL DEFAULT '',
  ok tinyint(1) NOT NULL DEFAULT 0,
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  code varchar(80) NOT NULL DEFAULT '',
  error_class varchar(20) NOT NULL DEFAULT '',
  message text NULL,
  transcript text NULL,
  PRIMARY KEY  (id),
  KEY log_id (log_id),
  KEY connection_time (connection_id,created_at),
  KEY created_at (created_at)
) {$charset};

CREATE TABLE {$evt} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  log_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(40) NOT NULL DEFAULT '',
  connection_id varchar(64) NOT NULL DEFAULT '',
  message text NULL,
  data text NULL,
  PRIMARY KEY  (id),
  KEY log_id (log_id),
  KEY type_time (type,created_at),
  KEY created_at (created_at)
) {$charset};"
		);

		// Only remember the schema version when the tables really exist, so a failed
		// install is retried on the next request instead of being skipped forever.
		if ( self::exists() ) {
			update_option( 'sbm_db_version', SBM_DB_VERSION, false );
		}

		self::$installing = false;
	}

	/**
	 * Install when the schema is missing or old.
	 */
	public static function maybe_install() {
		if ( (int) get_option( 'sbm_db_version', 0 ) < SBM_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Current UTC time for the database.
	 *
	 * @param int $offset Seconds to add.
	 *
	 * @return string
	 */
	public static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $offset );
	}

	/**
	 * Insert a new log row for a message.
	 *
	 * @param Message $message Message.
	 * @param array   $ctx     Context (source, tag, file, sensitive, parent_id).
	 * @param string  $status  Initial status.
	 *
	 * @return int Row id (0 when logging failed; sending continues regardless).
	 */
	public static function insert( Message $message, array $ctx, $status = self::STATUS_SENDING ) {
		global $wpdb;

		self::maybe_install();

		$store = self::should_store_content( $ctx );
		$row   = array(
			'created_at'   => self::now(),
			'updated_at'   => self::now(),
			'status'       => $status,
			'message_id'   => substr( $message->message_id, 0, 255 ),
			'subject'      => $message->subject,
			'from_email'   => substr( $message->from_email, 0, 255 ),
			'from_name'    => substr( $message->from_name, 0, 255 ),
			'to_display'   => self::to_display( $message ),
			'recipients'   => wp_json_encode(
				array(
					'to'  => $message->to,
					'cc'  => $message->cc,
					'bcc' => $message->bcc,
				)
			),
			'reply_to'     => wp_json_encode( $message->reply_to ),
			'content_type' => substr( $message->content_type, 0, 80 ),
			'headers'      => wp_json_encode( $message->headers ),
			'body_html'    => $store ? self::cap( $message->html ) : null,
			'body_text'    => $store ? self::cap( $message->text ) : null,
			'attachments'  => wp_json_encode( self::attachment_meta( $message ) ),
			'source'       => isset( $ctx['source'] ) ? substr( (string) $ctx['source'], 0, 191 ) : '',
			'source_file'  => isset( $ctx['file'] ) ? substr( (string) $ctx['file'], 0, 255 ) : '',
			'tag'          => isset( $ctx['tag'] ) ? substr( (string) $ctx['tag'], 0, 191 ) : '',
			'is_sensitive' => empty( $ctx['sensitive'] ) ? 0 : 1,
			'parent_id'    => isset( $ctx['parent_id'] ) ? (int) $ctx['parent_id'] : 0,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert( self::table(), $row );

		if ( false === $ok ) {
			// The table may be missing (restored database, manual drop): create once and retry.
			self::install();
			$ok = $wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}

		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Keep content for this email?
	 *
	 * @param array $ctx Context.
	 *
	 * @return bool
	 */
	public static function should_store_content( array $ctx ) {
		if ( ! Settings::get( 'log.store_content', true ) || ! empty( $ctx['sensitive'] ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Update fields of a row.
	 *
	 * @param int   $id     Row id.
	 * @param array $fields Fields.
	 */
	public static function update( $id, array $fields ) {
		global $wpdb;

		if ( ! $id ) {
			return;
		}

		$fields['updated_at'] = self::now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Record one delivery attempt.
	 *
	 * @param int        $log_id     Log id.
	 * @param Connection $connection Connection.
	 * @param Result     $result     Result.
	 * @param bool       $transcript Keep the SMTP transcript.
	 */
	public static function attempt( $log_id, Connection $connection, Result $result, $transcript = false ) {
		global $wpdb;

		self::maybe_install();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			self::attempts_table(),
			array(
				'log_id'        => (int) $log_id,
				'created_at'    => self::now(),
				'connection_id' => substr( $connection->id, 0, 64 ),
				'mailer'        => substr( $connection->mailer, 0, 40 ),
				'ok'            => $result->ok ? 1 : 0,
				'duration_ms'   => max( 0, (int) $result->duration_ms ),
				'code'          => substr( $result->http_status ? $result->http_status . ( '' !== $result->code ? ' ' . $result->code : '' ) : $result->code, 0, 80 ),
				'error_class'   => $result->ok ? '' : substr( $result->class, 0, 20 ),
				'message'       => $result->ok ? ( '' !== $result->provider_id ? 'id ' . $result->provider_id : $result->message ) : ( '' !== $result->skipped ? 'skipped: ' . $result->skipped : $result->summary() ),
				'transcript'    => $transcript && '' !== $result->transcript ? substr( $result->transcript, 0, 20000 ) : null,
			)
		);
	}

	/**
	 * Record an event.
	 *
	 * @param string $type          Event type (error, delivered, bounced, complaint, opened, clicked, oauth, queue, alert...).
	 * @param string $message       Message.
	 * @param int    $log_id        Related email.
	 * @param string $connection_id Related connection.
	 * @param array  $data          Extra data.
	 */
	public static function event( $type, $message, $log_id = 0, $connection_id = '', array $data = array() ) {
		global $wpdb;

		self::maybe_install();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			self::events_table(),
			array(
				'created_at'    => self::now(),
				'log_id'        => (int) $log_id,
				'type'          => substr( sanitize_key( $type ), 0, 40 ),
				'connection_id' => substr( (string) $connection_id, 0, 64 ),
				'message'       => Result::clean( $message ),
				'data'          => $data ? wp_json_encode( $data ) : null,
			)
		);
	}

	/**
	 * One row.
	 *
	 * @param int $id Id.
	 *
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ) );
	}

	/**
	 * Attempts of a row.
	 *
	 * @param int $id Log id.
	 *
	 * @return array
	 */
	public static function attempts( $id ) {
		global $wpdb;

		$table = self::attempts_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE log_id = %d ORDER BY id ASC", (int) $id ) );
	}

	/**
	 * Events of a row.
	 *
	 * @param int $id Log id.
	 *
	 * @return array
	 */
	public static function events_for( $id ) {
		global $wpdb;

		$table = self::events_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE log_id = %d ORDER BY id ASC", (int) $id ) );
	}

	/**
	 * Query rows for the log screen and exports.
	 *
	 * @param array $args status, connection, source, search, from (Y-m-d), to (Y-m-d), page, per_page, ids.
	 *
	 * @return array rows, total
	 */
	public static function query( array $args ) {
		global $wpdb;

		$table  = self::table();
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['status'] ) ) {
			$statuses = array_filter( array_map( 'sanitize_key', (array) $args['status'] ) );
			if ( $statuses ) {
				$where[] = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
				$params  = array_merge( $params, $statuses );
			}
		}
		if ( ! empty( $args['connection'] ) ) {
			$where[]  = 'connection_id = %s';
			$params[] = (string) $args['connection'];
		}
		if ( ! empty( $args['source'] ) ) {
			$where[]  = 'source = %s';
			$params[] = (string) $args['source'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(subject LIKE %s OR to_display LIKE %s OR recipients LIKE %s OR from_email LIKE %s OR provider_id LIKE %s)';
			$params   = array_merge( $params, array( $like, $like, $like, $like, $like ) );
		}
		if ( ! empty( $args['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $args['from'] ) ) {
			$where[]  = 'created_at >= %s';
			$params[] = get_gmt_from_date( $args['from'] . ' 00:00:00' );
		}
		if ( ! empty( $args['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $args['to'] ) ) {
			$where[]  = 'created_at <= %s';
			$params[] = get_gmt_from_date( $args['to'] . ' 23:59:59' );
		}
		if ( ! empty( $args['ids'] ) ) {
			$ids     = array_map( 'absint', (array) $args['ids'] );
			$where[] = 'id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$params  = array_merge( $params, $ids );
		}

		$sql_where = implode( ' AND ', $where );
		$per_page  = isset( $args['per_page'] ) ? max( 1, min( 5000, (int) $args['per_page'] ) ) : 25;
		$page      = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$offset    = ( $page - 1 ) * $per_page;
		$columns   = isset( $args['columns'] ) ? $args['columns'] : 'id, created_at, updated_at, status, subject, from_email, from_name, to_display, source, tag, is_sensitive, connection_id, mailer, provider_id, attempts, next_attempt_at, error, error_class, opens, clicks, parent_id, attachments';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$rows_sql  = "SELECT {$columns} FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d";

		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );
		$rows  = $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( $params, array( $per_page, $offset ) ) ) );
		// phpcs:enable

		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Delete rows (and their attempts, events and stored files).
	 *
	 * @param int[] $ids Ids.
	 *
	 * @return int Deleted count.
	 */
	public static function delete( array $ids ) {
		global $wpdb;

		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return 0;
		}

		foreach ( $ids as $id ) {
			Storage::remove( $id );
		}

		$in = implode( ',', $ids );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = (int) $wpdb->query( 'DELETE FROM ' . self::table() . " WHERE id IN ({$in})" );
		$wpdb->query( 'DELETE FROM ' . self::attempts_table() . " WHERE log_id IN ({$in})" );
		$wpdb->query( 'DELETE FROM ' . self::events_table() . " WHERE log_id IN ({$in})" );
		// phpcs:enable

		return $deleted;
	}

	/**
	 * Retention: drop old rows, then strip old content.
	 *
	 * @return array rows, content
	 */
	public static function purge() {
		global $wpdb;

		$days         = max( 1, (int) Settings::get( 'log.retention_days', 90 ) );
		$content_days = max( 1, (int) Settings::get( 'log.content_days', 30 ) );
		$cutoff       = self::now( -$days * DAY_IN_SECONDS );
		$content_cut  = self::now( -$content_days * DAY_IN_SECONDS );
		$table        = self::table();
		$removed      = 0;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		do {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE created_at < %s AND status NOT IN ('retrying','queued','sending') LIMIT 500", $cutoff ) );
			if ( $ids ) {
				$removed += self::delete( $ids );
			}
		} while ( count( $ids ) === 500 );

		$strip_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE created_at < %s AND status NOT IN ('retrying','queued','sending') AND (body_html IS NOT NULL OR body_text IS NOT NULL OR snapshot IS NOT NULL OR attachments LIKE %s)",
				$content_cut,
				'%"file"%'
			)
		);

		foreach ( (array) $strip_ids as $strip_id ) {
			Storage::remove( (int) $strip_id );
		}

		$stripped = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET body_html = NULL, body_text = NULL, snapshot = NULL WHERE created_at < %s AND status NOT IN ('retrying','queued','sending') AND (body_html IS NOT NULL OR body_text IS NOT NULL OR snapshot IS NOT NULL)",
				$content_cut
			)
		);

		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::events_table() . ' WHERE log_id = 0 AND created_at < %s', $cutoff ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::attempts_table() . ' WHERE log_id = 0 AND created_at < %s', $cutoff ) );
		// phpcs:enable

		return array(
			'rows'    => $removed,
			'content' => $stripped,
		);
	}

	/**
	 * First recipients for list display.
	 *
	 * @param Message $message Message.
	 *
	 * @return string
	 */
	private static function to_display( Message $message ) {
		$list = wp_list_pluck( $message->to, 0 );

		if ( ! $list ) {
			$list = array_merge( wp_list_pluck( $message->cc, 0 ), wp_list_pluck( $message->bcc, 0 ) );
		}

		$text = implode( ', ', $list );

		return strlen( $text ) > 500 ? substr( $text, 0, 497 ) . '...' : $text;
	}

	/**
	 * Attachment metadata (no content). "file" points at a stored copy when one exists.
	 *
	 * @param Message $message Message.
	 *
	 * @return array
	 */
	public static function attachment_meta( Message $message ) {
		$out = array();

		foreach ( $message->attachments as $att ) {
			$size = null !== $att['content'] ? strlen( $att['content'] ) : ( '' !== $att['path'] && is_readable( $att['path'] ) ? (int) filesize( $att['path'] ) : 0 );

			$item = array(
				'name'   => $att['name'],
				'type'   => Message::attachment_type( $att ),
				'size'   => $size,
				'inline' => 'inline' === $att['disposition'],
				'cid'    => (string) $att['cid'],
			);

			if ( '' !== $att['path'] && Storage::owns( $att['path'] ) ) {
				$item['file'] = $att['path'];
			}

			$out[] = $item;
		}

		return $out;
	}

	/**
	 * Limit body size.
	 *
	 * @param string $body Body.
	 *
	 * @return string
	 */
	private static function cap( $body ) {
		$body = (string) $body;

		return strlen( $body ) > self::MAX_BODY ? substr( $body, 0, self::MAX_BODY ) : $body;
	}

	/**
	 * Counts by status since a time.
	 *
	 * @param string $since UTC datetime.
	 *
	 * @return array status => count
	 */
	public static function counts_since( $since ) {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$table} WHERE created_at >= %s GROUP BY status", $since ) );
		$out  = array();

		foreach ( (array) $rows as $row ) {
			$out[ $row->status ] = (int) $row->n;
		}

		return $out;
	}

	/**
	 * Does the log table exist?
	 *
	 * @return bool
	 */
	public static function exists() {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
