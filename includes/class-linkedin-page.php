<?php
/**
 * What LinkedIn's public pages say about a post (what anybody sees without logging in): pure parsing, no HTTP. Used by
 * Log a post (Post_Fetcher) and by importers, so they read LinkedIn alike. Pages are read with the HTML API.
 *
 * A post page carries one JSON-LD `SocialMediaPosting` (a video post: `VideoObject`, text in `description`, author in
 * `creator`, cover in `thumbnailUrl`): `articleBody` with its line breaks, `author` { name, url }, `datePublished`,
 * `image` (one ImageObject, or a list for a post with several pictures, alt text in `description`; `feedshare-`,
 * `videocover-`, `feedshare-thumbnail` are pictures, `articleshare-` is the card of a shared link), and for a reshare the
 * original in `sharedContent` (without its address). A repost's own page has no post, only the activity it shared. A
 * `lnkd.in` link answers with a "you are leaving LinkedIn" page (its `external_url_click` link holds the address) or a
 * plain redirect.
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
 * LinkedIn public page parser.
 *
 * @phpstan-type Picture array{url: string, alt: string}
 * @phpstan-type Posting array{author_name: string, author_url: string, text: string, image_url: string, images: list<Picture>, link_card: bool}
 */
final class Linkedin_Page {

	/** JSON-LD types that hold a post. */
	private const POST_TYPES = array( 'SocialMediaPosting', 'VideoObject', 'Article' );

