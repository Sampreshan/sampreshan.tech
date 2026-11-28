<?php
/**
 * WP-CLI commands: wp sbmail ...
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Manage ShivBodh Mail from the command line.
 */
class CLI {

	/**
	 * Show delivery status.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sbmail status
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function status( $args, $assoc ) {
		$primary = Connections::primary();
		$queue   = Queue::status();
		$counts  = Log::counts_since( Log::now( -DAY_IN_SECONDS ) );

		\WP_CLI::line( 'Version:   ' . SBM_VERSION );
		\WP_CLI::line( 'Delivery:  ' . ( Settings::is_on() ? 'ON' : 'off' ) );
		\WP_CLI::line( 'Primary:   ' . $primary->name() . ' [' . $primary->id . ', ' . $primary->mailer . ']' );

		$backups = array();
		foreach ( (array) Settings::get( 'backups', array() ) as $id ) {
			$c         = Connections::get( (string) $id );
			$backups[] = $c ? $c->name() . ' [' . $c->id . ']' . ( $c->enabled ? '' : ' (disabled)' ) : $id . ' (missing)';
		}
		\WP_CLI::line( 'Backups:   ' . ( $backups ? implode( ', ', $backups ) : '-' ) );
		\WP_CLI::line( 'Queue:     ' . $queue['count'] . ' waiting' . ( $queue['next'] ? ', next attempt ' . $queue['next'] . ' UTC' : '' ) );
		\WP_CLI::line( 'Last 24h:  ' . ( $counts ? wp_json_encode( $counts ) : 'no emails' ) );

		$conflicts = Conflicts::active();
		if ( $conflicts ) {
			\WP_CLI::warning( 'Other mail plugins active: ' . implode( ', ', $conflicts ) );
		}
		$runtime = Conflicts::runtime();
		if ( '' !== $runtime ) {
			\WP_CLI::warning( 'Another plugin\'s mailer class was in use while sending: ' . $runtime );
		}
	}

	/**
	 * List connections (no secrets).
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv. Default table.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function connections( $args, $assoc ) {
		$rows = array();

		foreach ( Connections::all() as $c ) {
			$usage  = Limits::usage( $c );
			$rows[] = array(
				'id'      => $c->id,
				'label'   => $c->name(),
				'mailer'  => $c->mailer,
				'enabled' => $c->enabled ? 'yes' : 'no',
				'role'    => Connections::role( $c->id ),
				'limits'  => $c->limits['minute'] . '/' . $c->limits['hour'] . '/' . $c->limits['day'],
				'sent24h' => $usage['day'],
				'paused'  => Limits::cooling( $c ) ? Limits::cooling( $c ) . 's' : '',
			);
		}

		\WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $rows, array( 'id', 'label', 'mailer', 'enabled', 'role', 'limits', 'sent24h', 'paused' ) );
	}

	/**
	 * Send a test email.
	 *
	 * ## OPTIONS
	 *
	 * <to>
	 * : Recipient.
	 *
	 * [--connection=<id>]
	 * : Connection id. Default: primary.
	 *
	 * [--plain]
	 * : Plain text instead of HTML.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function test( $args, $assoc ) {
		$to = sanitize_email( $args[0] );

		if ( ! is_email( $to ) ) {
			\WP_CLI::error( 'Invalid email address.' );
		}

		$connection = isset( $assoc['connection'] ) ? (string) $assoc['connection'] : Connections::primary()->id;

		if ( '__default' !== $connection && ! Connections::get( $connection ) ) {
			\WP_CLI::error( 'Unknown connection: ' . $connection );
		}

		$out = Tester::send( $to, '__default' === $connection ? '' : $connection, empty( $assoc['plain'] ) );

		foreach ( $out['attempts'] as $pair ) {
			$result = $pair[1];
			\WP_CLI::line( sprintf( '%s: %s (%d ms)%s', $pair[0]->name(), $result->ok ? 'OK' : 'FAILED ' . $result->summary(), $result->duration_ms, $result->provider_id ? ' id=' . $result->provider_id : '' ) );

			if ( ! $result->ok && '' !== $result->transcript ) {
				\WP_CLI::line( $result->transcript );
			}
		}

		if ( $out['ok'] ) {
			\WP_CLI::success( 'Test email accepted. Log #' . $out['log_id'] );
		} else {
			\WP_CLI::error( 'Test email failed. Log #' . $out['log_id'] );
		}
	}

	/**
	 * Verify a connection's credentials without sending.
	 *
	 * ## OPTIONS
	 *
	 * <connection>
	 * : Connection id.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function check( $args, $assoc ) {
		$connection = Connections::get( (string) $args[0] );

		if ( ! $connection ) {
			\WP_CLI::error( 'Unknown connection.' );
		}

		$result = Tester::check( $connection );

		if ( '' !== $result->transcript ) {
			\WP_CLI::line( $result->transcript );
		}

		if ( $result->ok ) {
			\WP_CLI::success( $result->message ? $result->message : 'OK' );
		} else {
			\WP_CLI::error( $result->summary() );
		}
	}

	/**
	 * List log entries.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : sent, delivered, failed, retrying, queued, partial, blocked, bounced.
	 *
	 * [--search=<text>]
	 * : Search subject / recipients.
	 *
	 * [--limit=<n>]
	 * : Rows. Default 20.
	 *
	 * [--format=<format>]
	 * : table, json, csv.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function log( $args, $assoc ) {
		$result = Log::query(
			array(
				'status'   => isset( $assoc['status'] ) ? explode( ',', $assoc['status'] ) : array(),
				'search'   => isset( $assoc['search'] ) ? $assoc['search'] : '',
				'per_page' => isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 20,
			)
		);

		$rows = array();
		foreach ( $result['rows'] as $row ) {
			$rows[] = array(
				'id'         => $row->id,
				'created'    => $row->created_at,
				'status'     => $row->status,
				'to'         => $row->to_display,
				'subject'    => mb_substr( (string) $row->subject, 0, 60 ),
				'source'     => $row->tag ? $row->tag : $row->source,
				'connection' => $row->connection_id,
				'attempts'   => $row->attempts,
				'error'      => mb_substr( (string) $row->error, 0, 120 ),
			);
		}

		\WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $rows, array( 'id', 'created', 'status', 'to', 'subject', 'source', 'connection', 'attempts', 'error' ) );
		\WP_CLI::line( 'Total matching: ' . $result['total'] );
	}

	/**
	 * Show one log entry with its attempts.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Log id.
	 *
	 * @subcommand log-show
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function log_show( $args, $assoc ) {
		$row = Log::get( (int) $args[0] );

		if ( ! $row ) {
			\WP_CLI::error( 'Not found.' );
		}

		foreach ( array( 'id', 'created_at', 'status', 'subject', 'from_email', 'to_display', 'source', 'source_file', 'tag', 'connection_id', 'provider_id', 'attempts', 'next_attempt_at', 'error', 'opens', 'clicks' ) as $field ) {
			\WP_CLI::line( str_pad( $field, 16 ) . ': ' . $row->$field );
		}

		\WP_CLI::line( '--- attempts ---' );
		foreach ( Log::attempts( (int) $row->id ) as $attempt ) {
			\WP_CLI::line( sprintf( '%s %s %s %dms %s %s', $attempt->created_at, $attempt->connection_id, $attempt->ok ? 'OK' : 'FAIL', $attempt->duration_ms, $attempt->code, $attempt->message ) );
		}
	}

	/**
	 * Retry failed or waiting emails now.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Log ids.
	 *
	 * [--all-waiting]
	 * : Retry every email waiting in the queue.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function retry( $args, $assoc ) {
		if ( ! empty( $assoc['all-waiting'] ) ) {
			global $wpdb;
			$table = Log::table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$args = $wpdb->get_col( "SELECT id FROM {$table} WHERE status IN ('retrying','queued') ORDER BY id ASC LIMIT 500" );
		}

		foreach ( $args as $id ) {
			$row = Log::get( (int) $id );

			if ( ! $row ) {
				\WP_CLI::warning( "#{$id} not found" );
				continue;
			}

			if ( in_array( $row->status, array( Log::STATUS_RETRYING, Log::STATUS_QUEUED ), true ) ) {
				\WP_CLI::line( "#{$id}: " . Queue::retry_now( (int) $id ) );
			} else {
				$out = Resender::resend( (int) $id );
				\WP_CLI::line( "#{$id}: " . ( $out['ok'] ? 'resent as #' . $out['log_id'] : 'failed: ' . $out['error'] ) );
			}
		}
	}

	/**
	 * Run the retry queue now.
	 *
	 * @subcommand queue-run
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function queue_run( $args, $assoc ) {
		$stats = Queue::run( 200 );
		\WP_CLI::success( wp_json_encode( $stats ) );
	}

	/**
	 * Import settings from WP Mail SMTP.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only show what would be imported.
	 *
	 * @subcommand import-wpms
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function import_wpms( $args, $assoc ) {
		if ( ! Importer::available() ) {
			\WP_CLI::error( 'No WP Mail SMTP settings found.' );
		}

		$preview = Importer::preview();
		\WP_CLI::line( 'Active WP Mail SMTP mailer: ' . $preview['active'] );
		\WP_CLI::line( 'From settings: ' . wp_json_encode( $preview['from'] ) );
		foreach ( $preview['connections'] as $item ) {
			\WP_CLI::line( sprintf( ' - %s: %s%s%s', $item[0], $item[1], $item[2] ? '' : ' (incomplete)', $item[3] ? ' [primary]' : '' ) );
		}

		if ( ! empty( $assoc['dry-run'] ) ) {
			return;
		}

		$created = Importer::run( true );
		\WP_CLI::success( 'Created: ' . implode( ', ', $created ) );
	}

	/**
	 * Switch delivery on or off.
	 *
	 * ## OPTIONS
	 *
	 * <mode>
	 * : on or off.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function mode( $args, $assoc ) {
		$mode = 'on' === $args[0] ? 'on' : 'off';
		Settings::update( array( 'mode' => $mode ) );
		Log::event( 'mode', 'Delivery switched ' . $mode . ' (WP-CLI).' );
		\WP_CLI::success( 'Delivery is ' . $mode . '.' );
	}

	/**
	 * Set the backup connections (ordered).
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Connection ids in order. Empty clears backups.
	 *
	 * [--primary=<id>]
	 * : Also set the primary connection.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function chain( $args, $assoc ) {
		if ( isset( $assoc['primary'] ) ) {
			if ( ! Connections::get( (string) $assoc['primary'] ) ) {
				\WP_CLI::error( 'Unknown primary connection.' );
			}
			Settings::update( array( 'primary' => (string) $assoc['primary'] ) );
		}

		foreach ( $args as $id ) {
			if ( ! Connections::get( (string) $id ) ) {
				\WP_CLI::error( 'Unknown connection: ' . $id );
			}
		}

		Settings::replace( 'backups', array_values( array_diff( array_map( 'strval', $args ), array( (string) Settings::get( 'primary' ) ) ) ) );
		$this->status( array(), array() );
	}

	/**
	 * Apply log retention now.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function purge( $args, $assoc ) {
		\WP_CLI::success( wp_json_encode( Log::purge() ) );
	}

	/**
	 * Check SPF, DKIM, DMARC and MX of a domain.
	 *
	 * ## OPTIONS
	 *
	 * <domain>
	 * : Domain.
	 *
	 * [--connection=<id>]
	 * : Check against this connection's provider.
	 *
	 * [--selector=<selector>]
	 * : Extra DKIM selector.
	 *
	 * @subcommand domain-check
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function domain_check( $args, $assoc ) {
		$connection = isset( $assoc['connection'] ) ? Connections::get( (string) $assoc['connection'] ) : Connections::primary();

		foreach ( DomainCheck::run( $args[0], $connection, isset( $assoc['selector'] ) ? $assoc['selector'] : '' ) as $check ) {
			\WP_CLI::line( sprintf( '[%s] %s: %s', strtoupper( $check[1] ), $check[0], $check[2] ) );
		}
	}

	/**
	 * Send the weekly summary now.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function summary( $args, $assoc ) {
		if ( Reports::send_summary( true ) ) {
			\WP_CLI::success( 'Summary sent.' );
		} else {
			\WP_CLI::error( 'Summary could not be sent.' );
		}
	}

	/**
	 * Send a test alert through all enabled channels.
	 *
	 * @subcommand alert-test
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function alert_test( $args, $assoc ) {
		foreach ( Alerts::test() as $channel => $outcome ) {
			\WP_CLI::line( $channel . ': ' . ( true === $outcome ? 'OK' : $outcome ) );
		}
	}
}
