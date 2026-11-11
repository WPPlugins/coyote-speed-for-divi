<?php
/**
 * Divi's Conditional Display options and the page cache.
 *
 * Divi decides on the server whether a module with conditions is shown, at the
 * moment the page is built. A cached copy would repeat that decision for every
 * visitor, so while a page is being built for the cache this class notes which
 * conditions it uses, and turns them into rules for the cached copy:
 *
 * - Date and time: Divi's rules can only change result at a few known moments
 *   (the date and time set, midnight, or the "from" and "until" times). The copy
 *   is kept until the next of those moments, then rebuilt. A one-off rule whose
 *   moment has passed never changes again, so the page caches normally.
 * - Cookie, page visit, post visit and cart contents: Divi reads a cookie. The
 *   copy is built for, and only served to, visitors without that cookie; anyone
 *   with it gets the live page.
 * - Number of views, browser, operating system and conditions added by other
 *   plugins: the page is never cached. Divi updates its view counter with a
 *   cookie on every visit, and browser or system checks would need one copy per
 *   device.
 * - Everything else (post type, category, logged-in status, URL parameter,
 *   product purchased and so on) is the same for every logged-out visitor at a
 *   given address, so it caches normally.
 *
 * Pages Divi tracks visits on (those named in a "has visited" condition
 * elsewhere) are never cached either: Divi records the visit by sending a cookie
 * when the page is viewed, which a cached copy can't do.
 *
 * Only runs while a page is being built for the cache, so it costs nothing on
 * cached pages, in the admin or for logged-in users.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

/**
 * Watches the modules on the page being cached.
 */
class CSFD_Conditions {

	const NONE  = 0;
	const RULES = 1;
	const NEVER = 2;

	/** Kept for code written against 1.6.2. */
	const TIMED = 1;

	/** Condition names that are the same for every logged-out visitor at one address. */
	const STABLE = array( 'postType', 'categories', 'tags', 'author', 'customField', 'tagPage', 'categoryPage', 'dateArchive', 'searchResults', 'loggedInStatus', 'userRole', 'urlParameter', 'productPurchase' );

	/** Conditions Divi decides from a cookie, and the cookie (or cookie prefix) it reads. */
	const COOKIE_BASED = array(
		'pageVisit'    => array( 'divi_post_visit' ),
		'postVisit'    => array( 'divi_post_visit' ),
		'cartContents' => array( 'woocommerce_items_in_cart', 'wp_woocommerce_session_' ),
	);

	/** Condition names that can't be cached at all. Unknown names are treated the same way. */
	const UNCACHEABLE = array( 'numberOfViews', 'browser', 'operatingSystem' );

	/** @var int Strictest level found on this page so far. */
	private static $level = self::NONE;

	/** @var array<string,bool> Names of the conditions that set the level. */
	private static $names = array();

	/** @var int Unix time the cached copy must be rebuilt by, or 0 for no deadline. */
	private static $expires = 0;

	/** @var array<string,bool> Cookie names (or prefixes) whose visitors get the live page. */
	private static $cookies = array();

	/** @var int|null Fixed "now" for tests. */
	private static $now = null;

