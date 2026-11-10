<?php
/**
 * Writes the plugin's block of rules to the top of the site's .htaccess file.
 * The block is rebuilt from the settings every time they are saved.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

// The block must sit at the very top of .htaccess, above WordPress's own rules,
// so cached pages are served before WordPress loads. Core's insert_with_markers()
// can only append to the end, so this class reads and writes the file itself.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

/**
 * The plugin's .htaccess rules.
 */
class CSFD_Htaccess {

	const MARKER = 'Coyote Speed for Divi';

	public static function path() {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return get_home_path() . '.htaccess';
	}

	public static function is_writable() {
		$file = self::path();
		return file_exists( $file ) ? wp_is_writable( $file ) : wp_is_writable( dirname( $file ) );
	}

	/**
	 * The complete block, or an empty string if no module needs rules.
	 */
	public static function block() {
		if ( ! CSFD_Environment::uses_htaccess() ) {
			return ''; // Nginx and others ignore .htaccess files.
		}
		$rules = array();
		if ( CSFD_Environment::page_cache_active() ) {
			$rules = array_merge( $rules, self::cache_rules() );
		}
		if ( csfd_on( 'webp' ) ) {
			$rules = array_merge( $rules, self::webp_rules() );
		}
		if ( csfd_on( 'browser_cache' ) ) {
			$rules = array_merge( $rules, self::browser_rules() );
		}
		if ( csfd_on( 'compression' ) ) {
			$rules = array_merge( $rules, self::compression_rules() );
		}
		if ( ! $rules ) {
			return '';
		}
		return '# BEGIN ' . self::MARKER . "\n"
			. "# Managed by the Coyote Speed for Divi plugin. Edits here are overwritten when its settings are saved.\n"
			. implode( "\n", $rules ) . "\n"
			. '# END ' . self::MARKER . "\n";
	}

	public static function strip( $content ) {
		return (string) preg_replace( '/# BEGIN ' . preg_quote( self::MARKER, '/' ) . '.*?# END ' . preg_quote( self::MARKER, '/' ) . '[^\n]*\n?\s*/s', '', $content );
	}

	/**
	 * Put the block at the very top, so cached pages are served before
	 * WordPress's own rules send every request to index.php.
	 */
	public static function write() {
		if ( ! self::is_writable() ) {
			return false;
		}
		$file    = self::path();
		$current = file_exists( $file ) ? (string) file_get_contents( $file ) : '';
		$rest    = ltrim( self::strip( $current ) );
		$block   = self::block();
		$new     = $block ? $block . "\n" . $rest : $rest;
		if ( $new === $current ) {
			return true;
		}
		return false !== file_put_contents( $file, $new, LOCK_EX );
	}

	public static function remove() {
		$file = self::path();
		if ( ! file_exists( $file ) || ! wp_is_writable( $file ) ) {
			return;
		}
		$current = (string) file_get_contents( $file );
		$new     = self::strip( $current );
		if ( $new !== $current ) {
			file_put_contents( $file, $new, LOCK_EX );
		}
	}

	/**
	 * Whether the file currently holds exactly the rules the settings call for.
	 */
	public static function is_current() {
		$file    = self::path();
		$content = file_exists( $file ) ? (string) file_get_contents( $file ) : '';
		$block   = self::block();
		if ( '' === $block ) {
			return false === strpos( $content, '# BEGIN ' . self::MARKER );
		}
		return false !== strpos( $content, trim( $block ) );
	}

	private static function cache_rules() {
		$disk  = CSFD_CACHE_DIR;
		$url   = wp_make_link_relative( content_url( '/cache/coyote-speed-for-divi' ) );
		$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );

