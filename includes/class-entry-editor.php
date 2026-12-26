<?php
/**
 * A timeline entry's details in the block editor's sidebar (src/admin/entry-editor/): where it was posted (account,
 * kind, language, address and id on the platform, previous post of a thread, counts), its link card and video, its
 * pictures and their alt text, the post it answers, quotes or reposts (and the copy kept of it), and its reaction. The
 * text, title, date and status are the editor's own; hashtags and languages have their own panels.
 *
 * Data: one REST field, FIELD, in the `edit` context only, for site administrators (`manage_options`): the account, the
 * platform id and the copy of other people's posts are not public REST data. A save is checked BEFORE anything is
 * written (`rest_pre_insert_flaghoist_log_post`): an unknown account, kind or reaction, a platform id another entry
 * holds on that network, a previous post that would make the thread loop, an invalid address or date refuse the whole
 * save with the reasons, and nothing changes. Everything is written through the same helpers as the archive API, so
 * the duplicate index, the terms and the search text of the copy stay right.
 *
 * Also hooks Audience::on_status_change() (any way back from Private to Published releases the audience note): it
 * must run on REST saves, where Admin is not loaded.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The entry's sidebar panels: REST field, checks, saving, script.
 */
final class Entry_Editor {

	/** The REST field. */
	public const FIELD = 'flaghoist_log_entry';

	/** Script handle. */
	public const HANDLE = 'flaghoist-log-entry-editor';

