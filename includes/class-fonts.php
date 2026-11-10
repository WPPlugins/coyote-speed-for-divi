<?php
/**
 * Downloads Google Fonts to the server and rewrites the page to use the local
 * copies, adding font-display: swap. Faster, and visitors' IP addresses are no
 * longer sent to Google. The main font files are then preloaded, so text is
 * drawn in the right font first time instead of jumping when the font arrives.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

/**
 * Local Google Fonts.
 */
class CSFD_Fonts {

	// A modern browser user agent, so Google returns compact WOFF2 files.
	const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

	// How many font files to preload. More than a few competes with the page itself.
	const MAX_PRELOADS = 3;

	/**
	 * Local stylesheets used on this page, as file paths.
	 *
	 * @var string[]
	 */
	private static $used_css = array();

	public static function init() {
		if ( is_admin() || ! csfd_on( 'local_fonts' ) ) {
			return;
		}
		add_filter( 'csfd_html', array( __CLASS__, 'rewrite' ) );
	}

	public static function web_dir() {
		return csfd_fonts_url();
	}

	public static function rewrite( $html ) {
		if ( csfd_skip_tweaks() || false === stripos( $html, 'fonts.g' ) ) {
			return $html;
		}
		self::$used_css = array();

		// 1. <link> stylesheets pointing at Google Fonts.
		$html = preg_replace_callback(
			'#<link[^>]+href=([\'"])((?:https?:)?//fonts\.googleapis\.com/css2?\?[^\'"]+)\1[^>]*>#i',
			function ( $m ) {
				$local = self::local_css( html_entity_decode( $m[2] ) );
				return $local ? str_replace( $m[2], esc_url( $local ), $m[0] ) : $m[0];
			},
			$html
		);

		// 2. @import of Google Fonts inside inline styles.
		$html = preg_replace_callback(
			'#@import\s+url\(\s*([\'"]?)((?:https?:)?//fonts\.googleapis\.com/css2?\?[^\'")]+)\1\s*\)#i',
			function ( $m ) {
				$local = self::local_css( html_entity_decode( $m[2] ) );
				return $local ? '@import url(' . esc_url( $local ) . ')' : $m[0];
			},
			$html
		);

		// 3. Font files referenced directly (inline @font-face, preload links).
		$html = preg_replace_callback(
			'#(?:https?:)?//fonts\.gstatic\.com/s/[^\s\'")]+#i',
			function ( $m ) {
				$name = self::local_font( $m[0] );
				return $name ? self::web_dir() . $name : $m[0];
			},
			$html
		);

		// 4. Drop preconnect hints to Google if nothing on the page uses Google any more.
		$hint     = '#<link[^>]*rel=([\'"])(?:preconnect|dns-prefetch)\1[^>]*>\s*#i';
		$stripped = preg_replace_callback(
			$hint,
			function ( $m ) {
				return preg_match( '#fonts\.(googleapis|gstatic)\.com#i', $m[0] ) ? '' : $m[0];
			},
			$html
		);
		if ( ! preg_match( '#fonts\.(googleapis|gstatic)\.com#i', (string) $stripped ) ) {
			$html = $stripped;
		}

		// 5. Preload the main font files.
		return self::add_preloads( $html );
	}

	/**
	 * Adds <link rel="preload"> for the most important local font files: the
	 * upright Latin ones used for ordinary text, up to MAX_PRELOADS.
	 */
	private static function add_preloads( $html ) {
		$css = '';
		if ( preg_match_all( '#<style[^>]*>(.*?)</style>#is', $html, $styles ) ) {
			$css .= implode( "\n", $styles[1] );
		}
		foreach ( array_unique( self::$used_css ) as $file ) {
			if ( is_readable( $file ) ) {
				$css .= "\n" . file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the plugin's own local file.
			}
		}
		$urls = self::preload_candidates( $css );
		if ( ! $urls ) {
			return $html;
		}
		$links = '';
		foreach ( $urls as $url ) {
			if ( false === strpos( $html, 'rel="preload" href="' . $url . '"' ) ) {
				$links .= '<link rel="preload" href="' . esc_url( $url ) . '" as="font" type="font/woff2" crossorigin>' . "\n";
			}
		}
		$count = 0;
		$html  = preg_replace( '#<head\b[^>]*>#i', '$0' . "\n" . str_replace( '$', '\$', $links ), $html, 1, $count );
		return $html;
	}

	/**
	 * Picks local WOFF2 files from @font-face rules: upright styles covering
	 * basic Latin (or with no unicode-range at all).
	 *
	 * @param string $css CSS to search.
	 * @return string[] Font URLs.
	 */
	public static function preload_candidates( $css ) {
		$dir  = self::web_dir();
		$urls = array();
		if ( ! preg_match_all( '#@font-face\s*\{([^}]*)\}#i', $css, $faces ) ) {
			return $urls;
		}
		foreach ( $faces[1] as $face ) {
			if ( preg_match( '#font-style\s*:\s*(italic|oblique)#i', $face ) ) {
				continue;
			}
			if ( preg_match( '#unicode-range\s*:([^;]+)#i', $face, $range ) && false === stripos( $range[1], 'U+0000-00FF' ) ) {
				continue;
			}
			if ( ! preg_match( '#url\(\s*[\'"]?([^\'")\s]+\.woff2)[\'"]?\s*\)#i', $face, $src ) ) {
				continue;
			}
			$url = $src[1];
			if ( false === strpos( $url, '/' ) ) {
				$url = $dir . $url; // Relative name inside one of our local stylesheets.
			}
			if ( 0 !== strpos( $url, $dir ) ) {
				continue; // Only fonts this plugin stored.
			}
			$urls[ $url ] = true;
			if ( count( $urls ) >= self::MAX_PRELOADS ) {
				break;
			}
		}
		return array_keys( $urls );
	}

