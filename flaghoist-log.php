<?php
/**
 * Plugin Name:       Flaghoist Log - Social Archive
 * Plugin URI:        https://www.webpresencecare.com/plugins
 * Description:       A timeline on your own site for everything you post on social networks: log or import your posts and show them with filters, blocks and templates.
 * Version:           0.3.9
 * Requires at least: 7.2
 * Requires PHP:      8.4
 * Author:            Patricia BT
 * Author URI:        https://patriciabt.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       flaghoist-log
 * Domain Path:       /languages
 * Update URI:        https://github.com/webpresencecare/flaghoist-log
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FLAGHOIST_LOG_VERSION', '0.3.9' );
define( 'FLAGHOIST_LOG_FILE', __FILE__ );
define( 'FLAGHOIST_LOG_DIR', __DIR__ );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		$file = __DIR__ . '/includes/class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( ! str_contains( $name, '\\' ) && is_readable( $file ) ) {
			require_once $file;
		}
	}
);

require_once __DIR__ . '/includes/functions.php';

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );

// Priority 5: plugins that build on the timeline (Flaghoist Log Import, Flaghoist Outbound) boot at 10 and find it
// ready.
add_action( 'plugins_loaded', array( Plugin::class, 'boot' ), 5 );
