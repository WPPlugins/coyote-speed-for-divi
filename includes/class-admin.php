<?php
/**
 * Settings page (Settings > Coyote Speed for Divi), action buttons and admin notices.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens.
 */
class CSFD_Admin {

	const PAGE = 'coyote-speed-for-divi';

	/**
	 * Hook suffix of the settings page, used to load its CSS and JS only there.
	 *
	 * @var string
	 */
	private static $hook = '';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_notices', array( __CLASS__, 'custom_css_notice' ) );
		add_action( 'update_option_' . CSFD_OPTION, array( __CLASS__, 'after_save' ) );
		add_action( 'add_option_' . CSFD_OPTION, array( __CLASS__, 'after_save' ) );
		add_action( 'admin_post_csfd_purge', array( __CLASS__, 'handle_purge' ) );
		add_action( 'admin_post_csfd_db_clean', array( __CLASS__, 'handle_db_clean' ) );
		add_action( 'admin_post_csfd_fonts_clear', array( __CLASS__, 'handle_fonts_clear' ) );
		add_action( 'admin_post_csfd_htaccess', array( __CLASS__, 'handle_htaccess' ) );
		add_action( 'admin_post_csfd_host_check', array( __CLASS__, 'handle_host_check' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CSFD_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		self::$hook = (string) add_options_page(
			__( 'Coyote Speed for Divi', 'coyote-speed-for-divi' ),
			__( 'Coyote Speed for Divi', 'coyote-speed-for-divi' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	public static function register() {
		register_setting( 'csfd', CSFD_OPTION, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function assets( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'csfd-admin', CSFD_URL . 'assets/admin.css', array(), CSFD_VERSION );
		wp_enqueue_script( 'csfd-admin', CSFD_URL . 'assets/admin.js', array(), CSFD_VERSION, array( 'in_footer' => true ) );
		wp_localize_script(
			'csfd-admin',
			'csfdAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'csfd_webp' ),
				'i18n'    => array(
					/* translators: 1: images checked so far, 2: total images, 3: WebP files created. Keep the %1$d style placeholders. */
					'progress' => __( 'Checked %1$d of %2$d images. %3$d WebP files created.', 'coyote-speed-for-divi' ),
					'finished' => __( 'Finished.', 'coyote-speed-for-divi' ),
					'stopped'  => __( 'Stopped:', 'coyote-speed-for-divi' ),
					'lost'     => __( 'Connection lost. Click the button again to carry on.', 'coyote-speed-for-divi' ),
				),
			)
		);
	}

	/**
	 * Hook suffix of the settings page, for add-ons loading their own assets there.
	 */
	public static function page_hook() {
		return self::$hook;
	}

	/**
	 * Prints one row of the Status table. Public so add-ons can add rows.
	 *
	 * @param string $label Row label (plain text).
	 * @param string $html  Value; may contain <span class="ok|bad">.
	 */
	public static function row( $label, $html ) {
		self::status_row( $label, $html );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'coyote-speed-for-divi' ) . '</a>' );
		return $links;
	}

	private static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'options-general.php' ) );
	}

	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = csfd_defaults();
		$out      = array();
		$switches = array( 'page_cache', 'browser_cache', 'compression', 'emojis', 'embeds', 'xmlrpc', 'clean_head', 'dashicons', 'heartbeat', 'self_pingbacks', 'revisions', 'jquery_migrate', 'defer_js', 'local_fonts', 'webp', 'db_weekly' );
		foreach ( $switches as $key ) {
			$out[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}
		foreach ( array( 'cache_exclude', 'defer_exclude', 'delay_js', 'preconnect', 'preload' ) as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) ? sanitize_textarea_field( wp_unslash( $input[ $key ] ) ) : $defaults[ $key ];
		}
		$out['cache_lifetime'] = isset( $input['cache_lifetime'] ) ? min( 168, absint( $input['cache_lifetime'] ) ) : $defaults['cache_lifetime'];
		$quality               = isset( $input['webp_quality'] ) ? absint( $input['webp_quality'] ) : 80;
		$out['webp_quality']   = max( 50, min( 95, $quality ? $quality : 80 ) );
		$block_css             = isset( $input['block_css'] ) ? sanitize_key( $input['block_css'] ) : '';
		$out['block_css']      = in_array( $block_css, array( 'off', 'divi', 'all' ), true ) ? $block_css : 'divi';
		return $out;
	}

	public static function after_save() {
		CSFD_Cache::write_folder_files();
		CSFD_Htaccess::write();
		CSFD_Cache::purge_all( 'settings' );
		csfd_schedule_events();
	}

	/* ------------------------------------------------------------------
	 * Action handlers
	 * ------------------------------------------------------------------ */

	public static function handle_purge() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'coyote-speed-for-divi' ) );
		}
		check_admin_referer( 'csfd_purge' );
		$scope = isset( $_GET['scope'] ) ? sanitize_key( wp_unslash( $_GET['scope'] ) ) : 'all';
		if ( 'url' === $scope && ! empty( $_GET['url'] ) ) {
			CSFD_Cache::purge_url( esc_url_raw( wp_unslash( $_GET['url'] ) ) );
		} elseif ( 'divi' === $scope ) {
			// Divi's CSS first, so no page is cached again with the old CSS in between.
			CSFD_Cache::clear_divi_css();
			CSFD_Cache::purge_all( 'manual_divi' );
			self::back( 'purged_divi' );
		} else {
			CSFD_Cache::purge_all( 'manual' );
		}
		self::back( 'purged' );
	}

	public static function handle_db_clean() {
		self::guard( 'csfd_db_clean' );
		CSFD_Database::clean_all();
		self::back( 'db_cleaned' );
	}

	public static function handle_fonts_clear() {
		self::guard( 'csfd_fonts_clear' );
		CSFD_Fonts::clear();
		CSFD_Cache::purge_all( 'fonts' );
		self::back( 'fonts_cleared' );
	}

	public static function handle_host_check() {
		self::guard( 'csfd_host_check' );
		CSFD_Environment::check_host_cache( true );
		CSFD_Environment::refresh_if_changed();
		self::back( 'host_checked' );
	}

	public static function handle_htaccess() {
		self::guard( 'csfd_htaccess' );
		self::back( CSFD_Htaccess::write() ? 'htaccess_ok' : 'htaccess_fail' );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'coyote-speed-for-divi' ) );
		}
		check_admin_referer( $action );
	}

	private static function back( $message ) {
		$referer = wp_get_referer();
		if ( $referer && 0 !== strpos( $referer, admin_url() ) ) {
			wp_safe_redirect( $referer ); // Came from the front end: just go back.
			exit;
		}
		wp_safe_redirect( add_query_arg( 'csfd_msg', $message, $referer ? $referer : self::url() ) );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Notices
	 * ------------------------------------------------------------------ */

	/**
	 * Warns about a brace that doesn't pair up in the site-wide custom CSS, on
	 * the screens where people work on it or look for problems: Divi's Theme
	 * Options, the Dashboard and this plugin's settings page.
	 */
	public static function custom_css_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! current_user_can( 'edit_theme_options' ) || ! in_array( $screen->id, array( 'settings_page_' . self::PAGE, 'toplevel_page_et_divi_options', 'dashboard' ), true ) ) {
			return;
		}
		$problem = CSFD_Environment::custom_css_problem();
		if ( ! $problem ) {
			return;
		}
		$text = 'extra' === $problem['kind']
			/* translators: %d: line number in the custom CSS. */
			? __( 'Line %d of your custom CSS has a } with no { before it. Browsers skip it, but it usually means the rule above it has lost its opening {.', 'coyote-speed-for-divi' )
			/* translators: %d: line number in the custom CSS. */
			: __( 'Line %d of your custom CSS opens a { that is never closed with }. Browsers then read every later rule as part of it, so styles after it can stop working for visitors.', 'coyote-speed-for-divi' );
		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s %s</p></div>',
			esc_html__( 'Coyote Speed for Divi:', 'coyote-speed-for-divi' ),
			esc_html( sprintf( $text, (int) $problem['line'] ) ),
			esc_html__( 'Find it in Divi > Theme Options > General > Custom CSS, or Appearance > Customize > Additional CSS.', 'coyote-speed-for-divi' )
		);
	}

	public static function notices() {
		$messages = array(
			'purged'        => array( 'success', __( 'Page cache purged.', 'coyote-speed-for-divi' ) ),
			'purged_divi'   => array( 'success', __( 'Page cache purged and Divi\'s CSS cleared. Divi rebuilds each page\'s CSS on its next visit.', 'coyote-speed-for-divi' ) ),
			'db_cleaned'    => array( 'success', __( 'Database tidied.', 'coyote-speed-for-divi' ) ),
			'fonts_cleared' => array( 'success', __( 'Local fonts cleared. They will be downloaded again on the next page view.', 'coyote-speed-for-divi' ) ),
			'htaccess_ok'   => array( 'success', __( '.htaccess rules updated.', 'coyote-speed-for-divi' ) ),
			'htaccess_fail' => array( 'error', __( 'Could not write to .htaccess. Copy the rules shown below into it by hand.', 'coyote-speed-for-divi' ) ),
			'host_checked'  => array( 'success', __( 'Hosting checked again.', 'coyote-speed-for-divi' ) ),
		);
		// Display only: picks one of the fixed messages above, nothing is changed.
		$key = isset( $_GET['csfd_msg'] ) ? sanitize_key( wp_unslash( $_GET['csfd_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $messages[ $key ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $messages[ $key ][0] ), esc_html( $messages[ $key ][1] ) );
		}

		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'settings_page_' . self::PAGE, 'plugins' ), true ) ) {
			return;
		}
		$others = self::other_optimisers();
		if ( $others ) {
			$text = sprintf(
				/* translators: %s: names of other active optimisation plugins, separated by commas. */
				_n(
					'%s is also active. Running two optimisation plugins usually causes conflicts. Deactivate it, or switch off the overlapping features in one of them.',
					'%s are also active. Running two optimisation plugins usually causes conflicts. Deactivate them, or switch off the overlapping features in one of them.',
					count( $others ),
					'coyote-speed-for-divi'
				),
				implode( ', ', $others )
			);
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>',
				esc_html__( 'Coyote Speed for Divi:', 'coyote-speed-for-divi' ),
				esc_html( $text )
			);
		}
	}

	private static function other_optimisers() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$known = array(
			'wp-rocket/wp-rocket.php'                     => 'WP Rocket',
			'w3-total-cache/w3-total-cache.php'           => 'W3 Total Cache',
			'wp-super-cache/wp-cache.php'                 => 'WP Super Cache',
			'litespeed-cache/litespeed-cache.php'         => 'LiteSpeed Cache',
			'wp-fastest-cache/wpFastestCache.php'         => 'WP Fastest Cache',
			'autoptimize/autoptimize.php'                 => 'Autoptimize',
			'perfmatters/perfmatters.php'                 => 'Perfmatters',
			'sg-cachepress/sg-cachepress.php'             => 'SiteGround Speed Optimizer',
			'wp-optimize/wp-optimize.php'                 => 'WP-Optimize',
			'breeze/breeze.php'                           => 'Breeze',
			'hummingbird-performance/wp-hummingbird.php'  => 'Hummingbird',
			'cache-enabler/cache-enabler.php'             => 'Cache Enabler',
			'flying-press/flying-press.php'               => 'FlyingPress',
			'nitropack/main.php'                          => 'NitroPack',
			'webp-express/webp-express.php'               => 'WebP Express',
			'host-webfonts-local/host-webfonts-local.php' => 'OMGF',
		);
		$found = array();
		foreach ( $known as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$found[ $file ] = $name;
			}
		}
		// An add-on can remove a plugin it works alongside on purpose.
		return array_values( (array) apply_filters( 'csfd_conflicting_plugins', $found ) );
	}

	/* ------------------------------------------------------------------
	 * Page building blocks
	 * ------------------------------------------------------------------ */

	/**
	 * Tags allowed in help text.
	 */
	private static function help_tags() {
		return array(
			'code'   => array(),
			'strong' => array(),
		);
	}

	private static function field_name( $key ) {
		return CSFD_OPTION . '[' . $key . ']';
	}

	private static function toggle( $key, $label, $help ) {
		printf(
			'<label class="csfd-toggle"><input type="checkbox" name="%s" value="1" %s> <strong>%s</strong></label><p class="description">%s</p>',
			esc_attr( self::field_name( $key ) ),
			checked( csfd_on( $key ), true, false ),
			esc_html( $label ),
			wp_kses( $help, self::help_tags() )
		);
	}

	private static function textarea( $key, $help, $placeholder = '' ) {
		printf(
			'<textarea name="%s" rows="4" class="large-text code" placeholder="%s">%s</textarea><p class="description">%s</p>',
			esc_attr( self::field_name( $key ) ),
			esc_attr( $placeholder ),
			esc_textarea( (string) csfd_get( $key ) ),
			wp_kses( $help, self::help_tags() )
		);
	}

	private static function number( $key, $label, $min, $max, $suffix = '' ) {
		printf(
			'<p><label><strong>%s</strong> <input type="number" min="%d" max="%d" class="small-text" name="%s" value="%s"> %s</label></p>',
			esc_html( $label ),
			(int) $min,
			(int) $max,
			esc_attr( self::field_name( $key ) ),
			esc_attr( (string) csfd_get( $key ) ),
			esc_html( $suffix )
		);
	}

	private static function action_button( $action, $label, $class = 'button', $scope = 'all' ) {
		printf(
			'<a class="%s" href="%s">%s</a> ',
			esc_attr( $class ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . $action . ( 'csfd_purge' === $action ? '&scope=' . $scope : '' ) ), $action ) ),
			esc_html( $label )
		);
	}

	private static function heading( $text ) {
		printf( '<p><strong>%s</strong></p>', esc_html( $text ) );
	}

	private static function status_row( $label, $html ) {
		printf(
			'<tr><td>%s</td><td>%s</td></tr>',
			esc_html( $label ),
			wp_kses( $html, array( 'span' => array( 'class' => array() ) ) )
		);
	}

	private static function idle_host_cache_text() {
		$idle = CSFD_Environment::host_cache_idle();
		if ( ! $idle ) {
			return esc_html__( 'None found', 'coyote-speed-for-divi' );
		}
		/* translators: %s: response header name, e.g. "X-Proxy-Cache". */
		return esc_html( sprintf( __( 'Present (%s) but not storing pages, so this plugin\'s page cache is used instead.', 'coyote-speed-for-divi' ), $idle ) );
	}

	private static function good( $text ) {
		return '<span class="ok">' . esc_html( $text ) . '</span>';
	}

	private static function bad( $text ) {
		return '<span class="bad">' . esc_html( $text ) . '</span>';
	}

	/* ------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap csfd">
			<h1><?php esc_html_e( 'Coyote Speed for Divi', 'coyote-speed-for-divi' ); ?></h1>
			<?php
			self::render_status();
			self::render_compatibility();
			?>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'csfd' );
				self::render_page_cache();
				self::render_browser();
				self::render_extras();
				self::render_javascript();
				self::render_fonts();
				self::render_images();
				?>
				<div class="csfd-box">
					<h2><?php esc_html_e( 'Database', 'coyote-speed-for-divi' ); ?></h2>
					<?php self::toggle( 'db_weekly', __( 'Tidy the database weekly', 'coyote-speed-for-divi' ), __( 'Runs the clean-up below automatically once a week.', 'coyote-speed-for-divi' ) ); ?>
				</div>
				<?php
				// Add-on settings boxes, saved with the rest of the form.
				do_action( 'csfd_settings_sections' );
				submit_button( __( 'Save settings', 'coyote-speed-for-divi' ) );
				?>
			</form>
			<?php
			self::render_webp_converter();
			self::render_database();
			// Add-on boxes with their own buttons (outside the settings form).
			do_action( 'csfd_settings_after_form' );
			self::render_divi_tips();
			?>
		</div>
		<?php
	}

	private static function render_status() {
		// Look for a page cache run by the host (at most every 12 hours), and
		// apply the result straight away if it changed.
		CSFD_Environment::check_host_cache();
		CSFD_Environment::refresh_if_changed();

		$stats    = CSFD_Cache::stats();
		$divi     = csfd_divi_version();
		$writable = CSFD_Htaccess::is_writable();
		$current  = CSFD_Htaccess::is_current();
		$htaccess = CSFD_Environment::uses_htaccess();
		$blockers = CSFD_Environment::page_cache_blockers();
		$host     = CSFD_Environment::managed_host();

		if ( ! csfd_on( 'page_cache' ) ) {
			$cache = esc_html__( 'Off', 'coyote-speed-for-divi' );
		} elseif ( $blockers ) {
			$cache = self::bad( __( 'Paused (see Page caching below)', 'coyote-speed-for-divi' ) );
		} else {
			$cache = esc_html(
				sprintf(
					/* translators: 1: number of cached pages, 2: disk space they use, e.g. "1.2 MB". */
					_n( '%1$s page cached (%2$s)', '%1$s pages cached (%2$s)', $stats['pages'], 'coyote-speed-for-divi' ),
					number_format_i18n( $stats['pages'] ),
					size_format( $stats['bytes'] )
				)
			);
			if ( ! $htaccess ) {
				$cache .= ' <span class="description">' . esc_html__( 'Served by PHP on this server: fast, though not as fast as Apache.', 'coyote-speed-for-divi' ) . '</span>';
			}
		}

		$server = CSFD_Environment::server_label();
		if ( $host ) {
			/* translators: 1: web server name, e.g. "Nginx", 2: hosting company. */
			$server = sprintf( __( '%1$s (%2$s)', 'coyote-speed-for-divi' ), $server, $host );
		}

		if ( ! $htaccess ) {
			$rules = esc_html__( 'Not used on this server. Browser caching, compression and WebP serving need setting up in your server\'s own configuration; ask your host.', 'coyote-speed-for-divi' );
		} elseif ( $current ) {
			$rules = self::good( __( 'Up to date', 'coyote-speed-for-divi' ) );
		} elseif ( $writable ) {
			$rules = self::bad( __( 'Out of date', 'coyote-speed-for-divi' ) );
		} else {
			$rules = self::bad( __( 'File not writable', 'coyote-speed-for-divi' ) );
		}
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'Status', 'coyote-speed-for-divi' ); ?></h2>
			<table class="csfd-status">
				<?php
				self::status_row(
					__( 'Divi', 'coyote-speed-for-divi' ),
					/* translators: %s: Divi version number. */
					$divi ? self::good( sprintf( __( 'Divi %s', 'coyote-speed-for-divi' ), $divi ) ) : self::bad( __( 'Divi theme not found', 'coyote-speed-for-divi' ) )
				);
				self::status_row( __( 'Web server', 'coyote-speed-for-divi' ), esc_html( $server ) );
				self::status_row( __( 'Page cache', 'coyote-speed-for-divi' ), $cache );
				$last = CSFD_Cache::describe_last_purge();
				if ( $last && CSFD_Environment::page_cache_active() ) {
					self::status_row( __( 'Last cleared', 'coyote-speed-for-divi' ), esc_html( $last ) );
				}
				self::status_row( __( '.htaccess rules', 'coyote-speed-for-divi' ), $rules );
				$host_cache = CSFD_Environment::host_cache();
				self::status_row(
					__( 'Host page cache', 'coyote-speed-for-divi' ),
					/* translators: %s: response header name, e.g. "X-Proxy-Cache". */
					$host_cache ? esc_html( sprintf( __( 'Found (%s). Clear it from your hosting control panel after making changes.', 'coyote-speed-for-divi' ), $host_cache ) ) : self::idle_host_cache_text()
				);
				if ( csfd_on( 'local_fonts' ) ) {
					$fonts = CSFD_Fonts::status();
					if ( ! empty( $fonts['error']['message'] ) ) {
						/* translators: %s: the reason a font download failed. */
						$font_text = self::bad( sprintf( __( 'Last download failed: %s', 'coyote-speed-for-divi' ), $fonts['error']['message'] ) );
					} elseif ( $fonts['files'] ) {
						/* translators: %d: number of font files stored on this server. */
						$font_text = self::good( sprintf( _n( '%d font file stored on this server', '%d font files stored on this server', $fonts['files'], 'coyote-speed-for-divi' ), $fonts['files'] ) );
					} else {
						$font_text = esc_html__( 'Nothing stored yet. Fonts are fetched the first time a page that uses them is built.', 'coyote-speed-for-divi' );
					}
					self::status_row( __( 'Local fonts', 'coyote-speed-for-divi' ), $font_text );
				}
				// Add-on status lines.
				do_action( 'csfd_status_rows' );
				self::status_row(
					__( 'WebP support', 'coyote-speed-for-divi' ),
					CSFD_Images::supported() ? self::good( __( 'Server can create WebP', 'coyote-speed-for-divi' ) ) : self::bad( __( 'Server cannot create WebP', 'coyote-speed-for-divi' ) )
				);
				?>
			</table>
			<p>
				<?php
				self::action_button( 'csfd_purge', __( 'Purge page cache', 'coyote-speed-for-divi' ), 'button button-primary' );
				if ( CSFD_Cache::divi_css_clearable() ) {
					self::action_button( 'csfd_purge', __( 'Purge page cache and Divi\'s CSS', 'coyote-speed-for-divi' ), 'button', 'divi' );
				}
				if ( $htaccess && ! $current ) {
					self::action_button( 'csfd_htaccess', __( 'Rewrite .htaccess rules', 'coyote-speed-for-divi' ) );
				}
				self::action_button( 'csfd_host_check', __( 'Check hosting again', 'coyote-speed-for-divi' ) );
				?>
			</p>
			<?php if ( $htaccess && ! $current && ! $writable && CSFD_Htaccess::block() ) : ?>
				<p><?php echo wp_kses( __( 'Add these lines to the <strong>very top</strong> of the .htaccess file in your site\'s root folder:', 'coyote-speed-for-divi' ), self::help_tags() ); ?></p>
				<textarea class="large-text code" rows="10" readonly><?php echo esc_textarea( CSFD_Htaccess::block() ); ?></textarea>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One line about Pro, shown only where Pro solves the problem just described,
	 * and only when Pro isn't installed. Developers can hide it with the
	 * csfd_show_pro_hints filter.
	 *
	 * @param array $blockers Reasons page caching is paused.
	 */
	private static function render_pro_hints( $blockers ) {
		if ( defined( 'CSFD_PRO_VERSION' ) || ! apply_filters( 'csfd_show_pro_hints', true ) ) {
			return;
		}
		$hints = array();
		if ( isset( $blockers['dynamic'] ) && 'WooCommerce' === $blockers['dynamic'] ) {
			$hints[] = __( 'Coyote Speed for Divi Pro adds page caching built for WooCommerce shops, so baskets and checkouts are never served from the cache.', 'coyote-speed-for-divi' );
		}
		if ( isset( $blockers['host'] ) || isset( $blockers['host_cache'] ) ) {
			$hints[] = __( 'Coyote Speed for Divi Pro can clear SiteGround, WP Engine, Kinsta, Pantheon, LiteSpeed and Cloudways caches for you, whenever this plugin clears its own.', 'coyote-speed-for-divi' );
		}
		foreach ( $hints as $hint ) {
			printf(
				'<p class="csfd-pro-hint">%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a></p>',
				esc_html( $hint ),
				esc_url( 'https://wiredcoyotedigital.com/coyote-speed-for-divi/' ),
				esc_html__( 'About Pro', 'coyote-speed-for-divi' )
			);
		}
	}

	/**
	 * Warnings about other plugins' settings known to break Divi 5 layouts.
	 */
	private static function render_compatibility() {
		self::render_overlaps();
		$divi = csfd_divi_version();
		if ( '' === $divi || version_compare( $divi, '5.0', '<' ) || ! CSFD_Environment::sg_combined_css() ) {
			return;
		}
		?>
		<div class="notice notice-warning inline csfd-inline-notice">
			<p><strong><?php esc_html_e( 'SiteGround\'s "Combine CSS Files" is switched on.', 'coyote-speed-for-divi' ); ?></strong> <?php esc_html_e( 'On Divi 5 it changes the order of Divi\'s styles, which can break layouts for logged-out visitors. A common sign is a menu dropping onto its own line below the logo. You won\'t see it while logged in.', 'coyote-speed-for-divi' ); ?></p>
			<p><?php esc_html_e( 'Turn it off under Speed Optimizer, then Frontend, then CSS, and purge SiteGround\'s cache. "Minify CSS Files" can stay on. Divi already loads only the CSS each page needs, so nothing is lost. Then click "Check hosting again" above to clear this message.', 'coyote-speed-for-divi' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Settings in Divi and other speed plugins that overlap with this plugin's,
	 * or can trouble Divi: one box per source, one line per clash, each with the
	 * change to make. Nothing shows when nothing clashes.
	 */
	private static function render_overlaps() {
		foreach ( CSFD_Environment::overlaps() as $source => $found ) {
			$box = self::overlap_text( $source );
			?>
			<div class="notice notice-warning inline csfd-inline-notice">
				<p><strong><?php echo esc_html( $box['title'] ); ?></strong> <?php echo esc_html( $box['intro'] ); ?></p>
				<ul class="csfd-list">
					<?php foreach ( $found as $key => $names ) : ?>
						<?php if ( isset( $box['advice'][ $key ] ) ) : ?>
							<li><?php echo esc_html( sprintf( $box['advice'][ $key ], self::quoted_list( $names ) ) ); ?></li>
						<?php endif; ?>
					<?php endforeach; ?>
				</ul>
				<p><?php echo esc_html( $box['after'] ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * The wording for one source's box: title, intro, advice per key (%s = the
	 * setting names involved) and a closing line.
	 *
	 * @param string $source divi, litespeed, wprocket or autoptimize.
	 */
	private static function overlap_text( $source ) {
		$css    = __( 'Divi already loads only the CSS each page needs and makes its own critical CSS, so these add nothing and can break layouts for logged-out visitors.', 'coyote-speed-for-divi' );
		$after  = __( 'After changing its settings, purge its cache and check the site in a private window. This message updates by itself.', 'coyote-speed-for-divi' );
		$combine = __( 'Combining Divi\'s scripts can stop parts of the page working.', 'coyote-speed-for-divi' );
		switch ( $source ) {
			case 'divi':
				return array(
					'title'  => __( 'Divi\'s own settings overlap with this plugin.', 'coyote-speed-for-divi' ),
					'intro'  => __( 'You\'ll find them in Divi > Theme Options > General > Performance:', 'coyote-speed-for-divi' ),
					'advice' => array(
						/* translators: %s: Divi setting name. */
						'defer' => __( 'Divi\'s %s is on, and so is "Defer JavaScript" here. Switch one off. This plugin\'s version leaves jQuery alone, so it\'s the safer of the two.', 'coyote-speed-for-divi' ),
						/* translators: %s: Divi setting name. */
						'fonts' => __( 'Divi\'s %s is on, and so is "Host Google Fonts on this server" here. Switch Divi\'s off: fonts served from your own server replace it and send nothing to Google.', 'coyote-speed-for-divi' ),
					),
					'after'  => __( 'After saving Divi\'s settings, purge the page cache and Divi\'s CSS. This message updates by itself.', 'coyote-speed-for-divi' ),
				);
			case 'wprocket':
				return array(
					'title'  => __( 'WP Rocket is active.', 'coyote-speed-for-divi' ),
					'intro'  => __( 'It caches the pages here. A few of its other settings do the same job as this plugin\'s:', 'coyote-speed-for-divi' ),
					'advice' => array(
						/* translators: %s: WP Rocket setting name. */
						'defer'      => __( 'Both plugins defer JavaScript. Switch off one: "Defer JavaScript" here, or %s in WP Rocket (File Optimization).', 'coyote-speed-for-divi' ),
						/* translators: %s: WP Rocket setting name. */
						'delay'      => __( 'WP Rocket\'s %s already holds back scripts until the visitor interacts, and so does your list under "Delay until the visitor interacts" here. Keep one: empty the list here, or switch WP Rocket\'s off (File Optimization).', 'coyote-speed-for-divi' ),
						/* translators: %s: WP Rocket setting name. */
						'js_combine' => __( 'WP Rocket has %s switched on.', 'coyote-speed-for-divi' ) . ' ' . $combine . ' ' . __( 'Switch it off under File Optimization.', 'coyote-speed-for-divi' ),
						/* translators: %s: WP Rocket setting name. */
						'fonts'      => __( 'Both plugins host Google Fonts on your server. Keep one: "Host Google Fonts on this server" here, or %s in WP Rocket (Media).', 'coyote-speed-for-divi' ),
					),
					'after'  => $after,
				);
			case 'autoptimize':
				return array(
					'title'  => __( 'Autoptimize is active.', 'coyote-speed-for-divi' ),
					'intro'  => __( 'A few of its settings overlap with this plugin or can trouble Divi:', 'coyote-speed-for-divi' ),
					'advice' => array(
						/* translators: %s: Autoptimize setting name. */
						'defer'      => __( 'Both plugins defer JavaScript. Switch off one: "Defer JavaScript" here, or %s in Autoptimize (Settings > Autoptimize, JS, CSS & HTML).', 'coyote-speed-for-divi' ),
						/* translators: %s: Autoptimize setting name. */
						'js_combine' => __( 'Autoptimize has %s switched on.', 'coyote-speed-for-divi' ) . ' ' . $combine . ' ' . __( 'Switch it off under Settings > Autoptimize, JS, CSS & HTML.', 'coyote-speed-for-divi' ),
						/* translators: %s: Autoptimize setting names. */
						'css'        => __( 'Autoptimize has %s switched on.', 'coyote-speed-for-divi' ) . ' ' . $css . ' ' . __( 'Switch them off under Settings > Autoptimize, JS, CSS & HTML.', 'coyote-speed-for-divi' ),
						/* translators: %s: Autoptimize setting name. */
						'fonts'      => __( 'Autoptimize\'s %s setting changes how Google Fonts load, and "Host Google Fonts on this server" is on here. Set Autoptimize\'s to "Leave as is" (Settings > Autoptimize, Extra).', 'coyote-speed-for-divi' ),
					),
					'after'  => $after,
				);
			default:
				return array(
					'title'  => __( 'LiteSpeed Cache is active.', 'coyote-speed-for-divi' ),
					'intro'  => __( 'It caches the pages here, which is right on a LiteSpeed server. A few of its other settings overlap with this plugin or can trouble Divi:', 'coyote-speed-for-divi' ),
					'advice' => array(
						'delay_all'  => __( 'LiteSpeed Cache\'s "Load JS Deferred" is set to Delayed, which holds back all JavaScript until the visitor scrolls, taps or clicks. Divi menus, sliders and animations can stay frozen until then. Set it to Deferred (or Off, if "Defer JavaScript" is on here), and list only heavy widgets such as chat and reviews under "Delay until the visitor interacts" here. In LiteSpeed Cache: Page Optimization, then JS Settings.', 'coyote-speed-for-divi' ),
						'defer'      => __( 'Both plugins defer JavaScript. Switch off one: "Defer JavaScript" here, or "Load JS Deferred" in LiteSpeed Cache (Page Optimization, then JS Settings). This plugin\'s version leaves jQuery alone so Divi keeps working.', 'coyote-speed-for-divi' ),
						'js_combine' => __( 'LiteSpeed Cache\'s "JS Combine" is on.', 'coyote-speed-for-divi' ) . ' ' . $combine . ' ' . __( 'Switch it off under Page Optimization, then JS Settings. "JS Minify" can stay on.', 'coyote-speed-for-divi' ),
						/* translators: %s: LiteSpeed Cache setting names, e.g. "CSS Combine" and "Generate UCSS". */
						'css'        => __( 'LiteSpeed Cache has %s switched on.', 'coyote-speed-for-divi' ) . ' ' . $css . ' ' . __( 'Switch them off under Page Optimization, then CSS Settings. "CSS Minify" can stay on.', 'coyote-speed-for-divi' ),
						/* translators: %s: LiteSpeed Cache setting names, e.g. "Remove Google Fonts". */
						'fonts'      => __( 'LiteSpeed Cache has %s switched on, and "Host Google Fonts on this server" is on here. Switch off LiteSpeed Cache\'s setting (Page Optimization, then HTML Settings). Fonts served from your own server load faster and send nothing to Google.', 'coyote-speed-for-divi' ),
						'webp'       => __( 'Both plugins serve WebP images. Use one: "Create and serve WebP images" here, or "Next-Gen Image Format" in LiteSpeed Cache (Image Optimization, then Image Optimization Settings).', 'coyote-speed-for-divi' ),
					),
					'after'  => __( 'After changing LiteSpeed Cache\'s settings, purge its cache and check the site in a private window. This message updates by itself.', 'coyote-speed-for-divi' ),
				);
		}
	}

	/**
	 * "A", "A" and "B", or "A", "B" and "C".
	 *
	 * @param string[] $names Setting names.
	 */
	private static function quoted_list( $names ) {
		$names = array_map(
			function ( $name ) {
				return '"' . $name . '"';
			},
			array_values( $names )
		);
		$last  = array_pop( $names );
		/* translators: 1: list of setting names, 2: the last setting name. */
		return $names ? sprintf( __( '%1$s and %2$s', 'coyote-speed-for-divi' ), implode( ', ', $names ), $last ) : $last;
	}

	private static function render_page_cache() {
		$blockers = CSFD_Environment::page_cache_blockers();
		$members  = CSFD_Environment::membership_plugins();
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'Page caching', 'coyote-speed-for-divi' ); ?></h2>
			<?php if ( $blockers && csfd_on( 'page_cache' ) ) : ?>
				<div class="notice notice-warning inline csfd-inline-notice">
					<p><strong><?php esc_html_e( 'Page caching is paused on this site.', 'coyote-speed-for-divi' ); ?></strong> <?php esc_html_e( 'Every other feature on this page works as normal.', 'coyote-speed-for-divi' ); ?></p>
					<ul class="csfd-list">
						<?php foreach ( $blockers as $key => $names ) : ?>
							<li><?php echo esc_html( CSFD_Environment::describe_blocker( $key, $names ) ); ?></li>
						<?php endforeach; ?>
					</ul>
					<p><?php esc_html_e( 'Caching switches itself back on if this changes.', 'coyote-speed-for-divi' ); ?></p>
					<?php if ( array_intersect_key( $blockers, array_flip( array( 'host', 'host_cache', 'plugin' ) ) ) ) : ?>
						<p><?php esc_html_e( 'That other cache gives every visitor the same saved copy, so it can\'t follow Divi\'s Conditions. Pages with cookie, page visit, cart, date and time, number of views, browser or operating system conditions are sent with a "don\'t keep this page" instruction, so visitors always see the right version. Other pages are cached as normal.', 'coyote-speed-for-divi' ); ?></p>
					<?php endif; ?>
					<?php self::render_pro_hints( $blockers ); ?>
				</div>
			<?php elseif ( $members && csfd_on( 'page_cache' ) ) : ?>
				<div class="notice notice-info inline csfd-inline-notice">
					<p>
						<strong>
						<?php
						/* translators: %s: names of membership or course plugins, separated by commas. */
						echo esc_html( sprintf( __( '%s detected.', 'coyote-speed-for-divi' ), implode( ', ', $members ) ) );
						?>
						</strong>
						<?php esc_html_e( 'Logged-in members always see live pages, so page caching only affects logged-out visitors, who all see the same public pages. If a public page shows live information (places left on a course, for example), add it to "Never cache these pages" below.', 'coyote-speed-for-divi' ); ?>
					</p>
				</div>
			<?php endif; ?>
			<?php
			self::toggle(
				'page_cache',
				__( 'Cache pages', 'coyote-speed-for-divi' ),
				__( 'Saves each page as a ready-made file and serves it without running WordPress or Divi. This is the biggest speed gain. Logged-in users always see the live site. Pages with forms (Divi contact forms, Divi Form Builder and most others) are cached too, but refreshed every 6 hours so their security codes never expire. Pages using Divi\'s Conditions are handled for you: date and time conditions refresh the page at the exact moment they change, visitors with a cookie a condition reads get the live page, and number of views, browser and operating system conditions mean the page isn\'t cached.', 'coyote-speed-for-divi' )
			);
			self::number( 'cache_lifetime', __( 'Refresh cached pages every', 'coyote-speed-for-divi' ), 0, 168, __( 'hours', 'coyote-speed-for-divi' ) );
			?>
			<p class="description csfd-flush"><?php esc_html_e( 'The cache also clears itself whenever you save a page, post, menu, Divi preset, Theme Builder template or theme option. Keep this under 12 hours: some Divi modules, such as the email opt-in, use security codes that expire after 12-24 hours. 0 means never expire. Pages with forms always refresh every 6 hours or sooner.', 'coyote-speed-for-divi' ); ?></p>
			<?php
			self::heading( __( 'Never cache these pages', 'coyote-speed-for-divi' ) );
			self::textarea( 'cache_exclude', __( 'One per line. Any page whose address contains this text is never cached.', 'coyote-speed-for-divi' ), "/members/\n/live-prices/" );
			?>
		</div>
		<?php
	}

	private static function render_browser() {
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'Browser caching and compression', 'coyote-speed-for-divi' ); ?></h2>
			<?php
			self::toggle( 'browser_cache', __( 'Browser caching', 'coyote-speed-for-divi' ), __( 'Tells browsers to keep images, fonts, CSS and JavaScript so returning visitors don\'t download them again. Divi\'s own CSS files are always re-checked, so design changes show up straight away.', 'coyote-speed-for-divi' ) );
			self::toggle( 'compression', __( 'Compression', 'coyote-speed-for-divi' ), __( 'Squeezes pages, CSS and JavaScript before sending. Harmless if your server already does this.', 'coyote-speed-for-divi' ) );
			?>
		</div>
		<?php
	}

	private static function render_extras() {
		$mode    = csfd_get( 'block_css' );
		$choices = array(
			'divi' => __( 'Remove on Divi-built pages only (recommended)', 'coyote-speed-for-divi' ),
			'all'  => __( 'Remove everywhere (only if no posts use the block editor)', 'coyote-speed-for-divi' ),
			'off'  => __( 'Keep it', 'coyote-speed-for-divi' ),
		);
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'Remove WordPress extras', 'coyote-speed-for-divi' ); ?></h2>
			<?php
			self::toggle( 'emojis', __( 'Emoji script', 'coyote-speed-for-divi' ), __( 'Removes the script WordPress loads for emoji support. Modern browsers show emoji fine without it.', 'coyote-speed-for-divi' ) );
			self::toggle( 'embeds', __( 'Embed script', 'coyote-speed-for-divi' ), __( 'Stops other sites embedding your posts. YouTube and other embeds on your own pages still work.', 'coyote-speed-for-divi' ) );
			self::toggle( 'xmlrpc', __( 'XML-RPC', 'coyote-speed-for-divi' ), __( 'Switches off an old remote-publishing system that is mainly used by hackers guessing passwords. Leave this off if you use Jetpack or the WordPress mobile app.', 'coyote-speed-for-divi' ) );
			self::toggle( 'clean_head', __( 'Tidy the page header', 'coyote-speed-for-divi' ), __( 'Removes the WordPress version number, shortlink and other links in the page code that nothing uses.', 'coyote-speed-for-divi' ) );
			self::toggle( 'dashicons', __( 'Dashicons for visitors', 'coyote-speed-for-divi' ), __( 'Stops loading the admin icon font for logged-out visitors.', 'coyote-speed-for-divi' ) );
			self::toggle( 'heartbeat', __( 'Calm the Heartbeat', 'coyote-speed-for-divi' ), __( 'Stops the WordPress "heartbeat" on the public site and slows it to once a minute in the dashboard. Autosave still works.', 'coyote-speed-for-divi' ) );
			self::toggle( 'self_pingbacks', __( 'Self-pingbacks', 'coyote-speed-for-divi' ), __( 'Stops WordPress leaving a comment on your own post every time you link to it.', 'coyote-speed-for-divi' ) );
			self::toggle( 'revisions', __( 'Limit revisions', 'coyote-speed-for-divi' ), __( 'Keeps the last 10 saved versions of each page instead of unlimited. Divi pages can build up hundreds.', 'coyote-speed-for-divi' ) );
			?>
			<p class="csfd-subhead"><strong><?php esc_html_e( 'Block editor CSS', 'coyote-speed-for-divi' ); ?></strong></p>
			<?php
			foreach ( $choices as $value => $label ) {
				printf(
					'<label class="csfd-radio"><input type="radio" name="%s" value="%s" %s> %s</label>',
					esc_attr( self::field_name( 'block_css' ) ),
					esc_attr( $value ),
					checked( $mode, $value, false ),
					esc_html( $label )
				);
			}
			?>
			<p class="description csfd-flush"><?php esc_html_e( 'WordPress loads styling for its block editor on every page. Pages built with Divi don\'t need it. Blog posts written in the block editor do.', 'coyote-speed-for-divi' ); ?></p>
		</div>
		<?php
	}

	private static function render_javascript() {
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'JavaScript', 'coyote-speed-for-divi' ); ?> <span class="csfd-caution"><?php esc_html_e( '(test after changing)', 'coyote-speed-for-divi' ); ?></span></h2>
			<?php
			self::toggle( 'defer_js', __( 'Defer JavaScript', 'coyote-speed-for-divi' ), __( 'Lets the page appear before scripts finish loading. jQuery stays as it is so Divi keeps working. If you switch this on, switch off Divi\'s own "Defer Additional Third Party Scripts" option so the two don\'t overlap.', 'coyote-speed-for-divi' ) );
			self::heading( __( 'Don\'t defer', 'coyote-speed-for-divi' ) );
			self::textarea( 'defer_exclude', __( 'One per line: a script name or part of its web address. If something stops working after switching on Defer, add it here.', 'coyote-speed-for-divi' ) );
			self::toggle( 'jquery_migrate', __( 'Remove jQuery Migrate', 'coyote-speed-for-divi' ), __( 'Removes a compatibility layer for very old jQuery code. Some older Divi add-on modules still need it, so check sliders, menus and pop-ups afterwards.', 'coyote-speed-for-divi' ) );
			self::heading( __( 'Delay until the visitor interacts', 'coyote-speed-for-divi' ) );
			self::textarea(
				'delay_js',
				__( 'One per line: part of a script\'s web address, or a word from inside it. Matching scripts wait until the visitor first scrolls, taps, clicks or presses a key, instead of loading straight away. Ideal for review, chat and social widgets, which are often the heaviest scripts on a page. If you add analytics, visits from people who leave without touching the page won\'t be counted.', 'coyote-speed-for-divi' ),
				"reviews-widget.js\nchat-widget"
			);
			?>
		</div>
		<?php
	}

	private static function render_fonts() {
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'Fonts and early loading', 'coyote-speed-for-divi' ); ?></h2>
			<?php self::toggle( 'local_fonts', __( 'Host Google Fonts on this server', 'coyote-speed-for-divi' ), __( 'Downloads the Google Fonts your site uses and serves them from your own server. Faster, and visitors\' details are no longer sent to Google (helpful for UK and EU GDPR). If your Divi version has an "Improve Google Fonts Loading" option, switch it off.', 'coyote-speed-for-divi' ) ); ?>
			<p><?php self::action_button( 'csfd_fonts_clear', __( 'Re-download fonts', 'coyote-speed-for-divi' ) ); ?></p>
			<?php
			self::heading( __( 'Connect early to', 'coyote-speed-for-divi' ) );
			self::textarea( 'preconnect', __( 'One web address per line, for outside services every page uses (analytics, a video host).', 'coyote-speed-for-divi' ), 'https://cdn.example.com' );
			self::heading( __( 'Load these first', 'coyote-speed-for-divi' ) );
			self::textarea( 'preload', __( 'One per line. Use for the large image at the top of a page. Put the page address first to load it on that page only, e.g. <code>/ https://yoursite.com/wp-content/uploads/hero.jpg</code> for the home page.', 'coyote-speed-for-divi' ) );
			?>
		</div>
		<?php
	}

	private static function render_images() {
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'Images', 'coyote-speed-for-divi' ); ?></h2>
			<?php
			self::toggle( 'webp', __( 'Create and serve WebP images', 'coyote-speed-for-divi' ), __( 'Makes a smaller WebP copy of every JPEG and PNG you upload and serves it to browsers that support it. Your originals are untouched, and nothing in Divi needs changing.', 'coyote-speed-for-divi' ) );
			self::number( 'webp_quality', __( 'WebP quality', 'coyote-speed-for-divi' ), 50, 95, __( '(80 is a good balance)', 'coyote-speed-for-divi' ) );
			?>
		</div>
		<?php
	}

	private static function render_webp_converter() {
		if ( ! csfd_on( 'webp' ) || ! CSFD_Images::supported() ) {
			return;
		}
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'Convert existing images', 'coyote-speed-for-divi' ); ?></h2>
			<p><?php esc_html_e( 'New uploads are converted automatically. This converts everything already in your media library, a few images at a time. Keep this page open until it finishes. You can run it again safely; images already converted are skipped.', 'coyote-speed-for-divi' ); ?></p>
			<p><button type="button" class="button button-primary" id="csfd-webp-start"><?php esc_html_e( 'Convert existing images', 'coyote-speed-for-divi' ); ?></button> <span id="csfd-webp-progress" aria-live="polite"></span></p>
		</div>
		<?php
	}

	private static function render_database() {
		$counts = CSFD_Database::counts();
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'Database clean-up', 'coyote-speed-for-divi' ); ?></h2>
			<table class="widefat striped csfd-db-table">
				<tbody>
				<?php
				foreach ( CSFD_Database::items() as $key => $label ) {
					printf( '<tr><td>%s</td><td>%s</td></tr>', esc_html( $label ), esc_html( number_format_i18n( $counts[ $key ] ) ) );
				}
				?>
				</tbody>
			</table>
			<p><?php self::action_button( 'csfd_db_clean', __( 'Clean up now', 'coyote-speed-for-divi' ) ); ?> <span class="description"><?php esc_html_e( 'Take a backup first if you\'ve never run a clean-up on this site.', 'coyote-speed-for-divi' ); ?></span></p>
		</div>
		<?php
	}

	private static function render_divi_tips() {
		$tags = self::help_tags();
		?>
		<div class="csfd-box">
			<h2><?php esc_html_e( 'Recommended Divi settings', 'coyote-speed-for-divi' ); ?></h2>
			<p><?php echo wp_kses( __( 'Coyote Speed is designed to sit alongside Divi\'s own performance features, not replace them. In <strong>Divi &rarr; Theme Options &rarr; Performance</strong>:', 'coyote-speed-for-divi' ), $tags ); ?></p>
			<ul class="csfd-list">
				<li><?php echo wp_kses( __( 'Leave Divi\'s dynamic CSS, dynamic modules, dynamic icons, dynamic JavaScript and critical CSS options <strong>on</strong>. This plugin never touches Divi\'s CSS.', 'coyote-speed-for-divi' ), $tags ); ?></li>
				<li><?php echo wp_kses( __( 'If you switch on <strong>Defer JavaScript</strong> here, switch off Divi\'s "Defer Additional Third Party Scripts".', 'coyote-speed-for-divi' ), $tags ); ?></li>
				<li><?php echo wp_kses( __( 'If you switch on <strong>Host Google Fonts</strong> here, switch off Divi\'s "Improve Google Fonts Loading", if your version has it.', 'coyote-speed-for-divi' ), $tags ); ?></li>
				<li><?php echo wp_kses( __( 'If a page ever looks wrong to visitors but right in the builder, click Divi\'s <strong>Clear CSS Cache</strong> button, then <strong>Purge page cache</strong> above.', 'coyote-speed-for-divi' ), $tags ); ?></li>
			</ul>
		</div>
		<?php
	}
}
