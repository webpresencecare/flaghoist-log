<?php
/**
 * The duplicate-check index: one row per (network key, platform id), with a unique index, so a post is never put on
 * the timeline twice, whichever way it arrives (Log a post, an import, a publisher) and even when two imports run at
 * the same time. Derived from the entries' meta (`_flaghoist_log_network_key`, `_flaghoist_log_remote_id`); `wp
 * flaghoist-log reindex` rebuilds it.
 *
 * Measured on a timeline of over 10,000 entries: about 6 ms per lookup, against 25 to 58 ms when searching post meta (no index on
 * meta_value).
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the index.
 */
final class Remote_Ids {

	/**
	 * Hooks: the row goes with its post (otherwise a re-import would be refused as a duplicate of nothing).
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 2 );
	}

	/**
	 * Before any post is deleted: timeline entries only (other posts, or posts of a site without the table, are not
	 * touched).
	 *
	 * @param int           $post_id Post id.
	 * @param \WP_Post|null $post    Post.
	 * @return void
	 */
	public static function on_delete( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && Post_Type::NAME === $post->post_type ) {
			self::forget_post( (int) $post_id );
		}
	}

	/**
	 * The stored hash of a platform id.
	 *
	 * @param string $remote_id Platform id.
	 * @return string
	 */
	public static function hash( string $remote_id ): string {
		return sha1( $remote_id );
	}

	/**
	 * The entry holding a platform id on a network.
	 *
	 * @param string $network_key Network key.
	 * @param string $remote_id   Platform id.
	 * @return int Post id, 0 when none.
	 */
	public static function find( string $network_key, string $remote_id ): int {
		global $wpdb;
		if ( '' === $network_key || '' === $remote_id ) {
			return 0;
		}
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values prepared; must see other requests' rows.
		$post_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE network_key = %s AND remote_hash = %s", $network_key, self::hash( $remote_id ) ) );
		if ( $post_id && Post_Type::NAME !== get_post_type( $post_id ) ) {
			self::forget_post( $post_id );
			return 0;
		}
		return $post_id;
	}

	/**
	 * Registers an entry's platform id. The unique index decides: the answer is the entry that holds it now, which is
	 * another one when someone was first.
	 *
	 * @param int    $post_id     Post id.
	 * @param string $network_key Network key.
	 * @param string $remote_id   Platform id.
	 * @return int The holder's post id (0 on empty input).
	 */
	public static function register( int $post_id, string $network_key, string $remote_id ): int {
		global $wpdb;
		if ( $post_id <= 0 || '' === $network_key || '' === $remote_id ) {
			return 0;
		}
		$table = Schema::table();
		$hash  = self::hash( $remote_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values prepared.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} ( network_key, remote_hash, post_id ) VALUES ( %s, %s, %d )", $network_key, $hash, $post_id ) );
		$holder = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE network_key = %s AND remote_hash = %s", $network_key, $hash ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $holder;
	}

	/**
	 * Registers an entry from its meta (after an edit of its platform id or network).
	 *
	 * @param int $post_id Post id.
	 * @return int The holder's post id, 0 when the entry has no platform id.
	 */
	public static function sync_post( int $post_id ): int {
		$remote_id   = get_post_meta( $post_id, Entry::META_REMOTE_ID, true );
		$network_key = get_post_meta( $post_id, Entry::META_NETWORK_KEY, true );
		if ( ! is_string( $remote_id ) || '' === $remote_id || ! is_string( $network_key ) || '' === $network_key ) {
			return 0;
		}
		return self::register( $post_id, $network_key, $remote_id );
	}

	/**
	 * Removes an entry's rows.
	 *
	 * @param int|string $post_id Post id.
	 * @return void
	 */
	public static function forget_post( $post_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete( Schema::table(), array( 'post_id' => (int) $post_id ), array( '%d' ) );
	}

	/**
	 * Rebuilds the index from the entries' meta without ever emptying it (an import running meanwhile still finds
	 * every id): rows that no longer match their entry go, then the missing ones are added. When two entries share a
	 * platform id (data from before the index), the one already holding it keeps it, else the older one.
	 *
	 * @return int Rows in the index.
	 */
	public static function rebuild(): int {
		global $wpdb;
		$table = Schema::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a derived index; names are fixed literals; values prepared.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE r FROM {$table} r
				LEFT JOIN {$wpdb->posts} p ON p.ID = r.post_id AND p.post_type = %s
				LEFT JOIN {$wpdb->postmeta} rid ON rid.post_id = r.post_id AND rid.meta_key = %s AND SHA1( rid.meta_value ) = r.remote_hash
				LEFT JOIN {$wpdb->postmeta} nk ON nk.post_id = r.post_id AND nk.meta_key = %s AND nk.meta_value = r.network_key
				WHERE p.ID IS NULL OR rid.meta_id IS NULL OR nk.meta_id IS NULL",
				Post_Type::NAME,
				Entry::META_REMOTE_ID,
				Entry::META_NETWORK_KEY
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} ( network_key, remote_hash, post_id )
				SELECT nk.meta_value, SHA1( rid.meta_value ), p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} rid ON rid.post_id = p.ID AND rid.meta_key = %s AND rid.meta_value <> ''
				INNER JOIN {$wpdb->postmeta} nk ON nk.post_id = p.ID AND nk.meta_key = %s AND nk.meta_value <> ''
				WHERE p.post_type = %s ORDER BY p.ID ASC",
				Entry::META_REMOTE_ID,
				Entry::META_NETWORK_KEY,
				Post_Type::NAME
			)
		);
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $count;
	}
}
