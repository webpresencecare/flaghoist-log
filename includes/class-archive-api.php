<?php
/**
 * The archive API: how posts already published elsewhere get onto the timeline (Log a post, Flaghoist Log Import, any
 * plugin). It records; it never sends anything. The public functions are in includes/functions.php; their contract is
 * versioned (`flaghoist_log_archive_api_version()`) and documented in docs/developer/archive-api.md.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Archive API implementation.
 */
final class Archive_Api {

	/** Version of the public contract. Bump only for a breaking change. */
	public const VERSION = 1;

	/** The timeline's per-year entry counts (year index). */
	public const YEAR_COUNTS_TRANSIENT = 'flaghoist_log_year_counts';

	/** Statuses an archived entry may have. */
	public const STATUSES = array( 'publish', 'private', 'draft' );

	/** Fields update() accepts. */
	public const UPDATABLE = array( 'content_html', 'status', 'media_ids', 'link', 'video', 'quoted', 'remote_post_url', 'audience' );

	/**
	 * How deeply begin_batch() calls are nested.
	 *
	 * @var int
	 */
	private static int $batch_depth = 0;

	// Batches.

	/**
	 * Whether a batch is open.
	 *
	 * @return bool
	 */
	public static function in_batch(): bool {
		return self::$batch_depth > 0;
	}

	/**
	 * Starts a batch: term counting waits for the matching end. Batches nest.
	 *
	 * @return void
	 */
	public static function begin_batch(): void {
		if ( 0 === self::$batch_depth ) {
			wp_defer_term_counting( true );
		}
		++self::$batch_depth;
	}

	/**
	 * Ends a batch: deferred term counts, the year counts cleared once, `flaghoist_log_archive_batch_ended`.
	 *
	 * @return void
	 */
	public static function end_batch(): void {
		if ( self::$batch_depth <= 0 ) {
			return;
		}
		--self::$batch_depth;
		if ( 0 === self::$batch_depth ) {
			wp_defer_term_counting( false );
			delete_transient( self::YEAR_COUNTS_TRANSIENT );
			/**
			 * Fires when the outermost archive batch ends.
			 */
			do_action( 'flaghoist_log_archive_batch_ended' );
		}
	}

	/**
	 * Clears the year counts, unless a batch will.
	 *
	 * @return void
	 */
	public static function changed(): void {
		if ( 0 === self::$batch_depth ) {
			delete_transient( self::YEAR_COUNTS_TRANSIENT );
		}
	}

	// Lookups.

	/**
	 * The entry holding a platform id on a network.
	 *
	 * @param string $network_key    Network key.
	 * @param string $remote_post_id Platform id.
	 * @return int Post id, 0 when none.
	 */
	public static function find_post_by_remote( string $network_key, string $remote_post_id ): int {
		return Remote_Ids::find( sanitize_key( $network_key ), $remote_post_id );
	}

	/**
	 * The timeline's archive address for a hashtag, whether or not the term exists yet.
	 *
	 * @param string $tag Hashtag, with or without #.
	 * @return string
	 */
	public static function hashtag_url( string $tag ): string {
		$slug = sanitize_title( mb_strtolower( ltrim( trim( $tag ), '#' ), 'UTF-8' ) );
		if ( '' === $slug ) {
			return '';
		}
		$term = get_term_by( 'slug', $slug, Taxonomies::HASHTAG );
		if ( $term instanceof \WP_Term ) {
			$link = get_term_link( $term );
			if ( is_string( $link ) ) {
				return $link;
			}
		}
		if ( get_option( 'permalink_structure' ) ) {
			return home_url( user_trailingslashit( Taxonomies::get_base( Taxonomies::HASHTAG ) . '/' . $slug ) );
		}
		return add_query_arg( Taxonomies::HASHTAG, $slug, home_url( '/' ) );
	}

