<?php
/**
 * Link cards: the title, description and picture of an address shared in a post, fetched once and remembered. The
 * picture is copied into the Media Library (marked Entry::META_COPIED = `card`), so the card survives the other site.
 * Old links can fall back to the Wayback Machine.
 *
 * Every request here starts with an admin action (Log a post, the editor's link card, an importer). The address
 * comes out of post text, so it is untrusted: every request goes through wp_safe_remote_get() (no private or internal
 * addresses, no odd ports), redirects are followed hop by hop so each one is checked, and size and time are capped.
 * Pages are read with the HTML API.
 *
 * Cache: one transient per address (`flaghoist_log_card_<md5>`), 30 days for a card, a day for a failure. The address
 * a page was finally found at gets its own transient too, so another short link to the same page reuses the card.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Error;
use WP_Http;
use WP_HTML_Tag_Processor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetch, parse, remember.
 *
 * @phpstan-type Card array{url: string, final_url: string, title: string, description: string, image_id: int, source: string}
 * @phpstan-type Parsed array{title: string, description: string, image_url: string, canonical: string}
 */
final class Link_Preview {

	public const MAX_REDIRECTS = 5;
	public const TIMEOUT       = 8;
	public const MAX_BODY      = 1048576;
	// 1 MB of HTML is plenty for the head.
	public const MAX_IMAGE = 5242880;
	// 5 MB.

	/** A card is remembered this long. */
	public const SUCCESS_TTL = 30 * DAY_IN_SECONDS;

	/**
	 * A failed fetch is not retried for this long (a re-run must not hammer a dead site), unless a Wayback fallback is
	 * asked for that was not tried yet.
	 */
	public const FAILURE_TTL = DAY_IN_SECONDS;

	/** Transient name prefix. */
	public const CACHE_PREFIX = 'flaghoist_log_card_';

	/** Attachment meta on a copied picture: sha1 of the address it was copied from (so it is copied once). */
	public const META_SOURCE = '_flaghoist_log_source';

	/**
	 * When the last request was sent to archive.org (microtime), for the throttle.
	 *
	 * @var float
	 */
	private static float $last_archive_request = 0.0;

	/**
	 * The User-Agent of every request this plugin sends: its name and version, never the site's address (a private
	 * site stays out of other servers' logs).
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return 'Flaghoist Log/' . FLAGHOIST_LOG_VERSION;
	}

	/**
	 * Runs a WordPress lookup (oEmbed) with this plugin's User-Agent instead of WordPress's, which carries the site's
	 * address.
	 *
	 * @template T
	 * @param callable(): T $lookup The lookup.
	 * @return T
	 */
	public static function with_own_agent( callable $lookup ) {
		$agent = static fn(): string => self::user_agent();
		add_filter( 'http_headers_useragent', $agent, 99 );
		try {
			return $lookup();
		} finally {
			remove_filter( 'http_headers_useragent', $agent, 99 );
		}
	}

