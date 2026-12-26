<?php
/**
 * Log a post: records a post made directly on a platform. Two stateless steps, both REST (Rest):
 *
 * 1. read(): the post's address and the account it was posted from, read through Post_Fetcher (Bluesky, the Fediverse,
 *    LinkedIn, video addresses), or an empty draft to fill in by hand. Nothing is saved, and no picture is copied.
 * 2. save(): the draft as the person checked and changed it, saved through the archive API with origin `logged`.
 *    Pictures and link card pictures are copied into the Media Library only here; when the save is refused, the copies
 *    are deleted again, so a refused post leaves nothing behind. Nothing is ever sent anywhere.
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
 * Reading and saving a logged post.
 */
final class Log_Post {

	/**
	 * An account (retired ones included: logging old posts is what they are for) with its network.
	 *
	 * @param int $id Account id.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null Account and network.
	 */
	public static function account( int $id ): ?array {
		$account = Accounts::get( $id );
		$network = $account ? Networks::get( (int) $account['network_id'] ) : null;
		return $account && $network ? array( $account, $network ) : null;
	}

	/**
	 * Step 1: a draft to check, read from the post's address (or empty, to fill in by hand).
	 *
	 * @param int    $account_id Account id.
	 * @param string $url        The post's address ('' to fill the form in by hand).
	 * @param bool   $as_repost  The address is the original of a post that was reposted or boosted.
	 * @return array{item: array<string, mixed>, notices: list<array<string, mixed>>}|WP_Error
	 */
	public static function read( int $account_id, string $url, bool $as_repost ) {
		$found = self::account( $account_id );
		if ( ! $found ) {
			return new WP_Error( 'flaghoist_log_no_account', __( 'Pick the account this was posted from.', 'flaghoist-log' ), array( 'status' => 400 ) );
		}
		list( $account, $network ) = $found;
		// Decoded first: sanitize_text_field() deletes %XX sequences, which broke encoded addresses (LinkedIn's `urn%3Ali%3Ashare%3A...`).
		$url     = trim( sanitize_text_field( rawurldecode( $url ) ) );
		$notices = array();

		if ( '' === $url ) {
			$item = Post_Fetcher::item_defaults();
			if ( $as_repost ) {
				$item['kind'] = 'repost';
				$notices[]    = self::notice( 'info', __( 'Logging a repost by hand: fill in "The original post" below (who wrote it, what it said); the date is set to now, change it to when you reposted it.', 'flaghoist-log' ) );
			}
			return array(
				'item'    => self::draft( $item, $account, $network ),
				'notices' => $notices,
			);
		}

		$item = Post_Fetcher::fetch( $url, $account, $network, $as_repost );
		if ( is_wp_error( $item ) ) {
			$item->add_data( array( 'status' => 422 ) );
			return $item;
		}
		$remote_id = (string) ( $item['remote_post_id'] ?? '' );
		$existing  = '' !== $remote_id ? Archive_Api::find_post_by_remote( (string) $network['network_key'], $remote_id ) : 0;
		if ( $existing ) {
			$notices[] = self::duplicate_notice( $existing );
		}
		$author = (string) ( $item['author'] ?? '' );
		$handle = (string) $account['handle'];
		if ( '' !== $author && '' !== trim( $handle ) && ! self::same_handle( $author, $handle ) ) {
			$notices[] = self::notice(
				'warning',
				sprintf(
					/* translators: 1: the post's author, 2: the account's own handle. */
					__( 'This post is by %1$s, but the account you picked is %2$s. Check that it is the right account.', 'flaghoist-log' ),
					$author,
					$handle
				)
			);
		}
		foreach ( (array) ( $item['notices'] ?? array() ) as $message ) {
			if ( is_string( $message ) && '' !== $message ) {
				$notices[] = self::notice( 'info', $message );
			}
		}
		return array(
			'item'    => self::draft( $item, $account, $network ),
			'notices' => $notices,
		);
	}

	/**
	 * A notice for the screen.
	 *
	 * @param string                                  $status  info, warning or error.
	 * @param string                                  $message Message (plain text).
	 * @param list<array{label: string, url: string}> $actions Links.
	 * @return array{status: string, message: string, actions: list<array{label: string, url: string}>}
	 */
	private static function notice( string $status, string $message, array $actions = array() ): array {
		return array(
			'status'  => $status,
			'message' => $message,
			'actions' => $actions,
		);
	}

