<?php
/**
 * Admin bootstrap: menu, assets, notices, dashboard widget, admin bar, OAuth return.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail\Admin;

use ShivBodh\Mail\Conflicts;
use ShivBodh\Mail\Connections;
use ShivBodh\Mail\Log;
use ShivBodh\Mail\Mailers\OAuthMailer;
use ShivBodh\Mail\Mailers\Registry;
use ShivBodh\Mail\Plugin;
use ShivBodh\Mail\Queue;
use ShivBodh\Mail\Reports;
use ShivBodh\Mail\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens live under one top-level menu.
 */
final class Admin {

	const SLUG = 'shivbodh-mail';

	/**
	 * Capability required for every screen and action.
	 *
	 * @return string
	 */
	public static function capability() {
		/**
		 * Filter the capability needed to manage ShivBodh Mail.
		 *
		 * @param string $capability Capability.
		 */
		return (string) apply_filters( 'sbm_capability', 'manage_options' );
	}

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_init', array( __CLASS__, 'admin_init' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SBM_FILE ), array( __CLASS__, 'action_links' ) );

		Actions::register();
	}

	/**
	 * Maintenance on admin requests.
	 */
	public static function admin_init() {
		Log::maybe_install();

		if ( current_user_can( self::capability() ) ) {
			Plugin::schedule();
		}

		self::maybe_oauth_return();
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		$cap = self::capability();

		add_menu_page( __( 'ShivBodh Mail', 'shivbodh-mail' ), __( 'ShivBodh Mail', 'shivbodh-mail' ), $cap, self::SLUG, array( Screens::class, 'dashboard' ), 'dashicons-email-alt2', 81 );

		$pages = array(
			self::SLUG                 => array( __( 'Dashboard', 'shivbodh-mail' ), 'dashboard' ),
			self::SLUG . '-connections' => array( __( 'Connections', 'shivbodh-mail' ), 'connections' ),
			self::SLUG . '-routing'    => array( __( 'Smart Routing', 'shivbodh-mail' ), 'routing' ),
			self::SLUG . '-log'        => array( __( 'Email Log', 'shivbodh-mail' ), 'log' ),
			self::SLUG . '-reports'    => array( __( 'Reports', 'shivbodh-mail' ), 'reports' ),
			self::SLUG . '-alerts'     => array( __( 'Alerts', 'shivbodh-mail' ), 'alerts' ),
			self::SLUG . '-controls'   => array( __( 'Email Controls', 'shivbodh-mail' ), 'controls' ),
			self::SLUG . '-tools'      => array( __( 'Tools', 'shivbodh-mail' ), 'tools' ),
			self::SLUG . '-settings'   => array( __( 'Settings', 'shivbodh-mail' ), 'settings' ),
		);

		foreach ( $pages as $slug => $page ) {
			add_submenu_page( self::SLUG, $page[0] . ' — ShivBodh Mail', $page[0], $cap, $slug, array( Screens::class, $page[1] ) );
		}
	}

	/**
	 * Is this one of our screens?
	 *
	 * @return bool
	 */
	public static function is_our_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return 0 === strpos( $page, self::SLUG );
	}

	/**
	 * Assets on our screens.
	 */
	public static function assets() {
		if ( ! self::is_our_screen() ) {
			return;
		}

		$url = plugins_url( 'assets/', SBM_FILE );

		wp_enqueue_style( 'sbm-admin', $url . 'admin.css', array(), SBM_VERSION );
		wp_enqueue_script( 'sbm-admin', $url . 'admin.js', array(), SBM_VERSION, true );
		wp_localize_script(
			'sbm-admin',
			'sbmAdmin',
			array(
				'confirmDelete' => __( 'Delete this? It cannot be undone.', 'shivbodh-mail' ),
				'confirmOff'    => __( 'Switch delivery off? WordPress will send email on its own again.', 'shivbodh-mail' ),
				'presets'       => self::smtp_presets(),
			)
		);
	}

	/**
	 * SMTP presets for the connection form.
	 *
	 * @return array
	 */
	private static function smtp_presets() {
		$out = array();

		foreach ( \ShivBodh\Mail\Mailers\Smtp::presets() as $key => $preset ) {
			$out[ $key ] = array(
				'host'       => $preset[1],
				'port'       => $preset[2],
				'encryption' => $preset[3],
				'auth'       => $preset[4],
				'autotls'    => 'local' !== $key,
			);
		}

		return $out;
	}

	/**
	 * Plugin list links.
	 *
	 * @param array $links Links.
	 *
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Dashboard', 'shivbodh-mail' ) . '</a>' );

		return $links;
	}

	/**
	 * One-time notice after an action.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message.
	 * @param string $details Pre-formatted details (shown in a <pre>).
	 */
	public static function flash( $type, $message, $details = '' ) {
		set_transient(
			'sbm_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'details' => $details,
			),
			120
		);
	}

	/**
	 * Notices: flash messages on our screens, problems on all admin screens.
	 */
	public static function notices() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}

		if ( self::is_our_screen() ) {
			$flash = get_transient( 'sbm_flash_' . get_current_user_id() );

			if ( is_array( $flash ) ) {
				delete_transient( 'sbm_flash_' . get_current_user_id() );

				echo '<div class="notice notice-' . esc_attr( $flash['type'] ) . ' is-dismissible sbm-flash"><p>' . esc_html( $flash['message'] ) . '</p>';
				if ( '' !== $flash['details'] ) {
					echo '<pre class="sbm-pre">' . esc_html( $flash['details'] ) . '</pre>';
				}
				echo '</div>';
			}
		}

		if ( ! Settings::is_on() ) {
			return;
		}

		$conflicts = Conflicts::active();
		if ( $conflicts ) {
			echo '<div class="notice notice-error"><p>' . esc_html(
				sprintf(
					/* translators: %s: plugin names */
					__( 'ShivBodh Mail: another mail plugin is active (%s). Deactivate it so that only one plugin delivers email.', 'shivbodh-mail' ),
					implode( ', ', $conflicts )
				)
			) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-tools#import' ) ) . '">' . esc_html__( 'Open Tools', 'shivbodh-mail' ) . '</a></p></div>';
		}

		$override = Conflicts::pluggable_override();
		if ( '' !== $override ) {
			echo '<div class="notice notice-error"><p>' . esc_html(
				sprintf(
					/* translators: %s: file */
					__( 'ShivBodh Mail: wp_mail() is replaced by %s, so ShivBodh Mail cannot deliver email.', 'shivbodh-mail' ),
					$override
				)
			) . '</p></div>';
		}
	}

	/**
	 * Dashboard widget.
	 */
	public static function dashboard_widget() {
		if ( current_user_can( self::capability() ) ) {
			wp_add_dashboard_widget( 'sbm_dashboard', __( 'Email delivery (ShivBodh Mail)', 'shivbodh-mail' ), array( __CLASS__, 'render_widget' ) );
		}
	}

	/**
	 * Widget body.
	 */
	public static function render_widget() {
		$totals = Reports::totals( Log::now( -7 * DAY_IN_SECONDS ), Log::now( 60 ) );
		$daily  = Reports::daily( 7 );
		$queue  = Queue::status();
		$max    = 1;

		foreach ( $daily as $day ) {
			$max = max( $max, $day['total'] );
		}

		echo '<div class="sbm-widget">';
		echo '<p><strong>' . esc_html( Settings::is_on() ? __( 'Delivery is on', 'shivbodh-mail' ) : __( 'Delivery is off', 'shivbodh-mail' ) ) . '</strong> · ' . esc_html( Connections::primary()->name() ) . '</p>';
		echo '<ul class="sbm-widget-stats">';
		echo '<li><span>' . esc_html( (string) $totals['sent'] ) . '</span> ' . esc_html__( 'sent', 'shivbodh-mail' ) . '</li>';
		echo '<li><span>' . esc_html( (string) $totals['failed'] ) . '</span> ' . esc_html__( 'failed', 'shivbodh-mail' ) . '</li>';
		echo '<li><span>' . esc_html( (string) $queue['count'] ) . '</span> ' . esc_html__( 'waiting', 'shivbodh-mail' ) . '</li>';
		echo '<li><span>' . esc_html( (string) $totals['failover'] ) . '</span> ' . esc_html__( 'by backup', 'shivbodh-mail' ) . '</li>';
		echo '</ul>';
		echo '<div class="sbm-bars" role="img" aria-label="' . esc_attr__( 'Emails per day, last 7 days', 'shivbodh-mail' ) . '">';
		foreach ( $daily as $day ) {
			$h = (int) round( $day['total'] / $max * 60 );
			echo '<span class="sbm-bar" style="height:' . esc_attr( (string) max( 2, $h ) ) . 'px" title="' . esc_attr( $day['day'] . ': ' . $day['total'] . ' / ' . $day['failed'] . ' ' . __( 'failed', 'shivbodh-mail' ) ) . '"></span>';
		}
		echo '</div>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-log' ) ) . '">' . esc_html__( 'Email log', 'shivbodh-mail' ) . '</a> · <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-reports' ) ) . '">' . esc_html__( 'Reports', 'shivbodh-mail' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Admin bar warning when emails failed in the last 24 hours.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! is_admin_bar_showing() || ! current_user_can( self::capability() ) || ! Settings::is_on() ) {
			return;
		}

		$failed = get_transient( 'sbm_bar_failed' );

		if ( false === $failed ) {
			$counts = Log::exists() ? Log::counts_since( Log::now( -DAY_IN_SECONDS ) ) : array();
			$failed = isset( $counts['failed'] ) ? (int) $counts['failed'] : 0;
			set_transient( 'sbm_bar_failed', $failed, 5 * MINUTE_IN_SECONDS );
		}

		if ( (int) $failed <= 0 ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => 'sbm-failed',
				/* translators: %d: count */
				'title' => '<span class="ab-icon dashicons dashicons-email-alt2" aria-hidden="true"></span><span class="ab-label">' . esc_html( sprintf( _n( '%d email failed', '%d emails failed', (int) $failed, 'shivbodh-mail' ), (int) $failed ) ) . '</span>',
				'href'  => admin_url( 'admin.php?page=' . self::SLUG . '-log&status=failed' ),
				'meta'  => array( 'class' => 'sbm-admin-bar-failed' ),
			)
		);
	}

	/**
	 * State parameter for OAuth.
	 *
	 * @param string $connection_id Connection id.
	 *
	 * @return string
	 */
	public static function oauth_state( $connection_id ) {
		return 'sbm.' . $connection_id . '.' . wp_create_nonce( 'sbm_oauth_' . $connection_id );
	}

	/**
	 * Handle the OAuth redirect back to admin-post.php.
	 */
	private static function maybe_oauth_return() {
		global $pagenow;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified through the state nonce.
		if ( 'admin-post.php' !== $pagenow || empty( $_GET['state'] ) || 0 !== strpos( sanitize_text_field( wp_unslash( $_GET['state'] ) ), 'sbm.' ) ) {
			return;
		}

		$state = explode( '.', sanitize_text_field( wp_unslash( $_GET['state'] ) ) );
		$id    = isset( $state[1] ) ? sanitize_key( $state[1] ) : '';
		$back  = admin_url( 'admin.php?page=' . self::SLUG . '-connections&edit=' . rawurlencode( $id ) );

		if ( ! current_user_can( self::capability() ) || ! isset( $state[2] ) || ! wp_verify_nonce( $state[2], 'sbm_oauth_' . $id ) ) {
			wp_die( esc_html__( 'The authorization link has expired. Please start again from the connection screen.', 'shivbodh-mail' ), 403 );
		}

		$connection = Connections::get( $id );
		$mailer     = $connection ? Registry::make( $connection ) : null;

		if ( ! $mailer instanceof OAuthMailer ) {
			wp_die( esc_html__( 'Unknown connection.', 'shivbodh-mail' ), 404 );
		}

		if ( ! empty( $_GET['error'] ) ) {
			$error = sanitize_text_field( wp_unslash( $_GET['error'] ) ) . ( ! empty( $_GET['error_description'] ) ? ': ' . sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '' );
			self::flash( 'error', __( 'Authorization was not completed.', 'shivbodh-mail' ), $error );
			wp_safe_redirect( $back );
			exit;
		}

		$code   = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$result = $mailer->exchange_code( $code );
		// phpcs:enable

		if ( $result->ok ) {
			self::flash( 'success', __( 'Connected. Send a test email to confirm.', 'shivbodh-mail' ) );
		} else {
			self::flash( 'error', __( 'Connecting failed.', 'shivbodh-mail' ), $result->summary() );
		}

		wp_safe_redirect( $back );
		exit;
	}
}
