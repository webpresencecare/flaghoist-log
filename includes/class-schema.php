<?php
/**
 * The plugin's one table (the duplicate-check index, see Remote_Ids) and the one-shot rewrite flush.
 *
 * The table is created on activation and, for sites that never saw an activation (a site added to a network where the
 * plugin is active for every site, a must-use install), the first time the site runs the plugin.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the table.
 */
final class Schema {

	/** Schema version of this code. Bump it (and add to install()) for any table change. */
	public const VERSION = 2;

	/** The site's schema version. */
	public const VERSION_OPTION = 'flaghoist_log_db_version';

	/** Set when the timeline's addresses changed: rewrite rules are flushed once, late on the next request. */
	public const FLUSH_OPTION = 'flaghoist_log_flush_rewrite';

	/** The table's name, after the site's prefix. */
	private const TABLE = 'flaghoist_log_remote_ids';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 1 );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_filter( 'wpmu_drop_tables', array( __CLASS__, 'drop_with_site' ), 10, 2 );
	}

	/**
	 * The table's full name on the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * `wpmu_drop_tables`: a site deleted from its network takes its duplicate index with it (WordPress only knows its
	 * own tables). Runs when this plugin is loaded in the request that deletes the site.
	 *
	 * @param mixed $tables  The tables WordPress is about to drop.
	 * @param mixed $site_id The site being deleted.
	 * @return mixed
	 */
	public static function drop_with_site( $tables, $site_id = 0 ) {
		global $wpdb;
		if ( is_array( $tables ) && is_numeric( $site_id ) && (int) $site_id > 0 ) {
			$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . self::TABLE;
		}
		return $tables;
	}

	/**
	 * Installs or upgrades the table when this site is behind.
	 *
	 * @return void
	 */
	public static function maybe_install(): void {
		$installed = (int) get_option( self::VERSION_OPTION, 0 );
		if ( $installed < self::VERSION ) {
			if ( 1 === $installed ) {
				// 0.2.0: the timeline's default address became /timeline/; a site already running keeps /wall/.
				Settings::keep_address( 'wall' );
			}
			self::install();
		}
	}

	/**
	 * Creates the table (idempotent) and asks for a rewrite flush.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  network_key varchar(64) NOT NULL,
  remote_hash char(40) NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY remote (network_key,remote_hash),
  KEY post_id (post_id)
) {$charset};"
		);
		update_option( self::VERSION_OPTION, self::VERSION );
		update_option( self::FLUSH_OPTION, 1 );
	}

	/**
	 * Whether the table exists on the current site.
	 *
	 * @return bool
	 */
	public static function table_exists(): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a schema check, nothing to cache.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Asks for a rewrite flush on the next request (the timeline's or an archive's address word changed).
	 *
	 * @return void
	 */
	public static function request_flush(): void {
		update_option( self::FLUSH_OPTION, 1 );
	}

	/**
	 * Flushes the rewrite rules once, after the post type and taxonomies are registered.
	 *
	 * @return void
	 */
	public static function maybe_flush(): void {
		if ( get_option( self::FLUSH_OPTION ) ) {
			delete_option( self::FLUSH_OPTION );
			flush_rewrite_rules( false );
		}
	}
}