	/**
	 * A contact's handle on a network, found by name, from whoever answers `flaghoist_log_contact_handle_by_name` (a
	 * publisher's contacts). The timeline has no contacts of its own.
	 *
	 * @param string $name        Name in an export.
	 * @param string $network_key Network key.
	 * @return array{handle: string, profile_url: string}|null
	 */
	public static function find_contact_handle_by_name( string $name, string $network_key ): ?array {
		/**
		 * Filters the contact handle found for a name.
		 *
		 * @param array{handle: string, profile_url: string}|null $found       Null, or the handle and profile address.
		 * @param string                                          $name        Name as in the export.
		 * @param string                                          $network_key Network key.
		 */
		$found = apply_filters( 'flaghoist_log_contact_handle_by_name', null, $name, $network_key );
		if ( ! is_array( $found ) || ! isset( $found['handle'] ) || ! is_string( $found['handle'] ) ) {
			return null;
		}
		return array(
			'handle'      => $found['handle'],
			'profile_url' => is_string( $found['profile_url'] ?? null ) ? $found['profile_url'] : '',
		);
	}

	// Inserting and updating.

	/**
	 * Inserts one archived entry. Contract: docs/developer/archive-api.md.
	 *
	 * @param mixed $item The item.
	 * @return int|WP_Error Post id, or flaghoist_log_duplicate (data: existing_id), _network_mismatch, _no_account,
	 *                      _no_network, _invalid_item, _invalid_date.
	 */
	public static function insert( $item ) {
		if ( ! is_array( $item ) ) {
			return new WP_Error( 'flaghoist_log_invalid_item', __( 'The item must be an array.', 'flaghoist-log' ) );
		}
		$account = ! empty( $item['account_id'] ) ? Accounts::get( (int) $item['account_id'] ) : null;
		if ( ! $account ) {
			return new WP_Error( 'flaghoist_log_no_account', __( 'account_id is required and must be an existing account.', 'flaghoist-log' ) );
		}
		// The network comes from the account. The key given is only checked against it.
		$network = Networks::get( $account['network_id'] );
		if ( ! $network ) {
			return new WP_Error( 'flaghoist_log_no_network', __( 'The account’s network no longer exists.', 'flaghoist-log' ) );
		}
		if ( empty( $item['network_key'] ) || sanitize_key( (string) $item['network_key'] ) !== $network['network_key'] ) {
			return new WP_Error( 'flaghoist_log_network_mismatch', __( 'network_key does not match the network of account_id.', 'flaghoist-log' ) );
		}
		$origin = (string) ( $item['origin'] ?? 'import' );
		if ( ! in_array( $origin, Entry::ORIGINS, true ) ) {
			return new WP_Error( 'flaghoist_log_invalid_item', __( 'origin must be "import", "logged" or "outbound".', 'flaghoist-log' ) );
		}
		$status = (string) ( $item['status'] ?? 'publish' );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return new WP_Error( 'flaghoist_log_invalid_item', __( 'status must be publish, private or draft.', 'flaghoist-log' ) );
		}
		$style = Content_Styles::for_network( $network );
		$kind  = isset( $item['kind'] ) && '' !== $item['kind'] ? (string) $item['kind'] : (string) $style['kind'];
		if ( ! Taxonomies::is_valid_kind( $kind ) ) {
			return new WP_Error( 'flaghoist_log_invalid_item', __( 'kind is not a registered kind.', 'flaghoist-log' ) );
		}
		$reaction = '';
		if ( Reactions::KIND === $kind ) {
			$reaction = isset( $item['reaction'] ) && '' !== $item['reaction'] ? (string) $item['reaction'] : Reactions::FALLBACK;
			if ( ! Reactions::is_valid( $reaction ) ) {
				return new WP_Error( 'flaghoist_log_invalid_item', __( 'reaction is not a registered reaction.', 'flaghoist-log' ) );
			}
		}
		$date_gmt = self::parse_date( $item['published_gmt'] ?? null );
		if ( is_wp_error( $date_gmt ) ) {
			return $date_gmt;
		}
		$video_url = Urls::clean( $item['video']['url'] ?? '' );
		if ( $style['video_url'] && '' === $video_url ) {
			return new WP_Error( 'flaghoist_log_invalid_item', __( 'A video entry needs video[url].', 'flaghoist-log' ) );
		}
		$remote_id = (string) ( $item['remote_post_id'] ?? '' );
		if ( '' !== $remote_id ) {
			$existing = Remote_Ids::find( $network['network_key'], $remote_id );
			if ( $existing ) {
				return self::duplicate_error( $existing );
			}
		}
		$parent_id = (int) ( $item['parent_post_id'] ?? 0 );
		if ( $parent_id && Post_Type::NAME !== get_post_type( $parent_id ) ) {
			return new WP_Error( 'flaghoist_log_invalid_item', __( 'parent_post_id is not a log post.', 'flaghoist-log' ) );
		}

