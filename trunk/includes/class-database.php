<?php
/**
 * Database tidy-up. Only the things WordPress doesn't already clean itself
 * (it already empties the trash and old auto-drafts on its own).
 *
 * @package CoyoteSpeedForDivi
 */

defined( 'ABSPATH' ) || exit;

// These are one-off maintenance queries on WordPress's own tables, run on
// demand or weekly. WordPress has no API for them, and caching their results
// would be pointless, so direct queries are the right tool here.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Database tidy-up.
 */
class CSFD_Database {

	public static function init() {
		add_action( 'csfd_db_weekly', array( __CLASS__, 'clean_all' ) );
	}

	public static function items() {
		return array(
			'revisions'  => __( 'Post and page revisions older than 30 days', 'coyote-speed-for-divi' ),
			'spam'       => __( 'Spam and trashed comments', 'coyote-speed-for-divi' ),
			'transients' => __( 'Expired temporary data (transients)', 'coyote-speed-for-divi' ),
			'orphans'    => __( 'Leftover data from deleted posts and comments', 'coyote-speed-for-divi' ),
		);
	}

	private static function cutoff() {
		return gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
	}

	public static function counts() {
		global $wpdb;
		return array(
			'revisions'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_modified_gmt < %s", self::cutoff() ) ),
			'spam'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved IN ('spam','trash')" ),
			'transients' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $wpdb->esc_like( '_transient_timeout_' ) . '%', time() ) ),
			'orphans'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL" )
				+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id WHERE c.comment_ID IS NULL" ),
		);
	}

	public static function clean( $item ) {
		global $wpdb;
		switch ( $item ) {
			case 'revisions':
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_modified_gmt < %s", self::cutoff() ) );
				self::clean( 'orphans' );
				break;
			case 'spam':
				$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_approved IN ('spam','trash')" );
				self::clean( 'orphans' );
				break;
			case 'transients':
				delete_expired_transients( true );
				break;
			case 'orphans':
				$wpdb->query( "DELETE pm FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL" );
				$wpdb->query( "DELETE cm FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id WHERE c.comment_ID IS NULL" );
				break;
		}
	}

	public static function clean_all() {
		foreach ( array( 'revisions', 'spam', 'transients', 'orphans' ) as $item ) {
			self::clean( $item );
		}
		wp_cache_flush();
	}
}
// phpcs:enable
