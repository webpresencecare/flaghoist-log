<?php
/**
 * Copied pictures follow their entry's visibility.
 *
 * A picture the timeline or an importer copies (Entry::META_COPIED) is attached to the entry that shows it
 * (`post_parent`), so WordPress's own checks treat it like that entry: the media REST route never gives visitors a
 * picture of a private, draft or trashed entry. Only an unattached copied picture is attached; one already attached (to
 * another entry that shares it) keeps its parent. Deleting an entry for good detaches its copied pictures first:
 * WordPress would move them to the entry's parent, which for a reply is the previous entry of the thread, an entry that
 * does not show them.
 *
 * For anyone who cannot upload files (and so cannot browse the Media Library anyway), the media REST route also leaves
 * out every copied picture that is not attached to a published entry without a password: an unattached one (copied
 * before its entry was saved, or left over when an entry sharing it was deleted) and one of a password-protected entry.
 *
 * `wp flaghoist-log attach-pictures` attaches the pictures copied before this existed.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_REST_Attachments_Controller;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Attaches copied pictures to their entry and keeps the others out of the media REST route.
 */
final class Media_Parent {

	/** Query variable set on the media REST query of someone who may only see public pictures. */
	public const QUERY_VAR = 'flaghoist_log_public_pictures_only';

	/** Entry meta that lists pictures. */
	private const PICTURE_META = array( Entry::META_MEDIA_IDS, Entry::META_LINK_IMAGE_ID, Quoted::META );

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'detach' ), 5, 2 );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'rest_query' ) );
		add_filter( 'posts_where', array( __CLASS__, 'posts_where' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'rest_single' ), 10, 3 );
	}

	/**
	 * An entry's list of pictures was written (archive API, entry editor, core's meta API): attaches its new pictures.
	 *
	 * @param int    $meta_id   Meta id (unused).
	 * @param int    $object_id Post id.
	 * @param string $meta_key  Meta key.
	 * @return void
	 */
	public static function on_meta( $meta_id, $object_id, $meta_key ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- hook signature.
		if ( in_array( $meta_key, self::PICTURE_META, true ) ) {
			self::attach_for_post( (int) $object_id );
		}
	}

	/**
	 * Attaches an entry's unattached copied pictures to it.
	 *
	 * @param int  $post_id Entry id.
	 * @param bool $dry_run Only report.
	 * @return list<int> Attachment ids attached (or, in a dry run, that would be).
	 */
	public static function attach_for_post( int $post_id, bool $dry_run = false ): array {
		if ( Post_Type::NAME !== get_post_type( $post_id ) ) {
			return array();
		}
		$attached = array();
		foreach ( Media_Alt::attachment_ids( $post_id ) as $attachment_id ) {
			if ( 0 !== (int) get_post_field( 'post_parent', $attachment_id ) || ! Media_Cleanup::is_copied( $attachment_id ) ) {
				continue;
			}
			if ( ! $dry_run ) {
				self::set_parent( $attachment_id, $post_id );
			}
			$attached[] = $attachment_id;
		}
		return $attached;
	}

	/**
	 * Before an entry is deleted for good: its copied pictures become unattached (and so hidden from visitors) instead of
	 * moving to the entry's parent. Media_Cleanup then deletes those nothing else uses.
	 *
	 * @param int          $post_id Post id.
	 * @param WP_Post|null $post    Post.
	 * @return void
	 */
	public static function detach( int $post_id, $post = null ): void {
		$post = $post instanceof WP_Post ? $post : get_post( $post_id );
		if ( ! $post instanceof WP_Post || Post_Type::NAME !== $post->post_type ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => array( 'inherit', 'private' ),
				'post_parent'    => $post_id,
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an entry's own children only, on a delete.
					array(
						'key'     => Entry::META_COPIED,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		foreach ( $ids as $attachment_id ) {
			self::set_parent( (int) $attachment_id, 0 );
		}
	}

	/**
	 * Attaches the copied pictures of every entry (`wp flaghoist-log attach-pictures`). A picture several entries show
	 * goes to the first one met (newest first).
	 *
	 * @param bool $dry_run Only report.
	 * @return array{posts: int, attached: array<int, int>, copied: int, unattached: int} Entries looked at; attachment id
	 *         => entry id attached (or that would be); copied pictures, and unattached ones, before the run.
	 */
	public static function attach_all( bool $dry_run = false ): array {
		$copied     = self::count_copied( false );
		$unattached = self::count_copied( true );
		$attached   = array();
		$posts      = Media_Alt::each_entry(
			static function ( int $post_id ) use ( &$attached, $dry_run ): void {
				foreach ( self::attach_for_post( $post_id, $dry_run ) as $attachment_id ) {
					// In a dry run nothing changes, so a shared picture would be met again: the first entry wins.
					$attached[ $attachment_id ] ??= $post_id;
				}
			}
		);
		return array(
			'posts'      => $posts,
			'attached'   => $attached,
			'copied'     => $copied,
			'unattached' => $unattached,
		);
	}

	/**
	 * The media REST query of someone who cannot upload files: public pictures only (see posts_where()).
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed>
	 */
	public static function rest_query( $args ) {
		if ( is_array( $args ) && ! current_user_can( 'upload_files' ) ) {
			$args[ self::QUERY_VAR ] = true;
		}
		return $args;
	}

	/**
	 * Leaves out of a query marked by rest_query() the copied pictures not attached to a published entry without a
	 * password. Two indexed subqueries, on the media route of a visitor only.
	 *
	 * @param string        $where WHERE clause.
	 * @param WP_Query|null $query Query.
	 * @return string
	 */
	public static function posts_where( $where, $query = null ) {
		if ( ! $query instanceof WP_Query || ! $query->get( self::QUERY_VAR ) ) {
			return $where;
		}
		global $wpdb;
		return $where . $wpdb->prepare(
			" AND ( {$wpdb->posts}.ID NOT IN ( SELECT fhm.post_id FROM {$wpdb->postmeta} fhm WHERE fhm.meta_key = %s )"
			. " OR {$wpdb->posts}.post_parent IN ( SELECT fhp.ID FROM {$wpdb->posts} fhp WHERE fhp.post_status = 'publish' AND fhp.post_password = '' ) )",
			Entry::META_COPIED
		);
	}

	/**
	 * The single media route (`/wp/v2/media/<id>`, also an embed): the same pictures as posts_where() are not found for
	 * someone who cannot upload files. Checked before the callback: core's attachment controller cannot take an error
	 * from its prepare filter.
	 *
	 * @param mixed           $response Response so far (null to go on).
	 * @param mixed           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed The response so far, or a not-found error.
	 */
	public static function rest_single( $response, $handler, $request ) {
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( null !== $response || ! is_array( $callback ) || ! ( $callback[0] ?? null ) instanceof WP_REST_Attachments_Controller || 'get_item' !== ( $callback[1] ?? '' ) ) {
			return $response;
		}
		$post = get_post( (int) $request['id'] );
		if ( $post instanceof WP_Post && 'attachment' === $post->post_type && ! current_user_can( 'upload_files' ) && ! self::is_public( $post ) ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'flaghoist-log' ), array( 'status' => 404 ) );
		}
		return $response;
	}

	/**
	 * Whether a picture may be listed to anyone: not one the timeline copied, or one attached to a published entry (or
	 * other post) without a password.
	 *
	 * @param WP_Post $attachment Attachment.
	 * @return bool
	 */
	public static function is_public( WP_Post $attachment ): bool {
		if ( ! Media_Cleanup::is_copied( $attachment->ID ) ) {
			return true;
		}
		$parent = $attachment->post_parent > 0 ? get_post( $attachment->post_parent ) : null;
		return $parent instanceof WP_Post && 'publish' === $parent->post_status && '' === $parent->post_password;
	}

	/**
	 * Sets an attachment's parent, without the save hooks of wp_update_post() (only the column changes: no new
	 * modified date, no cache purge per picture over thousands).
	 *
	 * @param int $attachment_id Attachment id.
	 * @param int $parent_id     Parent id, 0 for none.
	 * @return void
	 */
	private static function set_parent( int $attachment_id, int $parent_id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_parent' => $parent_id ), array( 'ID' => $attachment_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one column; the cache is cleared right after.
		clean_post_cache( $attachment_id );
	}

	/**
	 * How many pictures the timeline copied, or of those how many are unattached.
	 *
	 * @param bool $unattached Only unattached ones.
	 * @return int
	 */
	private static function count_copied( bool $unattached ): int {
		global $wpdb;
		$sql = "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment'"
			. ( $unattached ? ' AND p.post_parent = 0' : '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- a one-off count for a command; $sql holds only fixed text.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, Entry::META_COPIED ) );
	}
}