		$content       = wp_kses_post( (string) ( $item['content_html'] ?? '' ) );
		$reference_url = Urls::clean( $item['reference_url'] ?? '' );
		$quoted        = Quoted::sanitize( $item['quoted'] ?? array() );
		// A long-form network's own title, else a video's: one plain line, kept as typed ("Why <details> beats
		// JavaScript" keeps its word); esc_html() below makes it safe.
		$explicit = self::plain_line( $item['title'] ?? '' );
		if ( '' === $explicit ) {
			$explicit = self::plain_line( $item['video']['title'] ?? '' );
		}
		$title = Entry::make_title( $style, $content, $explicit, $video_url );
		if ( '' !== $reaction ) {
			// A reaction has no words of its own: its title is the timeline's sentence ("Liked a post by Jane Doe").
			$target = isset( $item['reaction_target'] ) && 'comment' === $item['reaction_target'] ? 'comment' : 'post';
			$title  = Reactions::sentence( $reaction, $quoted, $reference_url, $target );
		}
		if ( '' === $title && $quoted ) {
			// A bare repost: titled by the original.
			$title = Quoted::title_text( $quoted );
		}
		if ( '' === $title && '' !== $reference_url ) {
			// A reshare whose content could not be kept: titled by where it points.
			$title = Urls::host( $reference_url );
		}

		// Titles are plain text made from the post's words: stored escaped, since core's Post Title block prints a
		// title as it is and the words may hold a tag ("Use the <details> element", or a stranger's reposted text).
		$title   = esc_html( $title );
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'     => Post_Type::NAME,
					'post_status'   => $status,
					'post_title'    => $title,
					'post_name'     => Entry::make_slug( $network['network_key'], $date_gmt ),
					'post_content'  => $content,
					'post_parent'   => $parent_id,
					'post_date_gmt' => $date_gmt,
					'post_date'     => get_date_from_gmt( $date_gmt ),
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		update_post_meta( $post_id, Entry::META_ORIGIN, $origin );
		update_post_meta( $post_id, Entry::META_SENT_AT, $date_gmt );
		wp_set_object_terms( $post_id, array( $account['id'] ), Taxonomies::ACCOUNT, false );
		Entry::stamp_network_key( $post_id, $network['network_key'] );

