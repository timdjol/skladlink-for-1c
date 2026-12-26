<?php

namespace Skladlink;

use WP_Filesystem_Direct;

defined( 'ABSPATH' ) || exit;

/**
 * The directory of the exchange in uploads.
 */
final class Files {
	public static function root(): string {
		return wp_upload_dir( null, false )['basedir'] . '/skladlink';
	}

	/** Always direct: a request of 1C cannot ask for an FTP password. */
	public static function system(): WP_Filesystem_Direct {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		defined( 'FS_CHMOD_DIR' ) || define( 'FS_CHMOD_DIR', 0755 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- a WordPress constant.
		defined( 'FS_CHMOD_FILE' ) || define( 'FS_CHMOD_FILE', 0644 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- a WordPress constant.

		return new WP_Filesystem_Direct( null );
	}

	public static function create( string $directory ): bool {
		if ( ! wp_mkdir_p( $directory ) ) {
			return false;
		}
		foreach ( array( self::root(), $directory ) as $path ) {
			if ( ! is_file( "$path/index.html" ) ) {
				self::system()->put_contents( "$path/index.html", '' );
			}
		}
		if ( ! is_file( self::root() . '/.htaccess' ) ) {
			self::system()->put_contents( self::root() . '/.htaccess', "Deny from all\n" );
		}

		return true;
	}

	public static function delete( string $directory ): void {
		if ( is_dir( $directory ) ) {
			self::system()->delete( $directory, true );
		}
	}
}
