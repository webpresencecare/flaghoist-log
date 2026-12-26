<?php
/**
 * WP-CLI commands: `wp flaghoist-log reindex`, `fix-alt`.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the commands.
 */
final class Cli {

	/**
	 * Registers the commands when WP-CLI runs.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'flaghoist-log', self::class );
		}
	}

	/**
	 * Recomputes every entry's terms and search text, then the duplicate index.
	 *
	 * ## EXAMPLES
	 *
	 *     wp flaghoist-log reindex
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function reindex( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI's command signature.
		$result = Taxonomies::reindex(
			static function ( int $done, int $total ): void {
				WP_CLI::log( sprintf( '%d / %d', $done, $total ) );
			}
		);
		WP_CLI::success(
			sprintf(
				/* translators: 1: number of entries, 2: number of platform ids in the duplicate index. */
				_n( '%1$d entry reindexed; %2$d platform ids in the duplicate index.', '%1$d entries reindexed; %2$d platform ids in the duplicate index.', $result['entries'], 'flaghoist-log' ),
				$result['entries'],
				$result['remote_ids']
			)
		);
	}

	/**
	 * Gives every picture of every entry alt text (a copied one is kept; an empty one gets the default).
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only count.
	 *
	 * ## EXAMPLES
	 *
	 *     wp flaghoist-log fix-alt --dry-run
	 *
	 * @subcommand fix-alt
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function fix_alt( array $args, array $assoc_args ): void {
		$dry    = isset( $assoc_args['dry-run'] );
		$result = Media_Alt::fix_all( $dry );
		$count  = count( $result['attachments'] );
		if ( $dry ) {
			/* translators: 1: number of pictures, 2: number of log posts looked at. */
			$message = _n( '%1$d picture would get alt text, across %2$d log posts.', '%1$d pictures would get alt text, across %2$d log posts.', $count, 'flaghoist-log' );
		} else {
			/* translators: 1: number of pictures, 2: number of log posts looked at. */
			$message = _n( '%1$d picture got alt text, across %2$d log posts.', '%1$d pictures got alt text, across %2$d log posts.', $count, 'flaghoist-log' );
		}
		WP_CLI::success( sprintf( $message, $count, $result['posts'] ) );
	}

	/**
	 * Attaches the pictures the timeline or an importer copied to the log post that shows them, so they follow its
	 * visibility (a private log post's pictures are no longer listed to visitors). Pictures already attached keep their
	 * parent; a picture several log posts show goes to the newest one.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only count.
	 *
	 * ## EXAMPLES
	 *
	 *     wp flaghoist-log attach-pictures --dry-run
	 *
	 * @subcommand attach-pictures
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function attach_pictures( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI's command signature.
		$dry    = isset( $assoc_args['dry-run'] );
		$result = Media_Parent::attach_all( $dry );
		$count  = count( $result['attached'] );

		/* translators: 1: number of copied pictures, 2: how many of them are attached to nothing. */
		WP_CLI::log( sprintf( __( 'Copied pictures: %1$d, attached to nothing: %2$d.', 'flaghoist-log' ), $result['copied'], $result['unattached'] ) );
		$statuses = array();
		foreach ( $result['attached'] as $post_id ) {
			$status              = (string) get_post_status( $post_id );
			$statuses[ $status ] = ( $statuses[ $status ] ?? 0 ) + 1;
		}
		ksort( $statuses );
		foreach ( $statuses as $status => $number ) {
			/* translators: 1: a post status, 2: number of pictures. */
			WP_CLI::log( sprintf( __( '- to log posts with the status %1$s: %2$d', 'flaghoist-log' ), $status, $number ) );
		}
		$left = max( 0, $result['unattached'] - $count );
		if ( $left > 0 ) {
			/* translators: %d: number of pictures. */
			WP_CLI::log( sprintf( _n( '%d copied picture stays attached to nothing: no log post shows it (visitors never get it from the media REST route).', '%d copied pictures stay attached to nothing: no log post shows them (visitors never get them from the media REST route).', $left, 'flaghoist-log' ), $left ) );
		}
		if ( $dry ) {
			/* translators: 1: number of pictures, 2: number of log posts looked at. */
			$message = _n( '%1$d picture would be attached, across %2$d log posts.', '%1$d pictures would be attached, across %2$d log posts.', $count, 'flaghoist-log' );
		} else {
			/* translators: 1: number of pictures, 2: number of log posts looked at. */
			$message = _n( '%1$d picture attached, across %2$d log posts.', '%1$d pictures attached, across %2$d log posts.', $count, 'flaghoist-log' );
		}
		WP_CLI::success( sprintf( $message, $count, $result['posts'] ) );
	}
}
