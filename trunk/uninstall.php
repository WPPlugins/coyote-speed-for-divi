<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 * Removes settings, .htaccess rules and cache folders. WebP copies of images
 * are left in place; they are harmless without the plugin.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'csfd_settings' );
delete_option( 'csfd_version' );
delete_option( 'csfd_env' );
delete_option( 'csfd_last_purge' );
delete_option( 'csfd_host_cache' );
delete_option( 'csfd_font_error' );
wp_clear_scheduled_hook( 'csfd_cache_gc' );
wp_clear_scheduled_hook( 'csfd_db_weekly' );

require_once ABSPATH . 'wp-admin/includes/file.php';
$csfd_htaccess = get_home_path() . '.htaccess';
if ( file_exists( $csfd_htaccess ) && wp_is_writable( $csfd_htaccess ) ) {
	// phpcs:disable WordPress.WP.AlternativeFunctions -- removes this plugin's own .htaccess block and cache folders.
	$csfd_content = (string) file_get_contents( $csfd_htaccess );
	$csfd_clean   = (string) preg_replace( '/# BEGIN Coyote Speed for Divi.*?# END Coyote Speed for Divi[^\n]*\n?\s*/s', '', $csfd_content );
	if ( $csfd_clean !== $csfd_content ) {
		file_put_contents( $csfd_htaccess, $csfd_clean, LOCK_EX );
	}
	// phpcs:enable
}

$csfd_uploads = wp_upload_dir( null, false );
foreach ( array( WP_CONTENT_DIR . '/cache/coyote-speed-for-divi', WP_CONTENT_DIR . '/cache/coyote-speed-for-divi-fonts', trailingslashit( $csfd_uploads['basedir'] ) . 'coyote-speed-for-divi' ) as $csfd_dir ) {
	if ( ! is_dir( $csfd_dir ) ) {
		continue;
	}
	$csfd_items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $csfd_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $csfd_items as $csfd_item ) {
		if ( $csfd_item->isDir() ) {
			rmdir( $csfd_item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		} else {
			wp_delete_file( $csfd_item->getPathname() );
		}
	}
	rmdir( $csfd_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}