		if ( '' !== $remote_id ) {
			update_post_meta( $post_id, Entry::META_REMOTE_ID, $remote_id );
			// The unique index decides, so two overlapping runs cannot both win.
			$holder = Remote_Ids::register( $post_id, $network['network_key'], $remote_id );
			if ( $holder !== $post_id ) {
				wp_delete_post( $post_id, true );
				return self::duplicate_error( $holder );
			}
		}
		$remote_url = Urls::clean( $item['remote_post_url'] ?? '' );
		if ( '' !== $remote_url ) {
			update_post_meta( $post_id, Entry::META_REMOTE_URL, $remote_url );
		}
		if ( '' !== $reference_url ) {
			update_post_meta( $post_id, Entry::META_REFERENCE_URL, $reference_url );
		}
		$local_id = sanitize_text_field( (string) ( $item['remote_local_id'] ?? '' ) );
		if ( '' !== $local_id ) {
			update_post_meta( $post_id, Entry::META_REMOTE_LOCAL_ID, $local_id );
		}
		$media_ids = Entry::attachment_ids( $item['media_ids'] ?? array() );
		if ( $media_ids ) {
			update_post_meta( $post_id, Entry::META_MEDIA_IDS, (string) wp_json_encode( $media_ids ) );
		}
		if ( $quoted ) {
			Quoted::write( $post_id, $quoted );
		}
		if ( '' !== $reaction ) {
			Reactions::set( $post_id, $reaction );
			if ( 'comment' === ( $item['reaction_target'] ?? '' ) ) {
				update_post_meta( $post_id, Reactions::TARGET_META, 'comment' );
			}
		}
		if ( ! empty( $item['link'] ) && is_array( $item['link'] ) ) {
			self::write_link( $post_id, $item['link'] );
		}
		if ( ! empty( $item['video'] ) && is_array( $item['video'] ) ) {
			self::write_video( $post_id, $item['video'] );
		}
		if ( ! empty( $item['stats_snapshot'] ) && is_array( $item['stats_snapshot'] ) ) {
			$stats = $item['stats_snapshot'];
			if ( ! isset( $stats['snapshot_date'] ) ) {
				$stats['snapshot_date'] = gmdate( 'Y-m-d' );
			}
			update_post_meta( $post_id, Entry::META_STATS, (string) wp_json_encode( $stats ) );
		}
		if ( isset( $item['audience'] ) && is_string( $item['audience'] ) && '' !== trim( $item['audience'] ) ) {
			update_post_meta( $post_id, Entry::META_AUDIENCE, sanitize_text_field( $item['audience'] ) );
		}
		if ( isset( $item['group'] ) && is_scalar( $item['group'] ) && '' !== (string) $item['group'] ) {
			update_post_meta( $post_id, Entry::META_GROUP, sanitize_text_field( (string) $item['group'] ) );
		}

		// Every picture has alt text: one copied from the original is kept, an empty one gets the default.
		Media_Alt::ensure_for_post( $post_id );
		Taxonomies::assign(
			$post_id,
			$kind,
			isset( $item['language'] ) ? (string) $item['language'] : null,
			array_map( 'strval', (array) ( $item['hashtags'] ?? array() ) )
		);
		self::changed();

