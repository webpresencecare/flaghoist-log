<?php
/**
 * A timeline entry: the names of its stored fields, and how its title, address and plain text are made.
 *
 * Every entry is one `flaghoist_log_post`. Its account is a term of the private account taxonomy (Taxonomies::ACCOUNT);
 * its other fields are the post meta below.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_HTML_Tag_Processor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Field names and helpers.
 */
final class Entry {

	/** How it got onto the timeline: `logged`, `import`, or another plugin's word (a publisher). */
	public const META_ORIGIN = '_flaghoist_log_origin';

	/** The network's key, copied from the account (for the duplicate index). */
	public const META_NETWORK_KEY = '_flaghoist_log_network_key';

	/** The platform's id (AT URI, ActivityPub object URI, X id, LinkedIn URN, Facebook id or a hash, video id). */
	public const META_REMOTE_ID = '_flaghoist_log_remote_id';

	/** A second, server-local id when a protocol needs one (Mastodon's numeric status id). */
	public const META_REMOTE_LOCAL_ID = '_flaghoist_log_remote_local_id';

	/** The post's address on its platform (public in REST). */
	public const META_REMOTE_URL = '_flaghoist_log_remote_url';

	/** Reply, quote, repost, reaction: the other post's address. */
	public const META_REFERENCE_URL = '_flaghoist_log_reference_url';

	/** Link card: address, title, description (public in REST) and picture (attachment id, public in REST). */
	public const META_LINK_URL         = '_flaghoist_log_link_url';
	public const META_LINK_TITLE       = '_flaghoist_log_link_title';
	public const META_LINK_DESCRIPTION = '_flaghoist_log_link_description';
	public const META_LINK_IMAGE_ID    = '_flaghoist_log_link_image_id';

	/** Video entries: the video's address (public in REST) and a remote thumbnail address (never copied). */
	public const META_VIDEO_URL       = '_flaghoist_log_video_url';
	public const META_VIDEO_THUMBNAIL = '_flaghoist_log_video_thumbnail_url';

	/** JSON list of attachment ids, in order. */
	public const META_MEDIA_IDS = '_flaghoist_log_media_ids';

	/** JSON counts (likes, reposts, replies) at import time. */
	public const META_STATS = '_flaghoist_log_stats';

	/** When it was published on its platform (UTC, `Y-m-d H:i:s`). */
	public const META_SENT_AT = '_flaghoist_log_sent_at';

	/** Cross-post group: entries that are the same post on several networks share it (written by a publisher). */
	public const META_GROUP = '_flaghoist_log_group';

	/** Why an entry is private (an importer's note); values starting with UNKNOWN_AUDIENCE wait for review. */
	public const META_AUDIENCE = '_flaghoist_log_audience';

	/** When a private entry was reviewed and kept private (UTC). */
	public const META_AUDIENCE_REVIEWED = '_flaghoist_log_audience_reviewed';

	/** The audience note kept when an entry was made public. */
	public const META_AUDIENCE_RELEASED = '_flaghoist_log_audience_released';

	/** Audience notes starting with this word wait for review. */
	public const UNKNOWN_AUDIENCE = 'Unknown';

	/**
	 * Attachment marker: a picture the timeline copied (`card`: a link card's picture; `import`: an importer's copy).
	 * Only marked pictures are ever deleted automatically.
	 */
	public const META_COPIED = '_flaghoist_log_copied';

	/**
	 * Origins of entries recorded after the fact (the archive API): logged by hand, imported, or sent with Flaghoist
	 * Outbound (on its own site, or received from it through the incoming route). Their text is final HTML.
	 */
	public const ORIGINS = array( 'logged', 'import', 'outbound' );

	/** Longest generated title, in characters. */
	public const TITLE_LENGTH = 60;

	/** Tags whose end is a word break in plain text. */
	private const BREAKS = array( 'BR', 'P', 'LI', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'BLOCKQUOTE', 'PRE', 'DIV', 'FIGCAPTION', 'TD', 'TH', 'TR', 'HR' );

