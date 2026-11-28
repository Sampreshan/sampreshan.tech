<?php
/**
 * Uninstall: remove data only when the owner asked for it in Settings.
 *
 * @package ShivBodh\Mail
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove everything for the current site.
 */
function sbm_uninstall_site() {
	global $wpdb;

	$settings = get_option( 'sbm_settings', array() );

	foreach ( array( 'sbm_queue_run', 'sbm_daily', 'sbm_weekly_summary' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}

	if ( ! is_array( $settings ) || empty( $settings['uninstall_remove'] ) ) {
		// Keep log and settings (re-installing continues where it stopped).
		return;
	}

	$key = get_option( 'sbm_storage_key' );
	if ( is_string( $key ) && preg_match( '/^[a-f0-9]{32}$/', $key ) ) {
		$uploads = wp_upload_dir( null, false );
		$dir     = rtrim( $uploads['basedir'], '/\\' ) . '/shivbodh-mail-' . $key;

		if ( is_dir( $dir ) ) {
			$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $items as $item ) {
				if ( $item->isDir() ) {
					@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				} else {
					wp_delete_file( $item->getPathname() );
				}
			}
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	foreach ( array( 'sbm_log', 'sbm_attempts', 'sbm_events' ) as $table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	foreach ( array( 'sbm_settings', 'sbm_connections', 'sbm_db_version', 'sbm_breaker', 'sbm_alert_throttle', 'sbm_runtime_conflict', 'sbm_storage_key', 'sbm_queue_lock', 'sbm_activated' ) as $option ) {
		delete_option( $option );
	}

	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_sbm\\_%' OR option_name LIKE '\\_transient\\_timeout\\_sbm\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = 'sbm_test_to'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $sbm_site_id ) {
		switch_to_blog( $sbm_site_id );
		sbm_uninstall_site();
		restore_current_blog();
	}
} else {
	sbm_uninstall_site();
}
