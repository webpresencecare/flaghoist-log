<?php
/**
 * The copy of another post kept with a quote, reply, repost or reaction (author, text, pictures, its link card), so it survives the original's deletion. Its text is also written to the excerpt, so search finds it.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the copy of another post.
 */
final class Quoted {

	public const META = '_flaghoist_log_quoted';

	/**
	 * Cleans a snapshot to the fields kept. Anything unusable is dropped; a snapshot with no author,
	 * no text and no picture is nothing at all and gives an empty array.
	 *
	 * Keys: `url` (address of the original post), `author_name`, `author_handle` (with or without the
	 * leading @), `author_url` (profile), `published_gmt` (ISO 8601 UTC, when known), `content_html` (block
	 * markup, sanitized here), `image_ids` (attachments already in the Media Library), optionally `link`
	 * (the original's own link card: url, title, description, image_id) and `unavailable` (true when the original
	 * could not be read any more: deleted, or from an account that is private or blocks you; such a copy may hold
	 * nothing else, and the timeline then says "Reposted a deleted post"). `unavailable` is only stored when true.
	 *
	 * @param mixed $quoted The snapshot.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $quoted ): array {
		if ( ! is_array( $quoted ) ) {
			return array();
		}

		$clean = array(
			'url'           => isset( $quoted['url'] ) ? Urls::clean( (string) $quoted['url'] ) : '',
			'author_name'   => isset( $quoted['author_name'] ) ? mb_substr( sanitize_text_field( (string) $quoted['author_name'] ), 0, 200 ) : '',
			'author_handle' => isset( $quoted['author_handle'] ) ? mb_substr( ltrim( sanitize_text_field( (string) $quoted['author_handle'] ), '@' ), 0, 200 ) : '',
			'author_url'    => isset( $quoted['author_url'] ) ? Urls::clean( (string) $quoted['author_url'] ) : '',
			'published_gmt' => '',
			'content_html'  => isset( $quoted['content_html'] ) ? wp_kses_post( (string) $quoted['content_html'] ) : '',
			'image_ids'     => array(),
		);

		if ( ! empty( $quoted['published_gmt'] ) && is_string( $quoted['published_gmt'] ) ) {
			$clean['published_gmt'] = Urls::iso_date( $quoted['published_gmt'] );
		}

		foreach ( isset( $quoted['image_ids'] ) ? (array) $quoted['image_ids'] : array() as $image_id ) {
			$image_id = (int) $image_id;
			if ( $image_id && 'attachment' === get_post_type( $image_id ) ) {
				$clean['image_ids'][] = $image_id;
			}
		}

		// The original's own link card (what its post shared), kept as the post's own card is.
		if ( ! empty( $quoted['link'] ) && is_array( $quoted['link'] ) ) {
			$link_url = isset( $quoted['link']['url'] ) ? Urls::clean( (string) $quoted['link']['url'] ) : '';
			if ( '' !== $link_url ) {
				$image_id      = isset( $quoted['link']['image_id'] ) ? (int) $quoted['link']['image_id'] : 0;
				$clean['link'] = array(
					'url'         => $link_url,
					'title'       => isset( $quoted['link']['title'] ) ? mb_substr( sanitize_text_field( (string) $quoted['link']['title'] ), 0, 300 ) : '',
					'description' => isset( $quoted['link']['description'] ) ? mb_substr( sanitize_text_field( (string) $quoted['link']['description'] ), 0, 1000 ) : '',
					'image_id'    => ( $image_id && 'attachment' === get_post_type( $image_id ) ) ? $image_id : 0,
				);
			}
		}

		if ( ! empty( $quoted['unavailable'] ) ) {
			$clean['unavailable'] = true;
		}

		$has_text = '' !== trim( wp_strip_all_tags( $clean['content_html'] ) );
		if ( '' === $clean['author_name'] && '' === $clean['author_handle'] && ! $has_text && empty( $clean['image_ids'] ) && empty( $clean['link'] ) && empty( $clean['unavailable'] ) ) {
			return array();
		}

		return $clean;
	}

	/**
	 * Writes (or removes) a post's snapshot, and the search text that goes with it.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $quoted  Snapshot, or empty to remove it.
	 */
	public static function write( int $post_id, $quoted ): void {
		if ( $post_id < 1 ) {
			return;
		}
		$clean = self::sanitize( $quoted );
		if ( empty( $clean ) ) {
			delete_post_meta( $post_id, self::META );
		} else {
			update_post_meta( $post_id, self::META, wp_slash( wp_json_encode( $clean ) ) );
		}
		self::sync_excerpt( $post_id );
		// Its text becomes searchable (or stops being).
	}

	/**
	 * A post's snapshot.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed> Empty when there is none.
	 */
	public static function read( int $post_id ): array {
		$raw  = get_post_meta( $post_id, self::META, true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $data ) ? self::sanitize( $data ) : array();
	}

	/**
	 * A short plain-text excerpt of the original, used as the title of a post that adds no text of its
	 * own (a boost or a bare repost).
	 *
	 * @param array<string, mixed> $quoted A copy.
	 * @return string
	 */
	public static function title_text( array $quoted ): string {
		$quoted = self::sanitize( $quoted );
		if ( empty( $quoted ) ) {
			return '';
		}
		$text = Entry::plain_excerpt( $quoted['content_html'] );
		if ( '' === $text ) {
			return ! empty( $quoted['unavailable'] ) ? __( 'Reposted a deleted post', 'flaghoist-log' ) : '';
		}
		$who = '' !== $quoted['author_name'] ? $quoted['author_name'] : $quoted['author_handle'];
		return '' !== $who ? $who . ': ' . $text : $text;
	}

	/**
	 * The plain text of a snapshot (author, handle, text, its link card's title and description), kept in the
	 * post's EXCERPT so the timeline's free-text search finds a post by what it quoted: WordPress's own search
	 * already covers title, excerpt and content, so this costs no extra query. The post type does not
	 * support excerpts, so the field is never shown in the editor, REST or the timeline's templates; it is search
	 * text only.
	 *
	 * @param mixed $quoted A snapshot.
	 * @return string '' when there is none.
	 */
	public static function search_text( $quoted ): string {
		$quoted = self::sanitize( $quoted );
		if ( empty( $quoted ) ) {
			return '';
		}

		$parts = array(
			$quoted['author_name'],
			'' !== $quoted['author_handle'] ? '@' . $quoted['author_handle'] : '',
			Entry::html_to_text( $quoted['content_html'] ),
			isset( $quoted['link']['title'] ) ? $quoted['link']['title'] : '',
			isset( $quoted['link']['description'] ) ? $quoted['link']['description'] : '',
		);

		return mb_substr( trim( implode( "\n", array_filter( $parts ) ) ), 0, 3000 );
	}

	/**
	 * Brings a post's search excerpt in line with its snapshot (repair, used by `wp flaghoist-log reindex`). Writes
	 * the column directly: no save hooks, no revisions, nothing else about the post changes.
	 *
	 * @param int $post_id Log post id.
	 * @return bool Whether the excerpt was changed.
	 */
	public static function sync_excerpt( int $post_id ): bool {
		global $wpdb;

		$wanted  = self::search_text( self::read( $post_id ) );
		$current = (string) get_post_field( 'post_excerpt', $post_id );
		if ( $wanted === $current ) {
			return false;
		}

		$wpdb->update( $wpdb->posts, array( 'post_excerpt' => $wanted ), array( 'ID' => (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- search text only, no hooks wanted; the cache is cleared right after.
		clean_post_cache( $post_id );
		return true;
	}
}