	/** Longest thread walked when looking for a loop. */
	private const MAX_DEPTH = 500;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_field' ) );
		add_filter( 'rest_pre_insert_' . Post_Type::NAME, array( __CLASS__, 'check' ), 10, 2 );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue' ) );
		add_action( 'add_meta_boxes_' . Post_Type::NAME, array( __CLASS__, 'remove_custom_fields_box' ) );
		add_action( 'transition_post_status', array( Audience::class, 'on_status_change' ), 10, 3 );
	}

	/**
	 * Whether the panels apply to an entry.
	 *
	 * @param WP_Post|null $post The entry.
	 * @return bool
	 */
	public static function applies( ?WP_Post $post ): bool {
		$applies = $post instanceof WP_Post && Post_Type::NAME === $post->post_type && 'auto-draft' !== $post->post_status;
		/**
		 * Filters whether the timeline's sidebar panels edit an entry (a publisher edits its unsent posts in its own
		 * screen).
		 *
		 * @param bool         $applies Whether they do.
		 * @param WP_Post|null $post    The entry.
		 */
		return (bool) apply_filters( 'flaghoist_log_entry_editor_applies', $applies, $post );
	}

	/**
	 * The "Custom fields" box exists only because the post type supports custom fields (for its public REST meta):
	 * every value it would show is in the panels.
	 *
	 * @return void
	 */
	public static function remove_custom_fields_box(): void {
		remove_meta_box( 'postcustom', Post_Type::NAME, 'normal' );
	}

	/**
	 * Registers the REST field.
	 *
	 * @return void
	 */
	public static function register_field(): void {
		register_rest_field(
			Post_Type::NAME,
			self::FIELD,
			array(
				'get_callback'    => array( __CLASS__, 'get_value' ),
				'update_callback' => array( __CLASS__, 'update_value' ),
				'schema'          => array(
					'description' => __( 'The details of a log post (edit context, site administrators only).', 'flaghoist-log' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'edit' ),
				),
			)
		);
	}

	// Reading.

	/**
	 * The field's value: everything the panels show.
	 *
	 * @param array<string, mixed> $data The entry as REST data (`id`).
	 * @return array<string, mixed>|null Null when the user may not see it, or the panels do not apply.
	 */
	public static function get_value( $data ): ?array {
		$post_id = (int) ( $data['id'] ?? 0 );
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post instanceof WP_Post || ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $post_id ) || ! self::applies( $post ) ) {
			return null;
		}
		$stats  = json_decode( (string) get_post_meta( $post_id, Entry::META_STATS, true ), true );
		$stats  = is_array( $stats ) ? $stats : array();
		$quoted = Quoted::read( $post_id );
		$when   = '';
		if ( ! empty( $quoted['published_gmt'] ) ) {
			$time = strtotime( (string) $quoted['published_gmt'] );
			$when = $time ? wp_date( 'Y-m-d\TH:i:s', $time ) : '';
		}
		$q_link   = is_array( $quoted['link'] ?? null ) ? $quoted['link'] : array();
		$media    = Entry::media_ids( $post_id );
		$q_images = array_values( array_map( 'intval', (array) ( $quoted['image_ids'] ?? array() ) ) );
		$alts     = array();
		foreach ( array_merge( $media, $q_images ) as $id ) {
			$alts[ (string) $id ] = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		}
		$stat      = static fn( string $key ): ?int => isset( $stats[ $key ] ) ? (int) $stats[ $key ] : null;
		$parent    = $post->post_parent ? get_post( $post->post_parent ) : null;
		$origin    = Entry::origin( $post_id );
		$q         = static fn( string $key ): string => isset( $quoted[ $key ] ) && is_scalar( $quoted[ $key ] ) ? (string) $quoted[ $key ] : '';
		$reference = (string) get_post_meta( $post_id, Entry::META_REFERENCE_URL, true );

		return array(
			'account_id'          => Taxonomies::account_id( $post_id ),
			'kind'                => Taxonomies::get_kind( $post_id ),
			'language'            => Taxonomies::get_language( $post_id ),
			'remote_post_url'     => (string) get_post_meta( $post_id, Entry::META_REMOTE_URL, true ),
			'remote_post_id'      => (string) get_post_meta( $post_id, Entry::META_REMOTE_ID, true ),
			'parent_id'           => (int) $post->post_parent,
			'parent_title'        => $parent instanceof WP_Post ? wp_trim_words( $parent->post_title, 12 ) : '',
			'stats'               => array(
				'likes'   => $stat( 'likes' ),
				'reposts' => $stat( 'reposts' ),
				'replies' => $stat( 'replies' ),
			),
			'origin'              => $origin,
			'origin_label'        => Entry::origin_label( $origin ),
			'link'                => array(
				'url'         => (string) get_post_meta( $post_id, Entry::META_LINK_URL, true ),
				'title'       => (string) get_post_meta( $post_id, Entry::META_LINK_TITLE, true ),
				'description' => (string) get_post_meta( $post_id, Entry::META_LINK_DESCRIPTION, true ),
				'image_id'    => (int) get_post_meta( $post_id, Entry::META_LINK_IMAGE_ID, true ),
			),
			'video_url'           => (string) get_post_meta( $post_id, Entry::META_VIDEO_URL, true ),
			'video_thumbnail_url' => (string) get_post_meta( $post_id, Entry::META_VIDEO_THUMBNAIL, true ),
			'media_ids'           => $media,
			'alts'                => (object) $alts,
			// The timeline's own fallback (Blocks::reference_url()): an importer may give only the copy's address.
			'reference_url'       => '' !== $reference ? $reference : $q( 'url' ),
			'reaction'            => Reactions::get( $post_id ),
			'reaction_target'     => Reactions::target( $post_id ),
			'quoted'              => array(
				'unavailable'   => ! empty( $quoted['unavailable'] ),
				'author_name'   => $q( 'author_name' ),
				'author_handle' => $q( 'author_handle' ),
				'author_url'    => $q( 'author_url' ),
				'published'     => $when,
				'text'          => Post_Fetcher::html_to_text( $q( 'content_html' ) ),
				'image_ids'     => $q_images,
				'link'          => array(
					'url'         => (string) ( $q_link['url'] ?? '' ),
					'title'       => (string) ( $q_link['title'] ?? '' ),
					'description' => (string) ( $q_link['description'] ?? '' ),
					'image_id'    => (int) ( $q_link['image_id'] ?? 0 ),
				),
			),
		);
	}

	// Checking, before anything is written.

	/**
	 * A string of the submitted value.
	 *
	 * @param array<string, mixed> $in  Submitted value.
	 * @param string               $key Key.
	 * @return string
	 */
	private static function str( array $in, string $key ): string {
		return isset( $in[ $key ] ) && is_scalar( $in[ $key ] ) ? trim( (string) $in[ $key ] ) : '';
	}

	/**
	 * A nested array of the submitted value.
	 *
	 * @param array<string, mixed> $in  Submitted value.
	 * @param string               $key Key.
	 * @return array<string, mixed>
	 */
	private static function arr( array $in, string $key ): array {
		return isset( $in[ $key ] ) && is_array( $in[ $key ] ) ? $in[ $key ] : array();
	}

	/**
	 * The problems a submitted value would cause, in words. Only the keys given are checked.
	 *
	 * @param int                  $post_id Entry id (0 for a new one).
	 * @param array<string, mixed> $in      Submitted value.
	 * @return list<string>
	 */
	public static function problems( int $post_id, array $in ): array {
		$problems = array();

		// The account, and with it the network the platform id belongs to.
		$network_key = $post_id ? (string) get_post_meta( $post_id, Entry::META_NETWORK_KEY, true ) : '';
		if ( isset( $in['account_id'] ) ) {
			$account = Accounts::get( (int) $in['account_id'] );
			if ( (int) $in['account_id'] && ! $account ) {
				$problems[] = __( 'That account does not exist.', 'flaghoist-log' );
			} elseif ( $account ) {
				$network_key = (string) $account['network_key'];
			}
		}
		$kind = self::str( $in, 'kind' );
		if ( '' !== $kind && ! Taxonomies::is_valid_kind( $kind ) ) {
			$problems[] = __( 'That kind is not registered.', 'flaghoist-log' );
		}
		$reaction = self::str( $in, 'reaction' );
		if ( Reactions::KIND === $kind && '' !== $reaction && ! Reactions::is_valid( $reaction ) ) {
			$problems[] = __( 'That reaction is not registered.', 'flaghoist-log' );
		}
		$remote = sanitize_text_field( self::str( $in, 'remote_post_id' ) );
		if ( '' !== $remote ) {
			$holder = Remote_Ids::find( $network_key, $remote );
			if ( $holder && $holder !== $post_id ) {
				$problems[] = __( 'Another entry already has that platform id on this network.', 'flaghoist-log' );
			}
		}

		// The previous post of a thread: another timeline entry that does not continue this one.
		$parent_id = (int) ( $in['parent_id'] ?? 0 );
		if ( $parent_id > 0 && ( ! $post_id || (int) get_post_field( 'post_parent', $post_id ) !== $parent_id ) && ! self::valid_parent( $post_id, $parent_id ) ) {
			$problems[] = __( 'That is not a valid previous post: it must be another log post that does not continue this one.', 'flaghoist-log' );
		}

		// Addresses: an address that cannot be stored is refused rather than silently dropped.
		$addresses = array(
			'remote_post_url' => __( 'The address on the platform is not a valid web address.', 'flaghoist-log' ),
			'reference_url'   => __( 'The address of the post it answers, quotes or reposts is not a valid web address.', 'flaghoist-log' ),
			'video_url'       => __( 'The video address is not a valid web address.', 'flaghoist-log' ),
		);
		foreach ( $addresses as $key => $message ) {
			$value = self::str( $in, $key );
			if ( '' !== $value && '' === Urls::clean( $value ) ) {
				$problems[] = $message;
			}
		}
		$link = self::str( self::arr( $in, 'link' ), 'url' );
		if ( '' !== $link && '' === Urls::clean( $link ) ) {
			$problems[] = __( 'The link card address is not a valid web address.', 'flaghoist-log' );
		}

		// The date of the original post.
		$published = self::str( self::arr( $in, 'quoted' ), 'published' );
		if ( '' !== $published && null === self::local_to_gmt( $published ) ) {
			$problems[] = __( 'The date of the original post is not valid.', 'flaghoist-log' );
		}

		return $problems;
	}

	/**
	 * Whether an entry may continue another: a timeline entry, not itself, and not one of its own followers.
	 *
	 * @param int $post_id   Entry (0 for a new one).
	 * @param int $parent_id Wanted previous post.
	 * @return bool
	 */
	public static function valid_parent( int $post_id, int $parent_id ): bool {
		if ( $parent_id === $post_id || Post_Type::NAME !== get_post_type( $parent_id ) ) {
			return false;
		}
		$seen = array( $parent_id => true );
		for ( $up = (int) get_post_field( 'post_parent', $parent_id ), $depth = 0; $up > 0 && $depth < self::MAX_DEPTH; $up = (int) get_post_field( 'post_parent', $up ), ++$depth ) {
			if ( $up === $post_id || isset( $seen[ $up ] ) ) {
				return false;
			}
			$seen[ $up ] = true;
		}
		return true;
	}

	/**
	 * A date typed in the site's time zone (`Y-m-dTH:i[:s]`) as ISO 8601 UTC, or null when it is not one.
	 *
	 * @param string $local Date.
	 * @return string|null
	 */
	private static function local_to_gmt( string $local ): ?string {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $local ) ) {
			return null;
		}
		$date = date_create_immutable( $local, wp_timezone() );
		if ( ! $date ) {
			return null;
		}
		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Refuses a save whose details are not valid, before WordPress writes anything.
	 *
	 * @param \stdClass|WP_Error $prepared The entry about to be saved.
	 * @param WP_REST_Request    $request  The request.
	 * @return \stdClass|WP_Error
	 */
	public static function check( $prepared, $request ) {
		if ( is_wp_error( $prepared ) || ! $request instanceof WP_REST_Request ) {
			return $prepared;
		}
		$in = $request->get_param( self::FIELD );
		if ( ! is_array( $in ) ) {
			return $prepared;
		}
		$post_id = (int) ( $prepared->ID ?? 0 );
		if ( $post_id && ! self::applies( get_post( $post_id ) ) ) {
			return $prepared;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Nothing was saved: only site administrators can change where a log post was posted.', 'flaghoist-log' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$problems = self::problems( $post_id, $in );
		if ( $problems ) {
			return new WP_Error(
				'flaghoist_log_entry_invalid',
				/* translators: %s: the problems found, one or more sentences. */
				sprintf( __( 'Nothing was saved. %s', 'flaghoist-log' ), implode( ' ', $problems ) ),
				array( 'status' => 400 )
			);
		}
		return $prepared;
	}

	// Saving.

	/**
	 * Writes the field, after check() let the save through.
	 *
	 * @param mixed   $value The submitted value.
	 * @param WP_Post $post  The saved entry.
	 * @return true|WP_Error
	 */
	public static function update_value( $value, $post ) {
		if ( ! is_array( $value ) || ! $post instanceof WP_Post || ! self::applies( $post ) ) {
			return true;
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You cannot change where this log post was posted.', 'flaghoist-log' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$problems = self::problems( (int) $post->ID, $value );
		if ( $problems ) {
			return new WP_Error( 'flaghoist_log_entry_invalid', implode( ' ', $problems ), array( 'status' => 400 ) );
		}
		return self::save( (int) $post->ID, $value );
	}

	/**
	 * Saves the details (problems() found none). Only the keys given are written.
	 *
	 * @param int                  $post_id Entry id.
	 * @param array<string, mixed> $in      The details, shaped as get_value() returns them.
	 * @return true|WP_Error
	 */
	public static function save( int $post_id, array $in ) {
		if ( $post_id < 1 ) {
			return new WP_Error( 'flaghoist_log_not_found', __( 'That is not a log post.', 'flaghoist-log' ) );
		}
		$old_key    = (string) get_post_meta( $post_id, Entry::META_NETWORK_KEY, true );
		$old_remote = (string) get_post_meta( $post_id, Entry::META_REMOTE_ID, true );

		// Account (and with it the network, project and network key), then the kind and the other terms.
		$account_id = (int) ( $in['account_id'] ?? 0 );
		if ( $account_id && Accounts::get( $account_id ) && Taxonomies::account_id( $post_id ) !== $account_id ) {
			Taxonomies::set_account( $post_id, $account_id );
		}
		$kind = self::str( $in, 'kind' );
		Taxonomies::assign( $post_id, Taxonomies::is_valid_kind( $kind ) ? $kind : null );

		// The platform's id: the duplicate index follows it (and the network key).
		$result = true;
		if ( array_key_exists( 'remote_post_id', $in ) ) {
			$new_remote = sanitize_text_field( self::str( $in, 'remote_post_id' ) );
			$new_key    = (string) get_post_meta( $post_id, Entry::META_NETWORK_KEY, true );
			if ( $new_remote !== $old_remote || $new_key !== $old_key ) {
				Remote_Ids::forget_post( $post_id );
				self::write_meta( $post_id, Entry::META_REMOTE_ID, $new_remote );
				$holder = Remote_Ids::sync_post( $post_id );
				if ( $holder && $holder !== $post_id ) {
					// Another save took it between the check and now.
					delete_post_meta( $post_id, Entry::META_REMOTE_ID );
					$result = new WP_Error( 'flaghoist_log_duplicate', __( 'Another entry took that platform id while this one was saved: it was not kept.', 'flaghoist-log' ), array( 'status' => 409 ) );
				}
			}
		}

		if ( array_key_exists( 'language', $in ) ) {
			$language = self::str( $in, 'language' );
			if ( '' === $language ) {
				wp_set_object_terms( $post_id, array(), Taxonomies::LANGUAGE, false );
			} else {
				Taxonomies::set_language( $post_id, $language );
			}
		}

		foreach ( array(
			'remote_post_url' => Entry::META_REMOTE_URL,
			'reference_url'   => Entry::META_REFERENCE_URL,
		) as $key => $meta ) {
			if ( array_key_exists( $key, $in ) ) {
				self::write_meta( $post_id, $meta, Urls::clean( self::str( $in, $key ) ) );
			}
		}

		if ( array_key_exists( 'link', $in ) ) {
			$link = self::arr( $in, 'link' );
			Archive_Api::write_link(
				$post_id,
				array(
					'url'         => self::str( $link, 'url' ),
					'title'       => self::str( $link, 'title' ),
					'description' => sanitize_textarea_field( self::str( $link, 'description' ) ),
					'image_id'    => (int) ( $link['image_id'] ?? 0 ),
				)
			);
		}
		if ( array_key_exists( 'video_url', $in ) ) {
			Archive_Api::write_video(
				$post_id,
				array(
					'url'           => self::str( $in, 'video_url' ),
					'thumbnail_url' => self::str( $in, 'video_thumbnail_url' ),
				)
			);
		}

		// Pictures and their alt text (saved on the picture itself).
		$alts = self::arr( $in, 'alts' );
		if ( array_key_exists( 'media_ids', $in ) ) {
			$media = Entry::attachment_ids( self::arr( $in, 'media_ids' ) );
			if ( $media ) {
				update_post_meta( $post_id, Entry::META_MEDIA_IDS, (string) wp_json_encode( $media ) );
			} else {
				delete_post_meta( $post_id, Entry::META_MEDIA_IDS );
			}
			self::save_alts( $alts, $media );
		}

		if ( array_key_exists( 'stats', $in ) ) {
			self::save_stats( $post_id, self::arr( $in, 'stats' ) );
		}

		if ( Reactions::KIND === Taxonomies::get_kind( $post_id ) && array_key_exists( 'reaction', $in ) ) {
			Reactions::set( $post_id, self::str( $in, 'reaction' ) );
			if ( 'comment' === self::str( $in, 'reaction_target' ) ) {
				update_post_meta( $post_id, Reactions::TARGET_META, 'comment' );
			} else {
				delete_post_meta( $post_id, Reactions::TARGET_META );
			}
		}

		if ( array_key_exists( 'quoted', $in ) ) {
			self::save_quoted( $post_id, self::arr( $in, 'quoted' ), self::str( $in, 'reference_url' ), $alts );
		}

		// The previous post of a thread (post_parent), written straight to the column: wp_update_post() from a save would loop.
		if ( array_key_exists( 'parent_id', $in ) ) {
			self::save_parent( $post_id, max( 0, (int) $in['parent_id'] ) );
		}

		Media_Alt::ensure_for_post( $post_id );
		Archive_Api::changed();
		return $result;
	}

	/**
	 * Saves the counts: given ones replace, empty ones are removed.
	 *
	 * @param int                  $post_id Entry id.
	 * @param array<string, mixed> $given   likes, reposts, replies.
	 * @return void
	 * @phpstan-param positive-int $post_id
	 */
	private static function save_stats( int $post_id, array $given ): void {
		$stats = json_decode( (string) get_post_meta( $post_id, Entry::META_STATS, true ), true );
		$stats = is_array( $stats ) ? $stats : array();
		foreach ( array( 'likes', 'reposts', 'replies' ) as $key ) {
			if ( ! array_key_exists( $key, $given ) ) {
				continue;
			}
			if ( null === $given[ $key ] || '' === $given[ $key ] || ! is_numeric( $given[ $key ] ) ) {
				unset( $stats[ $key ] );
			} else {
				$stats[ $key ] = max( 0, (int) $given[ $key ] );
			}
		}
		$counts = array_intersect_key( $stats, array_flip( array( 'likes', 'reposts', 'replies' ) ) );
		if ( $counts ) {
			update_post_meta( $post_id, Entry::META_STATS, (string) wp_json_encode( $stats ) );
		} else {
			delete_post_meta( $post_id, Entry::META_STATS );
		}
	}

	/**
	 * Saves the copy of the original post. Its text left as it is keeps its links and formatting; a changed text is
	 * rebuilt from the plain text.
	 *
	 * @param int                  $post_id   Entry id.
	 * @param array<string, mixed> $q         The copy, as get_value() shows it.
	 * @param string               $reference Address of the original.
	 * @param array<string, mixed> $alts      Alt texts by attachment id.
	 * @return void
	 * @phpstan-param positive-int $post_id
	 */
	private static function save_quoted( int $post_id, array $q, string $reference, array $alts ): void {
		$current = Quoted::read( $post_id );
		$html    = (string) ( $current['content_html'] ?? '' );
		$text    = self::str( $q, 'text' );
		// The same reading as get_value() (paragraphs end with a blank line): an unchanged text keeps its markup.
		$same   = trim( str_replace( "\r\n", "\n", $text ) ) === trim( str_replace( "\r\n", "\n", Post_Fetcher::html_to_text( $html ) ) );
		$images = Entry::attachment_ids( self::arr( $q, 'image_ids' ) );
		self::save_alts( $alts, $images );
		$copy   = array(
			'unavailable'   => ! empty( $q['unavailable'] ),
			'url'           => $reference,
			'author_name'   => self::str( $q, 'author_name' ),
			'author_handle' => self::str( $q, 'author_handle' ),
			'author_url'    => self::str( $q, 'author_url' ),
			'published_gmt' => (string) self::local_to_gmt( self::str( $q, 'published' ) ),
			'content_html'  => $same ? $html : Post_Fetcher::text_to_blocks( $text ),
			'image_ids'     => $images,
		);
		$q_link = self::arr( $q, 'link' );
		if ( '' !== self::str( $q_link, 'url' ) ) {
			$copy['link'] = array(
				'url'         => self::str( $q_link, 'url' ),
				'title'       => self::str( $q_link, 'title' ),
				'description' => self::str( $q_link, 'description' ),
				'image_id'    => (int) ( $q_link['image_id'] ?? 0 ),
			);
		}
		Quoted::write( $post_id, $copy );
	}

	/**
	 * Sets a meta, or removes it when the value is empty.
	 *
	 * @param int    $post_id Entry id.
	 * @param string $key     Meta key.
	 * @param string $value   Value.
	 * @return void
	 * @phpstan-param positive-int $post_id
	 */
	private static function write_meta( int $post_id, string $key, string $value ): void {
		if ( '' === $value ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		}
	}

	/**
	 * Saves the alt texts of the entry's pictures the user may edit.
	 *
	 * @param array<string, mixed> $alts Attachment id → text, as submitted.
	 * @param array<int, int>      $ids  The pictures of the entry.
	 * @return void
	 */
	private static function save_alts( array $alts, array $ids ): void {
		foreach ( $ids as $id ) {
			$key = (string) $id;
			if ( isset( $alts[ $key ] ) && is_string( $alts[ $key ] ) && current_user_can( 'edit_post', $id ) ) {
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $alts[ $key ] ) ) );
			}
		}
	}

	/**
	 * Sets the previous post of a thread (problems() refused itself, another post type and a loop).
	 *
	 * @param int $post_id   Entry id.
	 * @param int $parent_id Wanted parent, 0 for none.
	 * @return void
	 */
	private static function save_parent( int $post_id, int $parent_id ): void {
		global $wpdb;
		if ( (int) get_post_field( 'post_parent', $post_id ) === $parent_id ) {
			return;
		}
		$wpdb->update( $wpdb->posts, array( 'post_parent' => $parent_id ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one column, no save hooks wanted (this runs during a save); the cache is cleared right after.
		clean_post_cache( $post_id );
	}

	// The script.

	/**
	 * Every account, retired ones last, for the account selects (the entry's sidebar, Log a post):
	 * "Project: Network: Account (@handle)".
	 *
	 * @return list<array{value: int, label: string}>
	 */
	public static function account_options(): array {
		$projects = array();
		foreach ( Workspaces::get_all() as $project ) {
			$projects[ $project['id'] ] = $project['name'];
		}
		$out = array( array(), array() );
		foreach ( Accounts::get_all() as $account ) {
			$parts = array_values( array_filter( array( $projects[ $account['workspace_id'] ] ?? '', $account['network_label'], $account['label'] ) ) );
			$label = (string) array_shift( $parts );
			foreach ( $parts as $part ) {
				/* translators: 1: a project or network name, 2: what belongs to it (network, account). */
				$label = sprintf( _x( '%1$s: %2$s', 'project, network and account', 'flaghoist-log' ), $label, $part );
			}
			$handle = Accounts::display_name( $account );
			if ( str_starts_with( $handle, '@' ) ) {
				/* translators: 1: account name, 2: its handle (@name). */
				$label = sprintf( _x( '%1$s (%2$s)', 'account and handle', 'flaghoist-log' ), $label, $handle );
			}
			if ( $account['retired'] ) {
				/* translators: %s: account name. */
				$label = sprintf( __( '%s (retired)', 'flaghoist-log' ), $label );
			}
			$out[ $account['retired'] ? 1 : 0 ][] = array(
				'value' => $account['id'],
				'label' => $label,
			);
		}//end foreach
		// Accounts in use first, retired ones last.
		return array_merge( $out[0], $out[1] );
	}

	/**
	 * Loads the panels in the block editor of a timeline entry, for site administrators, with the choices they offer.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || Post_Type::NAME !== $screen->post_type || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$asset = Admin::asset( 'entry-editor' );
		if ( ! is_readable( FLAGHOIST_LOG_DIR . '/build/admin/entry-editor.js' ) ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'build/admin/entry-editor.js', FLAGHOIST_LOG_FILE ), $asset['dependencies'], $asset['version'], array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'flaghoist-log', FLAGHOIST_LOG_DIR . '/languages' );
		$languages = get_terms(
			array(
				'taxonomy'   => Taxonomies::LANGUAGE,
				'hide_empty' => false,
			)
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.flaghoistLogEntry = ' . wp_json_encode(
				array(
					'accounts'  => self::account_options(),
					'kinds'     => Admin::options( Taxonomies::get_kinds() ),
					'reactions' => Admin::reaction_options(),
					'languages' => is_array( $languages ) ? array_values( array_map( static fn( WP_Term $term ): string => $term->slug, array_filter( $languages, static fn( $term ): bool => $term instanceof WP_Term ) ) ) : array(),
				)
			) . ';',
			'before'
		);
		if ( is_readable( FLAGHOIST_LOG_DIR . '/build/admin/entry-editor.css' ) ) {
			wp_enqueue_style( self::HANDLE, plugins_url( 'build/admin/entry-editor.css', FLAGHOIST_LOG_FILE ), array( 'wp-components' ), $asset['version'] );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
	}
}
