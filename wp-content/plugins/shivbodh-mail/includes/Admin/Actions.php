<?php
/**
 * Admin form handlers (admin-post.php).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Admin;

use ShivBodh\Mail\Alerts;
use ShivBodh\Mail\Catcher\Factory;
use ShivBodh\Mail\Conflicts;
use ShivBodh\Mail\Connection;
use ShivBodh\Mail\Connections;
use ShivBodh\Mail\Controls;
use ShivBodh\Mail\Crypto;
use ShivBodh\Mail\DomainCheck;
use ShivBodh\Mail\Importer;
use ShivBodh\Mail\Limits;
use ShivBodh\Mail\Log;
use ShivBodh\Mail\Mailers\OAuthMailer;
use ShivBodh\Mail\Mailers\Registry;
use ShivBodh\Mail\Queue;
use ShivBodh\Mail\Reports;
use ShivBodh\Mail\Resender;
use ShivBodh\Mail\Result;
use ShivBodh\Mail\Router;
use ShivBodh\Mail\Settings;
use ShivBodh\Mail\Tester;

defined( 'ABSPATH' ) || exit;

/**
 * Every handler checks the capability and a nonce named "sbm_{action}".
 */
final class Actions {

	/**
	 * Actions handled.
	 *
	 * @var string[]
	 */
	const ACTIONS = array(
		'mode',
		'save_connection',
		'connection_op',
		'oauth_start',
		'test_email',
		'save_rule',
		'rule_op',
		'log_bulk',
		'log_resend',
		'export',
		'save_alerts',
		'test_alert',
		'save_controls',
		'save_settings',
		'import_wpms',
		'deactivate_conflicts',
		'run_queue',
		'purge_log',
		'send_summary',
		'export_settings',
		'import_settings',
		'domain_check',
	);

	/**
	 * Register handlers.
	 */
	public static function register() {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_sbm_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	/**
	 * Capability + nonce.
	 *
	 * @param string $action Action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( Admin::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'shivbodh-mail' ), 403 );
		}

		check_admin_referer( 'sbm_' . $action );
	}

	/**
	 * Redirect back.
	 *
	 * @param string $fallback Page slug suffix.
	 * @param array  $args     Query args.
	 */
	private static function back( $fallback = '', array $args = array() ) {
		$url = wp_get_referer();

		if ( ! $url || $args ) {
			$url = admin_url( 'admin.php?page=' . Admin::SLUG . ( '' !== $fallback ? '-' . $fallback : '' ) );
		}

		wp_safe_redirect( $args ? add_query_arg( $args, $url ) : $url );
		exit;
	}

	/**
	 * POST value.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 *
	 * @return mixed
	 */
	private static function post( $key, $default = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce.
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : $default; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	/**
	 * Summarise attempts for a notice.
	 *
	 * @param array $attempts [Connection, Result] pairs.
	 *
	 * @return string
	 */
	private static function attempts_text( array $attempts ) {
		$lines = array();

		foreach ( $attempts as $pair ) {
			$result  = $pair[1];
			$lines[] = $pair[0]->name() . ': ' . ( $result->ok ? 'OK' . ( $result->provider_id ? ' (id ' . $result->provider_id . ')' : '' ) : $result->summary() ) . ' — ' . $result->duration_ms . ' ms';

			if ( '' !== $result->transcript && ! $result->ok ) {
				$lines[] = $result->transcript;
			}
		}

		return implode( "\n", $lines );
	}

	/*
	 * ------------------------------------------------------------------
	 * Delivery mode
	 * ------------------------------------------------------------------
	 */

	/**
	 * Switch delivery on/off.
	 */
	public static function handle_mode() {
		self::guard( 'mode' );

		$mode = 'on' === self::post( 'mode' ) ? 'on' : 'off';
		Settings::update( array( 'mode' => $mode ) );
		Log::event( 'mode', 'Delivery switched ' . $mode . ' by user #' . get_current_user_id() . '.' );

		if ( 'on' === $mode && self::post( 'deactivate_conflicts' ) ) {
			self::deactivate_conflicting();
		}

		Admin::flash( 'success', 'on' === $mode ? __( 'ShivBodh Mail now delivers all email.', 'shivbodh-mail' ) : __( 'Delivery switched off. WordPress sends email on its own.', 'shivbodh-mail' ) );
		self::back();
	}

	/**
	 * Deactivate conflicting mail plugins.
	 *
	 * @return array Names deactivated.
	 */
	private static function deactivate_conflicting() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return array();
		}

		$active = Conflicts::active();
		if ( $active ) {
			deactivate_plugins( array_keys( $active ) );
			Log::event( 'conflict', 'Deactivated: ' . implode( ', ', $active ) );
		}

		return array_values( $active );
	}