	/**
	 * Links to an entry already on the timeline.
	 *
	 * @param int $post_id Entry.
	 * @return list<array{label: string, url: string}>
	 */
	private static function entry_links( int $post_id ): array {
		$links = array();
		$view  = get_permalink( $post_id );
		if ( is_string( $view ) && '' !== $view ) {
			$links[] = array(
				'label' => __( 'View it on the timeline', 'flaghoist-log' ),
				'url'   => $view,
			);
		}
		$edit = get_edit_post_link( $post_id, 'raw' );
		if ( is_string( $edit ) && '' !== $edit ) {
			$links[] = array(
				'label' => __( 'Edit it', 'flaghoist-log' ),
				'url'   => $edit,
			);
		}
		return $links;
	}

	/**
	 * The "already on the timeline" warning.
	 *
	 * @param int $post_id Existing entry.
	 * @return array{status: string, message: string, actions: list<array{label: string, url: string}>}
	 */
	private static function duplicate_notice( int $post_id ): array {
		return self::notice( 'warning', __( 'This post is already on the timeline. Saving would be refused as a duplicate.', 'flaghoist-log' ), self::entry_links( $post_id ) );
	}

	/**
	 * Whether two handles are the same account (case-insensitive, leading @ ignored; an ActivityPub profile address
	 * matches the handle's user part).
	 *
	 * @param string $a Handle or address.
	 * @param string $b Handle or address.
	 * @return bool
	 */
	public static function same_handle( string $a, string $b ): bool {
		$a = strtolower( ltrim( trim( $a ), '@' ) );
		$b = strtolower( ltrim( trim( $b ), '@' ) );
		if ( preg_match( '#^https?://([^/]+)/(?:[^/]+/)*@?([^/?\#]+)/?$#', $a, $m ) ) {
			$user = $m[2];
			return $b === $user || $b === $user . '@' . $m[1] || str_starts_with( $b, $user . '@' );
		}
		return $a === $b;
	}

