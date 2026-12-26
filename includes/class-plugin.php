<?php
/**
 * Start-up: hooks every part.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots the plugin.
 */
final class Plugin {

	/**
	 * Hooks everything (on plugins_loaded, priority 5). Works on a single site and on a network, site by site.
	 *
	 * @return void
	 */
	public static function boot(): void {
		Schema::init();
		Post_Type::init();
		Taxonomies::init();
		Remote_Ids::init();
		Accounts::init();
		Wall::init();
		Wall_Templates::init();
		Feeds::init();
		Blocks::init();
		Bindings::init();
		Block_Preview::init();
		Entry_Editor::init();
		Media_Cleanup::init();
		Media_Parent::init();
		Rest::init();
		Privacy::init();
		Cli::init();
		if ( is_admin() ) {
			Admin::init();
		}
		Updater::init();

		/**
		 * Fires once the timeline is ready (plugins_loaded, priority 5): plugins that build on it hook in here.
		 */
		do_action( 'flaghoist_log_loaded' );
	}

	/**
	 * Activation: the table on this site (or on every site when activated for the whole network), and the timeline's
	 * addresses on the next request.
	 *
	 * @param bool $network_wide Activated for the whole network.
	 * @return void
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				Schema::install();
				restore_current_blog();
			}
			return;
		}
		Schema::install();
	}

	/**
	 * Deactivation: the timeline's addresses go with the next rewrite flush. Keeps every piece of data.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		delete_option( 'rewrite_rules' );
	}
}