	/**
	 * Button: deactivate conflicting plugins.
	 */
	public static function handle_deactivate_conflicts() {
		self::guard( 'deactivate_conflicts' );

		$names = self::deactivate_conflicting();
		/* translators: %s: plugin names */
		Admin::flash( 'success', $names ? sprintf( __( 'Deactivated: %s', 'shivbodh-mail' ), implode( ', ', $names ) ) : __( 'No conflicting plugin is active.', 'shivbodh-mail' ) );
		self::back( 'tools' );
	}

	/*
	 * ------------------------------------------------------------------
	 * Connections
	 * ------------------------------------------------------------------
	 */

	/**
	 * Create or update a connection.
	 */
	public static function handle_save_connection() {
		self::guard( 'save_connection' );

		$id       = sanitize_key( (string) self::post( 'id' ) );
		$mailer   = sanitize_key( (string) self::post( 'mailer' ) );
		$class    = Registry::get( $mailer );
		$existing = '' !== $id ? Connections::get( $id ) : null;

		if ( ! $class ) {
			Admin::flash( 'error', __( 'Choose a mailer.', 'shivbodh-mail' ) );
			self::back( 'connections' );
		}

		$connection = $existing ? $existing : new Connection();

		if ( $existing && $existing->mailer !== $mailer ) {
			// Different mailer: start with fresh settings, keep the webhook key.
			$key                  = isset( $existing->settings['webhook_key'] ) ? $existing->settings['webhook_key'] : '';
			$connection->settings = $key ? array( 'webhook_key' => $key ) : array();
		}

		$connection->mailer     = $mailer;
		$connection->label      = sanitize_text_field( (string) self::post( 'label' ) );
		$connection->enabled    = (bool) self::post( 'enabled' );
		$connection->from_email = sanitize_email( (string) self::post( 'from_email' ) );
		$connection->from_name  = sanitize_text_field( (string) self::post( 'from_name' ) );
		$connection->force_from = (bool) self::post( 'force_from' );

		$limits = (array) self::post( 'limits', array() );
		foreach ( array( 'minute', 'hour', 'day' ) as $window ) {
			$connection->limits[ $window ] = isset( $limits[ $window ] ) ? absint( $limits[ $window ] ) : 0;
		}

		$all_settings = (array) self::post( 's', array() );
		$values       = isset( $all_settings[ $mailer ] ) ? (array) $all_settings[ $mailer ] : array();
		$all_clear    = (array) self::post( 'clear', array() );
		$clear        = isset( $all_clear[ $mailer ] ) ? (array) $all_clear[ $mailer ] : array();

		foreach ( $class::fields() as $key => $field ) {
			$type = isset( $field['type'] ) ? $field['type'] : 'text';
			$raw  = isset( $values[ $key ] ) ? $values[ $key ] : null;

			if ( ! empty( $field['secret'] ) ) {
				$plain = trim( str_replace( array( "\r", "\n" ), '', (string) $raw ) );

				if ( '' !== $plain ) {
					$connection->set( $key, $plain, true );
				} elseif ( ! empty( $clear[ $key ] ) ) {
					unset( $connection->settings[ $key ] );
				}
				continue;
			}

			switch ( $type ) {
				case 'checkbox':
					$connection->settings[ $key ] = ! empty( $raw );
					break;
				case 'number':
					$connection->settings[ $key ] = absint( $raw );
					break;
				case 'select':
					$options                      = isset( $field['options'] ) ? (array) $field['options'] : array();
					$value                        = sanitize_text_field( (string) $raw );
					$connection->settings[ $key ] = array_key_exists( $value, $options ) ? $value : ( isset( $field['default'] ) ? $field['default'] : '' );
					break;
				default:
					$connection->settings[ $key ] = sanitize_text_field( (string) $raw );
			}
		}

		Connections::save( $connection );
		Limits::reset( $connection->id );

		Admin::flash( 'success', __( 'Connection saved. Use "Check" or send a test email to confirm it works.', 'shivbodh-mail' ) );
		self::back( 'connections', array( 'edit' => $connection->id ) );
	}

