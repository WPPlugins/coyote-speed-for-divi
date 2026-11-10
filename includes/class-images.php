<?php
/**
 * Creates a WebP copy (photo.jpg.webp) next to every JPEG/PNG upload and its
 * thumbnails. Apache then serves the WebP copy to browsers that accept it, so
 * no page content or Divi module needs changing.
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

class CSFD_Images {

	public static function init() {
		add_action( 'wp_ajax_csfd_webp_batch', array( __CLASS__, 'ajax_batch' ) );
		if ( ! csfd_on( 'webp' ) ) {
			return;
		}
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_generate' ), 20, 2 );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
	}

	public static function supported() {
		return wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
	}

	/**
	 * The main file plus every generated size, JPEG and PNG only.
	 */
	public static function files_for( $id, $meta = null ) {
		$meta = is_array( $meta ) ? $meta : wp_get_attachment_metadata( $id );
		$main = get_attached_file( $id );
		if ( ! $main ) {
			return array();
		}
		$dir   = trailingslashit( dirname( $main ) );
		$files = array( $main );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$files[] = $dir . $size['file'];
				}
			}
		}
		return array_values(
			array_unique(
				array_filter(
					$files,
					function ( $file ) {
						return (bool) preg_match( '/\.(jpe?g|png)$/i', $file );
					}
				)
			)
		);
	}

	public static function convert_file( $file ) {
		$dest = $file . '.webp';
		if ( file_exists( $dest ) ) {
			return true;
		}
		if ( ! file_exists( $file ) ) {
			return false;
		}
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return false;
		}
		$editor->set_quality( (int) csfd_get( 'webp_quality' ) );
		$saved = $editor->save( $dest, 'image/webp' );
		if ( is_wp_error( $saved ) || ! file_exists( $dest ) ) {
			return false;
		}
		// Keep the WebP copy only if it is actually smaller.
		if ( filesize( $dest ) >= filesize( $file ) ) {
			wp_delete_file( $dest );
			return false;
		}
		return true;
	}

	public static function on_generate( $meta, $id ) {
		if ( wp_attachment_is_image( $id ) && self::supported() ) {
			foreach ( self::files_for( $id, $meta ) as $file ) {
				self::convert_file( $file );
			}
		}
		return $meta;
	}

	public static function on_delete( $id ) {
		foreach ( self::files_for( $id ) as $file ) {
			if ( file_exists( $file . '.webp' ) ) {
				wp_delete_file( $file . '.webp' );
			}
		}
	}

	/**
	 * Converts existing images a few at a time, driven by the settings page.
	 */
	public static function ajax_batch() {
		check_ajax_referer( 'csfd_webp' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Not allowed.', 'coyote-speed-for-divi' ) );
		}
		if ( ! self::supported() ) {
			wp_send_json_error( __( 'This server cannot create WebP images.', 'coyote-speed-for-divi' ) );
		}
		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$query  = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => array( 'image/jpeg', 'image/png' ),
				'posts_per_page' => 5,
				'offset'         => $offset,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);
		$created = 0;
		foreach ( $query->posts as $id ) {
			foreach ( self::files_for( $id ) as $file ) {
				if ( ! file_exists( $file . '.webp' ) && self::convert_file( $file ) ) {
					$created++;
				}
			}
		}
		$next  = $offset + count( $query->posts );
		$total = (int) $query->found_posts;
		wp_send_json_success(
			array(
				'next'    => $next,
				'total'   => $total,
				'created' => $created,
				'done'    => $next >= $total || ! $query->posts,
			)
		);
	}
}