		/**
		 * Fires after an archived entry was inserted. Nothing was sent anywhere.
		 *
		 * @param int                  $post_id The new entry's id.
		 * @param array<string, mixed> $item    The item as given.
		 * @param array<string, mixed> $account The account.
		 */
		do_action( 'flaghoist_log_archived_post_inserted', $post_id, $item, $account );
		return $post_id;
	}

	/**
	 * Reads published_gmt strictly (ISO 8601; no offset means UTC; impossible and future dates refused).
	 *
	 * @param mixed $raw Date.
	 * @return string|WP_Error `Y-m-d H:i:s` UTC.
	 */
	public static function parse_date( $raw ) {
		$raw = is_string( $raw ) ? trim( $raw ) : '';
		// Strict on purpose: PHP's parser reads "" as now and "yesterday" as a date.
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}(:?\d{2})?)?$/i', $raw ) ) {
			return new WP_Error( 'flaghoist_log_invalid_date', __( 'published_gmt must be an ISO 8601 date, for example 2014-05-10T12:30:00Z.', 'flaghoist-log' ) );
		}
		try {
			$date = new DateTimeImmutable( $raw, new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return new WP_Error( 'flaghoist_log_invalid_date', __( 'published_gmt is not a valid date.', 'flaghoist-log' ) );
		}
		$errors = DateTimeImmutable::getLastErrors();
		if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return new WP_Error( 'flaghoist_log_invalid_date', __( 'published_gmt is not a real calendar date.', 'flaghoist-log' ) );
		}
		$date = $date->setTimezone( new DateTimeZone( 'UTC' ) );
		if ( $date->getTimestamp() > time() + 300 ) {
			return new WP_Error( 'flaghoist_log_invalid_date', __( 'published_gmt is in the future.', 'flaghoist-log' ) );
		}
		return $date->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A title as one plain line: invalid UTF-8 and control characters dropped, whitespace collapsed. Nothing that looks
	 * like a tag is removed (the caller escapes it).
	 *
	 * @param mixed $raw Text.
	 * @return string
	 */
	private static function plain_line( $raw ): string {
		$text = wp_check_invalid_utf8( is_scalar( $raw ) ? (string) $raw : '', true );
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $text );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * The duplicate error.
	 *
	 * @param int $existing_id The entry that holds the platform id.
	 * @return WP_Error
	 */
	private static function duplicate_error( int $existing_id ): WP_Error {
		return new WP_Error( 'flaghoist_log_duplicate', __( 'A post with that network and platform id is already on the timeline.', 'flaghoist-log' ), array( 'existing_id' => $existing_id ) );
	}

	/**
	 * Later changes to an archived entry: only UPDATABLE fields; entries other plugins wrote are refused.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $fields  Fields.
	 * @return true|WP_Error
	 */
	public static function update( int $post_id, $fields ) {
		if ( $post_id < 1 || Post_Type::NAME !== get_post_type( $post_id ) ) {
			return new WP_Error( 'flaghoist_log_not_found', __( 'That is not a log post.', 'flaghoist-log' ) );
		}
		if ( ! Entry::is_archived( $post_id ) ) {
			return new WP_Error( 'flaghoist_log_not_archived', __( 'Only entries that were logged, imported or sent with Flaghoist Outbound can be changed through the archive API.', 'flaghoist-log' ) );
		}
		if ( ! is_array( $fields ) ) {
			return new WP_Error( 'flaghoist_log_invalid_item', __( 'fields must be an array.', 'flaghoist-log' ) );
		}
		$unknown = array_diff( array_keys( $fields ), self::UPDATABLE );
		if ( $unknown ) {
			return new WP_Error(
				'flaghoist_log_invalid_field',
				sprintf(
					/* translators: %s: comma-separated field names. */
					__( 'These fields cannot be updated: %s.', 'flaghoist-log' ),
					implode( ', ', array_map( 'sanitize_key', array_map( 'strval', $unknown ) ) )
				)
			);
		}
		if ( isset( $fields['status'] ) && ! in_array( $fields['status'], self::STATUSES, true ) ) {
			return new WP_Error( 'flaghoist_log_invalid_item', __( 'status must be publish, private or draft.', 'flaghoist-log' ) );
		}
		$style     = Content_Styles::for_network( Entry::network( $post_id ) );
		$post_data = array( 'ID' => $post_id );
		if ( array_key_exists( 'content_html', $fields ) ) {
			$content                   = wp_kses_post( (string) $fields['content_html'] );
			$post_data['post_content'] = $content;
			$post_data['post_title']   = esc_html( Entry::make_title( $style, $content, '', (string) get_post_meta( $post_id, Entry::META_VIDEO_URL, true ) ) );
		}
		if ( isset( $fields['status'] ) ) {
			$post_data['post_status'] = $fields['status'];
		}
		if ( count( $post_data ) > 1 ) {
			$result = wp_update_post( wp_slash( $post_data ), true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		if ( array_key_exists( 'media_ids', $fields ) ) {
			$media_ids = Entry::attachment_ids( $fields['media_ids'] );
			if ( $media_ids ) {
				update_post_meta( $post_id, Entry::META_MEDIA_IDS, (string) wp_json_encode( $media_ids ) );
			} else {
				delete_post_meta( $post_id, Entry::META_MEDIA_IDS );
			}
		}
		if ( array_key_exists( 'link', $fields ) ) {
			self::write_link( $post_id, $fields['link'] );
		}
		if ( array_key_exists( 'video', $fields ) ) {
			self::write_video( $post_id, $fields['video'] );
		}
		if ( array_key_exists( 'remote_post_url', $fields ) ) {
			$url = Urls::clean( $fields['remote_post_url'] );
			if ( '' !== $url ) {
				update_post_meta( $post_id, Entry::META_REMOTE_URL, $url );
			} else {
				delete_post_meta( $post_id, Entry::META_REMOTE_URL );
			}
		}
		if ( array_key_exists( 'audience', $fields ) ) {
			$note = is_string( $fields['audience'] ) ? sanitize_text_field( $fields['audience'] ) : '';
			if ( '' !== $note ) {
				update_post_meta( $post_id, Entry::META_AUDIENCE, $note );
			} else {
				delete_post_meta( $post_id, Entry::META_AUDIENCE );
			}
		}
		if ( array_key_exists( 'quoted', $fields ) ) {
			Quoted::write( $post_id, $fields['quoted'] );
			// An entry with no words of its own (a bare repost, a reaction) is titled by what it points at, as on insert.
			if ( '' === Entry::html_to_text( (string) get_post_field( 'post_content', $post_id ) ) ) {
				$quoted    = Quoted::read( $post_id );
				$reference = (string) get_post_meta( $post_id, Entry::META_REFERENCE_URL, true );
				$title     = esc_html(
					Reactions::KIND === Taxonomies::get_kind( $post_id )
						? Reactions::sentence( Reactions::get( $post_id ), $quoted, $reference, Reactions::target( $post_id ) )
						: Quoted::title_text( $quoted )
				);
				if ( '' !== $title && get_post_field( 'post_title', $post_id ) !== $title ) {
					wp_update_post(
						wp_slash(
							array(
								'ID'         => $post_id,
								'post_title' => $title,
							)
						)
					);
				}
			}
		}//end if
		Media_Alt::ensure_for_post( $post_id );
		self::changed();
		return true;
	}

	/**
	 * Writes (or with an empty value removes) the link card.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $link    { url, title, description, image_id }.
	 * @return void
	 */
	public static function write_link( int $post_id, $link ): void {
		if ( $post_id < 1 ) {
			return;
		}
		$url = is_array( $link ) ? Urls::clean( $link['url'] ?? '' ) : '';
		if ( '' === $url ) {
			foreach ( array( Entry::META_LINK_URL, Entry::META_LINK_TITLE, Entry::META_LINK_DESCRIPTION, Entry::META_LINK_IMAGE_ID ) as $key ) {
				delete_post_meta( $post_id, $key );
			}
			return;
		}
		update_post_meta( $post_id, Entry::META_LINK_URL, $url );
		update_post_meta( $post_id, Entry::META_LINK_TITLE, sanitize_text_field( (string) ( $link['title'] ?? '' ) ) );
		update_post_meta( $post_id, Entry::META_LINK_DESCRIPTION, sanitize_text_field( (string) ( $link['description'] ?? '' ) ) );
		$image = (int) ( $link['image_id'] ?? 0 );
		if ( $image > 0 && 'attachment' === get_post_type( $image ) ) {
			update_post_meta( $post_id, Entry::META_LINK_IMAGE_ID, $image );
		} else {
			delete_post_meta( $post_id, Entry::META_LINK_IMAGE_ID );
		}
	}

	/**
	 * Writes (or with an empty value removes) the video fields. The thumbnail is an address only, never copied.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $video   { url, thumbnail_url }.
	 * @return void
	 */
	public static function write_video( int $post_id, $video ): void {
		if ( $post_id < 1 ) {
			return;
		}
		$url = is_array( $video ) ? Urls::clean( $video['url'] ?? '' ) : '';
		if ( '' === $url ) {
			delete_post_meta( $post_id, Entry::META_VIDEO_URL );
			delete_post_meta( $post_id, Entry::META_VIDEO_THUMBNAIL );
			return;
		}
		update_post_meta( $post_id, Entry::META_VIDEO_URL, $url );
		$thumbnail = Urls::clean( $video['thumbnail_url'] ?? '' );
		if ( '' !== $thumbnail ) {
			update_post_meta( $post_id, Entry::META_VIDEO_THUMBNAIL, $thumbnail );
		} else {
			delete_post_meta( $post_id, Entry::META_VIDEO_THUMBNAIL );
		}
	}
}
