<?php
/**
 * JavaScript deferral, preconnect and preload hints.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

class CSFD_Assets {

	public static function init() {
		if ( is_admin() ) {
			return;
		}
		if ( csfd_on( 'defer_js' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'defer' ), PHP_INT_MAX );
			add_action( 'wp_footer', array( __CLASS__, 'defer' ), 1 );
		}
		if ( csfd_lines( 'preconnect' ) ) {
			add_filter( 'wp_resource_hints', array( __CLASS__, 'preconnect' ), 10, 2 );
		}
		if ( csfd_lines( 'preload' ) ) {
			add_action( 'wp_head', array( __CLASS__, 'preload' ), 1 );
		}
		if ( csfd_lines( 'delay_js' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_delay_loader' ) );
			add_filter( 'csfd_html', array( __CLASS__, 'delay_scripts' ), 20 );
		}
	}

	public static function enqueue_delay_loader() {
		if ( ! csfd_skip_tweaks() ) {
			wp_enqueue_script( 'csfd-delay', CSFD_URL . 'assets/delay.js', array(), CSFD_VERSION, array( 'in_footer' => true ) );
		}
	}

	/**
	 * Holds back scripts listed under "Delay until the visitor interacts". Each
	 * matching <script> gets a type browsers don't run; assets/delay.js restores
	 * them on the first scroll, tap, click or key press.
	 *
	 * @param string $html The finished page.
	 */
	public static function delay_scripts( $html ) {
		if ( csfd_skip_tweaks() ) {
			return $html;
		}
		$rules = csfd_lines( 'delay_js' );
		return (string) preg_replace_callback(
			'#<script\b([^>]*)>(.*?)</script>#is',
			function ( $m ) use ( $rules ) {
				return self::maybe_delay( $m[0], $m[1], $m[2], $rules );
			},
			$html
		);
	}

	/**
	 * Rewrites one script tag if it matches a rule.
	 *
	 * @param string   $tag   The whole tag.
	 * @param string   $attrs Its attributes.
	 * @param string   $body  Its inline code.
	 * @param string[] $rules Addresses or words to match.
	 */
	public static function maybe_delay( $tag, $attrs, $body, $rules ) {
		if ( false !== strpos( $attrs, 'csfd-delay-js' ) || false !== strpos( $attrs, 'text/csfd-delay' ) ) {
			return $tag; // The loader itself, or already delayed.
		}
		$type = '';
		if ( preg_match( '#\stype\s*=\s*([\'"])(.*?)\1#i', $attrs, $t ) ) {
			$type = strtolower( trim( $t[2] ) );
			if ( ! in_array( $type, array( '', 'text/javascript', 'application/javascript', 'module' ), true ) ) {
				return $tag; // Data blocks such as JSON-LD are not scripts to run.
			}
		}
		$src    = preg_match( '#(?<![\w-])src\s*=\s*([\'"])(.*?)\1#i', $attrs, $s ) ? $s[2] : '';
		$target = '' !== $src ? $src : $body;
		$match  = false;
		foreach ( $rules as $rule ) {
			if ( '' !== $rule && false !== stripos( $target, $rule ) ) {
				$match = true;
				break;
			}
		}
		if ( ! $match ) {
			return $tag;
		}
		$attrs = preg_replace( '#\stype\s*=\s*([\'"]).*?\1#i', '', $attrs );
		$attrs = preg_replace( '#(?<![\w-])src\s*=#i', 'data-csfd-src=', $attrs );
		$extra = ' type="text/csfd-delay"' . ( $type ? ' data-csfd-type="' . esc_attr( $type ) . '"' : '' );
		return '<script' . $extra . $attrs . '>' . $body . '</script>';
	}

	/**
	 * Marks scripts as "defer" using WordPress's own loading-strategy system,
	 * which automatically keeps a script blocking when something depends on it
	 * running straight away. jQuery stays blocking by default so Divi's inline
	 * code keeps working.
	 */
	public static function defer() {
		if ( csfd_skip_tweaks() ) {
			return;
		}
		$scripts = wp_scripts();
		$exclude = csfd_lines( 'defer_exclude' );
		foreach ( $scripts->registered as $handle => $script ) {
			if ( empty( $script->src ) || ! empty( $script->extra['strategy'] ) ) {
				continue;
			}
			foreach ( $exclude as $rule ) {
				if ( $handle === $rule || false !== strpos( (string) $script->src, $rule ) ) {
					continue 2;
				}
			}
			$scripts->add_data( $handle, 'strategy', 'defer' );
		}
	}

	public static function preconnect( $urls, $type ) {
		if ( 'preconnect' !== $type ) {
			return $urls;
		}
		foreach ( csfd_lines( 'preconnect' ) as $url ) {
			$hint = array( 'href' => esc_url_raw( $url ) );
			if ( false !== strpos( $url, 'fonts.gstatic.com' ) ) {
				$hint['crossorigin'] = 'anonymous';
			}
			$urls[] = $hint;
		}
		return $urls;
	}

	/**
	 * Each line is either a URL (preloaded on every page) or "/page-path/ URL"
	 * (preloaded only on that page), e.g. "/ https://site.com/hero.jpg".
	 */
	public static function preload() {
		if ( csfd_is_builder() ) {
			return;
		}
		$current = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/', PHP_URL_PATH );
		$types   = array(
			'css'   => 'style',
			'js'    => 'script',
			'woff2' => 'font',
			'woff'  => 'font',
			'ttf'   => 'font',
			'otf'   => 'font',
			'jpg'   => 'image',
			'jpeg'  => 'image',
			'png'   => 'image',
			'webp'  => 'image',
			'avif'  => 'image',
			'gif'   => 'image',
			'svg'   => 'image',
		);
		foreach ( csfd_lines( 'preload' ) as $line ) {
			$url = $line;
			if ( '/' === $line[0] && false !== strpos( $line, ' ' ) ) {
				list( $page, $url ) = array_map( 'trim', explode( ' ', $line, 2 ) );
				if ( trailingslashit( $page ) !== trailingslashit( $current ) ) {
					continue;
				}
			}
			$ext = strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			if ( ! isset( $types[ $ext ] ) ) {
				continue;
			}
			$as = $types[ $ext ];
			if ( 'font' === $as ) {
				printf( '<link rel="preload" href="%s" as="font" type="%s" crossorigin>' . "\n", esc_url( $url ), esc_attr( 'font/' . $ext ) );
			} elseif ( 'image' === $as ) {
				printf( '<link rel="preload" href="%s" as="image" fetchpriority="high">' . "\n", esc_url( $url ) );
			} else {
				printf( '<link rel="preload" href="%s" as="%s">' . "\n", esc_url( $url ), esc_attr( $as ) );
			}
		}
	}
}
