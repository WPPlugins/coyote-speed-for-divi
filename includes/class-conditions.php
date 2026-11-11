<?php
/**
 * Divi's Conditional Display options and the page cache.
 *
 * Divi decides on the server whether a module with conditions is shown, at the
 * moment the page is built. A cached copy would repeat that decision for every
 * visitor, so while a page is being built for the cache this class notes which
 * conditions it uses:
 *
 * - Conditions that depend on the visitor (cookie, browser, visits and so on):
 *   the page is not cached at all.
 * - Conditions that depend on the clock (date and time, product stock): the page
 *   is cached, but only for a short time. See CSFD_Cache::timed_lifetime().
 * - Everything else is the same for every logged-out visitor at a given address,
 *   so it caches normally. Logged-in visitors and addresses with a query string
 *   never use the cache, which covers the logged-in, user role and URL parameter
 *   conditions.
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
	const TIMED = 1;
	const NEVER = 2;

	/**
	 * Condition names, as Divi stores them, that change with the visitor.
	 * Any condition not listed in this class (a third-party one) is treated
	 * the same way, to be safe.
	 */
	const VISITOR = array( 'cookie', 'browser', 'operatingSystem', 'pageVisit', 'postVisit', 'numberOfViews', 'productPurchase', 'cartContents' );

	/** Condition names that change with time. */
	const CLOCK = array( 'dateTime', 'productStock' );

	/** Condition names that are the same for every logged-out visitor at one address. */
	const STABLE = array( 'postType', 'categories', 'tags', 'author', 'customField', 'tagPage', 'categoryPage', 'dateArchive', 'searchResults', 'loggedInStatus', 'userRole', 'urlParameter' );

	/**
	 * The strictest level found on this page so far.
	 *
	 * @var int
	 */
	private static $level = self::NONE;

	/**
	 * Names of the conditions that set the level, for the note in the cached page.
	 *
	 * @var string[]
	 */
	private static $names = array();

	/**
	 * Starts watching. Called once a request is known to be cacheable.
	 */
	public static function watch() {
		self::$level = self::NONE;
		self::$names = array();
		// Sites that switch Divi's conditions off have nothing to watch.
		if ( ! apply_filters( 'et_is_display_conditions_functionality_enabled', true ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reading Divi's own filter on purpose.
			return;
		}
		// Divi 5 modules. Divi checks their conditions at priority 5; this only reads.
		add_filter( 'render_block_data', array( __CLASS__, 'check_block' ), 6, 1 );
		// Modules still saved in the Divi 4 format.
		add_filter( 'et_module_process_display_conditions', array( __CLASS__, 'check_legacy_module' ), 1, 3 );
	}

	public static function level() {
		return self::$level;
	}

	public static function names() {
		return array_keys( self::$names );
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
			self::note( (string) $condition[ $key ] );
		}
	}

	private static function note( $name ) {
		$level = self::level_for( $name );
		if ( self::NONE === $level ) {
			return;
		}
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
	 * csfd_condition_cache_level filter (0 = cache normally, 1 = short time, 2 = never).
	 *
	 * @param string $name Condition name as Divi stores it, e.g. "cookie".
	 * @return int
	 */
	public static function level_for( $name ) {
		if ( in_array( $name, self::STABLE, true ) ) {
			$level = self::NONE;
		} elseif ( in_array( $name, self::CLOCK, true ) ) {
			$level = self::TIMED;
		} else {
			$level = self::NEVER;
		}
		$level = (int) apply_filters( 'csfd_condition_cache_level', $level, $name );
		return max( self::NONE, min( self::NEVER, $level ) );
	}
}