	/**
	 * Small connection operations.
	 */
	public static function handle_connection_op() {
		self::guard( 'connection_op' );

		$id         = sanitize_key( (string) self::post( 'id' ) );
		$op         = sanitize_key( (string) self::post( 'op' ) );
		$connection = Connections::get( $id );

		if ( ! $connection ) {
			Admin::flash( 'error', __( 'Connection not found.', 'shivbodh-mail' ) );
			self::back( 'connections' );
		}

		$backups = array_values( array_map( 'strval', (array) Settings::get( 'backups', array() ) ) );

		switch ( $op ) {
			case 'primary':
				Settings::update( array( 'primary' => $id ) );
				Settings::replace( 'backups', array_values( array_diff( $backups, array( $id ) ) ) );
				/* translators: %s: connection */
				Admin::flash( 'success', sprintf( __( '%s is now the primary connection.', 'shivbodh-mail' ), $connection->name() ) );
				break;
			case 'backup_add':
				if ( ! in_array( $id, $backups, true ) && Settings::get( 'primary' ) !== $id ) {
					$backups[] = $id;
					Settings::replace( 'backups', $backups );
				}
				Admin::flash( 'success', __( 'Added as a backup connection.', 'shivbodh-mail' ) );
				break;
			case 'backup_remove':
				Settings::replace( 'backups', array_values( array_diff( $backups, array( $id ) ) ) );
				Admin::flash( 'success', __( 'Removed from the backup connections.', 'shivbodh-mail' ) );
				break;
			case 'up':
			case 'down':
				$pos = array_search( $id, $backups, true );
				if ( false !== $pos ) {
					$swap = 'up' === $op ? $pos - 1 : $pos + 1;
					if ( isset( $backups[ $swap ] ) ) {
						$tmp               = $backups[ $swap ];
						$backups[ $swap ]  = $backups[ $pos ];
						$backups[ $pos ]   = $tmp;
						Settings::replace( 'backups', $backups );
					}
				}
				break;
			case 'enable':
			case 'disable':
				$connection->enabled = 'enable' === $op;
				Connections::save( $connection );
				Admin::flash( 'success', $connection->enabled ? __( 'Connection enabled.', 'shivbodh-mail' ) : __( 'Connection disabled.', 'shivbodh-mail' ) );
				break;
			case 'reset_pause':
				Limits::reset( $id );
				Admin::flash( 'success', __( 'Pause cleared.', 'shivbodh-mail' ) );
				break;
			case 'check':
				$result = Tester::check( $connection );
				Admin::flash( $result->ok ? 'success' : 'error', $result->ok ? ( $result->message ? $result->message : __( 'Connection works.', 'shivbodh-mail' ) ) : $result->summary(), $result->transcript );
				break;
			case 'disconnect':
				$mailer = Registry::make( $connection );
				if ( $mailer instanceof OAuthMailer ) {
					$mailer->disconnect();
				}
				Admin::flash( 'success', __( 'Disconnected.', 'shivbodh-mail' ) );
				break;
			case 'delete':
				Connections::delete( $id );
				Admin::flash( 'success', __( 'Connection deleted.', 'shivbodh-mail' ) );
				self::back( 'connections', array( 'deleted' => 1 ) );
				break;
		}

		self::back( 'connections' );
	}

	/**
	 * Start the OAuth flow.
	 */
	public static function handle_oauth_start() {
		self::guard( 'oauth_start' );

		$connection = Connections::get( sanitize_key( (string) self::post( 'id' ) ) );
		$mailer     = $connection ? Registry::make( $connection ) : null;

		if ( ! $mailer instanceof OAuthMailer || ! $mailer->has_client() ) {
			Admin::flash( 'error', __( 'Save the Client ID and Client secret first.', 'shivbodh-mail' ) );
			self::back( 'connections' );
		}

		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- provider login page.
		wp_redirect( $mailer->authorize_url( Admin::oauth_state( $connection->id ) ) );
		exit;
	}

	/**
	 * Send a test email.
	 */
	public static function handle_test_email() {
		self::guard( 'test_email' );

		$to         = sanitize_email( (string) self::post( 'to' ) );
		$connection = sanitize_key( (string) self::post( 'connection' ) );

		if ( ! is_email( $to ) ) {
			Admin::flash( 'error', __( 'Enter a valid email address.', 'shivbodh-mail' ) );
			self::back();
		}

		update_user_meta( get_current_user_id(), 'sbm_test_to', $to );

		$out     = Tester::send( $to, '__default' === $connection ? '' : $connection, 'plain' !== self::post( 'format' ) );
		$details = self::attempts_text( $out['attempts'] );

		if ( $out['ok'] ) {
			/* translators: %s: address */
			Admin::flash( 'success', sprintf( __( 'Test email accepted for delivery to %s. Check the inbox (and spam folder).', 'shivbodh-mail' ), $to ), $details );
		} else {
			Admin::flash( 'error', __( 'The test email could not be sent.', 'shivbodh-mail' ), $details );
		}

		self::back();
	}

	/*
	 * ------------------------------------------------------------------
	 * Routing
	 * ------------------------------------------------------------------
	 */

