<?php
/**
 * Content styles: what kind of text a network takes (short text, long form with a title, video by address). A registry, so code asks what a style needs instead of testing its name.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content styles registry.
 */
final class Content_Styles {

	/**
	 * The style used when a network row holds a key the registry doesn't know (for
	 * example a style an addon registered and was later deactivated).
	 */
	public const FALLBACK = 'short_text';

	/**
	 * Built-in entries. Every key is optional except `label`; defaults() fills the rest.
	 *
	 * - label:       shown in the Networks form.
	 * - description: help text shown next to the label in the Networks form.
	 * - char_limit:  whether a character counter/limit applies to the variant text.
	 * - title:       'excerpt' (title derived from the text, no title field) or 'field'
	 *                (the composer shows a Title field; blank falls back to the excerpt).
	 * - text:        'required', 'optional' or 'none': the variant text/description.
	 * - video_url:   whether the composer shows a video URL field (required when shown).
	 * - kind:        the kind term entries of this style get.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function built_in(): array {
		return array(
			'short_text' => array(
				'label'       => __( 'Short text', 'flaghoist-log' ),
				'description' => __( 'A character-limited social post.', 'flaghoist-log' ),
				'char_limit'  => true,
				'title'       => 'excerpt',
				'text'        => 'required',
				'video_url'   => false,
				'kind'        => 'post',
			),
			'long_form'  => array(
				'label'       => __( 'Long form', 'flaghoist-log' ),
				'description' => __( 'A title and an open-length body, e.g. another WordPress site.', 'flaghoist-log' ),
				'char_limit'  => false,
				'title'       => 'field',
				'text'        => 'required',
				'video_url'   => false,
				'kind'        => 'article',
			),
			'video'      => array(
				'label'       => __( 'Video', 'flaghoist-log' ),
				'description' => __( 'A link-only video entry (YouTube, PeerTube), embedded by URL and never imported into the Media Library.', 'flaghoist-log' ),
				'char_limit'  => false,
				'title'       => 'field',
				'text'        => 'optional',
				'video_url'   => true,
				'kind'        => 'video',
			),
		);
	}

	/**
	 * Fills every optional key of an entry so callers never need isset() checks.
	 *
	 * @param string $key   Style key.
	 * @param mixed  $entry Raw entry.
	 * @return array<string, mixed>
	 */
	private static function normalize_entry( string $key, $entry ): array {
		return array_merge(
			array(
				'key'         => $key,
				'label'       => $key,
				'description' => '',
				'char_limit'  => true,
				'title'       => 'excerpt',
				'text'        => 'required',
				'video_url'   => false,
				'kind'        => 'post',
			),
			is_array( $entry ) ? $entry : array(),
			array( 'key' => $key )
		);
	}

	/**
	 * Every registered style, keyed by style key, after the `flaghoist_log_content_styles`
	 * filter. Entries a filter returns malformed (a non-string key, a non-array entry) are
	 * dropped rather than trusted.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$styles = apply_filters( 'flaghoist_log_content_styles', self::built_in() );
		$result = array();

		foreach ( (array) $styles as $key => $entry ) {
			if ( ! is_string( $key ) || '' === $key || ! is_array( $entry ) ) {
				continue;
			}
			$key            = sanitize_key( $key );
			$result[ $key ] = self::normalize_entry( $key, $entry );
		}

		if ( ! isset( $result[ self::FALLBACK ] ) ) {
			$built_in                 = self::built_in();
			$result[ self::FALLBACK ] = self::normalize_entry( self::FALLBACK, $built_in[ self::FALLBACK ] );
		}

		return $result;
	}

	/**
	 * Whether a style key is registered.
	 *
	 * @param string $key Style key.
	 * @return bool
	 */
	public static function exists( $key ): bool {
		$all = self::all();
		return is_string( $key ) && isset( $all[ $key ] );
	}

	/**
	 * Returns a registered style's entry, falling back to the default style for an unknown
	 * key so a variant of a deactivated addon's style still renders and validates.
	 *
	 * @param string $key Style key.
	 * @return array<string, mixed>
	 */
	public static function get( $key ): array {
		$all = self::all();
		return is_string( $key ) && isset( $all[ $key ] ) ? $all[ $key ] : $all[ self::FALLBACK ];
	}

	/**
	 * The entry for a network row's content style.
	 *
	 * @param array<string, mixed>|null $network Network.
	 * @return array<string, mixed>
	 */
	public static function for_network( ?array $network ): array {
		return self::get( is_array( $network ) && isset( $network['content_style'] ) ? $network['content_style'] : self::FALLBACK );
	}

	/**
	 * Validates a submitted style key: a registered key is kept, anything else becomes
	 * the fallback.
	 *
	 * @param mixed $key Submitted key.
	 * @return string
	 */
	public static function sanitize_key_or_default( $key ): string {
		return self::exists( $key ) ? $key : self::FALLBACK;
	}
}
