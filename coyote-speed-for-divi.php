<?php
/**
 * Plugin Name:       Coyote Speed for Divi
 * Plugin URI:        https://wiredcoyotedigital.com/coyote-speed-for-divi/
 * Description:       A lean speed plugin for Divi 5 sites. Page caching, bloat removal, browser caching, WebP images, local Google Fonts and a database tidy-up. Nothing else.
 * Version:           1.6.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Wiredcoyote Digital
 * Author URI:        https://wiredcoyotedigital.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       coyote-speed-for-divi
 */

defined( 'ABSPATH' ) || exit;

define( 'CSFD_VERSION', '1.6.2' );
define( 'CSFD_FILE', __FILE__ );
define( 'CSFD_DIR', plugin_dir_path( __FILE__ ) );
define( 'CSFD_URL', plugin_dir_url( __FILE__ ) );
define( 'CSFD_OPTION', 'csfd_settings' );
define( 'CSFD_CACHE_DIR', WP_CONTENT_DIR . '/cache/coyote-speed-for-divi' );

require_once CSFD_DIR . 'includes/functions.php';
require_once CSFD_DIR . 'includes/class-environment.php';
require_once CSFD_DIR . 'includes/class-htaccess.php';
require_once CSFD_DIR . 'includes/class-cache.php';
require_once CSFD_DIR . 'includes/class-conditions.php';
require_once CSFD_DIR . 'includes/class-bloat.php';
require_once CSFD_DIR . 'includes/class-assets.php';
require_once CSFD_DIR . 'includes/class-fonts.php';
require_once CSFD_DIR . 'includes/class-images.php';
require_once CSFD_DIR . 'includes/class-database.php';
require_once CSFD_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, 'csfd_activate' );
register_deactivation_hook( __FILE__, 'csfd_deactivate' );

// Runs before other plugins' start-up code, so cached pages are sent as early as possible.
add_action( 'plugins_loaded', 'csfd_boot', -9999 );

/**
 * Start each module. Each one checks its own on/off switch.
 */
function csfd_boot() {
	CSFD_Environment::refresh_if_changed();
	if ( is_admin() ) {
		csfd_maybe_upgrade();
	}

	// Fallback for servers that don't use .htaccess (such as Nginx): send the
	// cached copy from PHP before the theme and Divi load.
	if ( CSFD_Environment::page_cache_active() ) {
		CSFD_Cache::serve_early();
	}

	CSFD_Cache::init();
	CSFD_Bloat::init();
	CSFD_Assets::init();
	CSFD_Fonts::init();
	CSFD_Images::init();
	CSFD_Database::init();
	if ( is_admin() ) {
		CSFD_Admin::init();
	}

	// Lets a separate add-on plugin extend this one.
	do_action( 'csfd_loaded' );
}