	/**
	 * Save a routing rule.
	 */
	public static function handle_save_rule() {
		self::guard( 'save_rule' );

		$rules  = array_values( (array) Settings::get( 'routing', array() ) );
		$id     = sanitize_key( (string) self::post( 'rule_id' ) );
		$fields = Router::fields();
		$ops    = Router::operators();
		$cond   = (array) self::post( 'cond', array() );

		$rule = array(
			'id'          => '' !== $id ? $id : 'r' . substr( md5( uniqid( '', true ) ), 0, 8 ),
			'name'        => sanitize_text_field( (string) self::post( 'name' ) ),
			'enabled'     => (bool) self::post( 'enabled' ),
			'match'       => 'any' === self::post( 'match' ) ? 'any' : 'all',
			'connection'  => sanitize_key( (string) self::post( 'connection' ) ),
			'use_backups' => (bool) self::post( 'use_backups' ),
			'conditions'  => array(),
		);

		$count = isset( $cond['field'] ) ? count( (array) $cond['field'] ) : 0;

		for ( $i = 0; $i < $count; $i++ ) {
			$field = isset( $cond['field'][ $i ] ) ? sanitize_key( $cond['field'][ $i ] ) : '';
			$op    = isset( $cond['op'][ $i ] ) ? sanitize_key( $cond['op'][ $i ] ) : 'equals';
			$value = isset( $cond['value'][ $i ] ) ? sanitize_text_field( (string) $cond['value'][ $i ] ) : '';

			if ( ! isset( $fields[ $field ] ) || ! isset( $ops[ $op ] ) || ( '' === $value && 'has_attachments' !== $field ) ) {
				continue;
			}

			if ( 'regex' === $op && ! Router::valid_regex( $value ) ) {
				/* translators: %s: pattern */
				Admin::flash( 'error', sprintf( __( 'Invalid pattern: %s', 'shivbodh-mail' ), $value ) );
				self::back( 'routing' );
			}

			$rule['conditions'][] = array(
				'field' => $field,
				'op'    => $op,
				'value' => $value,
			);
		}

		if ( ! $rule['conditions'] || ! Connections::get( $rule['connection'] ) ) {
			Admin::flash( 'error', __( 'A rule needs at least one condition and a connection.', 'shivbodh-mail' ) );
			self::back( 'routing' );
		}

		$replaced = false;
		foreach ( $rules as $i => $existing ) {
			if ( isset( $existing['id'] ) && $existing['id'] === $rule['id'] ) {
				$rules[ $i ] = $rule;
				$replaced    = true;
			}
		}
		if ( ! $replaced ) {
			$rules[] = $rule;
		}

		Settings::replace( 'routing', array_values( $rules ) );
		Admin::flash( 'success', __( 'Routing rule saved.', 'shivbodh-mail' ) );
		self::back( 'routing', array( 'saved' => 1 ) );
	}

	/**
	 * Rule operations.
	 */
	public static function handle_rule_op() {
		self::guard( 'rule_op' );

		$rules = array_values( (array) Settings::get( 'routing', array() ) );
		$id    = sanitize_key( (string) self::post( 'rule_id' ) );
		$op    = sanitize_key( (string) self::post( 'op' ) );

		foreach ( $rules as $i => $rule ) {
			if ( ! isset( $rule['id'] ) || $rule['id'] !== $id ) {
				continue;
			}

			if ( 'delete' === $op ) {
				unset( $rules[ $i ] );
			} elseif ( 'toggle' === $op ) {
				$rules[ $i ]['enabled'] = empty( $rule['enabled'] );
			} elseif ( 'up' === $op && $i > 0 ) {
				$rules[ $i ]     = $rules[ $i - 1 ];
				$rules[ $i - 1 ] = $rule;
			} elseif ( 'down' === $op && isset( $rules[ $i + 1 ] ) ) {
				$rules[ $i ]     = $rules[ $i + 1 ];
				$rules[ $i + 1 ] = $rule;
			}
			break;
		}

		Settings::replace( 'routing', array_values( $rules ) );
		self::back( 'routing' );
	}

	/*
	 * ------------------------------------------------------------------
	 * Log
	 * ------------------------------------------------------------------
	 */

