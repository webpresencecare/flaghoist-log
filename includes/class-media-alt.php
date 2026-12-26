<?php
/**
 * Alternative text for every picture of a timeline entry.
 *
 * A picture that reaches an entry (its pictures, its link card's picture, the pictures of the post it quotes) always
 * ends up with alt text. Alt text it already has (copied from the original post, or typed in the Media Library) is kept
 * exactly as it is; only an empty one gets a default such as `Image for post "Hello world" on Bluesky`. Never overwrites,
 * never touches a picture that no entry shows.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Default alt text for entry pictures.
 */
final class Media_Alt {

	/** Core's alt text meta key. */
	public const META = '_wp_attachment_image_alt';

	/** Entries read per batch by each_entry(). */
	private const BATCH = 500;

	/**
	 * The default alt text for an entry's pictures: its title and its network.
	 *
	 * @param int $post_id Entry id.
	 * @return string
	 */
	public static function default_text( int $post_id ): string {
		// The raw title: get_the_title() would texturize quotes into HTML entities.
		$title   = trim( Entry::html_to_text( (string) get_post_field( 'post_title', $post_id ), ' ' ) );
		$row     = Entry::network( $post_id );
		$network = $row ? trim( $row['label'] ) : '';

		if ( '' !== $title && '' !== $network ) {
			/* translators: 1: the entry's title, 2: the network's name. Default alternative text of a picture. */
			return sprintf( __( 'Image for post "%1$s" on %2$s', 'flaghoist-log' ), $title, $network );
		}
		if ( '' !== $title ) {
			/* translators: %s: the entry's title. Default alternative text of a picture. */
			return sprintf( __( 'Image for post "%s"', 'flaghoist-log' ), $title );
		}
		if ( '' !== $network ) {
			/* translators: %s: the network's name. Default alternative text of a picture. */
			return sprintf( __( 'Image for a post on %s', 'flaghoist-log' ), $network );
		}
		return __( 'Image for a post', 'flaghoist-log' );
	}

	/**
	 * Every attachment an entry shows: its pictures, its link card's picture, and the quoted post's pictures and card.
	 *
	 * @param int $post_id Entry id.
	 * @return list<int> Existing attachment ids.
	 */
	public static function attachment_ids( int $post_id ): array {
		$raw    = get_post_meta( $post_id, Entry::META_MEDIA_IDS, true );
		$listed = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$ids    = array_map( 'intval', is_array( $listed ) ? $listed : array() );
		$ids[]  = (int) get_post_meta( $post_id, Entry::META_LINK_IMAGE_ID, true );
		$quoted = Quoted::read( $post_id );
		foreach ( isset( $quoted['image_ids'] ) && is_array( $quoted['image_ids'] ) ? $quoted['image_ids'] : array() as $id ) {
			$ids[] = (int) $id;
		}
		if ( ! empty( $quoted['link']['image_id'] ) ) {
			$ids[] = (int) $quoted['link']['image_id'];
		}
		$ids = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
		// One query for every picture instead of one per picture (Quoted::read() already looked its own up).
		_prime_post_caches( $ids, false, false );
		return array_values( array_filter( $ids, static fn( int $id ): bool => 'attachment' === get_post_type( $id ) ) );
	}

	/**
	 * Fills in alt text on every picture of an entry that has none.
	 *
	 * @param int  $post_id Entry id.
	 * @param bool $dry_run Only report what would be filled.
	 * @return list<int> Attachment ids that were (or, in a dry run, would be) filled.
	 */
	public static function ensure_for_post( int $post_id, bool $dry_run = false ): array {
		if ( Post_Type::NAME !== get_post_type( $post_id ) ) {
			return array();
		}
		$filled  = array();
		$default = null;
		foreach ( self::attachment_ids( $post_id ) as $attachment_id ) {
			if ( ! wp_attachment_is_image( $attachment_id ) || '' !== trim( (string) get_post_meta( $attachment_id, self::META, true ) ) ) {
				continue;
			}
			$default ??= self::default_text( $post_id );
			if ( ! $dry_run ) {
				update_post_meta( $attachment_id, self::META, wp_slash( $default ) );
			}
			$filled[] = $attachment_id;
		}
		return $filled;
	}

	/**
	 * Fills in alt text on the pictures of every entry (`wp flaghoist-log fix-alt`).
	 *
	 * @param bool $dry_run Only report.
	 * @return array{posts: int, attachments: list<int>} Entries looked at, attachments filled (or that would be).
	 */
	public static function fix_all( bool $dry_run = false ): array {
		$filled = array();
		$posts  = self::each_entry(
			static function ( int $post_id ) use ( &$filled, $dry_run ): void {
				array_push( $filled, ...self::ensure_for_post( $post_id, $dry_run ) );
			},
			array( 'trash' )
		);
		return array(
			'posts'       => $posts,
			'attachments' => array_values( array_unique( $filled ) ),
		);
	}

	/**
	 * Runs a step on every entry, newest first, in batches (the repair commands: fix_all(), Media_Parent::attach_all()).
	 *
	 * @param callable(int): void $step    Called with each entry's id.
	 * @param string[]            $without Statuses to leave out, besides those no entry has.
	 * @return int Entries looked at.
	 */
	public static function each_entry( callable $step, array $without = array() ): int {
		$ids = array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Post_Type::NAME,
					// An explicit list: 'any' skips statuses registered with exclude_from_search (a publisher's).
					'post_status'    => array_values( array_diff( array_keys( get_post_stati() ), array( 'auto-draft', 'inherit' ), $without ) ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);
		foreach ( array_chunk( $ids, self::BATCH ) as $chunk ) {
			_prime_post_caches( $chunk, false, true );
			foreach ( $chunk as $post_id ) {
				$step( $post_id );
			}
			// Nothing of a finished batch is needed again: memory stays flat over thousands of entries.
			wp_cache_flush_runtime();
		}
		return count( $ids );
	}
}
