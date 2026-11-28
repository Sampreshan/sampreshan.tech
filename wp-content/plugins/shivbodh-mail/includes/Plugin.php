<?php
/**
 * Bootstrap: hooks, cron jobs, activation.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Wires everything together. Only cheap hook registrations run on every request;
 * nothing touches the database until an email is sent or an admin screen opens.
 */
final class Plugin {

	const CRON_DAILY  = 'sbm_daily';
	const CRON_WEEKLY = 'sbm_weekly_summary';

	/** @var bool */
	private static $booted = false;

	/**
	 * Register hooks.
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( defined( 'SBM_DISABLE' ) && SBM_DISABLE ) {
			add_action( 'admin_notices', array( __CLASS__, 'disabled_notice' ) );

			return;
		}

		// Sending. Priority PHP_INT_MAX: we see the final values other plugins set.
		add_filter( 'wp_mail', array( Engine::class, 'on_wp_mail' ), PHP_INT_MAX );
		add_filter( 'pre_wp_mail', array( Engine::class, 'on_pre_wp_mail' ), PHP_INT_MAX );
		add_filter( 'wp_mail_from', array( Engine::class, 'filter_from_email' ), PHP_INT_MAX );
		add_filter( 'wp_mail_from_name', array( Engine::class, 'filter_from_name' ), PHP_INT_MAX );

		// Background jobs.
		add_action( Queue::HOOK, array( __CLASS__, 'queue_cron' ) );
		add_action( self::CRON_DAILY, array( __CLASS__, 'daily' ) );
		add_action( self::CRON_WEEKLY, array( __CLASS__, 'weekly' ) );

		// Public endpoints.
		add_action( 'init', array( Tracking::class, 'handle' ), 0 );
		add_action( 'rest_api_init', array( Webhooks::class, 'register' ) );

		add_action( 'plugins_loaded', array( __CLASS__, 'loaded' ), 20 );
	}

	/**
	 * After all plugins are loaded.
	 */
	public static function loaded() {
		add_action( 'init', array( __CLASS__, 'textdomain' ) );

		Controls::register();
		Privacy::register();

		if ( is_admin() || wp_doing_ajax() ) {
			Admin\Admin::init();
		}

		add_action( 'admin_bar_menu', array( Admin\Admin::class, 'admin_bar' ), 90 );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'sbmail', CLI::class );
		}
	}

	/**
	 * Load translations (WordPress 6.7+ expects this on "init").
	 */
	public static function textdomain() {
		load_plugin_textdomain( 'shivbodh-mail', false, dirname( plugin_basename( SBM_FILE ) ) . '/languages' );
	}

	/**
	 * Queue cron callback (arguments ignored).
	 */
	public static function queue_cron() {
		Queue::run();
	}

	/**
	 * Daily maintenance.
	 */
	public static function daily() {
		Log::purge();
		Alerts::check_backlog();
		Queue::run();
	}

	/**
	 * Weekly summary.
	 */
	public static function weekly() {
		Reports::send_summary( false );
	}

	/**
	 * Activation.
	 *
	 * @param bool $network_wide Network activation.
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids' ) ) as $site_id ) {
				switch_to_blog( $site_id );
				self::activate_site();
				restore_current_blog();
			}

			return;
		}

		self::activate_site();
	}

	/**
	 * Activation for one site.
	 */
	private static function activate_site() {
		Log::install();
		self::schedule();

		add_option( 'sbm_activated', time(), '', false );
	}

	/**
	 * Make sure recurring events exist.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( Queue::HOOK ) ) {
			wp_schedule_event( time() + 600, 'hourly', Queue::HOOK );
		}

		$tz = wp_timezone();

		if ( ! wp_next_scheduled( self::CRON_DAILY ) ) {
			$daily = new \DateTimeImmutable( 'tomorrow 03:17', $tz );
			wp_schedule_event( $daily->getTimestamp(), 'daily', self::CRON_DAILY );
		}

		if ( ! wp_next_scheduled( self::CRON_WEEKLY ) ) {
			$weekly = new \DateTimeImmutable( 'next monday 09:00', $tz );
			wp_schedule_event( $weekly->getTimestamp(), 'weekly', self::CRON_WEEKLY );
		}
	}

	/**
	 * Deactivation: stop jobs (data is kept).
	 */
	public static function deactivate() {
		wp_unschedule_hook( Queue::HOOK );
		wp_unschedule_hook( self::CRON_DAILY );
		wp_unschedule_hook( self::CRON_WEEKLY );
	}

	/**
	 * Notice when disabled by constant.
	 */
	public static function disabled_notice() {
		if ( current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'ShivBodh Mail is switched off by SBM_DISABLE in wp-config.php. WordPress sends email on its own.', 'shivbodh-mail' ) . '</p></div>';
		}
	}
}