	/**
	 * Plain text of some HTML (block markup included), read with the HTML API: block comments and scripts are left out,
	 * and the end of a paragraph, list item or line break separates words.
	 *
	 * @param string $html      HTML.
	 * @param string $separator What a break becomes.
	 * @return string
	 */
	public static function html_to_text( string $html, string $separator = "\n" ): string {
		if ( '' === $html ) {
			return '';
		}
		$processor = new WP_HTML_Tag_Processor( $html );
		$text      = '';
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#text' === $type ) {
				$text .= $processor->get_modifiable_text();
			} elseif ( '#tag' === $type && in_array( $processor->get_tag(), self::BREAKS, true ) && ( $processor->is_tag_closer() || 'BR' === $processor->get_tag() || 'HR' === $processor->get_tag() ) ) {
				$text .= $separator;
			}
		}
		$lines = array_map( static fn( string $line ): string => trim( (string) preg_replace( '/[ \t\x{00A0}]+/u', ' ', $line ) ), explode( "\n", $text ) );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
	}

	/**
	 * A plain-text excerpt, cut at a word.
	 *
	 * @param string $html   HTML or text.
	 * @param int    $length Longest result, in characters (an ellipsis is added when cut).
	 * @return string
	 */
	public static function plain_excerpt( string $html, int $length = self::TITLE_LENGTH ): string {
		/**
		 * Filters text before it becomes a plain-text title or excerpt (a publisher turns its mention tokens into names).
		 *
		 * @param string $html The text.
		 */
		$html  = (string) apply_filters( 'flaghoist_log_display_text', $html );
		$plain = trim( (string) preg_replace( '/\s+/u', ' ', self::html_to_text( $html, ' ' ) ) );
		if ( mb_strlen( $plain, 'UTF-8' ) <= $length ) {
			return $plain;
		}
		$cut   = mb_substr( $plain, 0, $length, 'UTF-8' );
		$space = mb_strrpos( $cut, ' ', 0, 'UTF-8' );
		if ( false !== $space && $space > (int) ( $length / 2 ) ) {
			$cut = mb_substr( $cut, 0, $space, 'UTF-8' );
		}
		return rtrim( $cut, " \t\n\r\0\x0B.,;:!?-" ) . '…';
	}

	/**
	 * An entry's title: the explicit title for styles that have one, else the text's start, else the video's host.
	 *
	 * @param array<string, mixed> $style          Content style (Content_Styles::get()).
	 * @param string               $text           The text (HTML).
	 * @param string               $explicit_title A title given by the platform (articles, videos).
	 * @param string               $video_url      Video address.
	 * @return string
	 */
	public static function make_title( array $style, string $text, string $explicit_title = '', string $video_url = '' ): string {
		$explicit = trim( $explicit_title );
		if ( 'field' === ( $style['title'] ?? '' ) && '' !== $explicit ) {
			return $explicit;
		}
		$excerpt = self::plain_excerpt( $text );
		if ( '' !== $excerpt ) {
			return $excerpt;
		}
		if ( '' !== $video_url ) {
			$host = wp_parse_url( $video_url, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host ) {
				return $host;
			}
		}
		return '';
	}

	/**
	 * An entry's address word: `YYYYMMDD-HHMMSS-<network key>`, in UTC.
	 *
	 * @param string $network_key Network key.
	 * @param string $date_gmt    Date, `Y-m-d H:i:s` UTC.
	 * @return string
	 */
	public static function make_slug( string $network_key, string $date_gmt ): string {
		$timestamp = strtotime( $date_gmt . ' UTC' );
		$key       = sanitize_title( $network_key );
		return sprintf( '%s-%s', gmdate( 'Ymd-His', false !== $timestamp ? $timestamp : time() ), '' !== $key ? $key : 'post' );
	}

	/**
	 * Copies the account's network key onto the entry (the duplicate index reads it).
	 *
	 * @param int    $post_id     Post id.
	 * @param string $network_key Network key.
	 * @return void
	 */
	public static function stamp_network_key( int $post_id, string $network_key ): void {
		if ( get_post_meta( $post_id, self::META_NETWORK_KEY, true ) !== $network_key ) {
			update_post_meta( $post_id, self::META_NETWORK_KEY, $network_key );
		}
	}

	/**
	 * The entry's account, or null.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed>|null See Accounts::get().
	 */
	public static function account( int $post_id ): ?array {
		$id = Taxonomies::account_id( $post_id );
		return $id ? Accounts::get( $id ) : null;
	}

	/**
	 * The entry's network, or null.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed>|null See Networks::get().
	 */
	public static function network( int $post_id ): ?array {
		$account = self::account( $post_id );
		return $account ? Networks::get( (int) $account['network_id'] ) : null;
	}

	/**
	 * How the entry got onto the timeline (empty when another plugin wrote it without saying).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function origin( int $post_id ): string {
		return (string) get_post_meta( $post_id, self::META_ORIGIN, true );
	}

	/**
	 * Whether the entry is a record of something already posted (logged, imported or sent with Flaghoist Outbound),
	 * which the archive API may change.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function is_archived( int $post_id ): bool {
		return in_array( self::origin( $post_id ), self::ORIGINS, true );
	}

	/**
	 * Words for an origin, for the admin.
	 *
	 * @param string $origin Origin.
	 * @return string
	 */
	public static function origin_label( string $origin ): string {
		return match ( $origin ) {
			'import'   => __( 'Import', 'flaghoist-log' ),
			'logged'   => __( 'Logged by hand', 'flaghoist-log' ),
			'outbound' => __( 'Sent with Flaghoist Outbound', 'flaghoist-log' ),
			''         => __( 'Other plugin', 'flaghoist-log' ),
			default    => $origin,
		};
	}

	/**
	 * Attachment ids from a JSON list in meta, or from a list.
	 *
	 * @param mixed $value JSON string or list.
	 * @return list<int> Existing attachment ids, in order.
	 */
	public static function attachment_ids( $value ): array {
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}
		$ids = is_array( $value ) ? array_values( array_filter( array_map( 'intval', $value ), static fn( int $id ): bool => $id > 0 ) ) : array();
		if ( $ids ) {
			_prime_post_caches( $ids, false, false );
		}
		$out = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && 'attachment' === get_post_type( $id ) && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * The entry's pictures.
	 *
	 * @param int $post_id Post id.
	 * @return list<int>
	 */
	public static function media_ids( int $post_id ): array {
		return self::attachment_ids( get_post_meta( $post_id, self::META_MEDIA_IDS, true ) );
	}
}
