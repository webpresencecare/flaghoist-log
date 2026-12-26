<?php
/**
 * Uninstall: the accounts' saved connection details always go; the timeline stays unless its owner opted in (Settings,
 * "Delete this site’s timeline when the plugin is deleted"; activated for the whole network, also the network's
 * setting). See includes/class-uninstall.php.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/flaghoist-log.php';

Flaghoist\Log\Uninstall::run();
