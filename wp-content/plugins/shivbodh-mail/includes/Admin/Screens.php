<?php
/**
 * Admin screens.
 *
 * @package ShivBodh\Mail\Admin
 */

namespace ShivBodh\Mail\Admin;

use ShivBodh\Mail\Alerts;
use ShivBodh\Mail\Conflicts;
use ShivBodh\Mail\Connections;
use ShivBodh\Mail\Controls;
use ShivBodh\Mail\Importer;
use ShivBodh\Mail\Initiator;
use ShivBodh\Mail\Limits;
use ShivBodh\Mail\Log;
use ShivBodh\Mail\Mailers\OAuthMailer;
use ShivBodh\Mail\Mailers\Registry;
use ShivBodh\Mail\Mailers\Smtp;
use ShivBodh\Mail\Queue;
use ShivBodh\Mail\Reports;
use ShivBodh\Mail\Resender;
use ShivBodh\Mail\Router;
use ShivBodh\Mail\Settings;
use ShivBodh\Mail\Storage;
use ShivBodh\Mail\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * Renders every screen. Plain server-rendered HTML with WordPress admin styles, so
 * nothing depends on a JavaScript build or the block editor packages.
 */
final class Screens {

	/**
	 * GET parameter.
	 *
	 * @param string $key Key.
	 *
	 * @return string
	 */
	private static function get( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * Page URL.
	 *
	 * @param string $page Page suffix ('' = dashboard).
	 * @param array  $args Args.
	 *
	 * @return string
	 */
	public static function url( $page = '', array $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . Admin::SLUG . ( '' !== $page ? '-' . $page : '' ) ) );
	}

	/**
	 * Open the page wrapper.
	 *
	 * @param string $title   Title.
	 * @param string $current Current tab.
	 */
	private static function open( $title, $current ) {
		if ( ! current_user_can( Admin::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'shivbodh-mail' ), 403 );
		}

		$tabs = array(
			''            => __( 'Dashboard', 'shivbodh-mail' ),
			'connections' => __( 'Connections', 'shivbodh-mail' ),
			'routing'     => __( 'Smart Routing', 'shivbodh-mail' ),
			'log'         => __( 'Email Log', 'shivbodh-mail' ),
			'reports'     => __( 'Reports', 'shivbodh-mail' ),
			'alerts'      => __( 'Alerts', 'shivbodh-mail' ),
			'controls'    => __( 'Email Controls', 'shivbodh-mail' ),
			'tools'       => __( 'Tools', 'shivbodh-mail' ),
			'settings'    => __( 'Settings', 'shivbodh-mail' ),
		);

		echo '<div class="wrap sbm-wrap">';
		echo '<h1 class="sbm-title">' . esc_html( $title ) . ' <span class="sbm-mode ' . ( Settings::is_on() ? 'is-on' : 'is-off' ) . '">' . esc_html( Settings::is_on() ? __( 'Delivery on', 'shivbodh-mail' ) : __( 'Delivery off', 'shivbodh-mail' ) ) . '</span></h1>';
		echo '<nav class="nav-tab-wrapper sbm-tabs" aria-label="' . esc_attr__( 'ShivBodh Mail sections', 'shivbodh-mail' ) . '">';
		foreach ( $tabs as $slug => $label ) {
			echo '<a class="nav-tab' . ( $slug === $current ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $slug ) ) . '"' . ( $slug === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Close the wrapper.
	 */
	private static function close() {
		echo '</div>';
	}

	/**
	 * Status badge.
	 *
	 * @param string $status Status.
	 *
	 * @return string
	 */
	public static function badge( $status ) {
		$labels = array(
			'sent'      => __( 'Sent', 'shivbodh-mail' ),
			'delivered' => __( 'Delivered', 'shivbodh-mail' ),
			'failed'    => __( 'Failed', 'shivbodh-mail' ),
			'retrying'  => __( 'Retrying', 'shivbodh-mail' ),
			'queued'    => __( 'Queued', 'shivbodh-mail' ),
			'sending'   => __( 'Sending', 'shivbodh-mail' ),
			'partial'   => __( 'Partly sent', 'shivbodh-mail' ),
			'blocked'   => __( 'Blocked', 'shivbodh-mail' ),
			'bounced'   => __( 'Bounced', 'shivbodh-mail' ),
		);

		return '<span class="sbm-badge sbm-badge-' . esc_attr( $status ) . '">' . esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ) . '</span>';
	}

	/**
	 * Local time of a UTC datetime.
	 *
	 * @param string|null $utc UTC.
	 *
	 * @return string
	 */
	private static function time( $utc ) {
		return $utc ? get_date_from_gmt( $utc, 'j M Y, H:i' ) : '—';
	}

	/**
	 * Connection select options.
	 *
	 * @param string $selected Selected id.
	 * @param bool   $default  Include "normal chain".
	 */
	private static function connection_options( $selected, $default = true ) {
		if ( $default ) {
			echo '<option value="">' . esc_html__( 'Normal delivery (primary + backups)', 'shivbodh-mail' ) . '</option>';
		}
		foreach ( Connections::all() as $connection ) {
			echo '<option value="' . esc_attr( $connection->id ) . '" ' . selected( $selected, $connection->id, false ) . '>' . esc_html( $connection->name() . ( $connection->enabled ? '' : ' (' . __( 'disabled', 'shivbodh-mail' ) . ')' ) ) . '</option>';
		}
		if ( ! Connections::all() ) {
			echo '<option value="__default">' . esc_html__( 'WordPress default (PHP mail)', 'shivbodh-mail' ) . '</option>';
		}
	}

	/**
	 * Test email form.
	 *
	 * @param string $connection Preselected connection.
	 */
	private static function test_form( $connection = '' ) {
		$to = (string) get_user_meta( get_current_user_id(), 'sbm_test_to', true );
		if ( '' === $to ) {
			$to = wp_get_current_user()->user_email;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-form sbm-test-form">';
		Fields::action( 'test_email' );
		echo '<div class="sbm-grid">';
		echo '<div class="sbm-field"><label class="sbm-label" for="sbm-test-to">' . esc_html__( 'Send to', 'shivbodh-mail' ) . '</label><input type="email" id="sbm-test-to" name="to" class="regular-text" required value="' . esc_attr( $to ) . '" autocomplete="email"></div>';
		echo '<div class="sbm-field"><label class="sbm-label" for="sbm-test-conn">' . esc_html__( 'Connection', 'shivbodh-mail' ) . '</label><select id="sbm-test-conn" name="connection">';
		self::connection_options( $connection, false );
		echo '</select></div>';
		echo '<div class="sbm-field"><label class="sbm-label" for="sbm-test-format">' . esc_html__( 'Format', 'shivbodh-mail' ) . '</label><select id="sbm-test-format" name="format"><option value="html">HTML</option><option value="plain">' . esc_html__( 'Plain text', 'shivbodh-mail' ) . '</option></select></div>';
		echo '</div>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Send test email', 'shivbodh-mail' ) . '</button></p>';
		echo '</form>';
	}

	/*
	 * ------------------------------------------------------------------
	 * Dashboard
	 * ------------------------------------------------------------------
	 */

	/**
	 * Dashboard.
	 */
	public static function dashboard() {
		self::open( __( 'ShivBodh Mail', 'shivbodh-mail' ), '' );

		$on        = Settings::is_on();
		$conflicts = Conflicts::active();
		$chain     = Connections::default_chain();
		$totals    = Reports::totals( Log::now( -7 * DAY_IN_SECONDS ), Log::now( 60 ) );
		$today     = Reports::totals( Log::now( -DAY_IN_SECONDS ), Log::now( 60 ) );
		$queue     = Queue::status();

		echo '<div class="sbm-cards">';

		// Delivery switch.
		echo '<section class="sbm-card sbm-card-wide"><h2>' . esc_html__( 'Delivery', 'shivbodh-mail' ) . '</h2>';
		if ( $on ) {
			echo '<p>' . esc_html__( 'ShivBodh Mail delivers every email this site sends.', 'shivbodh-mail' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Delivery is off: WordPress (or another mail plugin) sends email. Add and test a connection, then switch on.', 'shivbodh-mail' ) . '</p>';
		}
		if ( $conflicts ) {
			/* translators: %s: plugin names */
			echo '<p class="sbm-warn">' . esc_html( sprintf( __( 'Other mail plugin active: %s', 'shivbodh-mail' ), implode( ', ', $conflicts ) ) ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $on ? ' data-confirm="' . esc_attr__( 'Switch delivery off? WordPress will send email on its own again.', 'shivbodh-mail' ) . '"' : '' ) . '>';
		Fields::action( 'mode' );
		echo '<input type="hidden" name="mode" value="' . esc_attr( $on ? 'off' : 'on' ) . '">';
		if ( ! $on && $conflicts ) {
			echo '<label class="sbm-check"><input type="checkbox" name="deactivate_conflicts" value="1" checked> ' . esc_html__( 'Also deactivate the other mail plugin(s)', 'shivbodh-mail' ) . '</label>';
		}
		echo '<p><button type="submit" class="button ' . ( $on ? '' : 'button-primary' ) . '">' . esc_html( $on ? __( 'Switch delivery off', 'shivbodh-mail' ) : __( 'Switch delivery on', 'shivbodh-mail' ) ) . '</button></p>';
		echo '</form></section>';

		// Chain.
		echo '<section class="sbm-card"><h2>' . esc_html__( 'Delivery order', 'shivbodh-mail' ) . '</h2><ol class="sbm-chain">';
		foreach ( $chain as $i => $connection ) {
			$cool = Limits::cooling( $connection );
			echo '<li><strong>' . esc_html( $connection->name() ) . '</strong> <span class="sbm-muted">' . esc_html( 0 === $i ? __( 'primary', 'shivbodh-mail' ) : __( 'backup', 'shivbodh-mail' ) ) . '</span>';
			if ( $cool ) {
				/* translators: %d: minutes */
				echo ' <span class="sbm-badge sbm-badge-retrying">' . esc_html( sprintf( __( 'paused %d min', 'shivbodh-mail' ), (int) ceil( $cool / 60 ) ) ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ol><p><a class="button" href="' . esc_url( self::url( 'connections' ) ) . '">' . esc_html__( 'Manage connections', 'shivbodh-mail' ) . '</a></p></section>';

		// Stats.
		echo '<section class="sbm-card"><h2>' . esc_html__( 'Last 7 days', 'shivbodh-mail' ) . '</h2><ul class="sbm-stats">';
		echo '<li><span>' . esc_html( (string) $totals['sent'] ) . '</span>' . esc_html__( 'sent', 'shivbodh-mail' ) . '</li>';
		echo '<li><span>' . esc_html( (string) $totals['failed'] ) . '</span>' . esc_html__( 'failed', 'shivbodh-mail' ) . '</li>';
		echo '<li><span>' . esc_html( (string) $totals['failover'] ) . '</span>' . esc_html__( 'saved by backup', 'shivbodh-mail' ) . '</li>';
		echo '<li><span>' . esc_html( (string) $today['total'] ) . '</span>' . esc_html__( 'in last 24 h', 'shivbodh-mail' ) . '</li>';
		echo '</ul><p><a class="button" href="' . esc_url( self::url( 'reports' ) ) . '">' . esc_html__( 'Reports', 'shivbodh-mail' ) . '</a></p></section>';

		// Queue.
		echo '<section class="sbm-card"><h2>' . esc_html__( 'Retry queue', 'shivbodh-mail' ) . '</h2>';
		/* translators: %d: count */
		echo '<p>' . esc_html( sprintf( _n( '%d email waiting for a retry.', '%d emails waiting for a retry.', $queue['count'], 'shivbodh-mail' ), $queue['count'] ) ) . '</p>';
		if ( $queue['next'] ) {
			echo '<p class="sbm-muted">' . esc_html__( 'Next attempt:', 'shivbodh-mail' ) . ' ' . esc_html( self::time( $queue['next'] ) ) . '</p>';
		}
		Fields::button_form( 'run_queue', array(), __( 'Retry now', 'shivbodh-mail' ) );
		echo '</section>';

		echo '</div>';

		// Recent problems.
		$failed = Log::query(
			array(
				'status'   => array( 'failed', 'retrying', 'partial', 'bounced' ),
				'per_page' => 5,
			)
		);
		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Recent problems', 'shivbodh-mail' ) . '</h2>';
		if ( ! $failed['rows'] ) {
			echo '<p>' . esc_html__( 'No failed emails. Everything was delivered.', 'shivbodh-mail' ) . '</p>';
		} else {
			self::log_table( $failed['rows'], false );
		}
		echo '</section>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Send a test email', 'shivbodh-mail' ) . '</h2>';
		self::test_form();
		echo '</section>';

		self::close();
	}

	/*
	 * ------------------------------------------------------------------
	 * Connections
	 * ------------------------------------------------------------------
	 */

	/**
	 * Connections screen.
	 */
	public static function connections() {
		$edit = sanitize_key( self::get( 'edit' ) );

		if ( '' !== $edit || '1' === self::get( 'new' ) ) {
			self::connection_form( $edit );

			return;
		}

		self::open( __( 'Connections', 'shivbodh-mail' ), 'connections' );

		echo '<p>' . esc_html__( 'A connection is one way to send email (an SMTP server or an email service API). The primary connection sends everything; when it fails, the backups are tried in order. Failed emails wait in the retry queue.', 'shivbodh-mail' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( self::url( 'connections', array( 'new' => 1 ) ) ) . '">' . esc_html__( 'Add connection', 'shivbodh-mail' ) . '</a>';
		if ( Importer::available() ) {
			echo ' <a class="button" href="' . esc_url( self::url( 'tools' ) . '#import' ) . '">' . esc_html__( 'Import from WP Mail SMTP', 'shivbodh-mail' ) . '</a>';
		}
		echo '</p>';

		$all = Connections::all();

		if ( ! $all ) {
			echo '<div class="sbm-card sbm-card-full"><p>' . esc_html__( 'No connections yet. Until you add one, emails go through the server\'s PHP mail().', 'shivbodh-mail' ) . '</p></div>';
			self::close();

			return;
		}

		$backups = array_values( (array) Settings::get( 'backups', array() ) );

		echo '<table class="widefat striped sbm-table"><thead><tr>';
		foreach ( array( __( 'Connection', 'shivbodh-mail' ), __( 'Role', 'shivbodh-mail' ), __( 'Status', 'shivbodh-mail' ), __( 'Sent (hour / day)', 'shivbodh-mail' ), __( 'Actions', 'shivbodh-mail' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $all as $connection ) {
			$class = Registry::get( $connection->mailer );
			$role  = Connections::role( $connection->id );
			$usage = Limits::usage( $connection );
			$cool  = Limits::cooling( $connection );

			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Connection', 'shivbodh-mail' ) . '"><strong><a href="' . esc_url( self::url( 'connections', array( 'edit' => $connection->id ) ) ) . '">' . esc_html( $connection->name() ) . '</a></strong><br><span class="sbm-muted">' . esc_html( ( $class ? $class::label() : $connection->mailer ) . ' · ' . $connection->id ) . '</span></td>';

			$role_text = 'primary' === $role ? __( 'Primary', 'shivbodh-mail' ) : ( 'backup' === $role ? sprintf( /* translators: %d: position */ __( 'Backup %d', 'shivbodh-mail' ), array_search( $connection->id, $backups, true ) + 1 ) : '—' );
			echo '<td data-label="' . esc_attr__( 'Role', 'shivbodh-mail' ) . '">' . esc_html( $role_text ) . '</td>';

			echo '<td data-label="' . esc_attr__( 'Status', 'shivbodh-mail' ) . '">';
			if ( ! $connection->enabled ) {
				echo '<span class="sbm-badge sbm-badge-blocked">' . esc_html__( 'Disabled', 'shivbodh-mail' ) . '</span>';
			} elseif ( $cool ) {
				/* translators: %d: minutes */
				echo '<span class="sbm-badge sbm-badge-retrying">' . esc_html( sprintf( __( 'Paused %d min', 'shivbodh-mail' ), (int) ceil( $cool / 60 ) ) ) . '</span>';
			} else {
				echo '<span class="sbm-badge sbm-badge-sent">' . esc_html__( 'Active', 'shivbodh-mail' ) . '</span>';
			}
			$mailer = Registry::make( $connection );
			if ( $mailer instanceof OAuthMailer && ! $mailer->is_connected() ) {
				echo ' <span class="sbm-badge sbm-badge-failed">' . esc_html__( 'Not connected', 'shivbodh-mail' ) . '</span>';
			}
			echo '</td>';

			$limits = array_filter( $connection->limits );
			echo '<td data-label="' . esc_attr__( 'Sent (hour / day)', 'shivbodh-mail' ) . '">' . esc_html( $usage['hour'] . ' / ' . $usage['day'] ) . ( $limits ? '<br><span class="sbm-muted">' . esc_html__( 'limit', 'shivbodh-mail' ) . ' ' . esc_html( implode( ' · ', array_map( static function ( $w, $n ) { return $n . '/' . $w; }, array_keys( $limits ), $limits ) ) ) . '</span>' : '' ) . '</td>'; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment

			echo '<td data-label="' . esc_attr__( 'Actions', 'shivbodh-mail' ) . '" class="sbm-actions">';
			echo '<a class="button button-small" href="' . esc_url( self::url( 'connections', array( 'edit' => $connection->id ) ) ) . '">' . esc_html__( 'Edit', 'shivbodh-mail' ) . '</a> ';
			Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => 'check' ), __( 'Check', 'shivbodh-mail' ), 'button button-small' );
			if ( 'primary' !== $role ) {
				Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => 'primary' ), __( 'Make primary', 'shivbodh-mail' ), 'button button-small' );
			}
			if ( '' === $role ) {
				Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => 'backup_add' ), __( 'Use as backup', 'shivbodh-mail' ), 'button button-small' );
			} elseif ( 'backup' === $role ) {
				Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => 'up' ), __( 'Move up', 'shivbodh-mail' ), 'button button-small' );
				Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => 'backup_remove' ), __( 'Remove as backup', 'shivbodh-mail' ), 'button button-small' );
			}
			if ( $cool ) {
				Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => 'reset_pause' ), __( 'Resume now', 'shivbodh-mail' ), 'button button-small' );
			}
			echo '</td></tr>';
		}

		echo '</tbody></table>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Test a connection', 'shivbodh-mail' ) . '</h2>';
		self::test_form( (string) Settings::get( 'primary' ) );
		echo '</section>';

		self::close();
	}

	/**
	 * Add / edit form.
	 *
	 * @param string $id Connection id ('' = new).
	 */
	private static function connection_form( $id ) {
		$connection = '' !== $id ? Connections::get( $id ) : null;

		self::open( $connection ? __( 'Edit connection', 'shivbodh-mail' ) : __( 'Add connection', 'shivbodh-mail' ), 'connections' );

		if ( '' !== $id && ! $connection ) {
			echo '<p>' . esc_html__( 'Connection not found.', 'shivbodh-mail' ) . '</p>';
			self::close();

			return;
		}

		$current = $connection ? $connection->mailer : sanitize_key( self::get( 'mailer' ) );
		if ( ! Registry::get( $current ) ) {
			$current = 'smtp';
		}

		echo '<p><a href="' . esc_url( self::url( 'connections' ) ) . '">&larr; ' . esc_html__( 'All connections', 'shivbodh-mail' ) . '</a></p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-form" id="sbm-connection-form">';
		Fields::action( 'save_connection' );
		echo '<input type="hidden" name="id" value="' . esc_attr( $connection ? $connection->id : '' ) . '">';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Mailer', 'shivbodh-mail' ) . '</h2>';
		echo '<fieldset class="sbm-mailers"><legend class="screen-reader-text">' . esc_html__( 'Mailer', 'shivbodh-mail' ) . '</legend>';
		foreach ( Registry::all() as $mailer_id => $class ) {
			echo '<label class="sbm-mailer-choice"><input type="radio" name="mailer" value="' . esc_attr( $mailer_id ) . '" ' . checked( $current, $mailer_id, false ) . '> <span><strong>' . esc_html( $class::label() ) . '</strong>' . ( $class::description() ? '<small>' . esc_html( $class::description() ) . '</small>' : '' ) . '</span></label>';
		}
		echo '</fieldset></section>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Name and status', 'shivbodh-mail' ) . '</h2><div class="sbm-grid">';
		Fields::row( 'label', 'sbm-label', array( 'label' => __( 'Name (shown in logs)', 'shivbodh-mail' ), 'type' => 'text', 'placeholder' => __( 'e.g. ZeptoMail main', 'shivbodh-mail' ) ), $connection ? $connection->label : '' );
		Fields::row( 'enabled', 'sbm-enabled', array( 'label' => __( 'Enabled', 'shivbodh-mail' ), 'type' => 'checkbox' ), $connection ? $connection->enabled : true );
		echo '</div></section>';

		foreach ( Registry::all() as $mailer_id => $class ) {
			$same = $connection && $connection->mailer === $mailer_id;

			echo '<section class="sbm-card sbm-card-full sbm-mailer-fields" data-mailer="' . esc_attr( $mailer_id ) . '"' . ( $mailer_id === $current ? '' : ' hidden' ) . '>';
			echo '<h2>' . esc_html( $class::label() ) . ' ' . esc_html__( 'settings', 'shivbodh-mail' ) . '</h2>';

			if ( $class::docs_url() ) {
				echo '<p><a href="' . esc_url( $class::docs_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Provider documentation', 'shivbodh-mail' ) . '</a></p>';
			}

			if ( 'smtp' === $mailer_id ) {
				echo '<div class="sbm-field"><label class="sbm-label" for="sbm-preset">' . esc_html__( 'Fill in for', 'shivbodh-mail' ) . '</label><select id="sbm-preset" class="sbm-preset"><option value="">' . esc_html__( 'Choose a provider (optional)', 'shivbodh-mail' ) . '</option>';
				foreach ( Smtp::presets() as $key => $preset ) {
					echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $preset[0] ) . '</option>';
				}
				echo '</select></div>';
			}

			echo '<div class="sbm-grid">';
			foreach ( $class::fields() as $key => $field ) {
				$value = '';
				if ( $same && empty( $field['secret'] ) ) {
					$value = $connection->get( $key, isset( $field['default'] ) ? $field['default'] : '' );
				} elseif ( ! $same && isset( $field['default'] ) ) {
					$value = $field['default'];
				}

				$state = array(
					'has_secret' => $same && ! empty( $field['secret'] ) && $connection->has( $key ),
					'external'   => $connection && $connection->is_external( $key ) ? $connection->constant_name( $key ) : '',
					'clear_name' => 'clear[' . $mailer_id . '][' . $key . ']',
				);

				Fields::row( 's[' . $mailer_id . '][' . $key . ']', 'sbm-' . $mailer_id . '-' . $key, $field, $value, $state );
			}
			echo '</div>';

			if ( 'oauth' === $class::kind() ) {
				echo '<div class="sbm-note"><p><strong>' . esc_html__( 'Redirect URI', 'shivbodh-mail' ) . '</strong> — ' . esc_html__( 'add this exact address to your OAuth app:', 'shivbodh-mail' ) . '</p><p><code class="sbm-copy">' . esc_html( OAuthMailer::redirect_uri() ) . '</code></p>';
				if ( $same ) {
					$mailer = Registry::make( $connection );
					if ( $mailer instanceof OAuthMailer && $mailer->is_connected() ) {
						$account = (string) $connection->get( 'account_email', '' );
						/* translators: %s: account */
						echo '<p class="sbm-ok">' . esc_html( sprintf( __( 'Connected%s.', 'shivbodh-mail' ), '' !== $account ? ' (' . $account . ')' : '' ) ) . '</p>';
					} else {
						echo '<p class="sbm-warn">' . esc_html__( 'Not connected yet. Save the client details, then click "Connect".', 'shivbodh-mail' ) . '</p>';
					}
				}
				echo '</div>';
			}

			echo '</section>';
		}

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Sender for this connection (optional)', 'shivbodh-mail' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Some providers only accept verified sender addresses. Set one here to use it with this connection.', 'shivbodh-mail' ) . '</p><div class="sbm-grid">';
		Fields::row( 'from_email', 'sbm-from-email', array( 'label' => __( 'From email', 'shivbodh-mail' ), 'type' => 'email' ), $connection ? $connection->from_email : '' );
		Fields::row( 'from_name', 'sbm-from-name', array( 'label' => __( 'From name', 'shivbodh-mail' ), 'type' => 'text' ), $connection ? $connection->from_name : '' );
		Fields::row( 'force_from', 'sbm-force-from', array( 'label' => __( 'Always use this From address with this connection', 'shivbodh-mail' ), 'type' => 'checkbox' ), $connection ? $connection->force_from : false );
		echo '</div></section>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Sending limits (rate limiting)', 'shivbodh-mail' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'When a limit is reached, the next connection is used, or the email waits in the queue. 0 = no limit.', 'shivbodh-mail' ) . '</p><div class="sbm-grid">';
		foreach ( array(
			'minute' => __( 'Per minute', 'shivbodh-mail' ),
			'hour'   => __( 'Per hour', 'shivbodh-mail' ),
			'day'    => __( 'Per day', 'shivbodh-mail' ),
		) as $window => $label ) {
			Fields::row( 'limits[' . $window . ']', 'sbm-limit-' . $window, array( 'label' => $label, 'type' => 'number' ), $connection ? $connection->limits[ $window ] : 0 );
		}
		echo '</div></section>';

		echo '<p class="sbm-submit"><button type="submit" class="button button-primary button-large">' . esc_html__( 'Save connection', 'shivbodh-mail' ) . '</button></p>';
		echo '</form>';

		if ( $connection ) {
			echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Actions', 'shivbodh-mail' ) . '</h2><div class="sbm-actions">';
			Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => 'check' ), __( 'Check credentials', 'shivbodh-mail' ) );

			$mailer = Registry::make( $connection );
			if ( $mailer instanceof OAuthMailer ) {
				Fields::button_form( 'oauth_start', array( 'id' => $connection->id ), $mailer->is_connected() ? __( 'Reconnect', 'shivbodh-mail' ) : __( 'Connect', 'shivbodh-mail' ), 'button button-primary' );
				if ( $mailer->is_connected() ) {
					Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => 'disconnect' ), __( 'Disconnect', 'shivbodh-mail' ), 'button', __( 'Remove the stored access for this account?', 'shivbodh-mail' ) );
				}
			}

			Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => $connection->enabled ? 'disable' : 'enable' ), $connection->enabled ? __( 'Disable', 'shivbodh-mail' ) : __( 'Enable', 'shivbodh-mail' ) );
			Fields::button_form( 'connection_op', array( 'id' => $connection->id, 'op' => 'delete' ), __( 'Delete connection', 'shivbodh-mail' ), 'button sbm-danger', __( 'Delete this connection? It cannot be undone.', 'shivbodh-mail' ) );
			echo '</div></section>';

			if ( in_array( $connection->mailer, Webhooks::SUPPORTED, true ) ) {
				echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Delivery events (webhook)', 'shivbodh-mail' ) . '</h2>';
				echo '<p>' . esc_html__( 'Add this URL as a webhook in the provider\'s dashboard (events: delivered, bounced, complaint, opened, clicked). The log then shows "Delivered" and bounces.', 'shivbodh-mail' ) . '</p>';
				echo '<p><code class="sbm-copy">' . esc_html( Webhooks::url( $connection ) ) . '</code></p>';
				if ( 'ses' === $connection->mailer ) {
					echo '<p class="description">' . esc_html__( 'Amazon SES: create an SNS topic, subscribe this URL (HTTPS), and set it as event destination of your configuration set. The subscription is confirmed automatically.', 'shivbodh-mail' ) . '</p>';
				}
				echo '</section>';
			}

			echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Send a test email', 'shivbodh-mail' ) . '</h2>';
			self::test_form( $connection->id );
			echo '</section>';

			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: example constant */
					__( 'Tip: secrets can also be defined in wp-config.php, e.g. define( \'%s\', \'...\' );', 'shivbodh-mail' ),
					$connection->constant_name( 'api_key' )
				)
			) . '</p>';
		}

		self::close();
	}

	/*
	 * ------------------------------------------------------------------
	 * Routing
	 * ------------------------------------------------------------------
	 */

	/**
	 * Smart routing screen.
	 */
	public static function routing() {
		self::open( __( 'Smart Routing', 'shivbodh-mail' ), 'routing' );

		$rules   = array_values( (array) Settings::get( 'routing', array() ) );
		$edit_id = sanitize_key( self::get( 'edit' ) );
		$fields  = Router::fields();
		$ops     = Router::operators();

		echo '<p>' . esc_html__( 'Send different kinds of email through different connections. Rules are checked from top to bottom; the first matching rule wins. Emails that match no rule use the normal delivery order.', 'shivbodh-mail' ) . '</p>';

		if ( $rules ) {
			echo '<table class="widefat striped sbm-table"><thead><tr><th scope="col">' . esc_html__( 'Rule', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Conditions', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Send through', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'shivbodh-mail' ) . '</th></tr></thead><tbody>';

			foreach ( $rules as $rule ) {
				$connection = Connections::get( isset( $rule['connection'] ) ? (string) $rule['connection'] : '' );
				$parts      = array();
				foreach ( (array) $rule['conditions'] as $condition ) {
					$parts[] = ( isset( $fields[ $condition['field'] ] ) ? $condition['field'] : '?' ) . ' ' . ( isset( $ops[ $condition['op'] ] ) ? $ops[ $condition['op'] ] : $condition['op'] ) . ' "' . $condition['value'] . '"';
				}

				echo '<tr><td data-label="' . esc_attr__( 'Rule', 'shivbodh-mail' ) . '"><strong>' . esc_html( '' !== $rule['name'] ? $rule['name'] : $rule['id'] ) . '</strong>' . ( empty( $rule['enabled'] ) ? ' <span class="sbm-badge sbm-badge-blocked">' . esc_html__( 'off', 'shivbodh-mail' ) . '</span>' : '' ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Conditions', 'shivbodh-mail' ) . '">' . esc_html( implode( 'any' === $rule['match'] ? ' OR ' : ' AND ', $parts ) ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Send through', 'shivbodh-mail' ) . '">' . esc_html( $connection ? $connection->name() : __( '(missing connection)', 'shivbodh-mail' ) ) . ( ! empty( $rule['use_backups'] ) ? '<br><span class="sbm-muted">' . esc_html__( 'then backups', 'shivbodh-mail' ) . '</span>' : '' ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Actions', 'shivbodh-mail' ) . '" class="sbm-actions"><a class="button button-small" href="' . esc_url( self::url( 'routing', array( 'edit' => $rule['id'] ) ) ) . '">' . esc_html__( 'Edit', 'shivbodh-mail' ) . '</a> ';
				Fields::button_form( 'rule_op', array( 'rule_id' => $rule['id'], 'op' => 'up' ), __( 'Move up', 'shivbodh-mail' ), 'button button-small' );
				Fields::button_form( 'rule_op', array( 'rule_id' => $rule['id'], 'op' => 'toggle' ), empty( $rule['enabled'] ) ? __( 'Turn on', 'shivbodh-mail' ) : __( 'Turn off', 'shivbodh-mail' ), 'button button-small' );
				Fields::button_form( 'rule_op', array( 'rule_id' => $rule['id'], 'op' => 'delete' ), __( 'Delete', 'shivbodh-mail' ), 'button button-small sbm-danger', __( 'Delete this rule?', 'shivbodh-mail' ) );
				echo '</td></tr>';
			}

			echo '</tbody></table>';
		}

		$rule = array(
			'id'          => '',
			'name'        => '',
			'enabled'     => true,
			'match'       => 'all',
			'connection'  => '',
			'use_backups' => true,
			'conditions'  => array(),
		);
		foreach ( $rules as $candidate ) {
			if ( $candidate['id'] === $edit_id ) {
				$rule = $candidate;
			}
		}

		$conditions = array_values( (array) $rule['conditions'] );
		while ( count( $conditions ) < 3 ) {
			$conditions[] = array(
				'field' => '',
				'op'    => 'equals',
				'value' => '',
			);
		}

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html( '' !== $rule['id'] ? __( 'Edit rule', 'shivbodh-mail' ) : __( 'Add a rule', 'shivbodh-mail' ) ) . '</h2>';

		if ( ! Connections::all() ) {
			echo '<p>' . esc_html__( 'Add a connection first.', 'shivbodh-mail' ) . '</p></section>';
			self::close();

			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-form">';
		Fields::action( 'save_rule' );
		echo '<input type="hidden" name="rule_id" value="' . esc_attr( $rule['id'] ) . '"><div class="sbm-grid">';
		Fields::row( 'name', 'sbm-rule-name', array( 'label' => __( 'Rule name', 'shivbodh-mail' ), 'type' => 'text', 'placeholder' => __( 'e.g. Orders through ZeptoMail', 'shivbodh-mail' ) ), $rule['name'] );
		Fields::row( 'enabled', 'sbm-rule-enabled', array( 'label' => __( 'Rule is on', 'shivbodh-mail' ), 'type' => 'checkbox' ), $rule['enabled'] );
		Fields::row(
			'match',
			'sbm-rule-match',
			array(
				'label'   => __( 'Match', 'shivbodh-mail' ),
				'type'    => 'select',
				'options' => array(
					'all' => __( 'All conditions', 'shivbodh-mail' ),
					'any' => __( 'Any condition', 'shivbodh-mail' ),
				),
			),
			$rule['match']
		);
		echo '</div>';

		echo '<fieldset class="sbm-conditions"><legend>' . esc_html__( 'Conditions', 'shivbodh-mail' ) . '</legend>';
		foreach ( $conditions as $i => $condition ) {
			echo '<div class="sbm-condition">';
			echo '<label class="screen-reader-text" for="sbm-cf-' . (int) $i . '">' . esc_html__( 'Field', 'shivbodh-mail' ) . '</label><select id="sbm-cf-' . (int) $i . '" name="cond[field][]"><option value="">' . esc_html__( '— field —', 'shivbodh-mail' ) . '</option>';
			foreach ( $fields as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '" ' . selected( $condition['field'], $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
			echo '<label class="screen-reader-text" for="sbm-co-' . (int) $i . '">' . esc_html__( 'Operator', 'shivbodh-mail' ) . '</label><select id="sbm-co-' . (int) $i . '" name="cond[op][]">';
			foreach ( $ops as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '" ' . selected( $condition['op'], $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
			echo '<label class="screen-reader-text" for="sbm-cv-' . (int) $i . '">' . esc_html__( 'Value', 'shivbodh-mail' ) . '</label><input type="text" id="sbm-cv-' . (int) $i . '" name="cond[value][]" value="' . esc_attr( $condition['value'] ) . '" placeholder="' . esc_attr__( 'value', 'shivbodh-mail' ) . '">';
			echo '</div>';
		}
		echo '<p><button type="button" class="button sbm-add-condition">' . esc_html__( 'Add condition', 'shivbodh-mail' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Examples: Email type starts with "woocommerce:" · Any recipient domain is one of "outlook.com, hotmail.com, live.com" · Sent by is "plugin:vpc-dashboard".', 'shivbodh-mail' ) . '</p>';
		echo '</fieldset>';

		echo '<div class="sbm-grid"><div class="sbm-field"><label class="sbm-label" for="sbm-rule-conn">' . esc_html__( 'Send through', 'shivbodh-mail' ) . '</label><select id="sbm-rule-conn" name="connection" required>';
		self::connection_options( $rule['connection'], false );
		echo '</select></div>';
		Fields::row( 'use_backups', 'sbm-rule-backups', array( 'label' => __( 'If it fails, continue with the backup connections', 'shivbodh-mail' ), 'type' => 'checkbox' ), ! empty( $rule['use_backups'] ) );
		echo '</div><p><button type="submit" class="button button-primary">' . esc_html__( 'Save rule', 'shivbodh-mail' ) . '</button>';
		if ( '' !== $rule['id'] ) {
			echo ' <a class="button" href="' . esc_url( self::url( 'routing' ) ) . '">' . esc_html__( 'Cancel', 'shivbodh-mail' ) . '</a>';
		}
		echo '</p></form></section>';

		self::close();
	}

	/*
	 * ------------------------------------------------------------------
	 * Log
	 * ------------------------------------------------------------------
	 */

	/**
	 * Log rows table.
	 *
	 * @param array $rows   Rows.
	 * @param bool  $select Show checkboxes.
	 */
	private static function log_table( array $rows, $select ) {
		echo '<table class="widefat striped sbm-table sbm-log-table"><thead><tr>';
		if ( $select ) {
			echo '<td class="check-column"><label class="screen-reader-text" for="sbm-select-all">' . esc_html__( 'Select all', 'shivbodh-mail' ) . '</label><input type="checkbox" id="sbm-select-all" class="sbm-select-all"></td>';
		}
		foreach ( array( __( 'Date', 'shivbodh-mail' ), __( 'Status', 'shivbodh-mail' ), __( 'To', 'shivbodh-mail' ), __( 'Subject', 'shivbodh-mail' ), __( 'Source', 'shivbodh-mail' ), __( 'Connection', 'shivbodh-mail' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$view = self::url( 'log', array( 'view' => (int) $row->id ) );
			$conn = Connections::get( (string) $row->connection_id );

			echo '<tr>';
			if ( $select ) {
				echo '<th scope="row" class="check-column"><label class="screen-reader-text" for="sbm-row-' . (int) $row->id . '">' . esc_html__( 'Select', 'shivbodh-mail' ) . '</label><input type="checkbox" id="sbm-row-' . (int) $row->id . '" name="ids[]" value="' . (int) $row->id . '" form="sbm-bulk-form"></th>';
			}
			echo '<td data-label="' . esc_attr__( 'Date', 'shivbodh-mail' ) . '"><a href="' . esc_url( $view ) . '">' . esc_html( self::time( $row->created_at ) ) . '</a></td>';
			echo '<td data-label="' . esc_attr__( 'Status', 'shivbodh-mail' ) . '">' . self::badge( (string) $row->status ) . ( (int) $row->opens > 0 ? ' <span class="sbm-badge sbm-badge-opened">' . esc_html__( 'Opened', 'shivbodh-mail' ) . '</span>' : '' ) . ( (int) $row->attempts > 1 ? ' <span class="sbm-muted">×' . (int) $row->attempts . '</span>' : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
			echo '<td data-label="' . esc_attr__( 'To', 'shivbodh-mail' ) . '" class="sbm-break">' . esc_html( (string) $row->to_display ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Subject', 'shivbodh-mail' ) . '" class="sbm-break"><a href="' . esc_url( $view ) . '">' . esc_html( '' !== (string) $row->subject ? (string) $row->subject : __( '(no subject)', 'shivbodh-mail' ) ) . '</a>' . ( 'failed' === $row->status || 'retrying' === $row->status ? '<br><span class="sbm-error-text">' . esc_html( wp_html_excerpt( (string) $row->error, 140, '…' ) ) . '</span>' : '' ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Source', 'shivbodh-mail' ) . '">' . esc_html( '' !== (string) $row->tag ? (string) $row->tag : Initiator::source_name( (string) $row->source ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Connection', 'shivbodh-mail' ) . '">' . esc_html( $conn ? $conn->name() : (string) $row->connection_id ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Email log screen.
	 */
	public static function log() {
		$view = absint( self::get( 'view' ) );

		if ( $view ) {
			self::log_detail( $view );

			return;
		}

		self::open( __( 'Email Log', 'shivbodh-mail' ), 'log' );

		$args = array(
			'status'     => array_filter( array( sanitize_key( self::get( 'status' ) ) ) ),
			'connection' => sanitize_key( self::get( 'connection' ) ),
			'source'     => self::get( 'source' ),
			'search'     => self::get( 's' ),
			'from'       => self::get( 'from' ),
			'to'         => self::get( 'to' ),
			'page'       => max( 1, absint( self::get( 'paged' ) ) ),
			'per_page'   => 25,
		);

		$result = Log::query( $args );

		echo '<form method="get" class="sbm-filters" role="search"><input type="hidden" name="page" value="' . esc_attr( Admin::SLUG . '-log' ) . '">';
		echo '<label class="screen-reader-text" for="sbm-f-status">' . esc_html__( 'Status', 'shivbodh-mail' ) . '</label><select id="sbm-f-status" name="status"><option value="">' . esc_html__( 'All statuses', 'shivbodh-mail' ) . '</option>';
		foreach ( array( 'sent', 'delivered', 'failed', 'retrying', 'queued', 'partial', 'bounced', 'blocked' ) as $status ) {
			echo '<option value="' . esc_attr( $status ) . '" ' . selected( isset( $args['status'][0] ) ? $args['status'][0] : '', $status, false ) . '>' . wp_strip_all_tags( self::badge( $status ) ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- stripped escaped label.
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="sbm-f-conn">' . esc_html__( 'Connection', 'shivbodh-mail' ) . '</label><select id="sbm-f-conn" name="connection"><option value="">' . esc_html__( 'All connections', 'shivbodh-mail' ) . '</option>';
		foreach ( Connections::all() as $connection ) {
			echo '<option value="' . esc_attr( $connection->id ) . '" ' . selected( $args['connection'], $connection->id, false ) . '>' . esc_html( $connection->name() ) . '</option>';
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="sbm-f-from">' . esc_html__( 'From date', 'shivbodh-mail' ) . '</label><input type="date" id="sbm-f-from" name="from" value="' . esc_attr( $args['from'] ) . '">';
		echo '<label class="screen-reader-text" for="sbm-f-to">' . esc_html__( 'To date', 'shivbodh-mail' ) . '</label><input type="date" id="sbm-f-to" name="to" value="' . esc_attr( $args['to'] ) . '">';
		echo '<label class="screen-reader-text" for="sbm-f-s">' . esc_html__( 'Search', 'shivbodh-mail' ) . '</label><input type="search" id="sbm-f-s" name="s" value="' . esc_attr( $args['search'] ) . '" placeholder="' . esc_attr__( 'Subject, address or message id', 'shivbodh-mail' ) . '">';
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'shivbodh-mail' ) . '</button></form>';

		/* translators: %d: count */
		echo '<p class="sbm-muted">' . esc_html( sprintf( _n( '%d email', '%d emails', $result['total'], 'shivbodh-mail' ), $result['total'] ) ) . '</p>';

		if ( $result['rows'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="sbm-bulk-form" class="sbm-bulk" data-confirm-delete="' . esc_attr__( 'Delete the selected emails from the log?', 'shivbodh-mail' ) . '">';
			Fields::action( 'log_bulk' );
			echo '<label class="screen-reader-text" for="sbm-bulk-op">' . esc_html__( 'Bulk action', 'shivbodh-mail' ) . '</label><select id="sbm-bulk-op" name="op"><option value="resend">' . esc_html__( 'Resend', 'shivbodh-mail' ) . '</option><option value="retry">' . esc_html__( 'Retry now (waiting emails)', 'shivbodh-mail' ) . '</option><option value="delete">' . esc_html__( 'Delete', 'shivbodh-mail' ) . '</option></select> ';
			echo '<button type="submit" class="button">' . esc_html__( 'Apply to selected', 'shivbodh-mail' ) . '</button></form>';

			self::log_table( $result['rows'], true );

			$pages = (int) ceil( $result['total'] / $args['per_page'] );
			if ( $pages > 1 ) {
				echo '<nav class="sbm-pagination" aria-label="' . esc_attr__( 'Pages', 'shivbodh-mail' ) . '">';
				echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core function output.
					array(
						'base'      => add_query_arg( 'paged', '%#%' ),
						'format'    => '',
						'current'   => $args['page'],
						'total'     => $pages,
						'prev_text' => '&larr;',
						'next_text' => '&rarr;',
					)
				);
				echo '</nav>';
			}
		} else {
			echo '<div class="sbm-card sbm-card-full"><p>' . esc_html__( 'No emails found.', 'shivbodh-mail' ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-export">';
		Fields::action( 'export' );
		echo '<input type="hidden" name="format" value="csv">';
		foreach ( array( 'status' => isset( $args['status'][0] ) ? $args['status'][0] : '', 'search' => $args['search'], 'from' => $args['from'], 'to' => $args['to'] ) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<button type="submit" class="button">' . esc_html__( 'Export these emails (CSV)', 'shivbodh-mail' ) . '</button></form>';

		self::close();
	}

	/**
	 * One email.
	 *
	 * @param int $id Log id.
	 */
	private static function log_detail( $id ) {
		self::open( __( 'Email details', 'shivbodh-mail' ), 'log' );

		$row = Log::get( $id );

		echo '<p><a href="' . esc_url( self::url( 'log' ) ) . '">&larr; ' . esc_html__( 'Email log', 'shivbodh-mail' ) . '</a></p>';

		if ( ! $row ) {
			echo '<p>' . esc_html__( 'Email not found (it may have been removed by the retention setting).', 'shivbodh-mail' ) . '</p>';
			self::close();

			return;
		}

		$recipients = json_decode( (string) $row->recipients, true );
		$reply_to   = json_decode( (string) $row->reply_to, true );
		$headers    = json_decode( (string) $row->headers, true );
		$atts       = json_decode( (string) $row->attachments, true );
		$conn       = Connections::get( (string) $row->connection_id );

		$format = static function ( $list ) {
			$out = array();
			foreach ( (array) $list as $a ) {
				if ( isset( $a[0] ) ) {
					$out[] = '' !== $a[1] ? $a[1] . ' <' . $a[0] . '>' : $a[0];
				}
			}

			return implode( ', ', $out );
		};

		echo '<section class="sbm-card sbm-card-full"><h2 class="sbm-break">' . esc_html( '' !== (string) $row->subject ? (string) $row->subject : __( '(no subject)', 'shivbodh-mail' ) ) . '</h2>';
		echo '<dl class="sbm-dl">';
		$items = array(
			__( 'Status', 'shivbodh-mail' )      => self::badge( (string) $row->status ),
			__( 'Date', 'shivbodh-mail' )        => esc_html( self::time( $row->created_at ) ),
			__( 'From', 'shivbodh-mail' )        => esc_html( ( '' !== (string) $row->from_name ? $row->from_name . ' ' : '' ) . '<' . $row->from_email . '>' ),
			__( 'To', 'shivbodh-mail' )          => esc_html( $format( isset( $recipients['to'] ) ? $recipients['to'] : array() ) ),
			__( 'Cc', 'shivbodh-mail' )          => esc_html( $format( isset( $recipients['cc'] ) ? $recipients['cc'] : array() ) ),
			__( 'Bcc', 'shivbodh-mail' )         => esc_html( $format( isset( $recipients['bcc'] ) ? $recipients['bcc'] : array() ) ),
			__( 'Reply-To', 'shivbodh-mail' )    => esc_html( $format( $reply_to ) ),
			__( 'Sent by', 'shivbodh-mail' )     => esc_html( Initiator::source_name( (string) $row->source ) . ( '' !== (string) $row->tag ? ' · ' . $row->tag : '' ) ),
			__( 'Source file', 'shivbodh-mail' ) => esc_html( (string) $row->source_file ),
			__( 'Connection', 'shivbodh-mail' )  => esc_html( $conn ? $conn->name() : (string) $row->connection_id ),
			__( 'Provider id', 'shivbodh-mail' ) => esc_html( (string) $row->provider_id ),
			__( 'Message-ID', 'shivbodh-mail' )  => esc_html( (string) $row->message_id ),
			__( 'Attempts', 'shivbodh-mail' )    => esc_html( (string) $row->attempts . ( $row->next_attempt_at ? ' · ' . __( 'next', 'shivbodh-mail' ) . ' ' . self::time( $row->next_attempt_at ) : '' ) ),
			__( 'Opens / clicks', 'shivbodh-mail' ) => esc_html( (int) $row->opens . ' / ' . (int) $row->clicks ),
		);
		foreach ( $items as $label => $html ) {
			if ( '' === wp_strip_all_tags( $html ) ) {
				continue;
			}
			echo '<dt>' . esc_html( $label ) . '</dt><dd class="sbm-break">' . $html . '</dd>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</dl>';

		if ( '' !== (string) $row->error ) {
			echo '<div class="sbm-note sbm-note-error"><strong>' . esc_html__( 'Problem', 'shivbodh-mail' ) . ':</strong> <span class="sbm-break">' . esc_html( (string) $row->error ) . '</span></div>';
		}
		if ( $row->is_sensitive ) {
			echo '<p class="sbm-muted">' . esc_html__( 'This email contains a login link or code, so its content is not stored.', 'shivbodh-mail' ) . '</p>';
		}
		echo '</section>';

		// Actions.
		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Actions', 'shivbodh-mail' ) . '</h2>';
		if ( in_array( $row->status, array( 'retrying', 'queued' ), true ) ) {
			Fields::button_form( 'log_resend', array( 'id' => (int) $row->id, 'op' => 'retry' ), __( 'Retry now', 'shivbodh-mail' ), 'button button-primary' );
		}
		if ( Resender::possible( $row ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-form sbm-resend-form">';
			Fields::action( 'log_resend' );
			echo '<input type="hidden" name="id" value="' . (int) $row->id . '"><input type="hidden" name="op" value="resend"><div class="sbm-grid">';
			echo '<div class="sbm-field"><label class="sbm-label" for="sbm-resend-to">' . esc_html__( 'Resend to (empty = original recipients)', 'shivbodh-mail' ) . '</label><input type="email" id="sbm-resend-to" name="to" class="regular-text"></div>';
			echo '<div class="sbm-field"><label class="sbm-label" for="sbm-resend-conn">' . esc_html__( 'Through', 'shivbodh-mail' ) . '</label><select id="sbm-resend-conn" name="connection">';
			self::connection_options( '', true );
			echo '</select></div></div><p><button type="submit" class="button">' . esc_html__( 'Resend', 'shivbodh-mail' ) . '</button></p></form>';

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-inline-form">';
			Fields::action( 'export' );
			echo '<input type="hidden" name="format" value="eml"><input type="hidden" name="id" value="' . (int) $row->id . '"><button type="submit" class="button">' . esc_html__( 'Download .eml', 'shivbodh-mail' ) . '</button></form> ';
		}
		Fields::button_form( 'log_resend', array( 'id' => (int) $row->id, 'op' => 'delete' ), __( 'Delete from log', 'shivbodh-mail' ), 'button sbm-danger', __( 'Delete this email from the log?', 'shivbodh-mail' ) );
		echo '</section>';

		// Attempts timeline.
		$attempts = Log::attempts( (int) $row->id );
		if ( $attempts ) {
			echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Delivery attempts', 'shivbodh-mail' ) . '</h2><ol class="sbm-timeline">';
			foreach ( $attempts as $attempt ) {
				$c = Connections::get( (string) $attempt->connection_id );
				echo '<li class="' . ( $attempt->ok ? 'is-ok' : 'is-fail' ) . '"><strong>' . esc_html( $c ? $c->name() : (string) $attempt->connection_id ) . '</strong> · ' . esc_html( self::time( $attempt->created_at ) ) . ' · ' . esc_html( (string) $attempt->duration_ms ) . ' ms<br><span class="sbm-break">' . esc_html( ( $attempt->ok ? __( 'Accepted', 'shivbodh-mail' ) : __( 'Failed', 'shivbodh-mail' ) ) . ( '' !== (string) $attempt->code ? ' [' . $attempt->code . ']' : '' ) . ' ' . $attempt->message ) . '</span>';
				if ( ! empty( $attempt->transcript ) ) {
					echo '<details><summary>' . esc_html__( 'SMTP conversation', 'shivbodh-mail' ) . '</summary><pre class="sbm-pre">' . esc_html( (string) $attempt->transcript ) . '</pre></details>';
				}
				echo '</li>';
			}
			echo '</ol></section>';
		}

		// Provider events.
		$events = Log::events_for( (int) $row->id );
		if ( $events ) {
			echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Events', 'shivbodh-mail' ) . '</h2><ul class="sbm-timeline">';
			foreach ( $events as $event ) {
				echo '<li><strong>' . esc_html( (string) $event->type ) . '</strong> · ' . esc_html( self::time( $event->created_at ) ) . '<br><span class="sbm-break">' . esc_html( (string) $event->message ) . '</span></li>';
			}
			echo '</ul></section>';
		}

		// Content.
		if ( null !== $row->body_html && '' !== (string) $row->body_html ) {
			$csp = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data: https:; style-src \'unsafe-inline\'; font-src https: data:">';
			echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Preview', 'shivbodh-mail' ) . '</h2>';
			echo '<iframe class="sbm-preview" sandbox="" referrerpolicy="no-referrer" title="' . esc_attr__( 'Email preview', 'shivbodh-mail' ) . '" srcdoc="' . esc_attr( $csp . (string) $row->body_html ) . '"></iframe>';
			echo '</section>';
		}
		if ( null !== $row->body_text && '' !== (string) $row->body_text ) {
			echo '<section class="sbm-card sbm-card-full"><details><summary>' . esc_html__( 'Plain-text version', 'shivbodh-mail' ) . '</summary><pre class="sbm-pre">' . esc_html( (string) $row->body_text ) . '</pre></details></section>';
		}

		if ( is_array( $atts ) && $atts ) {
			echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Attachments', 'shivbodh-mail' ) . '</h2><ul>';
			foreach ( $atts as $att ) {
				echo '<li>' . esc_html( $att['name'] . ' (' . size_format( (int) $att['size'] ) . ', ' . $att['type'] . ')' . ( ! empty( $att['inline'] ) ? ' — ' . __( 'inline image', 'shivbodh-mail' ) : '' ) . ( ! empty( $att['file'] ) && is_readable( $att['file'] ) ? ' — ' . __( 'copy stored', 'shivbodh-mail' ) : '' ) ) . '</li>';
			}
			echo '</ul></section>';
		}

		if ( is_array( $headers ) && $headers ) {
			echo '<section class="sbm-card sbm-card-full"><details><summary>' . esc_html__( 'Custom headers', 'shivbodh-mail' ) . '</summary><pre class="sbm-pre">';
			foreach ( $headers as $header ) {
				echo esc_html( $header[0] . ': ' . $header[1] ) . "\n";
			}
			echo '</pre></details></section>';
		}

		self::close();
	}

	/*
	 * ------------------------------------------------------------------
	 * Reports
	 * ------------------------------------------------------------------
	 */

	/**
	 * Reports.
	 */
	public static function reports() {
		self::open( __( 'Email Reports', 'shivbodh-mail' ), 'reports' );

		$days = absint( self::get( 'days' ) );
		$days = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
		$from = Log::now( -$days * DAY_IN_SECONDS );
		$to   = Log::now( 60 );

		echo '<p class="sbm-period">';
		foreach ( array( 7, 30, 90 ) as $option ) {
			/* translators: %d: days */
			echo '<a class="button' . ( $option === $days ? ' button-primary' : '' ) . '" href="' . esc_url( self::url( 'reports', array( 'days' => $option ) ) ) . '"' . ( $option === $days ? ' aria-current="true"' : '' ) . '>' . esc_html( sprintf( __( '%d days', 'shivbodh-mail' ), $option ) ) . '</a> ';
		}
		echo '</p>';

		$t = Reports::totals( $from, $to );

		echo '<ul class="sbm-stats sbm-stats-wide">';
		$cards = array(
			__( 'Total', 'shivbodh-mail' )           => $t['total'],
			__( 'Sent', 'shivbodh-mail' )            => $t['sent'],
			__( 'Delivered', 'shivbodh-mail' )       => $t['delivered'],
			__( 'Failed', 'shivbodh-mail' )          => $t['failed'],
			__( 'Waiting', 'shivbodh-mail' )         => $t['waiting'],
			__( 'Saved by backup', 'shivbodh-mail' ) => $t['failover'],
			__( 'Opened', 'shivbodh-mail' )          => $t['opened'],
			__( 'Clicked', 'shivbodh-mail' )         => $t['clicked'],
		);
		foreach ( $cards as $label => $value ) {
			echo '<li><span>' . esc_html( (string) $value ) . '</span>' . esc_html( $label ) . '</li>';
		}
		echo '</ul>';

		// Daily chart.
		$daily = Reports::daily( $days );
		$max   = 1;
		foreach ( $daily as $day ) {
			$max = max( $max, $day['total'] );
		}

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Emails per day', 'shivbodh-mail' ) . '</h2>';
		echo '<div class="sbm-chart" role="img" aria-label="' . esc_attr__( 'Emails per day; dark part = failed', 'shivbodh-mail' ) . '">';
		foreach ( $daily as $day ) {
			$sent_h = (int) round( max( 0, $day['total'] - $day['failed'] ) / $max * 160 );
			$fail_h = (int) round( $day['failed'] / $max * 160 );
			echo '<div class="sbm-chart-col" title="' . esc_attr( wp_date( 'j M', strtotime( $day['day'] . ' 12:00:00' ) ) . ': ' . $day['total'] . ' (' . $day['failed'] . ' ' . __( 'failed', 'shivbodh-mail' ) . ', ' . $day['opened'] . ' ' . __( 'opened', 'shivbodh-mail' ) . ')' ) . '"><span class="sbm-chart-fail" style="height:' . esc_attr( (string) $fail_h ) . 'px"></span><span class="sbm-chart-ok" style="height:' . esc_attr( (string) max( $day['total'] ? 2 : 0, $sent_h ) ) . 'px"></span></div>';
		}
		echo '</div><p class="sbm-muted">' . esc_html( wp_date( 'j M', strtotime( $daily[0]['day'] . ' 12:00:00' ) ) . ' — ' . wp_date( 'j M Y' ) ) . '</p></section>';

		echo '<div class="sbm-cards">';

		echo '<section class="sbm-card"><h2>' . esc_html__( 'Connections', 'shivbodh-mail' ) . '</h2><table class="widefat striped sbm-table"><thead><tr><th scope="col">' . esc_html__( 'Connection', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Sent', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Failed attempts', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Avg time', 'shivbodh-mail' ) . '</th></tr></thead><tbody>';
		foreach ( Reports::connections( $from, $to ) as $item ) {
			echo '<tr><td data-label="' . esc_attr__( 'Connection', 'shivbodh-mail' ) . '">' . esc_html( $item['name'] ) . '</td><td data-label="' . esc_attr__( 'Sent', 'shivbodh-mail' ) . '">' . esc_html( (string) $item['sent'] ) . '</td><td data-label="' . esc_attr__( 'Failed attempts', 'shivbodh-mail' ) . '">' . esc_html( (string) $item['failed'] ) . '</td><td data-label="' . esc_attr__( 'Avg time', 'shivbodh-mail' ) . '">' . esc_html( $item['avg_ms'] ? $item['avg_ms'] . ' ms' : '—' ) . '</td></tr>';
		}
		echo '</tbody></table></section>';

		echo '<section class="sbm-card"><h2>' . esc_html__( 'Sent by', 'shivbodh-mail' ) . '</h2><table class="widefat striped sbm-table"><thead><tr><th scope="col">' . esc_html__( 'Source', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Emails', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Failed', 'shivbodh-mail' ) . '</th></tr></thead><tbody>';
		foreach ( Reports::sources( $from, $to ) as $item ) {
			echo '<tr><td data-label="' . esc_attr__( 'Source', 'shivbodh-mail' ) . '">' . esc_html( $item['name'] ) . '</td><td data-label="' . esc_attr__( 'Emails', 'shivbodh-mail' ) . '">' . esc_html( (string) $item['total'] ) . '</td><td data-label="' . esc_attr__( 'Failed', 'shivbodh-mail' ) . '">' . esc_html( (string) $item['failed'] ) . '</td></tr>';
		}
		echo '</tbody></table></section>';

		echo '</div>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Most sent emails', 'shivbodh-mail' ) . '</h2><table class="widefat striped sbm-table"><thead><tr><th scope="col">' . esc_html__( 'Subject', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Emails', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Failed', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Opened', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Clicked', 'shivbodh-mail' ) . '</th></tr></thead><tbody>';
		foreach ( Reports::top_subjects( $from, $to, 10 ) as $item ) {
			echo '<tr><td data-label="' . esc_attr__( 'Subject', 'shivbodh-mail' ) . '" class="sbm-break">' . esc_html( $item['subject'] ) . '</td><td data-label="' . esc_attr__( 'Emails', 'shivbodh-mail' ) . '">' . esc_html( (string) $item['total'] ) . '</td><td data-label="' . esc_attr__( 'Failed', 'shivbodh-mail' ) . '">' . esc_html( (string) $item['failed'] ) . '</td><td data-label="' . esc_attr__( 'Opened', 'shivbodh-mail' ) . '">' . esc_html( (string) $item['opened'] ) . '</td><td data-label="' . esc_attr__( 'Clicked', 'shivbodh-mail' ) . '">' . esc_html( (string) $item['clicked'] ) . '</td></tr>';
		}
		echo '</tbody></table></section>';

		$errors = Reports::top_errors( $from );
		if ( $errors ) {
			echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Most common errors', 'shivbodh-mail' ) . '</h2><table class="widefat striped sbm-table"><thead><tr><th scope="col">' . esc_html__( 'Connection', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Error', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Times', 'shivbodh-mail' ) . '</th><th scope="col">' . esc_html__( 'Last', 'shivbodh-mail' ) . '</th></tr></thead><tbody>';
			foreach ( $errors as $error ) {
				$c = Connections::get( (string) $error['connection_id'] );
				echo '<tr><td data-label="' . esc_attr__( 'Connection', 'shivbodh-mail' ) . '">' . esc_html( $c ? $c->name() : (string) $error['connection_id'] ) . '</td><td data-label="' . esc_attr__( 'Error', 'shivbodh-mail' ) . '" class="sbm-break">' . esc_html( (string) $error['message'] ) . '</td><td data-label="' . esc_attr__( 'Times', 'shivbodh-mail' ) . '">' . esc_html( (string) $error['n'] ) . '</td><td data-label="' . esc_attr__( 'Last', 'shivbodh-mail' ) . '">' . esc_html( self::time( $error['last_at'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></section>';
		}

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Weekly summary email', 'shivbodh-mail' ) . '</h2><p>' . esc_html__( 'A summary is emailed every Monday. Recipients are set in Settings.', 'shivbodh-mail' ) . '</p>';
		Fields::button_form( 'send_summary', array(), __( 'Send the summary now', 'shivbodh-mail' ) );
		echo '</section>';

		self::close();
	}

	/*
	 * ------------------------------------------------------------------
	 * Alerts
	 * ------------------------------------------------------------------
	 */

	/**
	 * Alerts.
	 */
	public static function alerts() {
		self::open( __( 'Alerts', 'shivbodh-mail' ), 'alerts' );

		echo '<p>' . esc_html__( 'Get told immediately when email delivery has a problem. Repeats of the same problem are held back for the throttle time.', 'shivbodh-mail' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-form">';
		Fields::action( 'save_alerts' );

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'When', 'shivbodh-mail' ) . '</h2>';
		Fields::row( 'enabled', 'sbm-alerts-enabled', array( 'label' => __( 'Send alerts', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'alerts.enabled', false ) );
		foreach ( Alerts::events() as $event => $label ) {
			Fields::row( 'events[' . $event . ']', 'sbm-event-' . $event, array( 'label' => $label, 'type' => 'checkbox' ), Settings::get( 'alerts.events.' . $event, false ) );
		}
		Fields::row( 'throttle', 'sbm-throttle', array( 'label' => __( 'Throttle (minutes between repeats of the same alert)', 'shivbodh-mail' ), 'type' => 'number' ), Settings::get( 'alerts.throttle', 30 ) );
		echo '</section>';

		$channels = array(
			'email'    => array(
				'to' => array( __( 'Send to (comma separated, empty = site admin email)', 'shivbodh-mail' ), 'text', false ),
			),
			'slack'    => array(
				'url' => array( __( 'Incoming webhook URL', 'shivbodh-mail' ), 'password', true ),
			),
			'teams'    => array(
				'url' => array( __( 'Workflow / incoming webhook URL', 'shivbodh-mail' ), 'password', true ),
			),
			'discord'  => array(
				'url' => array( __( 'Webhook URL', 'shivbodh-mail' ), 'password', true ),
			),
			'telegram' => array(
				'token'   => array( __( 'Bot token', 'shivbodh-mail' ), 'password', true ),
				'chat_id' => array( __( 'Chat ID', 'shivbodh-mail' ), 'text', false ),
			),
			'twilio'   => array(
				'sid'   => array( __( 'Account SID', 'shivbodh-mail' ), 'text', false ),
				'token' => array( __( 'Auth token', 'shivbodh-mail' ), 'password', true ),
				'from'  => array( __( 'From number', 'shivbodh-mail' ), 'text', false ),
				'to'    => array( __( 'To number', 'shivbodh-mail' ), 'text', false ),
			),
			'whatsapp' => array(
				'token'    => array( __( 'Access token', 'shivbodh-mail' ), 'password', true ),
				'phone_id' => array( __( 'Phone number ID', 'shivbodh-mail' ), 'text', false ),
				'to'       => array( __( 'Send to (with country code)', 'shivbodh-mail' ), 'text', false ),
				'template' => array( __( 'Approved template name (one body parameter)', 'shivbodh-mail' ), 'text', false ),
				'language' => array( __( 'Template language code', 'shivbodh-mail' ), 'text', false ),
			),
			'webhook'  => array(
				'url'    => array( __( 'URL (receives JSON)', 'shivbodh-mail' ), 'text', false ),
				'secret' => array( __( 'Signing secret (X-SBM-Signature: sha256=HMAC)', 'shivbodh-mail' ), 'password', true ),
			),
		);

		echo '<div class="sbm-cards">';
		foreach ( Alerts::channels() as $channel => $label ) {
			echo '<section class="sbm-card"><h2>' . esc_html( $label ) . '</h2>';
			Fields::row( 'ch[' . $channel . '][enabled]', 'sbm-ch-' . $channel, array( 'label' => __( 'Use this channel', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'alerts.channels.' . $channel . '.enabled', false ) );

			foreach ( $channels[ $channel ] as $key => $spec ) {
				$path = 'alerts.channels.' . $channel . '.' . $key;
				Fields::row(
					'ch[' . $channel . '][' . $key . ']',
					'sbm-ch-' . $channel . '-' . $key,
					array(
						'label'  => $spec[0],
						'type'   => $spec[1],
						'secret' => $spec[2],
					),
					$spec[2] ? '' : (string) Settings::get( $path, '' ),
					array(
						'has_secret' => $spec[2] && Settings::has_secret( $path ),
						'clear_name' => 'clear[' . $channel . '][' . $key . ']',
					)
				);
			}

			if ( 'whatsapp' === $channel ) {
				echo '<p class="description">' . esc_html__( 'Without a template, a plain text message is sent; WhatsApp only delivers that within 24 hours of the recipient\'s last message to your number.', 'shivbodh-mail' ) . '</p>';
			}
			echo '</section>';
		}
		echo '</div>';

		echo '<p class="sbm-submit"><button type="submit" class="button button-primary button-large">' . esc_html__( 'Save alerts', 'shivbodh-mail' ) . '</button></p></form>';

		Fields::button_form( 'test_alert', array(), __( 'Send a test alert', 'shivbodh-mail' ) );

		self::close();
	}

	/*
	 * ------------------------------------------------------------------
	 * Controls
	 * ------------------------------------------------------------------
	 */

	/**
	 * Email controls.
	 */
	public static function controls() {
		self::open( __( 'Email Controls', 'shivbodh-mail' ), 'controls' );

		echo '<p>' . esc_html__( 'Tick a notification to stop WordPress from sending it. Emails from WooCommerce, forms and other plugins are not affected.', 'shivbodh-mail' ) . '</p>';

		$disabled = (array) Settings::get( 'controls', array() );
		$groups   = array();
		foreach ( Controls::all() as $key => $control ) {
			$groups[ $control[0] ][ $key ] = $control[1];
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-form">';
		Fields::action( 'save_controls' );
		echo '<div class="sbm-cards">';
		foreach ( $groups as $group => $items ) {
			echo '<section class="sbm-card"><h2>' . esc_html( $group ) . '</h2>';
			foreach ( $items as $key => $label ) {
				/* translators: %s: notification */
				Fields::row( 'controls[' . $key . ']', 'sbm-control-' . $key, array( 'label' => sprintf( __( 'Do not send: %s', 'shivbodh-mail' ), $label ), 'type' => 'checkbox' ), ! empty( $disabled[ $key ] ) );
			}
			echo '</section>';
		}
		echo '</div><p class="sbm-submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save controls', 'shivbodh-mail' ) . '</button></p></form>';

		self::close();
	}

	/*
	 * ------------------------------------------------------------------
	 * Tools
	 * ------------------------------------------------------------------
	 */

	/**
	 * Tools.
	 */
	public static function tools() {
		self::open( __( 'Tools', 'shivbodh-mail' ), 'tools' );

		echo '<section class="sbm-card sbm-card-full" id="test"><h2>' . esc_html__( 'Email test', 'shivbodh-mail' ) . '</h2>';
		self::test_form();
		echo '</section>';

		// Domain check.
		$check = get_transient( 'sbm_domain_check_' . get_current_user_id() );
		$from  = (string) Settings::get( 'from_email', get_option( 'admin_email' ) );
		$host  = false !== strrpos( $from, '@' ) ? substr( $from, strrpos( $from, '@' ) + 1 ) : (string) wp_parse_url( home_url(), PHP_URL_HOST );

		echo '<section class="sbm-card sbm-card-full" id="domain"><h2>' . esc_html__( 'Domain checker (SPF, DKIM, DMARC)', 'shivbodh-mail' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-form">';
		Fields::action( 'domain_check' );
		echo '<div class="sbm-grid">';
		Fields::row( 'domain', 'sbm-dc-domain', array( 'label' => __( 'Sending domain', 'shivbodh-mail' ), 'type' => 'text' ), is_array( $check ) ? $check['domain'] : $host );
		echo '<div class="sbm-field"><label class="sbm-label" for="sbm-dc-conn">' . esc_html__( 'Check for connection', 'shivbodh-mail' ) . '</label><select id="sbm-dc-conn" name="connection">';
		self::connection_options( is_array( $check ) ? $check['connection'] : (string) Settings::get( 'primary' ), false );
		echo '</select></div>';
		Fields::row( 'selector', 'sbm-dc-selector', array( 'label' => __( 'DKIM selector from your provider (optional)', 'shivbodh-mail' ), 'type' => 'text' ), is_array( $check ) ? $check['selector'] : '' );
		echo '</div><p><button type="submit" class="button">' . esc_html__( 'Check domain', 'shivbodh-mail' ) . '</button></p></form>';

		if ( is_array( $check ) && ! empty( $check['results'] ) ) {
			echo '<ul class="sbm-checks">';
			foreach ( $check['results'] as $item ) {
				echo '<li class="is-' . esc_attr( $item[1] ) . '"><strong>' . esc_html( $item[0] ) . '</strong> <span class="sbm-badge sbm-badge-' . esc_attr( 'pass' === $item[1] ? 'sent' : ( 'warn' === $item[1] ? 'retrying' : 'failed' ) ) . '">' . esc_html( strtoupper( $item[1] ) ) . '</span><br><span class="sbm-break">' . esc_html( $item[2] ) . '</span></li>';
			}
			echo '</ul>';
		}
		echo '</section>';

		// Import.
		echo '<section class="sbm-card sbm-card-full" id="import"><h2>' . esc_html__( 'Switch from WP Mail SMTP', 'shivbodh-mail' ) . '</h2>';
		if ( Importer::available() ) {
			$preview = Importer::preview();
			/* translators: %s: mailer */
			echo '<p>' . esc_html( sprintf( __( 'WP Mail SMTP settings found (active mailer: %s). Importing creates these connections; WP Mail SMTP itself is not changed:', 'shivbodh-mail' ), $preview['active'] ) ) . '</p><ul class="sbm-list">';
			foreach ( $preview['connections'] as $item ) {
				echo '<li>' . esc_html( $item[1] . ( $item[3] ? ' — ' . __( 'primary', 'shivbodh-mail' ) : '' ) . ( $item[2] ? '' : ' — ' . __( 'incomplete, will be disabled', 'shivbodh-mail' ) ) ) . '</li>';
			}
			echo '</ul>';
			Fields::button_form( 'import_wpms', array(), __( 'Import WP Mail SMTP settings', 'shivbodh-mail' ), 'button button-primary' );
		} else {
			echo '<p>' . esc_html__( 'No WP Mail SMTP settings found on this site.', 'shivbodh-mail' ) . '</p>';
		}

		$conflicts = Conflicts::active();
		if ( $conflicts ) {
			/* translators: %s: plugins */
			echo '<p class="sbm-warn">' . esc_html( sprintf( __( 'Active mail plugins: %s', 'shivbodh-mail' ), implode( ', ', $conflicts ) ) ) . '</p>';
			Fields::button_form( 'deactivate_conflicts', array(), __( 'Deactivate them', 'shivbodh-mail' ), 'button', __( 'Deactivate the other mail plugins now?', 'shivbodh-mail' ) );
		}
		echo '</section>';

		// Settings backup.
		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Export / import settings', 'shivbodh-mail' ) . '</h2>';
		echo '<p>' . esc_html__( 'Use the same setup on another website. API keys, passwords and tokens are never exported.', 'shivbodh-mail' ) . '</p>';
		Fields::button_form( 'export_settings', array(), __( 'Download settings', 'shivbodh-mail' ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" enctype="multipart/form-data" class="sbm-form">';
		Fields::action( 'import_settings' );
		echo '<label class="sbm-label" for="sbm-import-file">' . esc_html__( 'Settings file', 'shivbodh-mail' ) . '</label><input type="file" id="sbm-import-file" name="file" accept="application/json,.json" required> <button type="submit" class="button">' . esc_html__( 'Import', 'shivbodh-mail' ) . '</button></form>';
		echo '</section>';

		// Maintenance.
		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Maintenance', 'shivbodh-mail' ) . '</h2><div class="sbm-actions">';
		Fields::button_form( 'run_queue', array(), __( 'Run the retry queue now', 'shivbodh-mail' ) );
		Fields::button_form( 'purge_log', array(), __( 'Apply log retention now', 'shivbodh-mail' ) );
		echo '</div></section>';

		// System info.
		global $wpdb;
		$cron  = wp_next_scheduled( Queue::HOOK );
		$info  = array(
			'ShivBodh Mail'        => SBM_VERSION . ' (db ' . (int) get_option( 'sbm_db_version' ) . ')',
			'WordPress'            => get_bloginfo( 'version' ),
			'PHP'                  => PHP_VERSION,
			'Database'             => $wpdb->db_server_info(),
			'PHPMailer'            => class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ? \PHPMailer\PHPMailer\PHPMailer::VERSION : '?',
			'Extensions'           => implode( ', ', array_filter( array( extension_loaded( 'openssl' ) ? 'openssl' : '', extension_loaded( 'curl' ) ? 'curl' : '', extension_loaded( 'sodium' ) ? 'sodium' : 'sodium (polyfill)', extension_loaded( 'mbstring' ) ? 'mbstring' : '' ) ) ),
			'WP-Cron'              => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? __( 'triggered by server cron', 'shivbodh-mail' ) : __( 'triggered by visits', 'shivbodh-mail' ) ) . ( $cron ? ' · ' . __( 'next queue check', 'shivbodh-mail' ) . ' ' . wp_date( 'j M H:i', $cron ) : '' ),
			'Attachment storage'   => '' !== Storage::dir() ? __( 'writable', 'shivbodh-mail' ) : __( 'NOT writable', 'shivbodh-mail' ),
			'wp_mail()'            => '' === Conflicts::pluggable_override() ? __( 'WordPress core', 'shivbodh-mail' ) : Conflicts::pluggable_override(),
			'Mailer conflicts'     => '' !== Conflicts::runtime() ? Conflicts::runtime() : __( 'none', 'shivbodh-mail' ),
		);
		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'System information', 'shivbodh-mail' ) . '</h2><dl class="sbm-dl">';
		foreach ( $info as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd class="sbm-break">' . esc_html( (string) $value ) . '</dd>';
		}
		echo '</dl></section>';

		self::close();
	}

	/*
	 * ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------
	 */

	/**
	 * Settings.
	 */
	public static function settings() {
		self::open( __( 'Settings', 'shivbodh-mail' ), 'settings' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-form">';
		Fields::action( 'save_settings' );

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Sender', 'shivbodh-mail' ) . '</h2><div class="sbm-grid">';
		Fields::row( 'from_email', 'sbm-s-from', array( 'label' => __( 'From email', 'shivbodh-mail' ), 'type' => 'email', 'help' => __( 'Use an address on your own domain that your provider has verified.', 'shivbodh-mail' ) ), Settings::get( 'from_email', '' ) );
		Fields::row( 'force_from_email', 'sbm-s-force-from', array( 'label' => __( 'Use this From email for every email (recommended)', 'shivbodh-mail' ), 'type' => 'checkbox', 'help' => __( 'The original sender (e.g. a contact form visitor) is kept as Reply-To.', 'shivbodh-mail' ) ), Settings::get( 'force_from_email' ) );
		Fields::row( 'from_name', 'sbm-s-name', array( 'label' => __( 'From name', 'shivbodh-mail' ), 'type' => 'text' ), Settings::get( 'from_name', '' ) );
		Fields::row( 'force_from_name', 'sbm-s-force-name', array( 'label' => __( 'Use this From name for every email', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'force_from_name' ) );
		Fields::row( 'return_path', 'sbm-s-rp', array( 'label' => __( 'Return-Path = From email (bounces come back to you)', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'return_path', true ) );
		Fields::row( 'reply_to_original_from', 'sbm-s-rt', array( 'label' => __( 'Keep the original sender as Reply-To when the From address is replaced', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'reply_to_original_from', true ) );
		Fields::row( 'auto_text', 'sbm-s-text', array( 'label' => __( 'Add a plain-text version to HTML emails (better inbox placement)', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'auto_text', true ) );
		Fields::row( 'message_id_domain', 'sbm-s-mid', array( 'label' => __( 'Use the From domain in the Message-ID', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'message_id_domain', true ) );
		echo '</div></section>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Retry queue and optimized sending', 'shivbodh-mail' ) . '</h2><div class="sbm-grid">';
		Fields::row( 'queue_enabled', 'sbm-s-q', array( 'label' => __( 'Retry emails that could not be delivered', 'shivbodh-mail' ), 'type' => 'checkbox', 'help' => __( 'Waits 1, 5, 15, 30 minutes, then 1, 2, 4, 8, 12, 24 hours.', 'shivbodh-mail' ) ), Settings::get( 'queue.enabled', true ) );
		Fields::row( 'queue_max_attempts', 'sbm-s-qmax', array( 'label' => __( 'Maximum attempts per email', 'shivbodh-mail' ), 'type' => 'number' ), Settings::get( 'queue.max_attempts', 10 ) );
		Fields::row( 'queue_async', 'sbm-s-async', array( 'label' => __( 'Optimized sending: send emails in the background (faster pages)', 'shivbodh-mail' ), 'type' => 'checkbox', 'help' => __( 'Emails leave on the next cron run. Login codes and password emails are always sent immediately.', 'shivbodh-mail' ) ), Settings::get( 'queue.async', false ) );
		echo '</div></section>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Email log', 'shivbodh-mail' ) . '</h2><div class="sbm-grid">';
		Fields::row( 'log_enabled', 'sbm-s-log', array( 'label' => __( 'Keep a log of every email', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'log.enabled', true ) );
		Fields::row( 'log_store_content', 'sbm-s-content', array( 'label' => __( 'Store email content (needed for preview and resend)', 'shivbodh-mail' ), 'type' => 'checkbox', 'help' => __( 'Emails with login links or codes are never stored.', 'shivbodh-mail' ) ), Settings::get( 'log.store_content', true ) );
		Fields::row( 'log_save_attachments', 'sbm-s-att', array( 'label' => __( 'Store copies of attachments (resend with attachments)', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'log.save_attachments', false ) );
		Fields::row( 'log_retention_days', 'sbm-s-ret', array( 'label' => __( 'Keep log entries for (days)', 'shivbodh-mail' ), 'type' => 'number' ), Settings::get( 'log.retention_days', 90 ) );
		Fields::row( 'log_content_days', 'sbm-s-cret', array( 'label' => __( 'Keep content and attachments for (days)', 'shivbodh-mail' ), 'type' => 'number' ), Settings::get( 'log.content_days', 30 ) );
		echo '</div></section>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Open and click tracking', 'shivbodh-mail' ) . '</h2><div class="sbm-grid">';
		Fields::row( 'tracking_opens', 'sbm-s-to', array( 'label' => __( 'Track opens (invisible image)', 'shivbodh-mail' ), 'type' => 'checkbox', 'help' => __( 'Some mail apps load images automatically, so opens are an estimate.', 'shivbodh-mail' ) ), Settings::get( 'tracking.opens', false ) );
		Fields::row( 'tracking_clicks', 'sbm-s-tc', array( 'label' => __( 'Track link clicks (links go through this website)', 'shivbodh-mail' ), 'type' => 'checkbox', 'help' => __( 'Unsubscribe links and login/password emails are never changed.', 'shivbodh-mail' ) ), Settings::get( 'tracking.clicks', false ) );
		echo '</div></section>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Weekly summary', 'shivbodh-mail' ) . '</h2><div class="sbm-grid">';
		Fields::row( 'summary_enabled', 'sbm-s-sum', array( 'label' => __( 'Email a summary every Monday', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'summary.enabled', true ) );
		Fields::row( 'summary_to', 'sbm-s-sumto', array( 'label' => __( 'Send to (comma separated, empty = site admin email)', 'shivbodh-mail' ), 'type' => 'text' ), Settings::get( 'summary.to', '' ) );
		echo '</div></section>';

		echo '<section class="sbm-card sbm-card-full"><h2>' . esc_html__( 'Advanced', 'shivbodh-mail' ) . '</h2><div class="sbm-grid">';
		Fields::row( 'block_all', 'sbm-s-block', array( 'label' => __( 'Block all emails (for a staging copy; emails are only logged)', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'block_all' ) );
		Fields::row( 'debug', 'sbm-s-debug', array( 'label' => __( 'Keep the SMTP conversation of successful sends too', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'debug' ) );
		Fields::row( 'uninstall_remove', 'sbm-s-uninstall', array( 'label' => __( 'Delete all ShivBodh Mail data when the plugin is deleted', 'shivbodh-mail' ), 'type' => 'checkbox' ), Settings::get( 'uninstall_remove' ) );
		echo '</div></section>';

		echo '<p class="sbm-submit"><button type="submit" class="button button-primary button-large">' . esc_html__( 'Save settings', 'shivbodh-mail' ) . '</button></p></form>';

		self::close();
	}
}