	/**
	 * The card for an address: remembered when there, otherwise fetched.
	 *
	 * @param string               $url  The address as shared (a short link is fine, it is followed).
	 * @param array<string, mixed> $args {
	 *     Optional.
	 *
	 *     @type string|int $as_of    When the link was shared (Y-m-d, YYYYMMDD or a timestamp): enables the Wayback
	 *                                Machine fallback, aiming at the snapshot closest to that date.
	 *     @type bool       $sideload Whether to copy the picture into the Media Library. Default true.
	 *     @type bool       $refresh  Ignore what is remembered. Default false.
	 * }
	 * @return Card|WP_Error `source` is `live` or `wayback` (where any part of it came from); `image_id` 0 for none.
	 */
	public static function get( string $url, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'as_of'    => '',
				'sideload' => true,
				'refresh'  => false,
			)
		);

		$url = self::normalize_url( $url );
		if ( '' === $url ) {
			return new WP_Error( 'flaghoist_log_link_preview_invalid', __( 'That is not a web address that can be previewed.', 'flaghoist-log' ) );
		}
		$as_of   = is_string( $args['as_of'] ) || is_int( $args['as_of'] ) ? self::normalize_date( $args['as_of'] ) : '';
		$refresh = (bool) $args['refresh'];

		if ( ! $refresh ) {
			$cached = self::cache_get( $url, '' !== $as_of );
			if ( null !== $cached ) {
				return 'ok' === $cached['status'] ? self::card_from_cache( $url, $cached ) : new WP_Error( 'flaghoist_log_link_preview_failed', __( 'No preview could be built for that address (a recent attempt failed).', 'flaghoist-log' ) );
			}
		}

		$live      = self::fetch_live( $url );
		$data      = array(
			'title'       => '',
			'description' => '',
			'image_url'   => '',
			'canonical'   => '',
		);
		$final_url = $url;
		$source    = 'live';

		if ( ! is_wp_error( $live ) ) {
			$final_url = $live['final_url'];
			$data      = $live['data'];

			// Another short link may already have led to this page: reuse its card, fetch nothing more.
			if ( ! $refresh && $final_url !== $url ) {
				$by_final = self::cache_get( $final_url, '' !== $as_of );
				if ( null !== $by_final && 'ok' === $by_final['status'] ) {
					self::cache_put( $url, $by_final );
					return self::card_from_cache( $url, $by_final );
				}
			}
		}

		$needs_wayback = '' !== $as_of && ( is_wp_error( $live ) || '' === $data['image_url'] || ( '' === $data['title'] && '' === $data['description'] ) );
		$image_base    = $final_url;
		$image_stamp   = '';

		if ( $needs_wayback ) {
			$archived = self::fetch_wayback( $url, $as_of );
			if ( null !== $archived ) {
				foreach ( array( 'title', 'description' ) as $field ) {
					if ( '' === $data[ $field ] && '' !== $archived['data'][ $field ] ) {
						$data[ $field ] = $archived['data'][ $field ];
						$source         = 'wayback';
					}
				}
				if ( '' === $data['image_url'] && '' !== $archived['data']['image_url'] ) {
					$data['image_url'] = $archived['data']['image_url'];
					$image_base        = $url;
					// The picture has to come from the same snapshot (its own "im_" flavour).
					$image_stamp = $archived['timestamp'];
					$source      = 'wayback';
				}
			}
		}

		if ( '' === $data['title'] && '' === $data['description'] && '' === $data['image_url'] ) {
			// Remembered as "wayback" when that was tried too, so a later call that asks for the fallback is not
			// blocked by a failure that never tried it.
			self::cache_put(
				$url,
				array(
					'status'    => 'failed',
					'final_url' => $final_url,
					'source'    => $needs_wayback ? 'wayback' : 'live',
				)
			);
			Logger::log( 'Link card failed', self::log_context( $url ) );
			return new WP_Error( 'flaghoist_log_link_preview_failed', __( 'No preview could be built for that address.', 'flaghoist-log' ) );
		}

		$image_id = 0;
		if ( $args['sideload'] && '' !== $data['image_url'] ) {
			$image_url = self::absolute_url( $data['image_url'], $image_base );
			if ( '' !== $image_url && '' !== $image_stamp ) {
				$image_url = 'https://web.archive.org/web/' . $image_stamp . 'im_/' . $image_url;
			}
			$alt        = '' !== $data['title'] ? $data['title'] : Urls::host( $final_url );
			$sideloaded = '' !== $image_url ? self::sideload_image( $image_url, $data['title'], $alt ) : 0;
			$image_id   = is_int( $sideloaded ) ? $sideloaded : 0;
		}

		$entry = array(
			'status'      => 'ok',
			'final_url'   => $final_url,
			'title'       => $data['title'],
			'description' => $data['description'],
			'image_id'    => $image_id,
			'source'      => $source,
		);
		self::cache_put( $url, $entry );
		if ( $final_url !== $url ) {
			self::cache_put( $final_url, $entry );
		}
		return self::card_from_cache( $url, $entry );
	}

	/**
	 * A remembered card: no request, ever (a save never waits on another site).
	 *
	 * @param string $url Address.
	 * @return Card|null Null when there is none.
	 */
	public static function cached( string $url ): ?array {
		$url = self::normalize_url( $url );
		if ( '' === $url ) {
			return null;
		}
		$entry = self::cache_get( $url, false );
		return null !== $entry && 'ok' === $entry['status'] ? self::card_from_cache( $url, $entry ) : null;
	}

	/**
	 * Forgets the card of an address (the next get() fetches it again).
	 *
	 * @param string $url Address.
	 * @return void
	 */
	public static function forget( string $url ): void {
		$url = self::normalize_url( $url );
		if ( '' !== $url ) {
			delete_transient( self::cache_key( $url ) );
		}
	}

	// Addresses and dates.

	/**
	 * An http or https address without its fragment, or ''. Same as Urls::normalize().
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function normalize_url( string $url ): string {
		return Urls::normalize( $url );
	}

	/**
	 * The first web address in a plain text, without the punctuation after it. Same as Urls::first_in_text().
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function extract_first_url( string $text ): string {
		return Urls::first_in_text( $text );
	}

	/**
	 * A possibly relative address (an og:image of "/img/a.png") made absolute against the page's own address. Any
	 * scheme other than http and https gives ''.
	 *
	 * @param string $maybe_relative Address as found in the page.
	 * @param string $base           The page's own address.
	 * @return string
	 */
	public static function absolute_url( string $maybe_relative, string $base ): string {
		$maybe_relative = trim( $maybe_relative );
		if ( '' === $maybe_relative || '' === Urls::normalize( $base ) ) {
			return '';
		}
		return Urls::normalize( WP_Http::make_absolute_url( $maybe_relative, $base ) );
	}

	/**
	 * A date for the Wayback Machine: Y-m-d, YYYYMMDD, a date string or a timestamp.
	 *
	 * @param string|int $as_of Date.
	 * @return string YYYYMMDD, or '' for none.
	 */
	public static function normalize_date( string|int $as_of ): string {
		if ( is_int( $as_of ) ) {
			return $as_of > 0 ? gmdate( 'Ymd', $as_of ) : '';
		}
		$as_of = trim( $as_of );
		if ( '' === $as_of ) {
			return '';
		}
		if ( ctype_digit( $as_of ) ) {
			return 8 === strlen( $as_of ) ? $as_of : gmdate( 'Ymd', (int) $as_of );
		}
		$time = strtotime( $as_of );
		return false !== $time ? gmdate( 'Ymd', $time ) : '';
	}

	// Fetching.

	/**
	 * Fetches the page, following redirects hop by hop (each one checked again by wp_safe_remote_get()), and reads it.
	 *
	 * @param string $url Normalised address.
	 * @return array{final_url: string, data: Parsed}|WP_Error
	 */
	private static function fetch_live( string $url ) {
		$current = $url;
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$response = wp_safe_remote_get(
				$current,
				array(
					'timeout'             => self::TIMEOUT,
					'redirection'         => 0,
					'user-agent'          => self::user_agent(),
					'limit_response_size' => self::MAX_BODY,
					'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml' ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				$next     = self::absolute_url( is_array( $location ) ? (string) reset( $location ) : $location, $current );
				if ( '' === $next ) {
					return new WP_Error( 'flaghoist_log_link_preview_redirect', __( 'The address redirects somewhere that cannot be followed.', 'flaghoist-log' ) );
				}
				$current = $next;
				continue;
			}
			if ( $code < 200 || $code >= 300 ) {
				return new WP_Error(
					'flaghoist_log_link_preview_http',
					sprintf(
						/* translators: %d: HTTP status code. */
						__( 'The page answered with HTTP %d.', 'flaghoist-log' ),
						$code
					)
				);
			}
			$body = self::to_utf8( wp_remote_retrieve_body( $response ), self::header( $response, 'content-type' ) );
			return array(
				'final_url' => $current,
				'data'      => self::parse( $body ),
			);
		}//end for
		return new WP_Error( 'flaghoist_log_link_preview_redirect', __( 'Too many redirects.', 'flaghoist-log' ) );
	}

	/**
	 * Asks the Wayback Machine for the snapshot closest to a date and reads it. Throttled (archive.org limits requests);
	 * the interval is filtered by `flaghoist_log_wayback_interval`.
	 *
	 * @param string $url   Original address.
	 * @param string $as_of YYYYMMDD.
	 * @return array{data: Parsed, timestamp: string}|null Null when there is no usable snapshot.
	 */
	private static function fetch_wayback( string $url, string $as_of ): ?array {
		self::throttle_archive();
		// Built by hand: the page address carries its own "?", "&" and must be encoded as one value.
		$lookup                     = wp_safe_remote_get(
			'https://archive.org/wayback/available?url=' . rawurlencode( $url ) . '&timestamp=' . rawurlencode( $as_of ),
			array(
				'timeout'    => self::TIMEOUT,
				'user-agent' => self::user_agent(),
			)
		);
		self::$last_archive_request = microtime( true );
		if ( is_wp_error( $lookup ) || 200 !== (int) wp_remote_retrieve_response_code( $lookup ) ) {
			return null;
		}
		$json      = json_decode( wp_remote_retrieve_body( $lookup ), true );
		$closest   = is_array( $json ) && isset( $json['archived_snapshots']['closest'] ) && is_array( $json['archived_snapshots']['closest'] ) ? $json['archived_snapshots']['closest'] : array();
		$timestamp = isset( $closest['timestamp'] ) && is_scalar( $closest['timestamp'] ) ? (string) $closest['timestamp'] : '';
		if ( empty( $closest['available'] ) || ! preg_match( '/^\d{8,14}$/', $timestamp ) ) {
			return null;
		}

		// "id_" is the original page, without the Wayback toolbar and rewritten links.
		self::throttle_archive();
		$snapshot                   = wp_safe_remote_get(
			'https://web.archive.org/web/' . $timestamp . 'id_/' . $url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 3,
				'limit_response_size' => self::MAX_BODY,
				'user-agent'          => self::user_agent(),
			)
		);
		self::$last_archive_request = microtime( true );
		if ( is_wp_error( $snapshot ) || 200 !== (int) wp_remote_retrieve_response_code( $snapshot ) ) {
			return null;
		}
		return array(
			'data'      => self::parse( self::to_utf8( wp_remote_retrieve_body( $snapshot ), self::header( $snapshot, 'content-type' ) ) ),
			'timestamp' => $timestamp,
		);
	}

	/**
	 * Waits until the minimum interval since the last archive.org request has passed.
	 *
	 * @return void
	 */
	private static function throttle_archive(): void {
		/**
		 * Filters the minimum time between two requests to the Wayback Machine, in seconds.
		 *
		 * @param float $interval Default 1.
		 */
		$interval = (float) apply_filters( 'flaghoist_log_wayback_interval', 1.0 );
		if ( $interval <= 0 || 0.0 === self::$last_archive_request ) {
			return;
		}
		$wait = $interval - ( microtime( true ) - self::$last_archive_request );
		if ( $wait > 0 ) {
			usleep( (int) ( $wait * 1000000 ) );
		}
	}

	/**
	 * One response header as a string.
	 *
	 * @param array<string, mixed> $response Response.
	 * @param string               $name     Header.
	 * @return string
	 */
	private static function header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return is_array( $value ) ? (string) reset( $value ) : $value;
	}

	/**
	 * A response body in UTF-8, using the charset the server or the page declares.
	 *
	 * @param string $body         Raw body.
	 * @param string $content_type Content-Type header.
	 * @return string
	 */
	public static function to_utf8( string $body, string $content_type ): string {
		$charset = preg_match( '/charset=["\']?([\w-]+)/i', $content_type, $match ) ? $match[1] : self::declared_charset( $body );
		if ( '' === $charset || in_array( strtolower( $charset ), array( 'utf-8', 'utf8' ), true ) || ! in_array( strtoupper( $charset ), array_map( 'strtoupper', mb_list_encodings() ), true ) ) {
			return $body;
		}
		$converted = mb_convert_encoding( $body, 'UTF-8', $charset );
		return is_string( $converted ) ? $converted : $body;
	}

	/**
	 * The charset a page declares in its head (`<meta charset>` or the http-equiv form), read with the HTML API.
	 *
	 * @param string $html Page.
	 * @return string '' when none.
	 */
	private static function declared_charset( string $html ): string {
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();
			if ( 'BODY' === $tag ) {
				break;
			}
			if ( 'META' !== $tag ) {
				continue;
			}
			$charset = self::attribute( $processor, 'charset' );
			if ( '' === $charset && 'content-type' === strtolower( self::attribute( $processor, 'http-equiv' ) ) ) {
				$charset = preg_match( '/charset=["\']?([\w-]+)/i', self::attribute( $processor, 'content' ), $match ) ? $match[1] : '';
			}
			if ( '' !== $charset ) {
				return $charset;
			}
		}
		return '';
	}

	// Reading.

	/**
	 * Reads the card out of a page with the HTML API: og:title, og:description, og:image, then the twitter:* tags,
	 * then the title element, the description meta and `<link rel="image_src">`. Comments and scripts are never read.
	 *
	 * @param string $html Page, UTF-8.
	 * @return Parsed
	 */
	public static function parse( string $html ): array {
		$result = array(
			'title'       => '',
			'description' => '',
			'image_url'   => '',
			'canonical'   => '',
		);
		if ( '' === trim( $html ) ) {
			return $result;
		}

		$meta      = array();
		$title     = null;
		$links     = array();
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			switch ( $processor->get_tag() ) {
				case 'META':
					$name    = self::attribute( $processor, 'property' );
					$key     = strtolower( '' !== $name ? $name : self::attribute( $processor, 'name' ) );
					$content = self::attribute( $processor, 'content' );
					if ( '' !== $key && '' !== $content && ! isset( $meta[ $key ] ) ) {
						$meta[ $key ] = $content;
					}
					break;
				case 'TITLE':
					if ( null === $title ) {
						$title = $processor->get_modifiable_text();
					}
					break;
				case 'LINK':
					$href = self::attribute( $processor, 'href' );
					foreach ( explode( ' ', strtolower( (string) preg_replace( '/\s+/', ' ', self::attribute( $processor, 'rel' ) ) ) ) as $rel ) {
						if ( '' !== $href && in_array( $rel, array( 'image_src', 'canonical' ), true ) && ! isset( $links[ $rel ] ) ) {
							$links[ $rel ] = $href;
						}
					}
					break;
			}//end switch
		}//end while

		$pick = static function ( array $keys ) use ( $meta ): string {
			foreach ( $keys as $key ) {
				if ( isset( $meta[ $key ] ) ) {
					return $meta[ $key ];
				}
			}
			return '';
		};

		$result['title']       = $pick( array( 'og:title', 'twitter:title' ) );
		$result['description'] = $pick( array( 'og:description', 'twitter:description', 'description' ) );
		$result['image_url']   = $pick( array( 'og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src' ) );
		$result['canonical']   = $pick( array( 'og:url' ) );
		if ( '' === $result['title'] && null !== $title ) {
			$result['title'] = $title;
		}
		if ( '' === $result['image_url'] && isset( $links['image_src'] ) ) {
			$result['image_url'] = $links['image_src'];
		}
		if ( '' === $result['canonical'] && isset( $links['canonical'] ) ) {
			$result['canonical'] = $links['canonical'];
		}

		// Some sites put markup in their meta descriptions: keep the words only.
		foreach ( array( 'title', 'description' ) as $field ) {
			$result[ $field ] = trim( (string) preg_replace( '/\s+/u', ' ', Entry::html_to_text( $result[ $field ], ' ' ) ) );
		}
		$result['title']       = mb_substr( $result['title'], 0, 300 );
		$result['description'] = mb_substr( $result['description'], 0, 1000 );
		return $result;
	}

	/**
	 * An attribute's value, trimmed ('' when missing or valueless).
	 *
	 * @param WP_HTML_Tag_Processor $processor Processor on a tag.
	 * @param string                $name      Attribute.
	 * @return string
	 */
	private static function attribute( WP_HTML_Tag_Processor $processor, string $name ): string {
		$value = $processor->get_attribute( $name );
		return is_string( $value ) ? trim( $value ) : '';
	}

	// Copying pictures.

	/**
	 * Copies a picture into the Media Library, marked as copied by the timeline (Entry::META_COPIED). Only real images
	 * are accepted (an image content type, then core's own file type check), up to 5 MB.
	 *
	 * @param string $image_url Absolute address of the picture.
	 * @param string $title     Attachment title.
	 * @param string $alt       Alternative text.
	 * @param string $copied    The marker's value: `card` (a link card's or a logged post's picture) or `import`.
	 * @return int|WP_Error Attachment id.
	 */
	public static function sideload_image( string $image_url, string $title, string $alt = '', string $copied = 'card' ) {
		$image_url = Urls::normalize( $image_url );
		if ( '' === $image_url ) {
			return new WP_Error( 'flaghoist_log_link_preview_image', __( 'That is not the address of a picture.', 'flaghoist-log' ) );
		}
		// Copied before (another card, or a card fetched again after its cache ran out): the same attachment.
		$existing = self::find_copy( $image_url );
		if ( $existing > 0 ) {
			return $existing;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = wp_tempnam( $image_url );
		if ( ! $tmp ) {
			return new WP_Error( 'flaghoist_log_link_preview_image', __( 'No temporary file could be made for the picture.', 'flaghoist-log' ) );
		}
		$response = wp_safe_remote_get(
			$image_url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 3,
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => self::MAX_IMAGE,
				'user-agent'          => self::user_agent(),
			)
		);
		$type     = is_wp_error( $response ) ? '' : self::header( $response, 'content-type' );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! str_starts_with( strtolower( $type ), 'image/' ) || ! filesize( $tmp ) ) {
			wp_delete_file( $tmp );
			Logger::log( 'Picture not copied', self::log_context( $image_url ) );
			return new WP_Error( 'flaghoist_log_link_preview_image', __( 'The picture could not be downloaded.', 'flaghoist-log' ) );
		}

		$path = (string) wp_parse_url( $image_url, PHP_URL_PATH );
		$name = '' !== $path ? sanitize_file_name( basename( $path ) ) : '';
		if ( '' === $name || ! preg_match( '/\.(jpe?g|png|gif|webp|avif)$/i', $name ) ) {
			// No usable extension in the address: one from the real content type.
			$extensions = array(
				'image/jpeg' => 'jpg',
				'image/png'  => 'png',
				'image/gif'  => 'gif',
				'image/webp' => 'webp',
				'image/avif' => 'avif',
			);
			$mime       = strtolower( trim( explode( ';', $type )[0] ) );
			$name       = 'link-preview-' . substr( md5( $image_url ), 0, 8 ) . '.' . ( $extensions[ $mime ] ?? 'jpg' );
		}

		$attachment_id = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $tmp,
			),
			0,
			'' !== $title ? $title : null,
			array(
				'meta_input' => array(
					Entry::META_COPIED => 'import' === $copied ? 'import' : 'card',
					self::META_SOURCE  => sha1( $image_url ),
				),
			)
		);
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $tmp );
			return $attachment_id;
		}
		$alt = sanitize_text_field( $alt );
		if ( '' !== $alt ) {
			update_post_meta( (int) $attachment_id, Media_Alt::META, wp_slash( $alt ) );
		}
		return (int) $attachment_id;
	}

	/**
	 * The picture already copied from an address, among the pictures the timeline copied (a rare admin action: one meta
	 * query).
	 *
	 * @param string $image_url Address of the picture.
	 * @return int Attachment id, 0 when none.
	 */
	public static function find_copy( string $image_url ): int {
		$image_url = Urls::normalize( $image_url );
		if ( '' === $image_url ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => array( 'inherit', 'private' ),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a rare admin action.
					array(
						'key'   => self::META_SOURCE,
						'value' => sha1( $image_url ),
					),
					array(
						'key'     => Entry::META_COPIED,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		return isset( $ids[0] ) ? (int) $ids[0] : 0;
	}

	// Cache.

	/**
	 * The transient name for an address.
	 *
	 * @param string $url Normalised address.
	 * @return string
	 */
	public static function cache_key( string $url ): string {
		return self::CACHE_PREFIX . md5( $url );
	}

	/**
	 * What is remembered for an address, if still good: a card whose picture still exists, or a failure that is not
	 * asking for a fallback it never tried.
	 *
	 * @param string $url           Normalised address.
	 * @param bool   $wants_wayback Whether the caller offers the Wayback fallback.
	 * @return array{status: string, final_url: string, title: string, description: string, image_id: int, source: string}|null
	 */
	private static function cache_get( string $url, bool $wants_wayback ): ?array {
		$entry = get_transient( self::cache_key( $url ) );
		if ( ! is_array( $entry ) || ! isset( $entry['status'] ) ) {
			return null;
		}
		$entry = array(
			'status'      => 'ok' === $entry['status'] ? 'ok' : 'failed',
			'final_url'   => is_string( $entry['final_url'] ?? null ) ? $entry['final_url'] : $url,
			'title'       => is_string( $entry['title'] ?? null ) ? $entry['title'] : '',
			'description' => is_string( $entry['description'] ?? null ) ? $entry['description'] : '',
			'image_id'    => (int) ( $entry['image_id'] ?? 0 ),
			'source'      => 'wayback' === ( $entry['source'] ?? '' ) ? 'wayback' : 'live',
		);
		if ( 'ok' === $entry['status'] ) {
			// The copied picture was deleted: no longer a complete card.
			return $entry['image_id'] && 'attachment' !== get_post_type( $entry['image_id'] ) ? null : $entry;
		}
		return ! $wants_wayback || 'wayback' === $entry['source'] ? $entry : null;
	}

	/**
	 * Remembers a card (30 days) or a failure (a day).
	 *
	 * @param string               $url   Normalised address.
	 * @param array<string, mixed> $entry status, final_url, and for a card title, description, image_id, source.
	 * @return void
	 */
	private static function cache_put( string $url, array $entry ): void {
		$ok = isset( $entry['status'] ) && 'ok' === $entry['status'];
		set_transient( self::cache_key( $url ), $entry, $ok ? self::SUCCESS_TTL : self::FAILURE_TTL );
	}

	/**
	 * The card shape from a remembered entry.
	 *
	 * @param string               $url   The address asked for.
	 * @param array<string, mixed> $entry Entry.
	 * @return Card
	 */
	private static function card_from_cache( string $url, array $entry ): array {
		return array(
			'url'         => $url,
			'final_url'   => is_string( $entry['final_url'] ?? null ) ? $entry['final_url'] : $url,
			'title'       => is_string( $entry['title'] ?? null ) ? $entry['title'] : '',
			'description' => is_string( $entry['description'] ?? null ) ? $entry['description'] : '',
			'image_id'    => (int) ( $entry['image_id'] ?? 0 ),
			'source'      => 'wayback' === ( $entry['source'] ?? '' ) ? 'wayback' : 'live',
		);
	}

	/**
	 * Diagnostics context for an address: host and path only.
	 *
	 * @param string $url Address.
	 * @return array{host: string, path: string}
	 */
	private static function log_context( string $url ): array {
		return array(
			'host' => (string) wp_parse_url( $url, PHP_URL_HOST ),
			'path' => (string) wp_parse_url( $url, PHP_URL_PATH ),
		);
	}
}
