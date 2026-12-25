<?php
/**
 * Reviewing who could see an entry on its platform.
 *
 * An importer makes an entry private when its audience on the platform was not "Public" (Friends, Only me, a group...)
 * or when nothing said who could see it, and records why in Entry::META_AUDIENCE (the "audience note"). The admin list
 * (Admin) filters by note and has two bulk actions: "Make public" and "Keep private (reviewed)".
 *
 * Making an entry public moves its note to Entry::META_AUDIENCE_RELEASED, which tells an importer that a person decided
 * and must not be overruled by a later run. Any other way back to Published (Quick Edit, the editor) does the same
 * (on_status_change(), hooked by Entry_Editor::init() so it also runs on REST saves).
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Post;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Audience notes: review, counts, the list filter.
 */
final class Audience {

	/** Filter value: an unknown audience not reviewed yet. */
	public const TO_REVIEW = '__to_review';

	/**
	 * Makes private entries public: status `publish`, written directly (as an importer made them private: no save
	 * hooks run, the date and text are untouched, and no content filter of the current user rewrites them), their note
	 * released, the term counts of their archives brought up to date.
	 *
	 * @param array<int|string> $ids Post ids.
	 * @return list<int> The ids that changed.
	 */
	public static function make_public( array $ids ): array {
		global $wpdb;
		$changed = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( Post_Type::NAME !== get_post_type( $id ) || 'private' !== get_post_status( $id ) ) {
				continue;
			}
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one column, no save hooks wanted (see above); the cache is cleared right after.
			clean_post_cache( $id );
			self::release_note( $id );
			$changed[] = $id;
		}
		if ( $changed ) {
			self::recount( $changed );
			Archive_Api::changed();
		}
		return $changed;
	}

	/**
	 * Marks private entries that carry an audience note as reviewed: they stay private and leave the "to review" list.
	 *
	 * @param array<int|string> $ids Post ids.
	 * @return list<int> The ids that changed.
	 */
	public static function keep_private( array $ids ): array {
		$changed = array();
		$now     = gmdate( 'Y-m-d H:i:s' );
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( Post_Type::NAME !== get_post_type( $id ) || 'private' !== get_post_status( $id ) || '' === (string) get_post_meta( $id, Entry::META_AUDIENCE, true ) ) {
				continue;
			}
			update_post_meta( $id, Entry::META_AUDIENCE_REVIEWED, $now );
			$changed[] = $id;
		}
		return $changed;
	}

	/**
	 * Moves an entry's audience note to the "released" meta (a person made it public).
	 *
	 * @param int $id Post id.
	 * @return void
	 */
	public static function release_note( int $id ): void {
		if ( $id < 1 ) {
			return;
		}
		$note = (string) get_post_meta( $id, Entry::META_AUDIENCE, true );
		if ( '' !== $note ) {
			update_post_meta( $id, Entry::META_AUDIENCE_RELEASED, wp_slash( $note ) );
			delete_post_meta( $id, Entry::META_AUDIENCE );
		}
		delete_post_meta( $id, Entry::META_AUDIENCE_REVIEWED );
	}

	/**
	 * Any other way from Private to Published (Quick Edit, Bulk Edit, the editor) releases the note too.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 * @return void
	 */
	public static function on_status_change( $new_status, $old_status, $post ): void {
		if ( $post instanceof WP_Post && Post_Type::NAME === $post->post_type && 'publish' === $new_status && 'private' === $old_status ) {
			self::release_note( (int) $post->ID );
		}
	}

	/**
	 * Brings the term counts of entries' taxonomies up to date (they count published entries only).
	 *
	 * @param array<int, int> $ids Post ids.
	 * @return void
	 */
	private static function recount( array $ids ): void {
		$terms = wp_get_object_terms( $ids, get_object_taxonomies( Post_Type::NAME ) );
		if ( ! is_array( $terms ) ) {
			return;
		}
		$by_taxonomy = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof WP_Term ) {
				$by_taxonomy[ $term->taxonomy ][] = (int) $term->term_taxonomy_id;
			}
		}
		foreach ( $by_taxonomy as $taxonomy => $tt_ids ) {
			wp_update_term_count_now( array_values( array_unique( $tt_ids ) ), (string) $taxonomy );
		}
	}

	/**
	 * Entries per audience note, and how many unknown ones are still to review.
	 *
	 * @return array{values: array<string, int>, to_review: int}
	 */
	public static function counts(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- admin-only counts over the plugin's own meta key, grouped (no API does this).
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_value AS v, COUNT(*) AS n FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s AND p.post_status <> 'trash' GROUP BY m.meta_value ORDER BY n DESC", Entry::META_AUDIENCE, Post_Type::NAME ), ARRAY_A );
		$to_review = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id LEFT JOIN {$wpdb->postmeta} r ON r.post_id = m.post_id AND r.meta_key = %s WHERE m.meta_key = %s AND m.meta_value LIKE %s AND p.post_type = %s AND p.post_status <> 'trash' AND r.meta_id IS NULL",
				Entry::META_AUDIENCE_REVIEWED,
				Entry::META_AUDIENCE,
				$wpdb->esc_like( Entry::UNKNOWN_AUDIENCE ) . '%',
				Post_Type::NAME
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		$values = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$values[ (string) $row['v'] ] = (int) $row['n'];
			}
		}
		return array(
			'values'    => $values,
			'to_review' => $to_review,
		);
	}

	/**
	 * Years that have entries, newest first (the list's year filter: years of history make hundreds of months).
	 *
	 * @return list<int>
	 */
	public static function years(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a short admin-only list on the type_status_date index; no API lists years.
		$years = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT YEAR(post_date) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft') ORDER BY 1 DESC", Post_Type::NAME ) );
		return array_values( array_filter( array_map( 'intval', $years ) ) );
	}

	/**
	 * The meta query for an audience filter value.
	 *
	 * @param string $audience A note, or TO_REVIEW.
	 * @return array<int|string, mixed> A list of clauses (never a bare clause: WP_Meta_Query ignores those).
	 */
	public static function meta_query_for( string $audience ): array {
		if ( self::TO_REVIEW === $audience ) {
			return array(
				'relation' => 'AND',
				array(
					'key'     => Entry::META_AUDIENCE,
					'value'   => '^' . Entry::UNKNOWN_AUDIENCE,
					'compare' => 'REGEXP',
				),
				array(
					'key'     => Entry::META_AUDIENCE_REVIEWED,
					'compare' => 'NOT EXISTS',
				),
			);
		}
		return array(
			array(
				'key'   => Entry::META_AUDIENCE,
				'value' => $audience,
			),
		);
	}
}