		$conditions = array(
			'RewriteCond %{REQUEST_METHOD} GET',
			'RewriteCond %{QUERY_STRING} ^$',
			'RewriteCond %{REQUEST_URI} /$',
			'RewriteCond %{HTTP:Cookie} !(' . implode( '|', csfd_bypass_cookies() ) . ') [NC]', // Names are limited to letters, digits, _ and -.
		);
		if ( $https ) {
			$conditions[] = 'RewriteCond %{HTTPS} on [OR]';
			$conditions[] = 'RewriteCond %{HTTP:X-Forwarded-Proto} https';
		}

		return array_merge(
			array(
				'# Serve cached pages straight from disk, without loading WordPress',
				'<IfModule mod_rewrite.c>',
				'RewriteEngine On',
			),
			$conditions,
			array(
				'RewriteCond %{HTTP:Accept-Encoding} gzip',
				'RewriteCond "' . $disk . '/%{HTTP_HOST}%{REQUEST_URI}index.html.gz" -f',
				'RewriteRule .* "' . $url . '/%{HTTP_HOST}%{REQUEST_URI}index.html.gz" [L]',
			),
			$conditions,
			array(
				'RewriteCond "' . $disk . '/%{HTTP_HOST}%{REQUEST_URI}index.html" -f',
				'RewriteRule .* "' . $url . '/%{HTTP_HOST}%{REQUEST_URI}index.html" [L]',
				'</IfModule>',
			)
		);
	}

	private static function webp_rules() {
		$uploads = wp_make_link_relative( wp_get_upload_dir()['baseurl'] );
		return array(
			'# Serve WebP copies of JPEG/PNG uploads to browsers that support them',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{HTTP_ACCEPT} image/webp',
			'RewriteCond %{REQUEST_URI} ^' . str_replace( '.', '\.', $uploads ) . '/',
			'RewriteCond %{REQUEST_FILENAME}.webp -f',
			'RewriteRule \.(jpe?g|png)$ %{REQUEST_URI}.webp [NC,T=image/webp,L]',
			'</IfModule>',
			'<IfModule mod_headers.c>',
			'<FilesMatch "\.(jpe?g|png|webp)$">',
			'Header append Vary Accept',
			'</FilesMatch>',
			'</IfModule>',
			'<IfModule mod_mime.c>',
			'AddType image/webp .webp',
			'</IfModule>',
		);
	}

	private static function browser_rules() {
		$year  = '"access plus 1 year"';
		$month = '"access plus 1 month"';
		$lines = array(
			'# Browser caching. Pages themselves (HTML) are deliberately left out:',
			'# a no-cache header on them would also stop host and CDN page caches.',
			'<IfModule mod_expires.c>',
			'ExpiresActive On',
			'ExpiresByType text/css ' . $month,
			'ExpiresByType application/javascript ' . $month,
			'ExpiresByType text/javascript ' . $month,
		);
		$long = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon', 'font/woff2', 'font/woff', 'font/ttf', 'font/otf', 'application/font-woff2', 'application/font-woff', 'application/vnd.ms-fontobject', 'video/mp4', 'video/webm' );
		foreach ( $long as $type ) {
			$lines[] = 'ExpiresByType ' . $type . ' ' . $year;
		}
		return array_merge(
			$lines,
			array(
				'</IfModule>',
				'# Divi rewrites its CSS files in place, so browsers must re-check them',
				'<IfModule mod_headers.c>',
				'<If "%{REQUEST_URI} =~ m#/et-cache/#">',
				'Header set Cache-Control "no-cache"',
				'Header unset Expires',
				'</If>',
				'</IfModule>',
			)
		);
	}

	private static function compression_rules() {
		return array(
			'# Compression',
			'<IfModule mod_deflate.c>',
			'<IfModule mod_filter.c>',
			'AddOutputFilterByType DEFLATE text/html text/plain text/css text/xml text/javascript application/javascript application/json application/xml application/rss+xml application/xhtml+xml image/svg+xml image/x-icon font/ttf font/otf application/vnd.ms-fontobject',
			'</IfModule>',
			'</IfModule>',
		);
	}
}
// phpcs:enable