	/**
	 * Whether an address is a LinkedIn short link.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_short_link( string $url ): bool {
		return (bool) preg_match( '#^https?://lnkd\.in/[A-Za-z0-9_-]+/?$#i', trim( $url ) );
	}

	/**
	 * The address a `lnkd.in` page leads to.
	 *
	 * @param string $html The page.
	 * @return string '' when none is found.
	 */
	public static function parse_short_link_page( string $html ): string {
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			if ( 'external_url_click' !== $processor->get_attribute( 'data-tracking-control-name' ) ) {
				continue;
			}
			$href = $processor->get_attribute( 'href' );
			$url  = is_string( $href ) ? trim( $href ) : '';
			return preg_match( '#^https?://#i', $url ) && ! self::is_short_link( $url ) ? esc_url_raw( $url ) : '';
		}
		return '';
	}

	/**
	 * The JSON-LD documents of a page, decoded.
	 *
	 * @param string $html The page.
	 * @return list<array<mixed>>
	 */
	public static function json_ld( string $html ): array {
		$found     = array();
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'SCRIPT' ) ) ) {
			$type = $processor->get_attribute( 'type' );
			if ( ! is_string( $type ) || 'application/ld+json' !== strtolower( trim( $type ) ) ) {
				continue;
			}
			$data = json_decode( $processor->get_modifiable_text(), true );
			if ( is_array( $data ) ) {
				$found[] = $data;
			}
		}
		return $found;
	}

	/**
	 * What a public post page says about its post.
	 *
	 * @param string $html The page.
	 * @return array{url: string, author_name: string, author_url: string, published_gmt: string, text: string, image_url: string, images: list<Picture>, link_card: bool, shared: Posting|null, has_video: bool}|null
	 *         Null when the page has no post. `shared` is the reshared original; `has_video` whether the page shows a video.
	 */
	public static function parse_post_page( string $html ): ?array {
		$documents = self::json_ld( $html );
		$has_video = false;
		foreach ( $documents as $data ) {
			if ( self::has_type( $data, 'VideoObject' ) ) {
				$has_video = true;
				break;
			}
		}
		foreach ( $documents as $data ) {
			if ( ! isset( $data['@type'] ) || ! in_array( $data['@type'], self::POST_TYPES, true ) ) {
				continue;
			}
			$shared = isset( $data['sharedContent'] ) && is_array( $data['sharedContent'] ) ? self::posting( $data['sharedContent'] ) : null;
			if ( null !== $shared && '' === $shared['author_name'] && '' === $shared['text'] ) {
				$shared = null;
			}
			return array_merge(
				self::posting( $data ),
				array(
					'url'           => isset( $data['@id'] ) && is_string( $data['@id'] ) ? esc_url_raw( $data['@id'] ) : '',
					'published_gmt' => isset( $data['datePublished'] ) && is_string( $data['datePublished'] ) ? $data['datePublished'] : '',
					'shared'        => $shared,
					'has_video'     => $has_video,
				)
			);
		}
		return null;
	}

	/**
	 * Whether a decoded JSON-LD value is, or holds, an object of a type.
	 *
	 * @param array<mixed> $data  Decoded JSON.
	 * @param string       $type  Type.
	 * @param int          $depth Nesting so far.
	 * @return bool
	 */
	private static function has_type( array $data, string $type, int $depth = 0 ): bool {
		if ( ( $data['@type'] ?? null ) === $type ) {
			return true;
		}
		if ( $depth >= 8 ) {
			return false;
		}
		foreach ( $data as $value ) {
			if ( is_array( $value ) && self::has_type( $value, $type, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The fields of one JSON-LD posting (the page's own, or its `sharedContent`).
	 *
	 * @param array<mixed> $data JSON-LD object.
	 * @return Posting
	 */
	private static function posting( array $data ): array {
		$text = '';
		foreach ( array( 'articleBody', 'description', 'headline' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) && '' !== trim( $data[ $key ] ) ) {
				$text = $data[ $key ];
				break;
			}
		}
		$author = array();
		if ( isset( $data['author'] ) && is_array( $data['author'] ) ) {
			$author = $data['author'];
		} elseif ( isset( $data['creator'] ) && is_array( $data['creator'] ) ) {
			$author = $data['creator'];
		}
		// `image` is one ImageObject, or a list of them for a post with several pictures (alt text in `description`); a
		// video's cover is `thumbnailUrl`. `articleshare-` is the card of a shared link.
		$objects = array();
		if ( isset( $data['image'] ) && is_array( $data['image'] ) ) {
			$objects = isset( $data['image']['url'] ) ? array( $data['image'] ) : $data['image'];
		}
		if ( isset( $data['thumbnailUrl'] ) && is_string( $data['thumbnailUrl'] ) ) {
			$objects[] = array( 'url' => $data['thumbnailUrl'] );
		}
		$images = array();
		$card   = false;
		foreach ( $objects as $object ) {
			if ( ! is_array( $object ) ) {
				continue;
			}
			$url = isset( $object['url'] ) && is_string( $object['url'] ) ? $object['url'] : '';
			if ( str_contains( $url, '/articleshare-' ) ) {
				$card = true;
			} elseif ( ( str_contains( $url, '/feedshare-' ) || str_contains( $url, '/videocover-' ) ) && ! isset( $images[ $url ] ) ) {
				$alt            = isset( $object['description'] ) && is_string( $object['description'] ) ? $object['description'] : '';
				$images[ $url ] = array(
					'url' => esc_url_raw( $url ),
					'alt' => sanitize_text_field( $alt ),
				);
			}
		}
		$images = array_values( $images );
		return array(
			'author_name' => isset( $author['name'] ) && is_string( $author['name'] ) ? sanitize_text_field( $author['name'] ) : '',
			'author_url'  => isset( $author['url'] ) && is_string( $author['url'] ) ? esc_url_raw( $author['url'] ) : '',
			'text'        => html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'image_url'   => $images ? $images[0]['url'] : '',
			'images'      => $images,
			'link_card'   => $card,
		);
	}

	/**
	 * The one other activity a post-less page refers to (a repost's page names the post it shared), as an address. Every
	 * attribute value, text, script and comment of the page is searched (read with the HTML API).
	 *
	 * @param string $html The page.
	 * @param string $url  The address that was asked for.
	 * @return string '' when there is none, or more than one.
	 */
	public static function shared_activity( string $html, string $url ): string {
		$own       = preg_match( '/urn:li:activity:(\d{15,})/', rawurldecode( $url ), $match ) ? $match[1] : '';
		$found     = array();
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_token() ) {
			$strings = array( $processor->get_modifiable_text() );
			if ( '#tag' === $processor->get_token_type() && ! $processor->is_tag_closer() ) {
				foreach ( $processor->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
					$value = $processor->get_attribute( $name );
					if ( is_string( $value ) ) {
						$strings[] = $value;
					}
				}
			}
			foreach ( $strings as $string ) {
				if ( str_contains( $string, 'urn:li:activity:' ) && preg_match_all( '/urn:li:activity:(\d{15,})/', $string, $all ) ) {
					foreach ( $all[1] as $id ) {
						if ( $id !== $own ) {
							$found[ $id ] = true;
						}
					}
				}
			}
		}
		return 1 === count( $found ) ? 'https://www.linkedin.com/feed/update/urn:li:activity:' . array_key_first( $found ) : '';
	}

	/**
	 * A short link's redirect target, when it is a real address (a page elsewhere or a LinkedIn post; never a login page
	 * or another short link).
	 *
	 * @param string $location The Location header.
	 * @return string
	 */
	public static function redirect_target( string $location ): string {
		$location = trim( $location );
		$host     = strtolower( (string) wp_parse_url( $location, PHP_URL_HOST ) );
		if ( ! preg_match( '#^https?://#i', $location ) || '' === $host || preg_match( '/(^|\.)lnkd\.in$/', $host ) ) {
			return '';
		}
		if ( preg_match( '/(^|\.)linkedin\.com$/', $host ) && ! preg_match( '#^/(posts|feed/update|pulse|company|in|events|newsletters|video)/#', (string) wp_parse_url( $location, PHP_URL_PATH ) ) ) {
			return '';
			// A login or sign-up page, not the link's target.
		}
		return esc_url_raw( $location );
	}
}
