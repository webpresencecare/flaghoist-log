<?php
/**
 * Deleting an entry for good also deletes the pictures the timeline copied for it, when nothing else uses them.
 *
 * Only pictures the timeline copied into the Media Library are ever considered: those marked Entry::META_COPIED
 * (`card`: a link card's or a logged post's picture; `import`: an importer's copy). A picture uploaded or chosen from
 * the Media Library carries no marker and is never deleted, nor is a network icon. A copied picture is kept as soon as
 * anything else may still use it: another entry's pictures, link card or quoted copy, a featured image, a network icon,
 * any post's content, or a parent that is not an entry. Moving an entry to the Trash changes nothing; only
 * "Delete permanently" (or emptying the Trash) does.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deletes a deleted entry's unused copied pictures.
 */
final class Media_Cleanup {

	/** Marker values that allow deletion. */
	public const COPIED_VALUES = array( 'card', 'import' );

	/** Entry meta holding JSON that may list the attachment (pictures, quoted copy). */
	private const JSON_KEYS = array( Entry::META_MEDIA_IDS, Quoted::META );

	/**
	 * Pictures of entries being deleted, read before their meta is gone: post id => attachment ids.
	 *
	 * @var array<int, list<int>>
	 */
	private static array $pending = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'before_delete_post', array( __CLASS__, 'remember' ), 10, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'clean_up' ), 10, 2 );
	}

	/**
	 * Reads the entry's pictures while its meta still exists.
	 *
	 * @param int          $post_id Post id.
	 * @param WP_Post|null $post    Post.
	 * @return void
	 */
	public static function remember( int $post_id, $post = null ): void {
		$post = $post instanceof WP_Post ? $post : get_post( $post_id );
		if ( ! $post instanceof WP_Post || Post_Type::NAME !== $post->post_type ) {
			return;
		}
		/**
		 * Filters whether deleting an entry for good also deletes the pictures the timeline copied for it that nothing
		 * else uses.
		 *
		 * @param bool    $delete Default true.
		 * @param WP_Post $post   The entry being deleted.
		 */
		if ( ! apply_filters( 'flaghoist_log_delete_unused_pictures', true, $post ) ) {
			return;
		}
		self::$pending[ $post_id ] = Media_Alt::attachment_ids( $post_id );
	}

	/**
	 * Once the entry is gone, deletes its copied pictures that nothing else uses.
	 *
	 * @param int          $post_id Post id.
	 * @param WP_Post|null $post    Post (unused; the hook passes it).
	 * @return void
	 */
	public static function clean_up( int $post_id, $post = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- hook signature.
		if ( ! isset( self::$pending[ $post_id ] ) ) {
			return;
		}
		$ids = self::$pending[ $post_id ];
		unset( self::$pending[ $post_id ] );
		self::delete_unused( $ids, $post_id );
	}

	/**
	 * Deletes the copied pictures among these that nothing other than an entry being deleted uses.
	 *
	 * @param int[] $ids        Attachment ids.
	 * @param int   $deleted_id The entry being deleted.
	 * @return list<int> Deleted attachment ids.
	 */
	public static function delete_unused( array $ids, int $deleted_id = 0 ): array {
		$deleted = array();
		foreach ( $ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( ! self::is_copied( $attachment_id ) || self::in_use( $attachment_id, $deleted_id ) ) {
				continue;
			}
			if ( wp_delete_attachment( $attachment_id, true ) ) {
				$deleted[] = $attachment_id;
			}
		}
		return $deleted;
	}

	/**
	 * Whether an attachment is a picture the timeline copied (and so may delete).
	 *
	 * @param int $attachment_id Attachment id.
	 * @return bool
	 */
	public static function is_copied( int $attachment_id ): bool {
		return 'attachment' === get_post_type( $attachment_id )
			&& in_array( get_post_meta( $attachment_id, Entry::META_COPIED, true ), self::COPIED_VALUES, true );
	}

	/**
	 * Whether anything other than the deleted entry may still use an attachment. Errs on the side of "yes".
	 *
	 * @param int $attachment_id Attachment id.
	 * @param int $deleted_id    The entry being deleted (not counted as a user).
	 * @return bool
	 */
	public static function in_use( int $attachment_id, int $deleted_id = 0 ): bool {
		global $wpdb;

		// A parent other than an entry (a page, a post). An entry parent proves nothing: copied pictures are attached to
		// the entry that showed them first (Media_Parent), and what entries show is read from their meta below.
		$parent = (int) get_post_field( 'post_parent', $attachment_id );
		if ( $parent && $parent !== $deleted_id && get_post( $parent ) && Post_Type::NAME !== get_post_type( $parent ) ) {
			return true;
		}
		if ( in_array( $attachment_id, Networks::icon_image_ids(), true ) ) {
			return true;
		}

		$id = (string) $attachment_id;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- checks on a delete path, nothing to cache; every value is prepared.
		$single = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) AND post_id <> %d AND meta_value = %s LIMIT 1",
				Entry::META_LINK_IMAGE_ID,
				'_thumbnail_id',
				$deleted_id,
				$id
			)
		);
		if ( $single ) {
			return true;
		}
		if ( self::listed_in_json( $attachment_id, $deleted_id ) ) {
			return true;
		}

		// Any post's content: an image block's class, or the file's name (also catches resized copies, name-300x200.jpg).
		$file = pathinfo( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ), PATHINFO_FILENAME );
		$like = array( '%wp-image-' . $id . '"%', '%wp-image-' . $id . ' %' );
		if ( strlen( $file ) >= 6 ) {
			$like[] = '%' . $wpdb->esc_like( $file ) . '%';
		}
		$where = implode( ' OR ', array_fill( 0, count( $like ), 'post_content LIKE %s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where is placeholders only, the values are one array.
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE ID NOT IN (%d, %d) AND post_type NOT IN ('revision', 'attachment') AND post_status <> 'auto-draft' AND ( $where ) LIMIT 1", array_merge( array( $deleted_id, $attachment_id ), $like ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		if ( $found ) {
			return true;
		}

		/**
		 * Filters whether something else still uses a copied picture (uses this plugin cannot see).
		 *
		 * @param bool $in_use        Default false.
		 * @param int  $attachment_id Attachment id.
		 * @param int  $deleted_id    The entry being deleted.
		 */
		return (bool) apply_filters( 'flaghoist_log_picture_in_use', false, $attachment_id, $deleted_id );
	}

	/**
	 * Whether another entry's pictures list or quoted copy names the attachment. The JSON is written by this plugin
	 * (`[12,345]`, `"image_ids":[12]`, `"image_id":12`), so a few exact LIKE patterns find the candidates, and each
	 * candidate is then decoded and checked: no regular expression, no false match on a longer number.
	 *
	 * @param int $attachment_id Attachment id.
	 * @param int $deleted_id    The entry being deleted.
	 * @return bool
	 */
	private static function listed_in_json( int $attachment_id, int $deleted_id ): bool {
		global $wpdb;
		$id       = (string) $attachment_id;
		$patterns = array( "[{$id}]", "[{$id},", ",{$id},", ",{$id}]", "\"{$id}\"", ":{$id},", ":{$id}}" );
		$like     = array_map( static fn( string $pattern ): string => '%' . $wpdb->esc_like( $pattern ) . '%', $patterns );
		$where    = implode( ' OR ', array_fill( 0, count( $like ), 'meta_value LIKE %s' ) );
		$offset   = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where is placeholders only, the values are one array; a delete-path check.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) AND post_id <> %d AND ( $where ) ORDER BY meta_id LIMIT %d, 100", array_merge( self::JSON_KEYS, array( $deleted_id ), $like, array( $offset ) ) ), ARRAY_A );
			$rows = is_array( $rows ) ? $rows : array();
			foreach ( $rows as $row ) {
				$data = json_decode( (string) $row['meta_value'], true );
				if ( ! is_array( $data ) ) {
					continue;
				}
				$listed = Entry::META_MEDIA_IDS === $row['meta_key'] ? $data : array_merge(
					isset( $data['image_ids'] ) && is_array( $data['image_ids'] ) ? $data['image_ids'] : array(),
					array( $data['link']['image_id'] ?? 0 )
				);
				foreach ( $listed as $value ) {
					if ( is_scalar( $value ) && (string) $value === $id ) {
						return true;
					}
				}
			}
			$offset += 100;
			$fetched = count( $rows );
		} while ( 100 === $fetched );
		return false;
	}
}