	private static function local_css( $url ) {
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		$key  = md5( $url );
		$file = csfd_fonts_dir() . '/css-' . $key . '.css';
		$web  = self::web_dir() . 'css-' . $key . '.css';
		if ( file_exists( $file ) ) {
			self::$used_css[] = $file;
			return $web;
		}
		if ( get_transient( 'csfd_font_fail_' . $key ) ) {
			return false;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 8,
				'user-agent'          => self::UA,
				'redirection'         => 0,
				'limit_response_size' => 512 * KB_IN_BYTES,
			)
		);
		if ( ! self::response_ok( $response, $url ) ) {
			set_transient( 'csfd_font_fail_' . $key, 1, HOUR_IN_SECONDS );
			return false;
		}

		$ok  = true;
		$css = preg_replace_callback(
			'#url\(\s*([\'"]?)(https://fonts\.gstatic\.com/[^\'")\s]+)\1\s*\)#i',
			function ( $m ) use ( &$ok ) {
				$name = self::local_font( $m[2] );
				if ( ! $name ) {
					$ok = false;
					return $m[0];
				}
				return 'url(' . $name . ')';
			},
			wp_remote_retrieve_body( $response )
		);
		if ( ! $ok || ! $css ) {
			set_transient( 'csfd_font_fail_' . $key, 1, HOUR_IN_SECONDS );
			return false;
		}

		$css = preg_replace_callback(
			'#@font-face\s*\{[^}]*\}#i',
			function ( $m ) {
				return false !== stripos( $m[0], 'font-display' ) ? $m[0] : preg_replace( '/\{/', '{font-display:swap;', $m[0], 1 );
			},
			$css
		);

		wp_mkdir_p( csfd_fonts_dir() );
		if ( false === file_put_contents( $file, $css ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- runs during a visitor's page load, where WP_Filesystem may need FTP details.
			self::record_error( $url, __( 'Could not save the font file on this server.', 'coyote-speed-for-divi' ) );
			return false;
		}
		self::$used_css[] = $file;
		return $web;
	}

	/**
	 * Downloads one font file and returns its local file name.
	 */
	private static function local_font( $url ) {
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		$ext = strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'woff2', 'woff', 'ttf', 'otf', 'eot' ), true ) ) {
			return false;
		}
		$name = md5( $url ) . '.' . $ext;
		$file = csfd_fonts_dir() . '/' . $name;
		if ( file_exists( $file ) ) {
			return $name;
		}
		if ( get_transient( 'csfd_font_fail_' . md5( $url ) ) ) {
			return false;
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => 5 * MB_IN_BYTES,
			)
		);
		if ( ! self::response_ok( $response, $url ) || '' === wp_remote_retrieve_body( $response ) ) {
			set_transient( 'csfd_font_fail_' . md5( $url ), 1, HOUR_IN_SECONDS );
			return false;
		}
		wp_mkdir_p( csfd_fonts_dir() );
		if ( false === file_put_contents( $file, wp_remote_retrieve_body( $response ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- as above.
			self::record_error( $url, __( 'Could not save the font file on this server.', 'coyote-speed-for-divi' ) );
			return false;
		}
		delete_option( 'csfd_font_error' );
		return $name;
	}

	/**
	 * Whether a download worked; records the reason for the settings page if not.
	 */
	private static function response_ok( $response, $url ) {
		if ( is_wp_error( $response ) ) {
			self::record_error( $url, $response->get_error_message() );
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code, e.g. 403. */
			self::record_error( $url, sprintf( __( 'Google answered with status %d.', 'coyote-speed-for-divi' ), $code ) );
			return false;
		}
		return true;
	}

	private static function record_error( $url, $message ) {
		update_option(
			'csfd_font_error',
			array(
				'time'    => time(),
				'url'     => (string) $url,
				'message' => (string) $message,
			),
			false
		);
	}

	/**
	 * Font status for the settings page: how many files are stored, and the
	 * last download problem if there was one.
	 */
	public static function status() {
		$files = is_dir( csfd_fonts_dir() ) ? glob( csfd_fonts_dir() . '/*.{woff2,woff,ttf,otf,eot}', GLOB_BRACE ) : array();
		return array(
			'files' => is_array( $files ) ? count( $files ) : 0,
			'error' => get_option( 'csfd_font_error' ),
		);
	}

	public static function clear() {
		delete_option( 'csfd_font_error' );
		csfd_delete_dir( csfd_fonts_dir() );
	}
}
