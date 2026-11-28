<?php
/**
 * Private storage for attachments of emails waiting for a retry (and saved
 * attachments for resend when enabled).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Files live in a directory with an unguessable name, are given unguessable names
 * themselves and are deleted as soon as the email is delivered or purged.
 * Define SBM_STORAGE_DIR to keep them outside the web root.
 */
final class Storage {

	/**
	 * Base directory (created on demand).
	 *
	 * @return string Empty when not writable.
	 */
	public static function dir() {
		if ( defined( 'SBM_STORAGE_DIR' ) && '' !== (string) SBM_STORAGE_DIR ) {
			$dir = rtrim( (string) SBM_STORAGE_DIR, '/\\' );
		} else {
			$key = get_option( 'sbm_storage_key' );

			if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{32}$/', $key ) ) {
				$key = bin2hex( random_bytes( 16 ) );
				update_option( 'sbm_storage_key', $key, false );
			}

			$uploads = wp_upload_dir( null, false );
			$dir     = rtrim( $uploads['basedir'], '/\\' ) . '/shivbodh-mail-' . $key;
		}

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		self::protect( $dir );

		return $dir;
	}

	/**
	 * Deny web access and directory listing.
	 *
	 * @param string $dir Directory.
	 */
	private static function protect( $dir ) {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "Require all denied\nDeny from all\n",
			'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
		);

		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * Directory for one email.
	 *
	 * @param int  $log_id Log id.
	 * @param bool $create Create it.
	 *
	 * @return string
	 */
	private static function email_dir( $log_id, $create ) {
		$base = self::dir();

		if ( '' === $base ) {
			return '';
		}

		$dir = $base . '/' . (int) $log_id . '-' . Crypto::sign( 'storage-' . (int) $log_id, 16 );

		if ( $create && ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		if ( $create ) {
			self::protect( $dir );
		}

		return $dir;
	}

	/**
	 * Copy the attachments of a message into storage and point the message at the copies.
	 *
	 * @param int     $log_id  Log id.
	 * @param Message $message Message (modified).
	 *
	 * @return true|string True, or an error message.
	 */
	public static function persist( $log_id, Message $message ) {
		if ( ! $message->attachments ) {
			return true;
		}

		$dir = self::email_dir( $log_id, true );
		if ( '' === $dir ) {
			return __( 'The attachment storage folder is not writable.', 'shivbodh-mail' );
		}

		foreach ( $message->attachments as $i => $att ) {
			$bytes = Message::attachment_bytes( $att );

			if ( false === $bytes ) {
				/* translators: %s: file name */
				return sprintf( __( 'Attachment could not be read: %s', 'shivbodh-mail' ), $att['name'] );
			}

			$target = $dir . '/' . bin2hex( random_bytes( 12 ) ) . '.bin';

			if ( false === file_put_contents( $target, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return __( 'The attachment storage folder is not writable.', 'shivbodh-mail' );
			}

			$message->attachments[ $i ]['path']    = $target;
			$message->attachments[ $i ]['content'] = null;
			if ( '' === $message->attachments[ $i ]['type'] ) {
				$message->attachments[ $i ]['type'] = Message::attachment_type( $att );
			}
		}

		return true;
	}

	/**
	 * Is this path one of our stored files?
	 *
	 * @param string $path Path.
	 *
	 * @return bool
	 */
	public static function owns( $path ) {
		$base = self::dir();

		return '' !== $base && 0 === strpos( wp_normalize_path( (string) $path ), wp_normalize_path( $base ) . '/' );
	}

	/**
	 * Delete stored files of one email.
	 *
	 * @param int $log_id Log id.
	 */
	public static function remove( $log_id ) {
		$dir = self::email_dir( $log_id, false );

		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		foreach ( (array) scandir( $dir ) as $name ) {
			if ( '.' !== $name && '..' !== $name && is_file( $dir . '/' . $name ) ) {
				wp_delete_file( $dir . '/' . $name );
			}
		}

		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Remove the whole storage (uninstall).
	 */
	public static function remove_all() {
		$base = self::dir();

		if ( '' === $base || ! is_dir( $base ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}

		@rmdir( $base ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
