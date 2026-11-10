<?php
/**
 * Removes WordPress features most Divi sites never use.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

class CSFD_Bloat {

	public static function init() {
		if ( csfd_on( 'emojis' ) ) {
			self::emojis();
		}
		if ( csfd_on( 'embeds' ) ) {
			self::embeds();
		}
		if ( csfd_on( 'xmlrpc' ) ) {
			self::xmlrpc();
		}
		if ( csfd_on( 'clean_head' ) ) {
			self::clean_head();
		}
		if ( csfd_on( 'self_pingbacks' ) ) {
			add_action( 'pre_ping', array( __CLASS__, 'no_self_pings' ) );
		}
		if ( csfd_on( 'revisions' ) ) {
			add_filter( 'wp_revisions_to_keep', array( __CLASS__, 'limit_revisions' ) );
		}
		if ( csfd_on( 'heartbeat' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'heartbeat_front' ), 1 );
			add_filter( 'heartbeat_settings', array( __CLASS__, 'heartbeat_interval' ) );
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'front_end_assets' ), 9999 );
	}

	private static function emojis() {
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'admin_print_styles', 'print_emoji_styles' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		remove_action( 'admin_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
		remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
		remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
		add_filter( 'emoji_svg_url', '__return_false' );
		add_filter(
			'tiny_mce_plugins',
			function ( $plugins ) {
				return is_array( $plugins ) ? array_diff( $plugins, array( 'wpemoji' ) ) : array();
			}
		);
		// Returning false here also stops WordPress adding an early connection
		// (dns-prefetch) to its emoji server, so no separate code is needed for that.
	}

	/**
	 * Stops other sites embedding your posts. Your own YouTube/Vimeo embeds still work.
	 */
	private static function embeds() {
		remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		remove_action( 'wp_head', 'wp_oembed_add_host_js' );
		add_filter( 'embed_oembed_discover', '__return_false' );
		add_action(
			'wp_footer',
			function () {
				wp_dequeue_script( 'wp-embed' );
			}
		);
	}

	private static function xmlrpc() {
		add_filter( 'xmlrpc_enabled', '__return_false' );
		add_filter( 'xmlrpc_methods', '__return_empty_array' );
		add_filter(
			'wp_headers',
			function ( $headers ) {
				unset( $headers['X-Pingback'] );
				return $headers;
			}
		);
		remove_action( 'wp_head', 'rsd_link' );
	}

	private static function clean_head() {
		remove_action( 'wp_head', 'wp_generator' );
		remove_action( 'wp_head', 'wlwmanifest_link' );
		remove_action( 'wp_head', 'rsd_link' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head' );
		remove_action( 'wp_head', 'rest_output_link_wp_head' );
		remove_action( 'wp_head', 'adjacent_posts_rel_link_wp_head' );
		remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
		remove_action( 'template_redirect', 'rest_output_link_header', 11 );
		add_filter( 'the_generator', '__return_empty_string' );
	}

	public static function no_self_pings( &$links ) {
		$home = home_url();
		foreach ( $links as $i => $link ) {
			if ( 0 === strpos( $link, $home ) ) {
				unset( $links[ $i ] );
			}
		}
	}

	public static function limit_revisions( $num ) {
		return ( $num < 0 || $num > 10 ) ? 10 : $num;
	}

	public static function heartbeat_front() {
		if ( ! csfd_skip_tweaks() ) {
			wp_deregister_script( 'heartbeat' );
		}
	}

	public static function heartbeat_interval( $settings ) {
		$settings['interval'] = 60;
		return $settings;
	}

	/**
	 * Dashicons, block-editor CSS and jQuery Migrate on the front end.
	 */
	public static function front_end_assets() {
		if ( csfd_skip_tweaks() ) {
			return;
		}
		if ( csfd_on( 'dashicons' ) && ! is_user_logged_in() ) {
			wp_dequeue_style( 'dashicons' );
		}

		$mode = csfd_get( 'block_css' );
		if ( 'all' === $mode || ( 'divi' === $mode && self::is_divi_page() ) ) {
			foreach ( array( 'wp-block-library', 'wp-block-library-theme', 'classic-theme-styles', 'global-styles', 'core-block-supports' ) as $handle ) {
				wp_dequeue_style( $handle );
			}
			remove_action( 'wp_footer', 'wp_enqueue_global_styles', 1 );
		}

		if ( csfd_on( 'jquery_migrate' ) ) {
			$scripts = wp_scripts();
			if ( isset( $scripts->registered['jquery'] ) ) {
				$scripts->registered['jquery']->deps = array_values( array_diff( $scripts->registered['jquery']->deps, array( 'jquery-migrate' ) ) );
			}
		}
	}

	/**
	 * A single page or post built with the Divi Builder. Blog posts written in
	 * the block editor keep their block styles.
	 */
	public static function is_divi_page() {
		if ( ! is_singular() ) {
			return false;
		}
		$id = get_queried_object_id();
		if ( function_exists( 'et_pb_is_pagebuilder_used' ) ) {
			return (bool) et_pb_is_pagebuilder_used( $id );
		}
		return 'on' === get_post_meta( $id, '_et_pb_use_builder', true );
	}
}
