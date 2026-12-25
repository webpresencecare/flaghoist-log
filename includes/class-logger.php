<?php
/**
 * Diagnostic lines for site owners who ask for them: off unless the `flaghoist_log_debug` filter returns true, then
 * written to PHP's error log. Hosts and paths only, never tokens, passwords or full addresses with query strings.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes diagnostic lines.
 */
final class Logger {

	/**
	 * Writes one line when diagnostics are on.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context (no secrets).
	 * @return void
	 */
	public static function log( string $message, array $context = array() ): void {
		/**
		 * Filters whether Flaghoist Log writes diagnostic lines to PHP's error log.
		 *
		 * @param bool $enabled Default false.
		 */
		if ( ! apply_filters( 'flaghoist_log_debug', false ) ) {
			return;
		}
		$line = '[Flaghoist Log] ' . $message . ( $context ? ' ' . wp_json_encode( $context ) : '' );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- opt-in diagnostics.
		error_log( $line );
	}
}
