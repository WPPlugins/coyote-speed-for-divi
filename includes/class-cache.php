<?php
/**
 * Page cache: saves each page as static HTML (plus a gzipped copy) that Apache
 * serves directly via .htaccess. Purges itself when content or Divi settings change.
 *
 * File handling note: the page cache reads and writes its own files directly
 * rather than through WP_Filesystem. It runs on visitors' page loads, must be
 * fast and atomic, and WP_Filesystem can require FTP credentials that a
 * front-end request never has. Every path is built from the cache folder plus
 * an allow-listed address (see valid_path()).
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

class CSFD_Cache {

	const FORM_FILE  = 'index-forms.html';
	const TIMED_FILE = 'index-timed.html';
	/** Rules for TIMED_FILE: when it expires and which cookies get the live page. */
	const RULES_FILE = 'index-timed.json';

	private static $cacheable     = false;
	private static $guarding      = false;
	private static $pending_purge = false;

	/**
	 * Why the pending purge was requested: array( code, detail ).
	 *
	 * @var array
	 */
	private static $purge_reason = array( 'other', '' );

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'start' ), -999 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'csfd_cache_gc', array( __CLASS__, 'garbage_collect' ) );
		add_action( 'shutdown', array( __CLASS__, 'run_pending_purge' ), 0 );

		// Purge triggers also run while a host cache has paused ours, so an add-on
		// listening for csfd_purged_all can flush the host's cache after changes.
		if ( csfd_on( 'page_cache' ) ) {
			self::register_purge_triggers();
		}
	}

	/* ------------------------------------------------------------------
	 * Serving and storing
	 * ------------------------------------------------------------------ */

	public static function start() {
		if ( is_admin() || csfd_is_builder() ) {
			return;
		}
		$cacheable = self::request_is_cacheable();
		if ( $cacheable && CSFD_Environment::page_cache_active() ) {
			self::$cacheable = true;
			CSFD_Conditions::watch();
		} elseif ( $cacheable && apply_filters( 'csfd_guard_other_caches', true ) ) {
			// Another cache (the host's, Cloudflare's or another plugin's) may keep
			// this page. Watch its Divi conditions so that cache can be told not to.
			self::$guarding = true;
			CSFD_Conditions::watch();
		}
		if ( self::$cacheable || self::$guarding || has_filter( 'csfd_html' ) ) {
			ob_start( array( __CLASS__, 'end_buffer' ) );
		}
	}

	public static function request_is_cacheable() {
		if ( 'GET' !== self::request_method() || ! empty( $_SERVER['QUERY_STRING'] ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		if ( is_user_logged_in() || self::has_bypass_cookie() ) {
			return false;
		}
		if ( csfd_is_builder() ) {
			return false;
		}
		if ( is_feed() || is_search() || is_404() || is_preview() || is_trackback() || is_robots() || is_embed() ) {
			return false;
		}
		if ( is_singular() && post_password_required() ) {
			return false;
		}
		if ( null === self::request_host() ) {
			return false;
		}
		$path = self::request_path();
		if ( null === $path ) {
			return false;
		}
		foreach ( csfd_lines( 'cache_exclude' ) as $rule ) {
			if ( false !== strpos( $path, $rule ) ) {
				return false;
			}
		}
		return (bool) apply_filters( 'csfd_cacheable', true );
	}

	/**
	 * The cached file to send for this request, or null. Uses only the request
	 * itself (method, address, cookies), the same checks Apache makes, so it can
	 * run before the theme loads.
	 */
	public static function early_file() {
		if ( 'GET' !== self::request_method() || ! empty( $_SERVER['QUERY_STRING'] ) || self::has_bypass_cookie() ) {
			return null;
		}
		$dir = self::dir_for_request();
		if ( ! $dir ) {
			return null;
		}
		$variants = array(
			'index.html'     => self::lifetime(),
			self::FORM_FILE  => self::form_lifetime(),
			self::TIMED_FILE => self::timed_lifetime(),
		);
		foreach ( $variants as $name => $max_age ) {
			$file = $dir . $name;
			if ( ! is_readable( $file ) ) {
				continue;
			}
			if ( self::TIMED_FILE === $name ) {
				$rules = self::read_rules( $dir );
				if ( null !== $rules ) {
					// Visitors with a cookie one of Divi's conditions reads get the live page.
					if ( CSFD_Conditions::visitor_has_rule_cookie( $rules['cookies'] ) ) {
						return null;
					}
					$expired = $rules['expires'] > 0 ? time() >= $rules['expires'] : ( self::lifetime() > 0 && filemtime( $file ) < time() - self::lifetime() );
					if ( $expired ) {
						wp_delete_file( $file );
						wp_delete_file( $dir . self::RULES_FILE );
						continue;
					}
					return $file;
				}
			}
			if ( $max_age > 0 && filemtime( $file ) < time() - $max_age ) {
				wp_delete_file( $file );
				wp_delete_file( $file . '.gz' );
				continue;
			}
			return $file;
		}
		return null;
	}

	/**
	 * Normal cached pages: the "Refresh cached pages every" setting, in seconds (0 = never).
	 */
	public static function lifetime() {
		return max( 0, (int) csfd_get( 'cache_lifetime' ) ) * HOUR_IN_SECONDS;
	}

	/**
	 * Pages with forms. A form's security code stays valid for at least half of
	 * WordPress's nonce life (12 hours by default), so refreshing at a quarter of
	 * it (6 hours) always leaves a visitor at least 6 hours to send the form.
	 * The age is checked on every request, so this never depends on WordPress's
	 * scheduled tasks running.
	 */
	public static function form_lifetime() {
		// Reads WordPress's own nonce_life setting (some security plugins shorten it),
		// so form pages always refresh well before their security codes expire.
		$life = (int) floor( (int) apply_filters( 'nonce_life', DAY_IN_SECONDS ) / 4 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reading a core WordPress filter on purpose.
		$normal = self::lifetime();
		if ( $normal > 0 ) {
			$life = min( $life, $normal );
		}
		return max( 900, $life );
	}

	/**
	 * Pages with a Divi date and time (or product stock) condition. A short life
	 * means a section set to appear at 9am, or a sale banner set to end at
	 * midnight, is at most this late. Change it with the csfd_timed_lifetime filter.
	 */
	public static function timed_lifetime() {
		$life = (int) apply_filters( 'csfd_timed_lifetime', 15 * MINUTE_IN_SECONDS );
		return max( MINUTE_IN_SECONDS, min( $life, self::form_lifetime() ) );
	}

	public static function serve_early() {
		$file = self::early_file();
		if ( ! $file ) {
			return;
		}
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
		header( 'X-Coyote-Cache: HIT (PHP)' );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- see the file handling note at the top.
		exit;
	}

	public static function end_buffer( $html ) {
		if ( strlen( $html ) < 255 || false === stripos( $html, '</html>' ) ) {
			return $html;
		}
		if ( 200 !== (int) http_response_code() || ! self::is_html_response() ) {
			return $html;
		}

		$filtered = (string) apply_filters( 'csfd_html', $html );
		if ( false === stripos( $filtered, '</html>' ) ) {
			$filtered = $html; // A filter went wrong; never serve a broken page.
		}

		if ( self::$cacheable && ! ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) {
			self::store_page( $filtered );
		}
		if ( self::$guarding ) {
			$note = self::guard_note();
			if ( '' !== $note ) {
				self::keep_out_of_other_caches();
				$filtered .= $note;
			}
		}
		return $filtered;
	}

	/**
	 * When another cache is in charge, the line to add to a page that cache
	 * mustn't keep, or '' if it can keep it. Such caches give every visitor the
	 * same copy and know nothing of Divi's rules: when a date condition changes,
	 * who has a cookie, which browser is visiting. A date rule that has passed
	 * for good leaves the page normal, so it stays cacheable.
	 */
	public static function guard_note() {
		if ( CSFD_Conditions::NONE === CSFD_Conditions::level() ) {
			return '';
		}
		return "\n<!-- Coyote Speed for Divi: asked caches not to keep this page, because of its Divi conditions (" . str_replace( '--', '- -', implode( ', ', CSFD_Conditions::names() ) ) . ') -->';
	}

	/**
	 * Tells other caches not to keep this response, the same way Divi does on
	 * its first visit after CSS changes: the DONOTCACHEPAGE constant (most
	 * caching plugins), headers (SiteGround's Dynamic Cache, Nginx and CDN caches
	 * such as Cloudflare) and LiteSpeed Cache's own action.
	 */
	private static function keep_out_of_other_caches() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the standard constant caching plugins read.
		}
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'X-Cache-Enabled: False' );
			header( 'X-Coyote-Cache: SKIP (Divi conditions)' );
		}
		do_action( 'litespeed_control_set_nocache', 'Divi conditions' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own action.
	}

	/**
	 * Decides how the finished page is cached, if at all.
	 *
	 * @param string $html The finished page.
	 */
	private static function store_page( $html ) {
		$conditions = CSFD_Conditions::level();
		if ( CSFD_Conditions::NEVER === $conditions ) {
			// Divi shows this page differently to different visitors.
			self::forget_request();
			return;
		}
		// This visitor's version depends on their own cookie: show it, but don't keep it.
		if ( CSFD_Conditions::RULES === $conditions && CSFD_Conditions::visitor_has_rule_cookie() ) {
			return;
		}
		$form = self::has_nonce_form( $html );
		// A developer can opt form pages out entirely with this filter.
		if ( $form && ! apply_filters( 'csfd_cache_form_pages', true ) ) {
			return;
		}
		if ( CSFD_Conditions::RULES === $conditions ) {
			$expires = CSFD_Conditions::expires();
			// Never longer than the "Refresh cached pages every" setting allows.
			if ( $expires > 0 && self::lifetime() > 0 ) {
				$expires = min( $expires, time() + self::lifetime() );
			}
			if ( $form ) {
				$form_deadline = time() + self::form_lifetime();
				$expires       = $expires > 0 ? min( $expires, $form_deadline ) : $form_deadline;
			}
			self::store(
				$html,
				'timed',
				array(
					'expires' => $expires,
					'cookies' => CSFD_Conditions::cookies(),
				)
			);
		} else {
			self::store( $html, $form ? 'form' : 'page' );
		}
	}

	private static function is_html_response() {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'text/html' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Pages with a form security code (a Divi contact form, Divi Form Builder and
	 * many others). The code expires after 12-24 hours, so these pages are cached
	 * separately with a short life. See form_lifetime().
	 */
	private static function has_nonce_form( $html ) {
		$has = (bool) preg_match( '/<input[^>]+name=["\'][^"\']*nonce[^"\']*["\']/i', $html );
		return (bool) apply_filters( 'csfd_is_form_page', $has, $html );
	}

	/**
	 * Normal pages are saved as index.html (plus a gzipped copy), which Apache
	 * serves directly. Form pages are saved as index-forms.html and pages with
	 * a Divi date and time condition as index-timed.html. Apache's rules ignore
	 * both, so they are only ever sent by PHP after an age check.
	 *
	 * @param string $html  The page.
	 * @param string $kind  "page", "form" or "timed" (a page with rules from Divi's Conditions).
	 * @param array  $rules For "timed": expires (Unix time, 0 for none) and cookies (names or prefixes).
	 */
	private static function store( $html, $kind = 'page', $rules = array() ) {
		$dir = self::dir_for_request();
		if ( ! $dir || ! wp_mkdir_p( $dir ) ) {
			return;
		}
		if ( ! file_exists( CSFD_CACHE_DIR . '/.htaccess' ) ) {
			self::write_folder_files();
		}

		$files = array(
			'page'  => 'index.html',
			'form'  => self::FORM_FILE,
			'timed' => self::TIMED_FILE,
		);
		$kind  = isset( $files[ $kind ] ) ? $kind : 'page';

		// A page that changes kind (gains a form, say) must not leave an older copy behind.
		foreach ( self::page_files() as $name ) {
			if ( $name !== $files[ $kind ] && ! ( 'page' === $kind && 'index.html.gz' === $name ) && file_exists( $dir . $name ) ) {
				wp_delete_file( $dir . $name );
			}
		}

		$note = '';
		if ( 'form' === $kind ) {
			$note = sprintf( ' (page with a form, refreshed every %s)', human_time_diff( 0, self::form_lifetime() ) );
		} elseif ( 'timed' === $kind ) {
			$rules = array(
				'expires' => isset( $rules['expires'] ) ? max( 0, (int) $rules['expires'] ) : time() + self::timed_lifetime(),
				'cookies' => isset( $rules['cookies'] ) ? array_values( array_map( 'strval', (array) $rules['cookies'] ) ) : array(),
			);
			$parts = array();
			if ( $rules['expires'] > 0 ) {
				$parts[] = 'refreshed at ' . gmdate( 'Y-m-d H:i', $rules['expires'] ) . ' UTC';
			}
			if ( $rules['cookies'] ) {
				$parts[] = 'visitors with the cookie ' . implode( ' or ', $rules['cookies'] ) . ' get the live page';
			}
			$note = ' (page with Divi conditions: ' . implode( '; ', $parts ) . ')';
		}
		$html .= "\n<!-- Cached by Coyote Speed for Divi " . gmdate( 'Y-m-d H:i:s' ) . ' UTC' . str_replace( '--', '- -', $note ) . ' -->';

		if ( 'timed' === $kind ) {
			// Rules first, so the page is never served without them.
			self::atomic_write( $dir . self::RULES_FILE, (string) wp_json_encode( $rules ) );
		}
		if ( 'page' !== $kind ) {
			self::atomic_write( $dir . $files[ $kind ], $html );
			return;
		}
		self::atomic_write( $dir . 'index.html', $html );
		if ( function_exists( 'gzencode' ) ) {
			self::atomic_write( $dir . 'index.html.gz', gzencode( $html, 6 ) );
		}
	}

	/**
	 * Every file a cached page can be stored as.
	 */
	private static function page_files() {
		return array( 'index.html', 'index.html.gz', self::FORM_FILE, self::TIMED_FILE, self::RULES_FILE );
	}

	/**
	 * The rules saved beside a timed page, or null if there are none (pages
	 * cached by 1.6.2, which only had a fixed 15-minute life).
	 *
	 * @param string $dir The page's cache folder.
	 * @return array|null
	 */
	private static function read_rules( $dir ) {
		$file = $dir . self::RULES_FILE;
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$rules = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- small local file written by this plugin.
		if ( ! is_array( $rules ) ) {
			return null;
		}
		return array(
			'expires' => isset( $rules['expires'] ) ? (int) $rules['expires'] : 0,
			'cookies' => isset( $rules['cookies'] ) ? array_map( 'strval', (array) $rules['cookies'] ) : array(),
		);
	}

	/**
	 * Removes any cached copy of the current address, for a page that must not be cached.
	 */
	private static function forget_request() {
		$dir = self::dir_for_request();
		if ( ! $dir ) {
			return;
		}
		foreach ( self::page_files() as $name ) {
			if ( file_exists( $dir . $name ) ) {
				wp_delete_file( $dir . $name );
			}
		}
	}

	private static function atomic_write( $file, $data ) {
		$tmp = $file . '.' . uniqid( '', true ) . '.tmp';
		// Write to a temporary file, then swap it in, so a visitor never gets a half-written page.
		// phpcs:disable WordPress.WP.AlternativeFunctions -- see the file handling note at the top.
		if ( false !== file_put_contents( $tmp, $data, LOCK_EX ) && ! rename( $tmp, $file ) ) {
			wp_delete_file( $tmp );
		}
		// phpcs:enable
	}

	/**
	 * The cache folder gets its own small .htaccess so Apache sends the gzipped
	 * copies with the right headers and never compresses them twice.
	 */
	public static function write_folder_files() {
		if ( ! wp_mkdir_p( CSFD_CACHE_DIR ) ) {
			return;
		}
		$rules = implode(
			"\n",
			array(
				'# Coyote Speed page cache',
				'<IfModule mod_mime.c>',
				'<FilesMatch "\.html\.gz$">',
				'ForceType text/html',
				'</FilesMatch>',
				'AddEncoding gzip .gz',
				'AddCharset UTF-8 .html .gz',
				'</IfModule>',
				'<IfModule mod_env.c>',
				'<FilesMatch "\.gz$">',
				'SetEnv no-gzip 1',
				'</FilesMatch>',
				'</IfModule>',
				'<IfModule mod_headers.c>',
				'Header set Vary "Accept-Encoding, Cookie"',
				'Header set Cache-Control "no-cache, must-revalidate, max-age=0"',
				'Header set X-Coyote-Cache "HIT"',
				'</IfModule>',
				'# Form and timed pages are only sent by PHP, after an age check',
				'<FilesMatch "^index-(forms|timed)\.(html|json)$">',
				'<IfModule mod_authz_core.c>',
				'Require all denied',
				'</IfModule>',
				'</FilesMatch>',
				'',
			)
		);
		// phpcs:disable WordPress.WP.AlternativeFunctions -- see the file handling note at the top.
		file_put_contents( CSFD_CACHE_DIR . '/.htaccess', $rules );
		file_put_contents( CSFD_CACHE_DIR . '/index.php', '' );
		// phpcs:enable
	}

	/* ------------------------------------------------------------------
	 * Paths
	 * ------------------------------------------------------------------ */

	public static function site_host() {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Only the site's own hostname is cached, so a forged Host header can't fill the disk.
	 */
	private static function request_host() {
		$requested = strtolower( isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '' );
		$site      = self::site_host();
		return ( $site && $requested === $site ) ? $site : null;
	}

	/**
	 * Only plain, trailing-slash paths are cached (the WordPress default), which
	 * keeps the .htaccess rules simple and the folder names safe.
	 */
	private static function request_path() {
		// Not passed through sanitize_text_field(): it strips %-encoded characters, which
		// could make two different addresses look the same and serve the wrong page.
		// Instead the path is checked against a strict allow-list in valid_path().
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path = (string) wp_parse_url( (string) $uri, PHP_URL_PATH );
		return self::valid_path( $path ) ? $path : null;
	}

	private static function request_method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	}

	/**
	 * Logged-in users, password-protected post viewers and recent commenters
	 * always get the live site, plus any cookies added through csfd_bypass_cookies.
	 * Only cookie names are read, never their values.
	 */
	private static function has_bypass_cookie() {
		$prefixes = csfd_bypass_cookies();
		foreach ( array_keys( $_COOKIE ) as $name ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- names only, compared with a fixed list.
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( (string) $name, $prefix ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function valid_path( $path ) {
		return '' !== $path
			&& '/' === substr( $path, -1 )
			&& preg_match( '#^[A-Za-z0-9/_.\-~]+$#', $path )
			&& false === strpos( $path, '..' )
			&& false === strpos( $path, '//' );
	}

	private static function dir_for_request() {
		$host = self::request_host();
		$path = self::request_path();
		return ( $host && $path ) ? CSFD_CACHE_DIR . '/' . $host . $path : null;
	}

	/* ------------------------------------------------------------------
	 * Purging
	 * ------------------------------------------------------------------ */

	/**
	 * Empties the page cache and remembers when and why, for the settings page.
	 *
	 * @param string $reason Short code, see describe_purge().
	 * @param string $detail Extra detail, such as an option or post name.
	 */
	public static function purge_all( $reason = 'other', $detail = '' ) {
		update_option(
			'csfd_last_purge',
			array(
				'time'   => time(),
				'reason' => (string) $reason,
				'detail' => (string) $detail,
			),
			false
		);
		$dir = CSFD_CACHE_DIR . '/' . self::site_host();
		if ( is_dir( $dir ) ) {
			$trash = CSFD_CACHE_DIR . '/.purge-' . str_replace( '.', '', uniqid( '', true ) );
			// Renaming is instant, so visitors stop getting old pages straight away; the copy is then deleted.
			if ( rename( $dir, $trash ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- see the file handling note at the top.
				$dir = $trash;
			}
			csfd_delete_dir( $dir );
		}
		do_action( 'csfd_purged_all' );
	}

	/**
	 * Whether Divi's own CSS files (in wp-content/et-cache) can be cleared from here.
	 */
	public static function divi_css_clearable() {
		return class_exists( 'ET_Core_PageResource' ) && method_exists( 'ET_Core_PageResource', 'remove_static_resources' );
	}

	/**
	 * Clears Divi's CSS files, the same as Divi's own Clear CSS Cache button.
	 * Divi rebuilds each page's CSS on its next visit.
	 */
	public static function clear_divi_css() {
		if ( ! self::divi_css_clearable() ) {
			return false;
		}
		// The same call as Divi's button: every post, every owner, and the files deleted, not just marked stale.
		ET_Core_PageResource::remove_static_resources( 'all', 'all', false, 'all', false, true );
		return true;
	}

	/**
	 * Whether purging does anything here: this plugin's cache is on, or Pro
	 * (or another add-on) clears a host or Cloudflare cache when it's purged.
	 */
	public static function purge_useful() {
		return CSFD_Environment::page_cache_active() || has_action( 'csfd_purged_all' );
	}

	public static function purge_url( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( $host !== self::site_host() ) {
			return;
		}
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$path = '' === $path ? '/' : '/' . $path . '/';
		if ( ! self::valid_path( $path ) ) {
			return;
		}
		$dir = CSFD_CACHE_DIR . '/' . $host . $path;
		foreach ( self::page_files() as $name ) {
			if ( file_exists( $dir . $name ) ) {
				wp_delete_file( $dir . $name );
			}
		}
		do_action( 'csfd_purged_url', $url );
	}

	/**
	 * Purges are collected during a request and run once at the end.
	 */
	public static function schedule_purge( $reason = 'other', $detail = '' ) {
		if ( ! self::$pending_purge ) {
			self::$purge_reason = array( (string) $reason, (string) $detail );
		}
		self::$pending_purge = true;
	}

	public static function run_pending_purge() {
		if ( ! self::$pending_purge ) {
			return;
		}
		self::$pending_purge = false;
		self::purge_all( self::$purge_reason[0], self::$purge_reason[1] );
		self::warm_homepage();
	}

	/**
	 * The last purge as a sentence for the settings page, or '' if none recorded.
	 */
	public static function describe_last_purge() {
		$last = get_option( 'csfd_last_purge' );
		if ( ! is_array( $last ) || empty( $last['time'] ) ) {
			return '';
		}
		$labels = array(
			'content'     => __( 'a page or post was published, updated or unpublished', 'coyote-speed-for-divi' ),
			'divi_layout' => __( 'a Divi Theme Builder template or library layout was saved', 'coyote-speed-for-divi' ),
			'divi_option' => __( 'a Divi setting changed', 'coyote-speed-for-divi' ),
			'site_option' => __( 'a site setting changed', 'coyote-speed-for-divi' ),
			'divi_cache'  => __( 'Divi cleared its own CSS cache', 'coyote-speed-for-divi' ),
			'divi_save'   => __( 'Divi saved global settings', 'coyote-speed-for-divi' ),
			'menu'        => __( 'a menu was saved', 'coyote-speed-for-divi' ),
			'customizer'  => __( 'the Customizer was saved', 'coyote-speed-for-divi' ),
			'theme'       => __( 'the theme was switched', 'coyote-speed-for-divi' ),
			'update'      => __( 'WordPress, a theme or a plugin was updated', 'coyote-speed-for-divi' ),
			'plugin'      => __( 'a plugin was activated or deactivated', 'coyote-speed-for-divi' ),
			'settings'    => __( 'these settings were saved', 'coyote-speed-for-divi' ),
			'manual'      => __( 'someone clicked Purge', 'coyote-speed-for-divi' ),
			'manual_divi' => __( 'someone clicked Purge page cache and Divi\'s CSS', 'coyote-speed-for-divi' ),
			'fonts'       => __( 'local fonts were re-downloaded', 'coyote-speed-for-divi' ),
			'environment' => __( 'the server or active plugins changed', 'coyote-speed-for-divi' ),
			'stock'       => __( 'a product\'s stock changed', 'coyote-speed-for-divi' ),
		);
		$what = isset( $labels[ $last['reason'] ] ) ? $labels[ $last['reason'] ] : __( 'another change', 'coyote-speed-for-divi' );
		if ( ! empty( $last['detail'] ) ) {
			$what .= ' (' . $last['detail'] . ')';
		}
		/* translators: 1: how long ago, e.g. "5 mins", 2: what caused it. */
		return sprintf( __( '%1$s ago, because %2$s.', 'coyote-speed-for-divi' ), human_time_diff( (int) $last['time'] ), $what );
	}

	private static function warm_homepage() {
		wp_remote_get(
			home_url( '/' ),
			array(
				'blocking'   => false,
				'timeout'    => 1,
				'user-agent' => 'Coyote Speed for Divi cache warmer',
			)
		);
	}

	private static function register_purge_triggers() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_post_status' ), 10, 3 );
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 10, 2 );
		add_action( 'updated_option', array( __CLASS__, 'on_option' ) );
		add_action( 'added_option', array( __CLASS__, 'on_option' ) );
		add_action( 'comment_post', array( __CLASS__, 'on_new_comment' ), 10, 2 );
		add_action( 'edit_comment', array( __CLASS__, 'on_comment' ) );
		add_action( 'wp_set_comment_status', array( __CLASS__, 'on_comment' ) );
		add_action( 'admin_init', array( __CLASS__, 'watch_divi_ajax' ) );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'watch_divi_rest' ), 10, 3 );

		$everything = array(
			'wp_update_nav_menu'        => 'menu',
			'customize_save_after'      => 'customizer',
			'switch_theme'              => 'theme',
			'upgrader_process_complete' => 'update',
			'activated_plugin'          => 'plugin',
			'deactivated_plugin'        => 'plugin',
		);
		foreach ( $everything as $hook => $reason ) {
			add_action(
				$hook,
				function () use ( $reason ) {
					self::schedule_purge( $reason );
				}
			);
		}
	}

	/**
	 * Any published post or page changing clears the whole cache. On a typical
	 * Divi site, blog modules and menus show posts across many pages, so this
	 * is the only way to never serve a stale listing.
	 */
	public static function on_post_status( $new, $old, $post ) {
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( 'publish' !== $new && 'publish' !== $old ) {
			return;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ( $type && $type->public ) || self::is_divi_type( $post->post_type ) ) {
			self::schedule_purge( 'content', $post->post_title );
		}
	}

	/**
	 * Theme Builder templates, headers, footers and library layouts.
	 */
	public static function on_save_post( $post_id, $post ) {
		if ( $post instanceof WP_Post && ! wp_is_post_revision( $post ) && self::is_divi_type( $post->post_type ) && self::is_editor_request() ) {
			self::schedule_purge( 'divi_layout', $post->post_title );
		}
	}

	private static function is_divi_type( $type ) {
		return 0 === strpos( (string) $type, 'et_' );
	}

	/**
	 * Divi stores presets, design variables, global colours and theme options as
	 * options starting with "et_". Divi 5 auto-clears well-known cache plugins
	 * but not this one, so we watch for those changes ourselves.
	 */
	public static function on_option( $name ) {
		$name = (string) $name;
		if ( ! self::is_editor_request() ) {
			return;
		}
		if ( preg_match( '/^(theme_mods_|widget_|sidebars_widgets$|blogname$|blogdescription$|site_icon$|page_on_front$|page_for_posts$|show_on_front$|permalink_structure$|date_format$|time_format$)/', $name ) ) {
			self::schedule_purge( 'site_option', $name );
			return;
		}
		// Divi options, ignoring the housekeeping ones it updates on its own.
		if ( 0 === strpos( $name, 'et_' ) && ! preg_match( '/(cache|status|account|update|version|license|_api|notice|dismiss|lock|_log|time|last_|stat|check|support|onboard|safe_mode|_ab_|nonce|token|tracking)/i', $name ) ) {
			self::schedule_purge( 'divi_option', $name );
		}
	}

	/**
	 * A visitor's new comment only clears the page once it's approved, so spam
	 * bots can't use comments to keep wiping the cache.
	 */
	public static function on_new_comment( $comment_id, $approved ) {
		if ( 1 === (int) $approved ) {
			self::on_comment( $comment_id );
		}
	}

	public static function on_comment( $comment_id ) {
		$comment = get_comment( $comment_id );
		if ( $comment && $comment->comment_post_ID ) {
			self::purge_url( (string) get_permalink( $comment->comment_post_ID ) );
		}
	}

	/**
	 * If Divi's own "Clear CSS cache" (or any Divi cache action) runs, clear ours too.
	 */
	public static function watch_divi_ajax() {
		// Only reads which Divi action is running, to clear our cache after it; Divi checks its own nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! wp_doing_ajax() || empty( $_REQUEST['action'] ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );
		// phpcs:enable
		$divi   = 0 === strpos( $action, 'et_' ) || false !== strpos( $action, 'divi' );
		if ( $divi && false !== strpos( $action, 'cache' ) && self::is_editor_request() ) {
			self::schedule_purge( 'divi_cache', $action );
		}
	}

	/**
	 * Divi 5 saves presets, variables and Theme Builder changes over the REST API.
	 */
	public static function watch_divi_rest( $response, $handler, $request ) {
		if ( $request instanceof WP_REST_Request && 'GET' !== $request->get_method() ) {
			$route = strtolower( $request->get_route() );
			$divi  = false !== strpos( $route, 'divi' ) || 0 === strpos( ltrim( $route, '/' ), 'et/' );
			if ( $divi && preg_match( '/(cache|preset|variable|global|theme-?builder|theme_builder|option|setting|template|layout)/', $route ) && self::is_editor_request() ) {
				self::schedule_purge( 'divi_save', $route );
			}
		}
		return $response;
	}

	/**
	 * A logged-in editor actually saving something. Plain page loads (GET) are
	 * ignored: Divi and WordPress quietly update their own settings while admin
	 * screens load, and treating that as a change would keep emptying the cache.
	 */
	private static function is_editor_request() {
		if ( wp_doing_cron() || in_array( self::request_method(), array( 'GET', 'HEAD', '' ), true ) ) {
			return false;
		}
		return is_user_logged_in() && ( current_user_can( 'edit_theme_options' ) || current_user_can( 'edit_others_posts' ) );
	}

	/* ------------------------------------------------------------------
	 * Housekeeping and admin bar
	 * ------------------------------------------------------------------ */

	public static function garbage_collect() {
		if ( ! is_dir( CSFD_CACHE_DIR ) ) {
			return;
		}
		$hours = (int) csfd_get( 'cache_lifetime' );
		$now   = time();
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( CSFD_CACHE_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$name = $file->getFilename();
			$age  = $now - $file->getMTime();
			$page = 'index.html' === $name || 'index.html.gz' === $name;
			$form  = self::FORM_FILE === $name;
			$timed = false;
			if ( self::TIMED_FILE === $name ) {
				$rules = self::read_rules( $file->getPath() . '/' );
				if ( null === $rules ) {
					$timed = $age > self::timed_lifetime(); // Cached by 1.6.2.
				} elseif ( $rules['expires'] > 0 ) {
					$timed = $now >= $rules['expires'];
				} else {
					$timed = $hours > 0 && $age > $hours * HOUR_IN_SECONDS;
				}
				if ( $timed ) {
					wp_delete_file( $file->getPath() . '/' . self::RULES_FILE );
				}
			}
			if ( ( $page && $hours > 0 && $age > $hours * HOUR_IN_SECONDS ) || ( $form && $age > self::form_lifetime() ) || $timed || ( '.tmp' === substr( $name, -4 ) && $age > HOUR_IN_SECONDS ) ) {
				wp_delete_file( $file->getPathname() );
			}
		}
		foreach ( glob( CSFD_CACHE_DIR . '/.purge-*', GLOB_ONLYDIR ) ?: array() as $leftover ) {
			csfd_delete_dir( $leftover );
		}
	}

	public static function stats() {
		$pages = 0;
		$bytes = 0;
		if ( is_dir( CSFD_CACHE_DIR ) ) {
			$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( CSFD_CACHE_DIR, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( in_array( $file->getFilename(), array( 'index.html', self::FORM_FILE, self::TIMED_FILE ), true ) ) {
					$pages++;
				}
				$bytes += $file->getSize();
			}
		}
		return array( 'pages' => $pages, 'bytes' => $bytes );
	}

	public static function admin_bar( $bar ) {
		$pages = self::purge_useful();
		$divi  = self::divi_css_clearable();
		if ( ! ( $pages || $divi ) || ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		$purge = admin_url( 'admin-post.php?action=csfd_purge' );
		$bar->add_node(
			array(
				'id'    => 'csfd',
				'title' => esc_html__( 'Coyote Speed for Divi', 'coyote-speed-for-divi' ),
			)
		);
		if ( $pages ) {
			$bar->add_node(
				array(
					'parent' => 'csfd',
					'id'     => 'csfd-purge-all',
					'title'  => esc_html__( 'Purge page cache', 'coyote-speed-for-divi' ),
					'href'   => wp_nonce_url( add_query_arg( 'scope', 'all', $purge ), 'csfd_purge' ),
				)
			);
		}
		if ( $divi ) {
			$bar->add_node(
				array(
					'parent' => 'csfd',
					'id'     => 'csfd-purge-divi',
					'title'  => $pages ? esc_html__( 'Purge page cache and Divi\'s CSS', 'coyote-speed-for-divi' ) : esc_html__( 'Clear Divi\'s CSS', 'coyote-speed-for-divi' ),
					'href'   => wp_nonce_url( add_query_arg( 'scope', 'divi', $purge ), 'csfd_purge' ),
				)
			);
		}
		if ( $pages && ! is_admin() && isset( $_SERVER['REQUEST_URI'] ) ) {
			$current = ( is_ssl() ? 'https://' : 'http://' ) . self::site_host() . esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
			$bar->add_node(
				array(
					'parent' => 'csfd',
					'id'     => 'csfd-purge-page',
					'title'  => esc_html__( 'Purge this page', 'coyote-speed-for-divi' ),
					'href'   => wp_nonce_url( add_query_arg( array( 'scope' => 'url', 'url' => rawurlencode( esc_url_raw( $current ) ) ), $purge ), 'csfd_purge' ),
				)
			);
		}
		if ( current_user_can( 'manage_options' ) ) {
			$bar->add_node(
				array(
					'parent' => 'csfd',
					'id'     => 'csfd-settings',
					'title'  => esc_html__( 'Settings', 'coyote-speed-for-divi' ),
					'href'   => admin_url( 'options-general.php?page=coyote-speed-for-divi' ),
				)
			);
		}
	}
}
