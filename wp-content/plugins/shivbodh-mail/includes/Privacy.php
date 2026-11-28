<?php
/**
 * WordPress privacy tools (export / erase personal data) and Site Health.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the email log to Tools > Export / Erase Personal Data and adds Site
 * Health checks.
 */
final class Privacy {

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health_tests' ) );
		add_filter( 'debug_information', array( __CLASS__, 'debug_information' ) );
	}

	/**
	 * Exporter registration.
	 *
	 * @param array $exporters Exporters.
	 *
	 * @return array
	 */
	public static function exporters( $exporters ) {
		$exporters['shivbodh-mail'] = array(
			'exporter_friendly_name' => __( 'Email log (ShivBodh Mail)', 'shivbodh-mail' ),
			'callback'               => array( __CLASS__, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Eraser registration.
	 *
	 * @param array $erasers Erasers.
	 *
	 * @return array
	 */
	public static function erasers( $erasers ) {
		$erasers['shivbodh-mail'] = array(
			'eraser_friendly_name' => __( 'Email log (ShivBodh Mail)', 'shivbodh-mail' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Rows that mention an address.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 *
	 * @return array
	 */
	private static function rows_for( $email, $page ) {
		global $wpdb;

		$table = Log::table();
		$like  = '%' . $wpdb->esc_like( '"' . $email . '"' ) . '%';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, subject, status FROM {$table} WHERE recipients LIKE %s OR from_email = %s OR reply_to LIKE %s ORDER BY id ASC LIMIT 100 OFFSET %d", $like, $email, $like, ( max( 1, (int) $page ) - 1 ) * 100 ) );
	}

	/**
	 * Export.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 *
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		$rows = self::rows_for( (string) $email, $page );
		$data = array();

		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'shivbodh-mail',
				'group_label' => __( 'Emails sent by this website', 'shivbodh-mail' ),
				'item_id'     => 'sbm-email-' . (int) $row->id,
				'data'        => array(
					array(
						'name'  => __( 'Date (UTC)', 'shivbodh-mail' ),
						'value' => $row->created_at,
					),
					array(
						'name'  => __( 'Subject', 'shivbodh-mail' ),
						'value' => (string) $row->subject,
					),
					array(
						'name'  => __( 'Status', 'shivbodh-mail' ),
						'value' => (string) $row->status,
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < 100,
		);
	}

	/**
	 * Erase.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 *
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		$rows = self::rows_for( (string) $email, 1 );
		$ids  = wp_list_pluck( $rows, 'id' );

		$removed = $ids ? Log::delete( $ids ) : 0;

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $rows ) < 100,
		);
	}

	/**
	 * Site Health tests.
	 *
	 * @param array $tests Tests.
	 *
	 * @return array
	 */
	public static function site_health_tests( $tests ) {
		$tests['direct']['shivbodh_mail'] = array(
			'label' => __( 'Email delivery', 'shivbodh-mail' ),
			'test'  => array( __CLASS__, 'health_test' ),
		);

		return $tests;
	}

	/**
	 * Site Health test.
	 *
	 * @return array
	 */
	public static function health_test() {
		$result = array(
			'label'       => __( 'Emails are delivered by ShivBodh Mail', 'shivbodh-mail' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Email', 'shivbodh-mail' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Recent emails were delivered without problems.', 'shivbodh-mail' ) . '</p>',
			'actions'     => '<a href="' . esc_url( admin_url( 'admin.php?page=shivbodh-mail' ) ) . '">' . esc_html__( 'Open ShivBodh Mail', 'shivbodh-mail' ) . '</a>',
			'test'        => 'shivbodh_mail',
		);

		if ( ! Settings::is_on() ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'ShivBodh Mail is installed but not delivering email', 'shivbodh-mail' );
			$result['description'] = '<p>' . esc_html__( 'Switch delivery on after adding and testing a connection.', 'shivbodh-mail' ) . '</p>';

			return $result;
		}

		$counts = Log::counts_since( Log::now( -DAY_IN_SECONDS ) );
		$failed = isset( $counts['failed'] ) ? (int) $counts['failed'] : 0;
		$queue  = Queue::status();

		if ( $failed > 0 || $queue['count'] > 0 ) {
			$result['status']      = $failed > 0 ? 'critical' : 'recommended';
			$result['label']       = __( 'Some emails were not delivered recently', 'shivbodh-mail' );
			$result['description'] = '<p>' . esc_html(
				sprintf(
					/* translators: 1: failed, 2: waiting */
					__( 'In the last 24 hours %1$d emails failed and %2$d are waiting for a retry.', 'shivbodh-mail' ),
					$failed,
					$queue['count']
				)
			) . '</p>';
		}

		return $result;
	}

	/**
	 * Site Health > Info section.
	 *
	 * @param array $info Info.
	 *
	 * @return array
	 */
	public static function debug_information( $info ) {
		$primary = Connections::primary();

		$info['shivbodh-mail'] = array(
			'label'  => 'ShivBodh Mail',
			'fields' => array(
				'version' => array(
					'label' => __( 'Version', 'shivbodh-mail' ),
					'value' => SBM_VERSION,
				),
				'mode'    => array(
					'label' => __( 'Delivery', 'shivbodh-mail' ),
					'value' => Settings::is_on() ? __( 'On', 'shivbodh-mail' ) : __( 'Off', 'shivbodh-mail' ),
				),
				'primary' => array(
					'label' => __( 'Primary connection', 'shivbodh-mail' ),
					'value' => $primary->name() . ' (' . $primary->mailer . ')',
				),
				'backups' => array(
					'label' => __( 'Backup connections', 'shivbodh-mail' ),
					'value' => (string) count( (array) Settings::get( 'backups', array() ) ),
				),
				'queue'   => array(
					'label' => __( 'Waiting for retry', 'shivbodh-mail' ),
					'value' => (string) Queue::status()['count'],
				),
			),
		);

		return $info;
	}
}