	/**
	 * A fetched item as the form's values.
	 *
	 * @param array<string, mixed> $item    Item (Post_Fetcher::item_defaults() shape).
	 * @param array<string, mixed> $account Account.
	 * @param array<string, mixed> $network Network.
	 * @return array<string, mixed>
	 */
	public static function draft( array $item, array $account, array $network ): array {
		$style  = Content_Styles::for_network( $network );
		$quoted = is_array( $item['quoted'] ?? null ) ? $item['quoted'] : array();
		$local  = '';
		$gmt    = (string) ( $item['published_gmt'] ?? '' );
		if ( '' !== $gmt ) {
			try {
				$local = ( new DateTimeImmutable( $gmt, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i:s' );
			} catch ( Exception $e ) {
				$local = '';
			}
		}
		// Nothing read (a repost, a video, a post typed by hand): start from now, in the site's time zone, to be changed.
		if ( '' === $local ) {
			$local = wp_date( 'Y-m-d\TH:i:s' );
		}
		$kind = (string) ( $item['kind'] ?? '' );
		return array(
			'account_id'       => (int) $account['id'],
			'is_video'         => ! empty( $style['video_url'] ),
			'text'             => (string) ( $item['text'] ?? '' ),
			'original_text'    => (string) ( $item['text'] ?? '' ),
			'original_html'    => (string) ( $item['content_html'] ?? '' ),
			'published_local'  => $local,
			'kind'             => Taxonomies::is_valid_kind( $kind ) ? $kind : (string) $style['kind'],
			'reaction'         => Reactions::FALLBACK,
			'reaction_target'  => 'post',
			'language'         => (string) ( $item['language'] ?? '' ),
			'remote_post_id'   => (string) ( $item['remote_post_id'] ?? '' ),
			'remote_post_url'  => (string) ( $item['remote_post_url'] ?? '' ),
			'reference_url'    => (string) ( $item['reference_url'] ?? '' ),
			'parent_remote_id' => (string) ( $item['parent_remote_id'] ?? '' ),
			'hashtags'         => array_values( array_map( 'strval', (array) ( $item['hashtags'] ?? array() ) ) ),
			'stats'            => (object) ( is_array( $item['stats'] ?? null ) ? $item['stats'] : array() ),
			'images'           => self::draft_images( $item['images'] ?? array() ),
			'media_ids'        => array(),
			'link'             => self::draft_link( $item['link'] ?? array() ),
			'video'            => array(
				'url'           => (string) ( $item['video']['url'] ?? '' ),
				'title'         => (string) ( $item['video']['title'] ?? '' ),
				'thumbnail_url' => (string) ( $item['video']['thumbnail_url'] ?? '' ),
			),
			'quoted'           => array(
				'author_name'   => (string) ( $quoted['author_name'] ?? '' ),
				'author_handle' => (string) ( $quoted['author_handle'] ?? '' ),
				'author_url'    => (string) ( $quoted['author_url'] ?? '' ),
				'published_gmt' => (string) ( $quoted['published_gmt'] ?? '' ),
				'text'          => (string) ( $quoted['text'] ?? '' ),
				'original_text' => (string) ( $quoted['text'] ?? '' ),
				'original_html' => (string) ( $quoted['content_html'] ?? '' ),
				'images'        => self::draft_images( $quoted['images'] ?? array() ),
				'link'          => self::draft_link( $quoted['link'] ?? array() ),
			),
		);
	}

	/**
	 * Pictures found on a post, all ticked.
	 *
	 * @param mixed $images [{ url, alt }].
	 * @return list<array{url: string, alt: string, keep: bool}>
	 */
	private static function draft_images( $images ): array {
		$out = array();
		foreach ( is_array( $images ) ? $images : array() as $image ) {
			$url = is_array( $image ) ? Urls::clean( $image['url'] ?? '' ) : '';
			if ( '' !== $url ) {
				$out[] = array(
					'url'  => $url,
					'alt'  => (string) ( $image['alt'] ?? '' ),
					'keep' => true,
				);
			}
		}
		return $out;
	}

	/**
	 * A link card as read.
	 *
	 * @param mixed $link { url, title, description, image_url }.
	 * @return array{url: string, title: string, description: string, image_url: string}
	 */
	private static function draft_link( $link ): array {
		$link = is_array( $link ) ? $link : array();
		return array(
			'url'         => (string) ( $link['url'] ?? '' ),
			'title'       => (string) ( $link['title'] ?? '' ),
			'description' => (string) ( $link['description'] ?? '' ),
			'image_url'   => (string) ( $link['image_url'] ?? '' ),
		);
	}

	// Step 2.

	/**
	 * A string from the input.
	 *
	 * @param array<string, mixed> $input Input.
	 * @param string               $key   Key.
	 * @return string
	 */
	private static function str( array $input, string $key ): string {
		return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '';
	}

	/**
	 * An array from the input.
	 *
	 * @param array<string, mixed> $input Input.
	 * @param string               $key   Key.
	 * @return array<string, mixed>
	 */
	private static function arr( array $input, string $key ): array {
		return isset( $input[ $key ] ) && is_array( $input[ $key ] ) ? $input[ $key ] : array();
	}

	/**
	 * Whether a text was left as it was read (then the original's rich markup is kept).
	 *
	 * @param string $text     Text now.
	 * @param string $original Text as read.
	 * @return bool
	 */
	private static function unchanged( string $text, string $original ): bool {
		return trim( str_replace( "\r\n", "\n", $text ) ) === trim( str_replace( "\r\n", "\n", $original ) );
	}

	/**
	 * Step 2: saves the checked draft through the archive API.
	 *
	 * @param array<string, mixed> $input The draft (draft() shape) as checked and changed.
	 * @return int|WP_Error The new entry's id.
	 */
	public static function save( array $input ) {
		$found = self::account( (int) self::str( $input, 'account_id' ) );
		if ( ! $found ) {
			return new WP_Error( 'flaghoist_log_no_account', __( 'Pick the account this was posted from.', 'flaghoist-log' ), array( 'status' => 400 ) );
		}
		list( $account, $network ) = $found;
		$style                     = Content_Styles::for_network( $network );

		// Date: typed in the site's time zone, stored in UTC.
		$local = trim( self::str( $input, 'published_local' ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $local ) ) {
			return new WP_Error( 'flaghoist_log_invalid_date', __( 'Enter the date and time the post was published.', 'flaghoist-log' ), array( 'status' => 400 ) );
		}
		try {
			$published_gmt = ( new DateTimeImmutable( $local, wp_timezone() ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		} catch ( Exception $e ) {
			return new WP_Error( 'flaghoist_log_invalid_date', __( 'That date is not valid.', 'flaghoist-log' ), array( 'status' => 400 ) );
		}

		// Text: untouched text keeps the original rich markup, edited text is rebuilt from the plain text.
		$text    = self::str( $input, 'text' );
		$content = '' !== self::str( $input, 'original_html' ) && self::unchanged( $text, self::str( $input, 'original_text' ) )
			? self::str( $input, 'original_html' )
			: Post_Fetcher::text_to_blocks( $text );

		$remote_id = sanitize_text_field( self::str( $input, 'remote_post_id' ) );
		$kind      = sanitize_key( self::str( $input, 'kind' ) );
		$item      = array(
			'account_id'      => (int) $account['id'],
			'network_key'     => (string) $network['network_key'],
			'origin'          => 'logged',
			'kind'            => $kind,
			'content_html'    => $content,
			'published_gmt'   => $published_gmt,
			'status'          => 'publish',
			'remote_post_id'  => $remote_id,
			'remote_post_url' => Urls::clean( self::str( $input, 'remote_post_url' ) ),
			'reference_url'   => Urls::clean( self::str( $input, 'reference_url' ) ),
			'language'        => sanitize_text_field( self::str( $input, 'language' ) ),
			'hashtags'        => self::hashtags( $input['hashtags'] ?? array() ),
		);
		if ( Reactions::KIND === $kind ) {
			$item['reaction']        = sanitize_key( self::str( $input, 'reaction' ) );
			$item['reaction_target'] = 'comment' === self::str( $input, 'reaction_target' ) ? 'comment' : 'post';
		}

		// Fail early on a duplicate, before copying any picture.
		if ( '' !== $remote_id ) {
			$existing = Archive_Api::find_post_by_remote( (string) $network['network_key'], $remote_id );
			if ( $existing ) {
				return new WP_Error(
					'flaghoist_log_duplicate',
					__( 'This post is already on the timeline: nothing was saved.', 'flaghoist-log' ),
					array(
						'status'      => 409,
						'existing_id' => $existing,
						'actions'     => self::entry_links( $existing ),
					)
				);
			}
		}

		$parent_remote = sanitize_text_field( self::str( $input, 'parent_remote_id' ) );
		if ( '' !== $parent_remote ) {
			$parent = Archive_Api::find_post_by_remote( (string) $network['network_key'], $parent_remote );
			if ( $parent ) {
				$item['parent_post_id'] = $parent;
			}
		}

		$stats = array();
		foreach ( self::arr( $input, 'stats' ) as $key => $value ) {
			if ( in_array( $key, array( 'likes', 'reposts', 'replies' ), true ) && is_numeric( $value ) ) {
				$stats[ $key ] = max( 0, (int) $value );
			}
		}
		if ( $stats ) {
			$item['stats_snapshot'] = array_merge( $stats, array( 'snapshot_date' => gmdate( 'Y-m-d' ) ) );
		}

		// Attachments made by this save, deleted again when it fails.
		$created = array();

		// Pictures: those kept from the original post, then those picked in the Media Library.
		/* translators: 1: picture address, 2: why it could not be copied. */
		$own_error = __( 'A picture could not be copied (%1$s): %2$s Untick it to save without it.', 'flaghoist-log' );
		/* translators: 1: picture address, 2: why it could not be copied. */
		$quoted_error = __( 'A picture of the original post could not be copied (%1$s): %2$s Untick it to save without it.', 'flaghoist-log' );
		$media_ids    = self::copy_images( self::arr( $input, 'images' ), wp_trim_words( wp_strip_all_tags( $content ), 8, '' ), $created, $own_error );
		if ( is_wp_error( $media_ids ) ) {
			return self::discard( $created, $media_ids );
		}
		foreach ( self::arr( $input, 'media_ids' ) as $picked ) {
			$picked = (int) $picked;
			if ( $picked > 0 && 'attachment' === get_post_type( $picked ) && current_user_can( 'edit_post', $picked ) && ! in_array( $picked, $media_ids, true ) ) {
				$media_ids[] = $picked;
			}
		}
		if ( $media_ids ) {
			$item['media_ids'] = $media_ids;
		}

		// The original post (quoted, boosted, replied to): unchanged text keeps its rich markup; its pictures are copied
		// now, like the post's own.
		$q           = self::arr( $input, 'quoted' );
		$quoted_text = self::str( $q, 'text' );
		$quoted_html = '' !== self::str( $q, 'original_html' ) && self::unchanged( $quoted_text, self::str( $q, 'original_text' ) )
			? self::str( $q, 'original_html' )
			: Post_Fetcher::text_to_blocks( $quoted_text );
		$quoted_ids  = self::copy_images( self::arr( $q, 'images' ), wp_trim_words( wp_strip_all_tags( $quoted_html ), 8, '' ), $created, $quoted_error );
		if ( is_wp_error( $quoted_ids ) ) {
			return self::discard( $created, $quoted_ids );
		}
		$quoted_link = array();
		$q_link      = self::arr( $q, 'link' );
		if ( '' !== trim( self::str( $q_link, 'url' ) ) ) {
			$when        = '' !== self::str( $q, 'published_gmt' ) ? substr( self::str( $q, 'published_gmt' ), 0, 10 ) : substr( $published_gmt, 0, 10 );
			$quoted_link = self::link_card( $q_link, $when, $created );
			if ( is_wp_error( $quoted_link ) ) {
				return self::discard( $created, $quoted_link );
			}
		}
		$quoted = Quoted::sanitize(
			array(
				'url'           => $item['reference_url'],
				'author_name'   => self::str( $q, 'author_name' ),
				'author_handle' => self::str( $q, 'author_handle' ),
				'author_url'    => self::str( $q, 'author_url' ),
				'published_gmt' => self::str( $q, 'published_gmt' ),
				'content_html'  => $quoted_html,
				'image_ids'     => $quoted_ids,
				'link'          => $quoted_link,
			)
		);
		if ( $quoted ) {
			$item['quoted'] = $quoted;
		}

		if ( $style['video_url'] ) {
			$video         = self::arr( $input, 'video' );
			$item['video'] = array(
				'url'           => Urls::clean( self::str( $video, 'url' ) ),
				'title'         => sanitize_text_field( self::str( $video, 'title' ) ),
				'thumbnail_url' => Urls::clean( self::str( $video, 'thumbnail_url' ) ),
			);
			if ( '' === $item['video']['url'] ) {
				return self::discard( $created, new WP_Error( 'flaghoist_log_invalid_item', __( 'Enter the video’s address.', 'flaghoist-log' ), array( 'status' => 400 ) ) );
			}
		} elseif ( '' !== trim( self::str( self::arr( $input, 'link' ), 'url' ) ) ) {
			$link = self::link_card( self::arr( $input, 'link' ), substr( $published_gmt, 0, 10 ), $created );
			if ( is_wp_error( $link ) ) {
				return self::discard( $created, $link );
			}
			$item['link'] = $link;
		}

		// An entry with nothing to show (no text, picture, link, original post or video) is a mistake, not a post.
		if ( '' === trim( wp_strip_all_tags( $content ) ) && empty( $item['media_ids'] ) && empty( $item['link'] ) && empty( $item['quoted'] ) && empty( $item['video']['url'] ) ) {
			return self::discard( $created, new WP_Error( 'flaghoist_log_empty', __( 'There is nothing to log yet: add the post’s text, a picture, a link, or the original post it quoted or shared.', 'flaghoist-log' ), array( 'status' => 400 ) ) );
		}

		$result = Archive_Api::insert( $item );
		if ( is_wp_error( $result ) ) {
			return self::discard( $created, $result );
		}
		return $result;
	}

	/**
	 * Deletes the pictures a refused save copied, so it leaves nothing behind. A copy made earlier and reused here
	 * (Link_Preview::sideload_image() hands back an existing copy of the same address) is kept while anything uses it.
	 *
	 * @param array<int, int> $created Attachments the save copied or reused.
	 * @param WP_Error        $error   Why it was refused.
	 * @return WP_Error The same error.
	 */
	private static function discard( array $created, WP_Error $error ): WP_Error {
		Media_Cleanup::delete_unused( $created );
		return $error;
	}

	/**
	 * Hashtags from a list or a comma-separated text, without #.
	 *
	 * @param mixed $raw Hashtags.
	 * @return list<string>
	 */
	private static function hashtags( $raw ): array {
		$list = is_array( $raw ) ? $raw : explode( ',', is_string( $raw ) ? $raw : '' );
		$out  = array();
		foreach ( $list as $tag ) {
			$tag = trim( str_replace( '#', '', sanitize_text_field( is_scalar( $tag ) ? (string) $tag : '' ) ) );
			if ( '' !== $tag ) {
				$out[] = $tag;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Copies the ticked pictures into the Media Library.
	 *
	 * @param array<int|string, mixed> $images  [{ url, alt, keep }].
	 * @param string                   $caption Words for the picture's title.
	 * @param array<int, int>          $created Attachments made by this save (added to).
	 * @param string                   $message Error sentence: 1: picture address, 2: reason.
	 * @return list<int>|WP_Error Attachment ids.
	 */
	private static function copy_images( array $images, string $caption, array &$created, string $message ) {
		$ids = array();
		foreach ( $images as $image ) {
			if ( ! is_array( $image ) || empty( $image['keep'] ) ) {
				continue;
			}
			$url = Urls::clean( $image['url'] ?? '' );
			if ( '' === $url ) {
				continue;
			}
			$alt = sanitize_text_field( self::str( $image, 'alt' ) );
			$id  = Link_Preview::sideload_image( $url, $caption, $alt );
			if ( is_wp_error( $id ) ) {
				return new WP_Error( 'flaghoist_log_image', sprintf( $message, $url, $id->get_error_message() ), array( 'status' => 422 ) );
			}
			// A copy made before is reused as it is: it gets the alt text typed here when it has none.
			if ( '' !== $alt && '' === (string) get_post_meta( (int) $id, '_wp_attachment_image_alt', true ) ) {
				update_post_meta( (int) $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
			}
			$created[] = (int) $id;
			$ids[]     = (int) $id;
		}
		return $ids;
	}

	/**
	 * A link card from what the form holds: the title and picture read from the post when there are some, else looked
	 * up from the page itself (live, or the Wayback Machine as of the post's date). A card whose page cannot be read
	 * still comes out, with what the person typed.
	 *
	 * @param array<string, mixed> $link    { url, title, description, image_url, image_id }.
	 * @param string               $as_of   `Y-m-d` the post was made.
	 * @param array<int, int>      $created Attachments made by this save (added to).
	 * @return array{url: string, title: string, description: string, image_id: int}|WP_Error
	 */
	private static function link_card( array $link, string $as_of, array &$created ) {
		$card = array(
			'url'         => Urls::clean( self::str( $link, 'url' ) ),
			'title'       => sanitize_text_field( self::str( $link, 'title' ) ),
			'description' => sanitize_textarea_field( self::str( $link, 'description' ) ),
			'image_id'    => 0,
		);
		if ( '' === $card['url'] ) {
			return new WP_Error( 'flaghoist_log_invalid_item', __( 'The link card address is not a valid web address.', 'flaghoist-log' ), array( 'status' => 400 ) );
		}
		// A picture already found by the link card lookup (Rest::link_card()) is in the Media Library.
		$image_id = (int) self::str( $link, 'image_id' );
		if ( $image_id > 0 && wp_attachment_is_image( $image_id ) ) {
			$card['image_id'] = $image_id;
		}
		$image_url = Urls::clean( self::str( $link, 'image_url' ) );
		if ( ! $card['image_id'] && '' !== $image_url ) {
			$copied = Link_Preview::sideload_image( $image_url, '' !== $card['title'] ? $card['title'] : $card['url'] );
			if ( ! is_wp_error( $copied ) ) {
				$card['image_id'] = (int) $copied;
				$created[]        = (int) $copied;
			}
		}
		if ( '' === $card['title'] || ! $card['image_id'] ) {
			$preview = Link_Preview::get( $card['url'], array( 'as_of' => $as_of ) );
			if ( ! is_wp_error( $preview ) ) {
				$card['title']       = '' !== $card['title'] ? $card['title'] : (string) ( $preview['title'] ?? '' );
				$card['description'] = '' !== $card['description'] ? $card['description'] : (string) ( $preview['description'] ?? '' );
				$card['image_id']    = $card['image_id'] ? $card['image_id'] : (int) ( $preview['image_id'] ?? 0 );
			}
		}
		return $card;
	}
}
