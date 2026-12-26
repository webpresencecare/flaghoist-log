<?php
/**
 * Uninstall (called by uninstall.php).
 *
 * Always, on every site: the accounts' saved connection details (the encrypted secrets) go. A credential never
 * outlives the plugin that used it; after a new installation the accounts are there and ask for theirs again.
 *
 * Everything else stays unless "delete data" is on. The network's setting (when the plugin ran for the whole network)
 * covers every site; otherwise each site's own setting covers that site. Removed on a site that opted in: the pictures
 * the timeline or an importer copied (marked), every entry, the timeline's terms (networks, projects, accounts, kinds,
 * hashtags, languages, flags), the duplicate index table, the settings and the caches. The site's own uploads, posts
 * and pages are never touched.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes the plugin's data where its owner opted in.
 */
final class Uninstall {

	/**
	 * Runs on every site.
	 *
	 * @return void
	 */
	public static function run(): void {
		$everywhere = is_multisite() && Settings::network_values()['delete_data'];
		$sites      = is_multisite() ? array_map(
			'intval',
			get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			)
		) : array( get_current_blog_id() );
		foreach ( $sites as $site_id ) {
			if ( is_multisite() ) {
				switch_to_blog( $site_id );
			}
			Secrets::delete_all();
			if ( $everywhere || Settings::values()['delete_data'] ) {
				self::site();
			}
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}
		if ( $everywhere ) {
			delete_site_option( Settings::NETWORK_OPTION );
		}
		delete_site_transient( Updater::CACHE );
	}

	/**
	 * Deletes the current site's timeline.
	 *
	 * @return void
	 */
	public static function site(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall: fixed queries; id lists are integers; the cached copies of deleted rows are deleted as they go.

		// Entries, in chunks, straight from the tables (wp_delete_post() would take minutes on tens of thousands).
		do {
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 500", Post_Type::NAME ) ) );
			if ( $ids ) {
				$list = implode( ',', $ids );
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$list})" );
				$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$list})" );
				$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_post_ID IN ({$list})" );
				$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$list}) OR ( post_parent IN ({$list}) AND post_type = 'revision' )" );
				self::forget_posts( $ids );
			}
		} while ( $ids );

		// Every term of the timeline's taxonomies (the accounts' connection details are gone already: run()).
		$taxonomies = array( Taxonomies::NETWORK, Taxonomies::WORKSPACE, Taxonomies::KIND, Taxonomies::HASHTAG, Taxonomies::LANGUAGE, Taxonomies::ACCOUNT, Taxonomies::FLAG );
		$in         = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- placeholders built from a fixed list.
		$tt_ids   = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ({$in})", $taxonomies ) ) );
		$term_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ({$in})", $taxonomies ) ) );
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		if ( $tt_ids ) {
			$list = implode( ',', $tt_ids );
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$list})" );
			$wpdb->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$list})" );
		}
		if ( $term_ids ) {
			$list   = implode( ',', $term_ids );
			$orphan = array_map( 'intval', $wpdb->get_col( "SELECT t.term_id FROM {$wpdb->terms} t LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.term_id IN ({$list}) AND tt.term_id IS NULL" ) );
			if ( $orphan ) {
				$list = implode( ',', $orphan );
				$wpdb->query( "DELETE FROM {$wpdb->termmeta} WHERE term_id IN ({$list})" );
				$wpdb->query( "DELETE FROM {$wpdb->terms} WHERE term_id IN ({$list})" );
			}
			wp_cache_delete_multiple( $term_ids, 'terms' );
			wp_cache_delete_multiple( $term_ids, 'term_meta' );
		}
		wp_cache_set_terms_last_changed();

		// Pictures the timeline or an importer copied (files included), once the entries are gone: only those nothing
		// else uses (a page that shows a copied link card picture keeps it).
		$pictures = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", Entry::META_COPIED ) ) );
		Media_Cleanup::delete_unused( $pictures );

		// The duplicate index.
		$table = Schema::table();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table.

		// Settings and caches.
		foreach ( array( Settings::OPTION, Schema::VERSION_OPTION, Schema::FLUSH_OPTION ) as $option ) {
			delete_option( $option );
		}
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_flaghoist_log_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_flaghoist_log_' ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// With a persistent object cache, transients live there, not in the options table.
		delete_transient( Archive_Api::YEAR_COUNTS_TRANSIENT );

		// The timeline's addresses go with it.
		delete_option( 'rewrite_rules' );
		// No wp_cache_flush(): with a shared object cache (Redis) it would empty every site's cache, once per site. The
		// deleted rows were forgotten one by one above; link card and video caches left there expire by themselves.
	}

	/**
	 * Forgets the cached copies of deleted entries: the posts, their meta, their terms, and every post query.
	 *
	 * @param int[] $ids Post ids.
	 * @return void
	 */
	private static function forget_posts( array $ids ): void {
		foreach ( array( 'posts', 'post_meta', 'post_parent' ) as $group ) {
			wp_cache_delete_multiple( $ids, $group );
		}
		foreach ( array( Taxonomies::NETWORK, Taxonomies::WORKSPACE, Taxonomies::KIND, Taxonomies::HASHTAG, Taxonomies::LANGUAGE, Taxonomies::ACCOUNT, Taxonomies::FLAG ) as $taxonomy ) {
			wp_cache_delete_multiple( $ids, $taxonomy . '_relationships' );
		}
		wp_cache_set_posts_last_changed();
	}
}