	/**
	 * Starts watching. Called once a request is known to be cacheable.
	 */
	public static function watch() {
		self::$level   = self::NONE;
		self::$names   = array();
		self::$expires = 0;
		self::$cookies = array();
		// Sites that switch Divi's conditions off have nothing to watch.
		if ( ! apply_filters( 'et_is_display_conditions_functionality_enabled', true ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reading Divi's own filter on purpose.
			return;
		}
		// Divi 5 modules. Divi checks their conditions at priority 5; this only reads.
		add_filter( 'render_block_data', array( __CLASS__, 'check_block' ), 6, 1 );
		// Divi 5's final show-or-hide decision for each module, with presets and global
		// (Library) content merged in. Divi's own check runs at priority 10; this only reads.
		add_filter( 'divi_module_library_register_module_render_block', array( __CLASS__, 'check_rendered_module' ), 11, 3 );
		// Modules still saved in the Divi 4 format.
		add_filter( 'et_module_process_display_conditions', array( __CLASS__, 'check_legacy_module' ), 1, 3 );
	}

	/**
	 * The level for the page as a whole, once it has been built.
	 */
	public static function level() {
		if ( self::NEVER !== self::$level && self::is_tracked_page() ) {
			self::$level                 = self::NEVER;
			self::$names                 = array();
			self::$names['visitTracked'] = true;
		}
		return self::$level;
	}

	public static function names() {
		return array_keys( self::$names );
	}

	public static function expires() {
		return self::$expires;
	}

	public static function cookies() {
		return array_keys( self::$cookies );
	}

	/**
	 * Whether this visitor has a cookie that one of the page's conditions reads.
	 * Such a visitor gets the live page, and their version is never saved.
	 *
	 * @param string[]|null $cookies Cookie names or prefixes; defaults to this page's.
	 */
	public static function visitor_has_rule_cookie( $cookies = null ) {
		$cookies = null === $cookies ? self::cookies() : (array) $cookies;
		if ( empty( $cookies ) || empty( $_COOKIE ) ) {
			return false;
		}
		foreach ( array_keys( $_COOKIE ) as $name ) {
			foreach ( $cookies as $rule ) {
				if ( '' !== $rule && 0 === strpos( (string) $name, $rule ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Divi 5: conditions live in attrs.module.decoration.conditions.desktop.value,
	 * either on the module itself or in a preset it uses.
	 *
	 * @param array $parsed_block The block about to be rendered.
	 * @return array Unchanged.
	 */
	public static function check_block( $parsed_block ) {
		if ( self::NEVER === self::$level || ! is_array( $parsed_block ) ) {
			return $parsed_block;
		}
		$name = isset( $parsed_block['blockName'] ) ? (string) $parsed_block['blockName'] : '';
		if ( 0 !== strpos( $name, 'divi/' ) ) {
			return $parsed_block;
		}
		$attrs = isset( $parsed_block['attrs'] ) && is_array( $parsed_block['attrs'] ) ? $parsed_block['attrs'] : array();
		self::note_all( self::divi5_conditions( $attrs ), 'conditionName' );

		// Conditions set in a preset only appear once Divi merges the preset in.
		$resolver = array( 'ET\Builder\Packages\ModuleLibrary\ModuleRegistration', 'resolve_module_attrs_for_renderability' );
		if ( self::NEVER !== self::$level && is_callable( $resolver ) ) {
			try {
				self::note_all( self::divi5_conditions( call_user_func( $resolver, $name, $attrs ) ), 'conditionName' );
			} catch ( Throwable $e ) {
				unset( $e ); // Divi changed; the module's own settings were still checked.
			}
		}
		return $parsed_block;
	}

	/**
	 * Divi 5: the settings Divi itself uses to decide whether a module is shown.
	 *
	 * @param bool  $is_displayable Divi's answer, returned unchanged.
	 * @param mixed $block          The block being rendered.
	 * @param array $module_attrs   The module's settings, presets and global content included.
	 * @return bool
	 */
	public static function check_rendered_module( $is_displayable, $block = null, $module_attrs = array() ) {
		unset( $block );
		if ( self::NEVER !== self::$level && is_array( $module_attrs ) ) {
			self::note_all( self::divi5_conditions( $module_attrs ), 'conditionName' );
		}
		return $is_displayable;
	}

	/**
	 * Divi 4 format: a base64-encoded JSON list in the display_conditions setting.
	 *
	 * @param string $output        The module's HTML.
	 * @param string $render_method Unused.
	 * @param object $module        The Divi 4 module.
	 * @return string Unchanged.
	 */
	public static function check_legacy_module( $output, $render_method = '', $module = null ) {
		unset( $render_method );
		if ( self::NEVER === self::$level || ! is_object( $module ) || empty( $module->props['display_conditions'] ) ) {
			return $output;
		}
		$raw  = (string) $module->props['display_conditions'];
		$list = json_decode( (string) base64_decode( $raw, true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Divi stores the setting this way; only read, never output.
		if ( ! is_array( $list ) ) {
			$list = json_decode( html_entity_decode( $raw ), true );
		}
		self::note_all( is_array( $list ) ? $list : array(), 'condition' );
		return $output;
	}

	private static function divi5_conditions( $attrs ) {
		$list = isset( $attrs['module']['decoration']['conditions']['desktop']['value'] ) ? $attrs['module']['decoration']['conditions']['desktop']['value'] : array();
		return is_array( $list ) ? $list : array();
	}

	/**
	 * @param array  $conditions Divi's list of conditions for one module.
	 * @param string $key        Where the condition's name is stored.
	 */
	private static function note_all( $conditions, $key ) {
		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) || empty( $condition[ $key ] ) ) {
				continue;
			}
			$settings = isset( $condition['conditionSettings'] ) && is_array( $condition['conditionSettings'] ) ? $condition['conditionSettings'] : array();
			if ( isset( $settings['enableCondition'] ) && 'off' === $settings['enableCondition'] ) {
				continue;
			}
			self::note( (string) $condition[ $key ], $settings );
		}
	}

	/**
	 * Turns one condition into rules for the cached copy.
	 *
	 * @param string $name     Condition name as Divi stores it.
	 * @param array  $settings Its settings.
	 */
	private static function note( $name, $settings ) {
		$level = self::level_for( $name );
		if ( self::NONE === $level ) {
			return;
		}
		if ( self::NEVER === $level ) {
			self::raise( self::NEVER, $name );
			return;
		}

		// Cookie-based: serve the copy only to visitors without the cookie.
		$cookies = array();
		if ( 'cookie' === $name ) {
			$cookie = isset( $settings['cookieName'] ) ? trim( (string) $settings['cookieName'] ) : '';
			if ( '' === $cookie ) {
				self::raise( self::NEVER, $name ); // Divi would read an unnamed cookie; play safe.
				return;
			}
			$cookies[] = $cookie;
		} elseif ( isset( self::COOKIE_BASED[ $name ] ) ) {
			$cookies = self::COOKIE_BASED[ $name ];
		}
		foreach ( $cookies as $cookie ) {
			self::$cookies[ $cookie ] = true;
		}

		// Time-based: rebuild at the next moment the result could change.
		$deadline = 0;
		if ( 'dateTime' === $name ) {
			$next = self::next_change( $settings );
			if ( 0 === $next ) {
				return; // A one-off moment already passed: the result can't change again.
			}
			// Couldn't work it out: fall back to the short refresh.
			$deadline = null === $next ? self::now() + CSFD_Cache::timed_lifetime() : $next;
		} elseif ( empty( $cookies ) ) {
			// Product stock, or a condition a developer marked as cached-with-rules.
			$deadline = self::now() + CSFD_Cache::timed_lifetime();
		}
		if ( $deadline > 0 && ( 0 === self::$expires || $deadline < self::$expires ) ) {
			self::$expires = $deadline;
		}
		self::raise( self::RULES, $name );
	}

	private static function raise( $level, $name ) {
		if ( $level > self::$level ) {
			self::$level = $level;
			self::$names = array();
		}
		if ( $level === self::$level ) {
			self::$names[ $name ] = true;
		}
	}

	/**
	 * How one condition affects caching. Developers can change it with the
	 * csfd_condition_cache_level filter (0 = cache normally, 1 = cache with rules,
	 * 2 = never cache).
	 *
	 * @param string $name Condition name as Divi stores it, e.g. "cookie".
	 * @return int
	 */
	public static function level_for( $name ) {
		if ( in_array( $name, self::STABLE, true ) ) {
			$level = self::NONE;
		} elseif ( 'dateTime' === $name || 'productStock' === $name || 'cookie' === $name || isset( self::COOKIE_BASED[ $name ] ) ) {
			$level = self::RULES;
		} else {
			$level = self::NEVER; // Includes UNCACHEABLE and anything unknown.
		}
		$level = (int) apply_filters( 'csfd_condition_cache_level', $level, $name );
		return max( self::NONE, min( self::NEVER, $level ) );
	}

	/**
	 * The next moment a Divi "Date & Time" condition could change its answer,
	 * as a Unix time. 0 means it never will; null means it can't be worked out.
	 *
	 * Mirrors the moments Divi itself compares against (see Divi's
	 * Conditions::_process_date_time_condition): the set date and time, midnight,
	 * and the "from" and "until" times, all in the site's time zone.
	 *
	 * @param array $settings The condition's settings.
	 * @return int|null
	 */
	public static function next_change( $settings ) {
		try {
			$zone = wp_timezone();
			$now  = ( new DateTimeImmutable( '@' . self::now() ) )->setTimezone( $zone );
			$rule = isset( $settings['displayRule'] ) ? (string) $settings['displayRule'] : 'isAfter';
			$date = isset( $settings['date'] ) ? trim( (string) $settings['date'] ) : '';
			$time = self::time_string( isset( $settings['time'] ) ? $settings['time'] : '' );
			$from = self::time_string( isset( $settings['fromTime'] ) ? $settings['fromTime'] : '' );
			$till = self::time_string( isset( $settings['untilTime'] ) ? $settings['untilTime'] : '' );
			$whole_day = ! ( isset( $settings['allDay'] ) && 'off' === $settings['allDay'] );
			$repeats   = isset( $settings['repeat'] ) && 'on' === $settings['repeat'];

			$moments = array();
			switch ( $rule ) {
				case 'isAfter':
				case 'isBefore':
					if ( '' === $date ) {
						return null;
					}
					$moments[] = new DateTimeImmutable( trim( $date . ' ' . $time ), $zone );
					break;

				case 'isOnSpecificDate':
				case 'isNotOnSpecificDate':
					if ( '' === $date ) {
						return null;
					}
					if ( $repeats && 'isOnSpecificDate' === $rule ) {
						$moments = self::daily_moments( $now, $whole_day, $from, $till, $time );
						break;
					}
					$day = new DateTimeImmutable( $date, $zone );
					if ( $whole_day ) {
						$moments[] = $day;
						$moments[] = $day->modify( 'tomorrow' );
					} else {
						$moments[] = new DateTimeImmutable( trim( $date . ' ' . $from ), $zone );
						$moments[] = new DateTimeImmutable( trim( $date . ' ' . $till ), $zone );
					}
					break;

				case 'isOnSpecificDays':
				case 'isFirstDayOfMonth':
				case 'isLastDayOfMonth':
					$moments = self::daily_moments( $now, $whole_day, $from, $till, $time );
					break;

				default:
					return null;
			}
		} catch ( Exception $e ) {
			unset( $e );
			return null; // A date Divi would also struggle with; fall back to the short refresh.
		}

		$next = 0;
		foreach ( $moments as $moment ) {
			$at = $moment->getTimestamp();
			if ( $at > self::now() && ( 0 === $next || $at < $next ) ) {
				$next = $at;
			}
		}
		return $next;
	}

	/**
	 * Midnight tonight, plus today's and tomorrow's "from", "until" and set times.
	 * Repeating and weekday rules can only change at one of these.
	 */
	private static function daily_moments( $now, $whole_day, $from, $till, $time = '' ) {
		$today    = $now->setTime( 0, 0, 0 );
		$tomorrow = $today->modify( '+1 day' );
		$moments  = array( $tomorrow );
		// A repeat set to end after a number of times ends at the rule's own time of day.
		$clocks = $whole_day ? array( $time ) : array( $from, $till, $time );
		foreach ( $clocks as $clock ) {
			if ( '' !== $clock ) {
				$moments[] = $today->modify( $clock );
				$moments[] = $tomorrow->modify( $clock );
			}
		}
		return $moments;
	}

	/**
	 * Same tidying Divi applies to times ("9:5" becomes "09:05:00"); '' for none.
	 */
	private static function time_string( $time ) {
		$time = trim( (string) $time );
		if ( '' === $time ) {
			return '';
		}
		$parts = array_pad( explode( ':', $time, 3 ), 3, '' );
		foreach ( $parts as $part ) {
			if ( '' !== $part && ! ctype_digit( $part ) ) {
				return '00:00:00';
			}
		}
		list( $h, $m, $s ) = array_map( 'intval', $parts );
		if ( $h > 23 || $m > 59 || $s > 59 ) {
			return '00:00:00';
		}
		return sprintf( '%02d:%02d:%02d', $h, $m, $s );
	}

	/**
	 * Whether Divi tracks visits to the page being built, for a "has visited"
	 * condition elsewhere on the site.
	 */
	private static function is_tracked_page() {
		if ( ! function_exists( 'get_queried_object_id' ) ) {
			return false;
		}
		$id = (int) get_queried_object_id();
		if ( $id <= 0 ) {
			return false;
		}
		$tracked = get_option( 'et_display_conditions_tracking_post_ids', array() );
		if ( ! is_array( $tracked ) ) {
			return false;
		}
		foreach ( $tracked as $ids ) {
			if ( in_array( $id, array_map( 'intval', (array) $ids ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function now() {
		return null === self::$now ? time() : self::$now;
	}

	/**
	 * Tests only: pretend it's this Unix time (null for the real time).
	 *
	 * @param int|null $time Unix time.
	 */
	public static function set_now( $time ) {
		self::$now = null === $time ? null : (int) $time;
	}
}