	/**
	 * Bulk actions on log rows.
	 */
	public static function handle_log_bulk() {
		self::guard( 'log_bulk' );

		$ids = array_filter( array_map( 'absint', (array) self::post( 'ids', array() ) ) );
		$op  = sanitize_key( (string) self::post( 'op' ) );

		if ( ! $ids ) {
			Admin::flash( 'warning', __( 'Select at least one email.', 'shivbodh-mail' ) );
			self::back( 'log' );
		}

		$done = 0;
		$fail = array();

		foreach ( $ids as $id ) {
			$row = Log::get( $id );
			if ( ! $row ) {
				continue;
			}

			if ( 'delete' === $op ) {
				$done += Log::delete( array( $id ) );
			} elseif ( 'retry' === $op && in_array( $row->status, array( Log::STATUS_RETRYING, Log::STATUS_QUEUED ), true ) ) {
				Queue::retry_now( $id );
				++$done;
			} elseif ( 'resend' === $op ) {
				$out = Resender::resend( $id );
				if ( $out['ok'] ) {
					++$done;
				} else {
					$fail[] = '#' . $id . ': ' . $out['error'];
				}
			}
		}

		/* translators: %d: count */
		Admin::flash( $fail ? 'warning' : 'success', sprintf( __( 'Done for %d email(s).', 'shivbodh-mail' ), $done ), implode( "\n", $fail ) );
		self::back( 'log' );
	}

	/**
	 * Resend / retry / delete one email from its detail view.
	 */
	public static function handle_log_resend() {
		self::guard( 'log_resend' );

		$id         = absint( self::post( 'id' ) );
		$op         = sanitize_key( (string) self::post( 'op', 'resend' ) );
		$to         = sanitize_email( (string) self::post( 'to' ) );
		$connection = sanitize_key( (string) self::post( 'connection' ) );

		if ( 'delete' === $op ) {
			Log::delete( array( $id ) );
			Admin::flash( 'success', __( 'Email deleted from the log.', 'shivbodh-mail' ) );
			self::back( 'log', array( 'deleted' => 1 ) );
		}

		if ( 'retry' === $op ) {
			$state = Queue::retry_now( $id );
			/* translators: %s: state */
			Admin::flash( 'sent' === $state ? 'success' : 'warning', sprintf( __( 'Retry result: %s', 'shivbodh-mail' ), $state ) );
			self::back( 'log', array( 'view' => $id ) );
		}

		$out = Resender::resend( $id, is_email( $to ) ? $to : '', $connection );

		if ( $out['ok'] ) {
			$note = $out['missing_attachments'] ? __( 'Attachments not stored, sent without:', 'shivbodh-mail' ) . ' ' . implode( ', ', $out['missing_attachments'] ) : '';
			/* translators: %d: log id */
			Admin::flash( 'success', sprintf( __( 'Email resent (log #%d).', 'shivbodh-mail' ), $out['log_id'] ), $note );
			self::back( 'log', array( 'view' => $out['log_id'] ) );
		}

		Admin::flash( 'error', __( 'Resend failed.', 'shivbodh-mail' ), $out['error'] );
		self::back( 'log', array( 'view' => $id ) );
	}

