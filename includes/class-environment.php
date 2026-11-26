<?php
/**
 * Works out what kind of server and site this is, and whether page caching
 * should step aside. Everything else in the plugin keeps working regardless.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

class CSFD_Environment {

	private static $blockers = null;

	/**
	 * "apache", "litespeed", "nginx" or "other".
	 */
	public static function server() {
		$software = strtolower( isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '' );
		if ( false !== strpos( $software, 'litespeed' ) || isset( $_SERVER['LSWS_EDITION'] ) ) {
			return 'litespeed';
		}
		if ( false !== strpos( $software, 'apache' ) ) {
			return 'apache';
		}
		if ( false !== strpos( $software, 'nginx' ) || false !== strpos( $software, 'openresty' ) ) {
			return 'nginx';
		}
		return 'other';
	}

	public static function server_label() {
		$labels = array(
			'apache'    => 'Apache',
			'litespeed' => 'LiteSpeed',
			'nginx'     => 'Nginx',
			'other'     => __( 'Unknown web server', 'coyote-speed-for-divi' ),
		);
		return $labels[ self::server() ];
	}

	/**
	 * Apache and LiteSpeed read .htaccess files. Nginx and others ignore them.
	 */
	public static function uses_htaccess() {
		return in_array( self::server(), array( 'apache', 'litespeed' ), true );
	}

	/**
	 * Managed hosts that cache pages themselves and ban or break caching plugins.
	 */
	public static function managed_host() {
		if ( defined( 'WPE_APIKEY' ) || function_exists( 'is_wpe' ) ) {
			return 'WP Engine';
		}
		if ( defined( 'KINSTAMU_VERSION' ) ) {
			return 'Kinsta';
		}
		if ( defined( 'PANTHEON_ENVIRONMENT' ) || ! empty( $_ENV['PANTHEON_ENVIRONMENT'] ) ) {
			return 'Pantheon';
		}
		if ( defined( 'FLYWHEEL_CONFIG_DIR' ) ) {
			return 'Flywheel';
		}
		if ( defined( 'IS_PRESSABLE' ) ) {
			return 'Pressable';
		}
		if ( ( defined( 'IS_ATOMIC' ) && IS_ATOMIC ) || defined( 'WPCOMSH_VERSION' ) ) {
			return 'WordPress.com';
		}
		if ( class_exists( '\WPaaS\Plugin' ) ) {
			return 'GoDaddy Managed WordPress';
		}
		return '';
	}

	/**
	 * Shops: carts, checkouts and stock levels change per visitor and minute by
	 * minute, which needs shop-aware caching this plugin deliberately leaves out.
	 */
	public static function shop_plugins() {
		$checks = array(
			'WooCommerce'            => class_exists( 'WooCommerce' ),
			'Easy Digital Downloads' => class_exists( 'Easy_Digital_Downloads' ),
		);
		return array_keys( array_filter( $checks ) );
	}

	/**
	 * Community plugins with constantly changing public pages, or their own
	 * login handling that a page cache can't safely rely on.
	 */
	public static function community_plugins() {
		$checks = array(
			'BuddyPress'      => defined( 'BP_VERSION' ),
			'Ultimate Member' => defined( 'UM_VERSION' ),
			's2Member'        => defined( 'WS_PLUGIN__S2MEMBER_VERSION' ),
		);
		return array_keys( array_filter( $checks ) );
	}

	/**
	 * Membership and course plugins that use the normal WordPress login. Members
	 * are logged in, so they always get live pages; logged-out visitors all see
	 * the same public pages, which are safe to cache. Detected only to show a tip.
	 */
	public static function membership_plugins() {
		$checks = array(
			'MemberPress'          => defined( 'MEPR_VERSION' ),
			'Paid Memberships Pro' => defined( 'PMPRO_VERSION' ),
			'Restrict Content Pro' => defined( 'RCP_PLUGIN_VERSION' ) || class_exists( 'RCP_Requirements_Check' ),
			'LearnDash'            => defined( 'LEARNDASH_VERSION' ),
			'LifterLMS'            => defined( 'LLMS_PLUGIN_FILE' ),
			'Tutor LMS'            => defined( 'TUTOR_VERSION' ),
		);
		return array_keys( array_filter( $checks ) );
	}

	/**
	 * Other plugins that cache whole pages. Two page caches fight each other.
	 */
	public static function other_page_cache() {
		$known = array(
			'wp-rocket/wp-rocket.php'                    => 'WP Rocket',
			'w3-total-cache/w3-total-cache.php'          => 'W3 Total Cache',
			'wp-super-cache/wp-cache.php'                => 'WP Super Cache',
			'litespeed-cache/litespeed-cache.php'        => 'LiteSpeed Cache',
			'wp-fastest-cache/wpFastestCache.php'        => 'WP Fastest Cache',
			'sg-cachepress/sg-cachepress.php'            => 'SiteGround Speed Optimizer',
			'breeze/breeze.php'                          => 'Breeze',
			'hummingbird-performance/wp-hummingbird.php' => 'Hummingbird',
			'cache-enabler/cache-enabler.php'            => 'Cache Enabler',
			'flying-press/flying-press.php'              => 'FlyingPress',
			'nitropack/main.php'                         => 'NitroPack',
		);
		// Read the active list directly; cheaper than loading the admin plugin API on every visit.
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $known as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				return $name;
			}
		}
		// Any other plugin that has installed a page-cache drop-in.
		if ( defined( 'WP_CACHE' ) && WP_CACHE && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ) ) {
			return 'advanced-cache.php';
		}
		return '';
	}

	/**
	 * Reasons page caching is paused, as key => the names involved (a host or
	 * plugin names). Kept free of translated text because this runs very early;
	 * describe_blocker() turns each one into a sentence for the settings page.
	 * An add-on can remove a reason it handles via the csfd_page_cache_blockers filter.
	 */
	public static function page_cache_blockers() {
		if ( null !== self::$blockers ) {
			return self::$blockers;
		}
		$reasons = array();

		$host = self::managed_host();
		if ( $host ) {
			$reasons['host'] = $host;
		}

		$other = self::other_page_cache();
		if ( $other ) {
			$reasons['plugin'] = $other;
		}

		$host_cache = self::host_cache();
		if ( $host_cache && ! $host ) {
			$reasons['host_cache'] = $host_cache;
		}

		$shop = self::shop_plugins();
		if ( $shop ) {
			$reasons['dynamic'] = implode( ', ', $shop );
		}

		$community = self::community_plugins();
		if ( $community ) {
			$reasons['community'] = implode( ', ', $community );
		}

		if ( is_multisite() ) {
			$reasons['multisite'] = 'multisite';
		}

		self::$blockers = (array) apply_filters( 'csfd_page_cache_blockers', $reasons );
		return self::$blockers;
	}

	/**
	 * A plain-English explanation of one reason, for the settings page.
	 *
	 * @param string $key   Reason key from page_cache_blockers().
	 * @param string $names The host or plugin names involved.
	 */
	public static function describe_blocker( $key, $names ) {
		switch ( $key ) {
			case 'host':
				/* translators: %s: hosting company name, e.g. "Kinsta". */
				return sprintf( __( 'Your host, %s, already caches pages and doesn\'t allow caching plugins.', 'coyote-speed-for-divi' ), $names );
			case 'host_cache':
				/* translators: %s: name of the response header that revealed the host's cache, e.g. "X-Proxy-Cache". */
				return sprintf( __( 'Your host already caches pages on its own servers (its %s header shows this), so visitors are served the host\'s saved copy before WordPress runs. The plugin\'s page cache steps aside so the two don\'t overlap. After you change pages or these settings, clear your host\'s cache from your hosting control panel so visitors see the changes.', 'coyote-speed-for-divi' ), $names );
			case 'plugin':
				if ( 'advanced-cache.php' === $names ) {
					return __( 'Another caching plugin is active (it has installed advanced-cache.php) and already caches pages. Two page caches running together cause stale and broken pages.', 'coyote-speed-for-divi' );
				}
				/* translators: %s: name of another caching plugin. */
				return sprintf( __( '%s is active and already caches pages. Two page caches running together cause stale and broken pages.', 'coyote-speed-for-divi' ), $names );
			case 'dynamic':
				/* translators: %s: shop plugin names, e.g. "WooCommerce". */
				return sprintf( __( '%s is active. Shops need cart-, checkout- and stock-aware caching, which this plugin deliberately leaves out to stay lean.', 'coyote-speed-for-divi' ), $names );
			case 'community':
				/* translators: %s: community plugin names, e.g. "BuddyPress". */
				return sprintf( __( '%s is active. Its public pages change constantly and it handles logins in ways a page cache can\'t safely rely on.', 'coyote-speed-for-divi' ), $names );
			case 'multisite':
				return __( 'This site is part of a WordPress multisite network. Page caching hasn\'t been tested on networks yet, so it stays off here for safety.', 'coyote-speed-for-divi' );
			default:
				// A reason added by an add-on is shown as given.
				return (string) $names;
		}
	}

	public static function page_cache_active() {
		return csfd_on( 'page_cache' ) && ! self::page_cache_blockers();
	}

	/**
	 * When anything that affects caching changes (a shop plugin activated, the
	 * site moved host), rewrite the rules and empty the cache. Runs on every
	 * request but only compares a short string.
	 */
	public static function refresh_if_changed() {
		// Command-line runs (WP-CLI, or a server cron job calling PHP directly)
		// have no web server details. Acting on them would make the plugin think
		// the server had changed, strip its .htaccess rules and empty the cache.
		if ( defined( 'WP_CLI' ) || empty( $_SERVER['SERVER_SOFTWARE'] ) ) {
			return;
		}
		$state = md5(
			wp_json_encode(
				array(
					CSFD_VERSION,
					self::server(),
					array_keys( self::page_cache_blockers() ),
					csfd_bypass_cookies(),
				)
			)
		);
		if ( get_option( 'csfd_env' ) === $state ) {
			return;
		}
		update_option( 'csfd_env', $state, true );
		CSFD_Cache::write_folder_files();
		CSFD_Htaccess::write();
		CSFD_Cache::purge_all( 'environment' );
		csfd_schedule_events();
	}

	public static function reset() {
		self::$blockers = null;
	}

	/**
	 * Response headers that show a server-level page cache in front of WordPress.
	 * Header name => human-readable name.
	 */
	private static function host_cache_headers() {
		return array(
			'x-proxy-cache'          => 'X-Proxy-Cache',
			'x-litespeed-cache'      => 'X-LiteSpeed-Cache',
			'x-varnish'              => 'X-Varnish',
			'x-sucuri-cache'         => 'X-Sucuri-Cache',
			'x-nginx-cache'          => 'X-Nginx-Cache',
			'x-fastcgi-cache'        => 'X-FastCGI-Cache',
			'x-srcache-fetch-status' => 'X-SRCache-Fetch-Status',
			'x-hcdn-cache-status'    => 'X-HCDN-Cache-Status',
		);
	}

	/**
	 * The header that revealed a working host page cache at the last check, or ''.
	 */
	public static function host_cache() {
		$check = get_option( 'csfd_host_cache' );
		return ( is_array( $check ) && ! empty( $check['header'] ) ) ? (string) $check['header'] : '';
	}

	/**
	 * Whether SiteGround Speed Optimizer was combining CSS files at the last check.
	 * On Divi 5 that reorders Divi's styles and can break layouts for visitors.
	 */
	public static function sg_combined_css() {
		$check = get_option( 'csfd_host_cache' );
		return is_array( $check ) && ! empty( $check['sg_combined_css'] );
	}

	/**
	 * Finds a brace that doesn't pair up in CSS, such as Divi's custom CSS. A
	 * missing } makes browsers read every later rule as part of the open one, so
	 * styles quietly stop working. Comments and quoted text are skipped; nested
	 * rules are fine as long as every { has its }.
	 *
	 * @param string $css The CSS.
	 * @return array|null ['kind' => 'unclosed'|'extra', 'line' => line number], or null if it pairs up.
	 */
	public static function css_brace_problem( $css ) {
		$css   = (string) $css;
		$open  = array(); // Line of each { still waiting for its }.
		$line  = 1;
		$len   = strlen( $css );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $css[ $i ];
			if ( "\n" === $c ) {
				$line++;
			} elseif ( '/' === $c && isset( $css[ $i + 1 ] ) && '*' === $css[ $i + 1 ] ) {
				$end   = strpos( $css, '*/', $i + 2 );
				$end   = false === $end ? $len : $end + 1;
				$line += substr_count( $css, "\n", $i, $end - $i );
				$i     = $end;
			} elseif ( '"' === $c || "'" === $c ) {
				for ( $i++; $i < $len && $css[ $i ] !== $c && "\n" !== $css[ $i ]; $i++ ) {
					if ( '\\' === $css[ $i ] ) {
						$i++;
					}
				}
				if ( $i < $len && "\n" === $css[ $i ] ) {
					$line++; // An unclosed quote ends at the line's end, as in browsers.
				}
			} elseif ( '{' === $c ) {
				$open[] = $line;
			} elseif ( '}' === $c ) {
				if ( ! $open ) {
					return array( 'kind' => 'extra', 'line' => $line );
				}
				array_pop( $open );
			}
		}
		// The first { left open is the one missing its }: later rules nest inside it.
		return $open ? array( 'kind' => 'unclosed', 'line' => $open[0] ) : null;
	}

	/**
	 * A brace problem in the site-wide custom CSS (Divi's Theme Options custom
	 * CSS is the same as Appearance > Customize > Additional CSS), or null.
	 */
	public static function custom_css_problem() {
		return function_exists( 'wp_get_custom_css' ) ? self::css_brace_problem( wp_get_custom_css() ) : null;
	}

	/**
	 * Settings elsewhere that do the same job as one of ours, or that can trouble
	 * Divi, as source => (key => the setting names involved). Sources: divi,
	 * litespeed, wprocket, autoptimize. Only sources with something to say appear.
	 */
	public static function overlaps() {
		return array_filter(
			array(
				'divi'        => self::divi_overlaps(),
				'litespeed'   => self::litespeed_overlaps(),
				'wprocket'    => self::wprocket_overlaps(),
				'autoptimize' => self::autoptimize_overlaps(),
			)
		);
	}

	/**
	 * Divi's own performance options that overlap with ours. Keys: defer, fonts.
	 * Read the way Divi reads them (et_get_option, named after the theme).
	 */
	public static function divi_overlaps() {
		if ( ! function_exists( 'et_get_option' ) ) {
			return array();
		}
		global $shortname;
		$theme = is_string( $shortname ) && '' !== $shortname ? $shortname : 'divi';
		$found = array();
		if ( csfd_on( 'defer_js' ) && 'on' === et_get_option( $theme . '_enable_jquery_body_super' ) ) {
			$found['defer'] = array( 'Defer Additional Third Party Scripts' );
		}
		if ( csfd_on( 'local_fonts' ) && 'on' === et_get_option( $theme . '_google_fonts_inline' ) ) {
			$found['fonts'] = array( 'Improve Google Fonts Loading' );
		}
		return $found;
	}

	/**
	 * WP Rocket settings that overlap with ours, read from its own option
	 * (wp_rocket_settings). Keys: defer, delay, js_combine, fonts. Its unused-CSS
	 * removal isn't flagged: WP Rocket switches Divi's Dynamic CSS off itself.
	 */
	public static function wprocket_overlaps() {
		if ( ! defined( 'WP_ROCKET_VERSION' ) ) {
			return array();
		}
		$rocket = get_option( 'wp_rocket_settings', array() );
		$on     = function ( $name ) use ( $rocket ) {
			return is_array( $rocket ) && ! empty( $rocket[ $name ] );
		};
		$found  = array();
		if ( csfd_on( 'defer_js' ) && $on( 'defer_all_js' ) ) {
			$found['defer'] = array( 'Load JavaScript deferred' );
		}
		if ( csfd_lines( 'delay_js' ) && $on( 'delay_js' ) ) {
			$found['delay'] = array( 'Delay JavaScript execution' );
		}
		if ( $on( 'minify_js' ) && $on( 'minify_concatenate_js' ) ) {
			$found['js_combine'] = array( 'Combine JavaScript files' );
		}
		if ( csfd_on( 'local_fonts' ) && $on( 'host_fonts_locally' ) ) {
			$found['fonts'] = array( 'Self-host Google Fonts' );
		}
		return $found;
	}

	/**
	 * Autoptimize settings that overlap with ours or can trouble Divi, read from
	 * its own options. Keys: defer, js_combine, css, fonts.
	 */
	public static function autoptimize_overlaps() {
		if ( ! defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) ) {
			return array();
		}
		$on    = function ( $name ) {
			return (bool) get_option( $name, false );
		};
		$found = array();
		if ( $on( 'autoptimize_js' ) ) {
			if ( $on( 'autoptimize_js_aggregate' ) ) {
				$found['js_combine'] = array( 'Aggregate JS-files?' );
			} elseif ( csfd_on( 'defer_js' ) && $on( 'autoptimize_js_defer_not_aggregate' ) ) {
				$found['defer'] = array( 'Do not aggregate but defer?' );
			}
		}
		if ( $on( 'autoptimize_css' ) ) {
			$css = array_filter(
				array(
					'Aggregate CSS-files?'          => $on( 'autoptimize_css_aggregate' ),
					'Eliminate render-blocking CSS?' => $on( 'autoptimize_css_defer' ),
				)
			);
			if ( $css ) {
				$found['css'] = array_keys( $css );
			}
		}
		$extra = get_option( 'autoptimize_extra_settings', array() );
		$fonts = is_array( $extra ) && isset( $extra['autoptimize_extra_radio_field_4'] ) ? (string) $extra['autoptimize_extra_radio_field_4'] : '1';
		if ( csfd_on( 'local_fonts' ) && in_array( $fonts, array( '2', '3', '4', '5' ), true ) ) {
			$found['fonts'] = array( 'Google Fonts' );
		}
		return $found;
	}

	/**
	 * LiteSpeed Cache settings that do the same job as one of ours, or that can
	 * trouble Divi, as key => the LiteSpeed Cache setting names involved. Empty
	 * when LiteSpeed Cache isn't active. Its settings are read straight from its
	 * own options (litespeed.conf.<name>), so this costs a few option reads.
	 *
	 * Keys: delay_all, defer, js_combine, css, fonts, webp.
	 */
	public static function litespeed_overlaps() {
		if ( ! defined( 'LSCWP_V' ) ) {
			return array();
		}
		$lsc   = function ( $name ) {
			return get_option( 'litespeed.conf.' . $name, false );
		};
		$found = array();

		// "Load JS Deferred": 1 = Deferred, 2 = Delayed (all JavaScript waits for the visitor).
		$defer = (int) $lsc( 'optm-js_defer' );
		if ( 2 === $defer ) {
			$found['delay_all'] = array( 'Load JS Deferred' );
		} elseif ( 1 === $defer && csfd_on( 'defer_js' ) ) {
			$found['defer'] = array( 'Load JS Deferred' );
		}
		if ( $lsc( 'optm-js_comb' ) ) {
			$found['js_combine'] = array( 'JS Combine' );
		}

		// Divi already loads only the CSS each page needs and makes its own critical CSS.
		$css = array_filter(
			array(
				'CSS Combine'             => $lsc( 'optm-css_comb' ),
				'Generate UCSS'           => $lsc( 'optm-ucss' ),
				'Load CSS Asynchronously' => $lsc( 'optm-css_async' ),
			)
		);
		if ( $css ) {
			$found['css'] = array_keys( $css );
		}

		if ( csfd_on( 'local_fonts' ) ) {
			$fonts = array_filter(
				array(
					'Remove Google Fonts'              => $lsc( 'optm-ggfonts_rm' ),
					'Load Google Fonts Asynchronously' => $lsc( 'optm-ggfonts_async' ),
				)
			);
			if ( $fonts ) {
				$found['fonts'] = array_keys( $fonts );
			}
		}
		if ( csfd_on( 'webp' ) && $lsc( 'img_optm-webp' ) ) {
			$found['webp'] = array( 'Next-Gen Image Format' );
		}
		return $found;
	}

	/**
	 * A host cache header that was present but never served a stored page, or ''.
	 */
	public static function host_cache_idle() {
		$check = get_option( 'csfd_host_cache' );
		return ( is_array( $check ) && ! empty( $check['idle'] ) ) ? (string) $check['idle'] : '';
	}

	/**
	 * Whether a cache header value means the page came from the cache.
	 *
	 * @param string $name  Header name, lower case.
	 * @param string $value Header value.
	 */
	private static function is_cache_hit( $name, $value ) {
		if ( 'x-varnish' === $name ) {
			return (bool) preg_match( '/^\s*\d+\s+\d+/', $value ); // Two request IDs: served from Varnish.
		}
		return false !== stripos( $value, 'hit' );
	}

	/**
	 * Requests the home page twice, the way a visitor would, and looks for a
	 * host page cache that actually serves stored pages. A cache that is present
	 * but never stores anything (always MISS) doesn't count, so the plugin's own
	 * page cache isn't paused for nothing. Runs from the settings page, at most
	 * every 12 hours unless forced, so visitors never wait for it.
	 *
	 * @param bool $force Check even if a recent result exists.
	 */
	public static function check_host_cache( $force = false ) {
		$check = get_option( 'csfd_host_cache' );
		if ( ! $force && is_array( $check ) && ! empty( $check['checked'] ) && $check['checked'] > time() - 12 * HOUR_IN_SECONDS ) {
			return;
		}
		$found    = '';
		$idle     = '';
		$combined = false;
		// The first request may only warm the host's cache; the second shows whether it serves from it.
		for ( $attempt = 0; $attempt < 2 && ! $found; $attempt++ ) {
			$response = wp_remote_get(
				home_url( '/' ),
				array(
					'timeout'    => 5,
					'user-agent' => 'Coyote Speed for Divi host cache check',
				)
			);
			if ( is_wp_error( $response ) ) {
				break;
			}
			// SiteGround Speed Optimizer's "Combine CSS Files" leaves a file with this name in the page.
			if ( false !== strpos( (string) wp_remote_retrieve_body( $response ), 'siteground-optimizer-combined-css' ) ) {
				$combined = true;
			}
			foreach ( self::host_cache_headers() as $name => $label ) {
				$value = (string) wp_remote_retrieve_header( $response, $name );
				if ( '' === $value ) {
					continue;
				}
				if ( self::is_cache_hit( $name, $value ) ) {
					$found = $label;
					break;
				}
				$idle = $label;
			}
			// Cloudflare only counts when it serves whole pages from its cache.
			if ( ! $found && 'HIT' === strtoupper( (string) wp_remote_retrieve_header( $response, 'cf-cache-status' ) ) ) {
				$found = 'CF-Cache-Status';
			}
		}
		update_option(
			'csfd_host_cache',
			array(
				'checked'         => time(),
				'header'          => $found,
				'idle'            => $found ? '' : $idle,
				'sg_combined_css' => $combined,
			),
			true
		);
		self::reset();
	}
}
