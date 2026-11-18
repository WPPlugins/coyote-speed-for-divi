<?php
/**
 * Shared helpers: settings, Divi detection, activation.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

/**
 * Default settings. Safe options are on; anything that can break a layout is off.
 */
function csfd_defaults() {
	return array(
		'page_cache'     => 1,
		'cache_lifetime' => 10,
		'cache_exclude'  => '',
		'browser_cache'  => 1,
		'compression'    => 1,
		'emojis'         => 1,
		'embeds'         => 1,
		'xmlrpc'         => 1,
		'clean_head'     => 1,
		'dashicons'      => 1,
		'block_css'      => 'divi',
		'heartbeat'      => 1,
		'self_pingbacks' => 1,
		'revisions'      => 1,
		'jquery_migrate' => 0,
		'defer_js'       => 0,
		'defer_exclude'  => "jquery-core\njquery-migrate",
		'delay_js'       => '',
		'preconnect'     => '',
		'preload'        => '',
		'local_fonts'    => 0,
		'webp'           => 0,
		'webp_quality'   => 80,
		'db_weekly'      => 0,
	);
}

function csfd_settings() {
	$saved = get_option( CSFD_OPTION, array() );
	return wp_parse_args( is_array( $saved ) ? $saved : array(), csfd_defaults() );
}

function csfd_get( $key ) {
	$settings = csfd_settings();
	return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
}

function csfd_on( $key ) {
	return ! empty( csfd_get( $key ) );
}

/**
 * A textarea setting as an array of non-empty lines.
 */
function csfd_lines( $key ) {
	$lines = preg_split( '/\r\n|\r|\n/', (string) csfd_get( $key ) );
	return array_values( array_filter( array_map( 'trim', $lines ) ) );
}

/**
 * Cookie-name prefixes that mean a visitor must always get the live site.
 * An add-on can extend this (for example with WooCommerce's cart cookies)
 * through the csfd_bypass_cookies filter. Only safe characters are kept,
 * because the list is also written into .htaccess.
 *
 * @return string[]
 */
function csfd_bypass_cookies() {
	$cookies = (array) apply_filters( 'csfd_bypass_cookies', array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_' ) );
	$clean   = array();
	foreach ( $cookies as $cookie ) {
		$cookie = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $cookie );
		if ( '' !== $cookie ) {
			$clean[] = $cookie;
		}
	}
	return array_values( array_unique( $clean ) );
}

/**
 * True when the Divi Visual Builder, Theme Builder or a preview is loading.
 */
function csfd_is_builder() {
	foreach ( array( 'et_fb', 'et_pb_preview', 'et_tb', 'et_bfb' ) as $param ) {
		if ( isset( $_GET[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether the Divi builder is loading.
			return true;
		}
	}
	return function_exists( 'is_customize_preview' ) && is_customize_preview();
}

/**
 * Front-end tweaks (defer, CSS removal, fonts) are skipped for editors so the
 * builder can never be affected. Test changes in a private browser window.
 */
function csfd_skip_tweaks() {
	if ( csfd_is_builder() ) {
		return true;
	}
	return is_user_logged_in() && current_user_can( 'edit_posts' );
}

function csfd_divi_version() {
	$theme = wp_get_theme( 'Divi' );
	return $theme->exists() ? (string) $theme->get( 'Version' ) : '';
}

function csfd_is_divi() {
	return 'Divi' === wp_get_theme()->get_template() || defined( 'ET_BUILDER_VERSION' );
}

/**
 * Delete a folder and everything in it.
 */
function csfd_delete_dir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $items as $item ) {
		if ( $item->isDir() ) {
			rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the plugin's own cache folders only.
		} else {
			wp_delete_file( $item->getPathname() );
		}
	}
	rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the plugin's own cache folders only.
}

/**
 * Folder for the downloaded Google Fonts, inside the uploads folder and
 * worked out at run time, so it follows the site's own uploads settings.
 */
function csfd_fonts_dir() {
	$uploads = wp_upload_dir( null, false );
	return trailingslashit( $uploads['basedir'] ) . 'coyote-speed-for-divi/fonts';
}

/**
 * Web address of the fonts folder, ending in a slash.
 */
function csfd_fonts_url() {
	$uploads = wp_upload_dir( null, false );
	return set_url_scheme( trailingslashit( $uploads['baseurl'] ) . 'coyote-speed-for-divi/fonts/' );
}

/**
 * Tidies up after an update to a new version. Runs once, on the first admin
 * page load after the update.
 */
function csfd_maybe_upgrade() {
	if ( CSFD_VERSION === get_option( 'csfd_version' ) ) {
		return;
	}
	// Versions before 1.6.0 kept fonts in wp-content/cache; they now live in uploads
	// and download again the first time a page needs them.
	csfd_delete_dir( WP_CONTENT_DIR . '/cache/coyote-speed-for-divi-fonts' );
	CSFD_Cache::write_folder_files();
	update_option( 'csfd_version', CSFD_VERSION, false );
}

function csfd_schedule_events() {
	if ( ! wp_next_scheduled( 'csfd_cache_gc' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'csfd_cache_gc' );
	}
	if ( csfd_on( 'db_weekly' ) ) {
		if ( ! wp_next_scheduled( 'csfd_db_weekly' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'csfd_db_weekly' );
		}
	} else {
		wp_clear_scheduled_hook( 'csfd_db_weekly' );
	}
}

function csfd_activate() {
	CSFD_Cache::write_folder_files();
	CSFD_Htaccess::write();
	csfd_schedule_events();
	update_option( 'csfd_version', CSFD_VERSION, false );
}

function csfd_deactivate() {
	delete_option( 'csfd_env' );
	CSFD_Htaccess::remove();
	csfd_delete_dir( CSFD_CACHE_DIR );
	wp_clear_scheduled_hook( 'csfd_cache_gc' );
	wp_clear_scheduled_hook( 'csfd_db_weekly' );
}