	/**
	 * Export the log (CSV) or one email (EML).
	 */
	public static function handle_export() {
		self::guard( 'export' );

		$format = sanitize_key( (string) self::post( 'format', 'csv' ) );

		if ( 'eml' === $format ) {
			self::export_eml( absint( self::post( 'id' ) ) );
		}

		$args = array(
			'status'   => array_filter( array( sanitize_key( (string) self::post( 'status' ) ) ) ),
			'search'   => sanitize_text_field( (string) self::post( 'search' ) ),
			'from'     => sanitize_text_field( (string) self::post( 'from' ) ),
			'to'       => sanitize_text_field( (string) self::post( 'to' ) ),
			'per_page' => 5000,
			'page'     => 1,
		);

		$result = Log::query( $args );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="email-log-' . gmdate( 'Ymd-His' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fputcsv( $out, array( 'id', 'date', 'status', 'from', 'to', 'subject', 'source', 'type', 'connection', 'attempts', 'opens', 'clicks', 'error' ) );

		foreach ( $result['rows'] as $row ) {
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'csv_cell' ),
					array(
						$row->id,
						get_date_from_gmt( $row->created_at, 'Y-m-d H:i:s' ),
						$row->status,
						$row->from_email,
						$row->to_display,
						$row->subject,
						$row->source,
						$row->tag,
						$row->connection_id,
						$row->attempts,
						$row->opens,
						$row->clicks,
						$row->error,
					)
				)
			);
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Spreadsheet formula injection guard.
	 *
	 * @param mixed $value Value.
	 *
	 * @return string
	 */
	public static function csv_cell( $value ) {
		$value = (string) $value;

		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Download one email as .eml.
	 *
	 * @param int $id Log id.
	 */
	private static function export_eml( $id ) {
		$row = Log::get( $id );

		if ( ! Resender::possible( $row ) ) {
			wp_die( esc_html__( 'The content of this email was not stored.', 'shivbodh-mail' ) );
		}

		$pm = Factory::create( true );
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		try {
			$recipients = json_decode( (string) $row->recipients, true );
			$pm->setFrom( (string) $row->from_email, (string) $row->from_name, false );
			foreach ( array( 'to' => 'addAddress', 'cc' => 'addCC', 'bcc' => 'addBCC' ) as $group => $method ) {
				foreach ( isset( $recipients[ $group ] ) ? (array) $recipients[ $group ] : array() as $address ) {
					$pm->$method( $address[0], $address[1] );
				}
			}
			foreach ( (array) json_decode( (string) $row->reply_to, true ) as $address ) {
				$pm->addReplyTo( $address[0], $address[1] );
			}
			$pm->Subject = (string) $row->subject;
			$pm->CharSet = 'UTF-8';
			if ( null !== $row->body_html && '' !== $row->body_html ) {
				$pm->isHTML( true );
				$pm->Body    = (string) $row->body_html;
				$pm->AltBody = (string) $row->body_text;
			} else {
				$pm->Body = (string) $row->body_text;
			}
			$pm->MessageID = (string) $row->message_id;
			$pm->XMailer   = ' ';
			$mime          = $pm->sbm_mime( true );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		// phpcs:enable

		nocache_headers();
		header( 'Content-Type: message/rfc822' );
		header( 'Content-Disposition: attachment; filename="email-' . (int) $id . '.eml"' );
		echo $mime; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw email download.
		exit;
	}

	/*
	 * ------------------------------------------------------------------
	 * Alerts, controls, settings
	 * ------------------------------------------------------------------
	 */

	/**
	 * Save alert settings.
	 */
	public static function handle_save_alerts() {
		self::guard( 'save_alerts' );

		$channels = (array) self::post( 'ch', array() );
		$clear    = (array) self::post( 'clear', array() );
		$events   = (array) self::post( 'events', array() );

		$patch = array(
			'alerts' => array(
				'enabled'  => (bool) self::post( 'enabled' ),
				'throttle' => min( 1440, absint( self::post( 'throttle', 30 ) ) ),
				'events'   => array(),
				'channels' => array(),
			),
		);

		foreach ( array_keys( Alerts::events() ) as $event ) {
			$patch['alerts']['events'][ $event ] = ! empty( $events[ $event ] );
		}

		$plain = array(
			'email'    => array( 'to' ),
			'telegram' => array( 'chat_id' ),
			'twilio'   => array( 'sid', 'from', 'to' ),
			'whatsapp' => array( 'phone_id', 'to', 'template', 'language' ),
			'webhook'  => array( 'url' ),
			'slack'    => array(),
			'discord'  => array(),
			'teams'    => array(),
		);
		$secret = array(
			'telegram' => array( 'token' ),
			'twilio'   => array( 'token' ),
			'whatsapp' => array( 'token' ),
			'webhook'  => array( 'secret' ),
			'slack'    => array( 'url' ),
			'discord'  => array( 'url' ),
			'teams'    => array( 'url' ),
			'email'    => array(),
		);

		foreach ( array_keys( Alerts::channels() ) as $channel ) {
			$values = isset( $channels[ $channel ] ) ? (array) $channels[ $channel ] : array();

			$patch['alerts']['channels'][ $channel ]['enabled'] = ! empty( $values['enabled'] );

			foreach ( $plain[ $channel ] as $key ) {
				$value = isset( $values[ $key ] ) ? (string) $values[ $key ] : '';
				$patch['alerts']['channels'][ $channel ][ $key ] = 'url' === $key ? esc_url_raw( $value ) : sanitize_text_field( $value );
			}

			foreach ( $secret[ $channel ] as $key ) {
				$value = isset( $values[ $key ] ) ? (string) $values[ $key ] : '';
				if ( 'url' === $key && '' !== $value ) {
					$value = esc_url_raw( $value );
				}
				Settings::patch_secret( $patch, 'alerts.channels.' . $channel . '.' . $key, $value, ! empty( $clear[ $channel ][ $key ] ) );
			}
		}

		Settings::update( $patch );
		Admin::flash( 'success', __( 'Alert settings saved.', 'shivbodh-mail' ) );
		self::back( 'alerts' );
	}

	/**
	 * Send a test alert.
	 */
	public static function handle_test_alert() {
		self::guard( 'test_alert' );

		$results = Alerts::test();
		$lines   = array();

		foreach ( $results as $channel => $outcome ) {
			$lines[] = $channel . ': ' . ( true === $outcome ? 'OK' : $outcome );
		}

		if ( ! $results ) {
			Admin::flash( 'warning', __( 'No alert channel is enabled.', 'shivbodh-mail' ) );
		} else {
			$all_ok = true;
			foreach ( $results as $outcome ) {
				if ( true !== $outcome ) {
					$all_ok = false;
				}
			}

			Admin::flash( $all_ok ? 'success' : 'warning', __( 'Test alert sent.', 'shivbodh-mail' ), implode( "\n", $lines ) );
		}

		self::back( 'alerts' );
	}

	/**
	 * Save email controls.
	 */
	public static function handle_save_controls() {
		self::guard( 'save_controls' );

		$posted   = (array) self::post( 'controls', array() );
		$controls = array();

		foreach ( array_keys( Controls::all() ) as $key ) {
			$controls[ $key ] = ! empty( $posted[ $key ] );
		}

		Settings::replace( 'controls', $controls );
		Admin::flash( 'success', __( 'Email controls saved.', 'shivbodh-mail' ) );
		self::back( 'controls' );
	}

	/**
	 * Save general settings.
	 */
	public static function handle_save_settings() {
		self::guard( 'save_settings' );

		$from_email = sanitize_email( (string) self::post( 'from_email' ) );
		$recipients = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) self::post( 'summary_to' ) ) ) ) );

		Settings::update(
			array(
				'from_email'             => $from_email,
				'from_name'              => sanitize_text_field( (string) self::post( 'from_name' ) ),
				'force_from_email'       => (bool) self::post( 'force_from_email' ),
				'force_from_name'        => (bool) self::post( 'force_from_name' ),
				'return_path'            => (bool) self::post( 'return_path' ),
				'reply_to_original_from' => (bool) self::post( 'reply_to_original_from' ),
				'auto_text'              => (bool) self::post( 'auto_text' ),
				'message_id_domain'      => (bool) self::post( 'message_id_domain' ),
				'queue'                  => array(
					'enabled'      => (bool) self::post( 'queue_enabled' ),
					'max_attempts' => max( 1, min( 20, absint( self::post( 'queue_max_attempts', 10 ) ) ) ),
					'async'        => (bool) self::post( 'queue_async' ),
				),
				'log'                    => array(
					'enabled'          => (bool) self::post( 'log_enabled' ),
					'store_content'    => (bool) self::post( 'log_store_content' ),
					'save_attachments' => (bool) self::post( 'log_save_attachments' ),
					'retention_days'   => max( 1, min( 3650, absint( self::post( 'log_retention_days', 90 ) ) ) ),
					'content_days'     => max( 1, min( 3650, absint( self::post( 'log_content_days', 30 ) ) ) ),
				),
				'tracking'               => array(
					'opens'  => (bool) self::post( 'tracking_opens' ),
					'clicks' => (bool) self::post( 'tracking_clicks' ),
				),
				'summary'                => array(
					'enabled' => (bool) self::post( 'summary_enabled' ),
					'to'      => implode( ', ', $recipients ),
				),
				'block_all'              => (bool) self::post( 'block_all' ),
				'debug'                  => (bool) self::post( 'debug' ),
				'uninstall_remove'       => (bool) self::post( 'uninstall_remove' ),
			)
		);

		Admin::flash( 'success', __( 'Settings saved.', 'shivbodh-mail' ) );
		self::back( 'settings' );
	}

	/*
	 * ------------------------------------------------------------------
	 * Tools
	 * ------------------------------------------------------------------
	 */

	/**
	 * Import from WP Mail SMTP.
	 */
	public static function handle_import_wpms() {
		self::guard( 'import_wpms' );

		if ( ! Importer::available() ) {
			Admin::flash( 'error', __( 'No WP Mail SMTP settings found.', 'shivbodh-mail' ) );
			self::back( 'tools' );
		}

		$created = Importer::run( true );

		/* translators: %d: count */
		Admin::flash( 'success', sprintf( __( 'Imported %d connection(s). Check them, send a test email, then switch delivery on.', 'shivbodh-mail' ), count( $created ) ), implode( ', ', $created ) );
		self::back( 'connections' );
	}

	/**
	 * Run the queue now.
	 */
	public static function handle_run_queue() {
		self::guard( 'run_queue' );

		$stats = Queue::run( 100 );
		/* translators: 1: processed, 2: sent */
		Admin::flash( 'success', sprintf( __( 'Queue processed: %1$d email(s), %2$d sent.', 'shivbodh-mail' ), $stats['processed'], $stats['sent'] ) );
		self::back();
	}

	/**
	 * Apply retention now.
	 */
	public static function handle_purge_log() {
		self::guard( 'purge_log' );

		$stats = Log::purge();
		/* translators: 1: rows, 2: content */
		Admin::flash( 'success', sprintf( __( 'Removed %1$d old entries and the content of %2$d entries.', 'shivbodh-mail' ), $stats['rows'], $stats['content'] ) );
		self::back( 'tools' );
	}

	/**
	 * Send the weekly summary now.
	 */
	public static function handle_send_summary() {
		self::guard( 'send_summary' );

		$ok = Reports::send_summary( true );
		Admin::flash( $ok ? 'success' : 'error', $ok ? __( 'Summary sent.', 'shivbodh-mail' ) : __( 'The summary could not be sent.', 'shivbodh-mail' ) );
		self::back( 'reports' );
	}

	/**
	 * Download settings (no secrets).
	 */
	public static function handle_export_settings() {
		self::guard( 'export_settings' );

		$settings = Settings::all();
		foreach ( Settings::SECRET_PATHS as $path ) {
			$parts = explode( '.', $path );
			$ref   = &$settings;
			foreach ( $parts as $i => $part ) {
				if ( ! isset( $ref[ $part ] ) ) {
					break;
				}
				if ( count( $parts ) - 1 === $i ) {
					$ref[ $part ] = '';
				} else {
					$ref = &$ref[ $part ];
				}
			}
			unset( $ref );
		}

		$connections = array();
		foreach ( Connections::all() as $connection ) {
			$data  = $connection->to_array();
			$class = Registry::get( $connection->mailer );
			foreach ( $data['settings'] as $key => $value ) {
				$field = $class ? $class::fields() : array();
				if ( ( isset( $field[ $key ]['secret'] ) && $field[ $key ]['secret'] ) || Crypto::is_encrypted( $value ) || in_array( $key, array( 'access_token', 'refresh_token', 'webhook_key' ), true ) ) {
					unset( $data['settings'][ $key ] );
				}
			}
			$connections[ $connection->id ] = $data;
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="shivbodh-mail-settings-' . gmdate( 'Ymd' ) . '.json"' );
		echo wp_json_encode(
			array(
				'plugin'      => 'shivbodh-mail',
				'version'     => SBM_VERSION,
				'site'        => home_url( '/' ),
				'settings'    => $settings,
				'connections' => $connections,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		exit;
	}

	/**
	 * Import settings JSON (secrets must be entered again).
	 */
	public static function handle_import_settings() {
		self::guard( 'import_settings' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$file = isset( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : '';
		$data = ( $file && is_uploaded_file( $file ) ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( ! is_array( $data ) || ! isset( $data['plugin'] ) || 'shivbodh-mail' !== $data['plugin'] ) {
			Admin::flash( 'error', __( 'This is not a ShivBodh Mail settings file.', 'shivbodh-mail' ) );
			self::back( 'tools' );
		}

		$settings = isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array();
		unset( $settings['mode'] );

		foreach ( Settings::SECRET_PATHS as $path ) {
			$parts = explode( '.', $path );
			$ref   = &$settings;
			foreach ( $parts as $i => $part ) {
				if ( ! isset( $ref[ $part ] ) ) {
					break;
				}
				if ( count( $parts ) - 1 === $i ) {
					unset( $ref[ $part ] );
				} else {
					$ref = &$ref[ $part ];
				}
			}
			unset( $ref );
		}

		Settings::update( $settings );

		$count = 0;
		foreach ( isset( $data['connections'] ) ? (array) $data['connections'] : array() as $id => $item ) {
			if ( ! is_array( $item ) || ! Registry::get( isset( $item['mailer'] ) ? (string) $item['mailer'] : '' ) ) {
				continue;
			}

			$item['id'] = sanitize_key( (string) $id );
			$incoming   = Connection::from_array( $item );
			$existing   = Connections::get( $incoming->id );

			if ( $existing && $existing->mailer === $incoming->mailer ) {
				// Keep stored secrets and tokens.
				$incoming->settings = array_merge( $existing->settings, $incoming->settings );
			}

			$incoming->settings = array_map(
				static function ( $value ) {
					return is_scalar( $value ) ? ( is_string( $value ) ? sanitize_text_field( $value ) : $value ) : '';
				},
				$incoming->settings
			);

			Connections::save( $incoming );
			++$count;
		}

		/* translators: %d: count */
		Admin::flash( 'success', sprintf( __( 'Settings imported (%d connections). Enter API keys and passwords again where needed.', 'shivbodh-mail' ), $count ) );
		self::back( 'tools' );
	}

	/**
	 * Domain check (result shown on the Tools screen).
	 */
	public static function handle_domain_check() {
		self::guard( 'domain_check' );

		$domain     = sanitize_text_field( (string) self::post( 'domain' ) );
		$connection = Connections::get( sanitize_key( (string) self::post( 'connection' ) ) );
		$selector   = sanitize_key( (string) self::post( 'selector' ) );

		set_transient(
			'sbm_domain_check_' . get_current_user_id(),
			array(
				'domain'     => $domain,
				'connection' => $connection ? $connection->id : '',
				'selector'   => $selector,
				'results'    => DomainCheck::run( $domain, $connection ? $connection : Connections::primary(), $selector ),
			),
			10 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::SLUG . '-tools#domain' ) );
		exit;
	}
}
