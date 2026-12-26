<?php
/**
 * Reactions (Like, Celebrate...): entries of kind `reaction` record one, shown as a sentence ("Liked a post by Jane Doe").
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reaction registry and sentences.
 */
final class Reactions {

	public const META = '_flaghoist_log_reaction';

	/**
	 * The kind term of a reaction entry.
	 */
	public const KIND = 'reaction';

	/**
	 * Meta saying the reaction was given to a comment (`comment`); absent for a post.
	 */
	public const TARGET_META = '_flaghoist_log_reaction_target';

	/**
	 * The reaction an entry falls back to when it has none (or one whose addon is gone).
	 */
	public const FALLBACK = 'like';

	/**
	 * The reactions, slug => { label, emoji, line }, after the `flaghoist_log_reactions` filter. `line` is the
	 * timeline's sentence, with %s for "a post by {author}" (or "a post on {host}").
	 *
	 * @return array<string, array{label: string, emoji: string, line: string}>
	 */
	public static function all(): array {
		$reactions = apply_filters(
			'flaghoist_log_reactions',
			array(
				'like'       => array(
					'label' => __( 'Like', 'flaghoist-log' ),
					'emoji' => '👍',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Liked %s', 'flaghoist-log' ),
				),
				'love'       => array(
					'label' => __( 'Love', 'flaghoist-log' ),
					'emoji' => '❤️',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Loved %s', 'flaghoist-log' ),
				),
				'celebrate'  => array(
					'label' => __( 'Celebrate', 'flaghoist-log' ),
					'emoji' => '👏',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Celebrated %s', 'flaghoist-log' ),
				),
				'support'    => array(
					'label' => __( 'Support', 'flaghoist-log' ),
					'emoji' => '🤝',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Supported %s', 'flaghoist-log' ),
				),
				'insightful' => array(
					'label' => __( 'Insightful', 'flaghoist-log' ),
					'emoji' => '💡',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Found %s insightful', 'flaghoist-log' ),
				),
				'funny'      => array(
					'label' => __( 'Funny', 'flaghoist-log' ),
					'emoji' => '😄',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Found %s funny', 'flaghoist-log' ),
				),
				'curious'    => array(
					'label' => __( 'Curious', 'flaghoist-log' ),
					'emoji' => '🤔',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Was curious about %s', 'flaghoist-log' ),
				),
				'care'       => array(
					'label' => __( 'Care', 'flaghoist-log' ),
					'emoji' => '🤗',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Cared about %s', 'flaghoist-log' ),
				),
				'haha'       => array(
					'label' => __( 'Haha', 'flaghoist-log' ),
					'emoji' => '😆',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Laughed at %s', 'flaghoist-log' ),
				),
				'wow'        => array(
					'label' => __( 'Wow', 'flaghoist-log' ),
					'emoji' => '😮',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Was amazed by %s', 'flaghoist-log' ),
				),
				'sad'        => array(
					'label' => __( 'Sad', 'flaghoist-log' ),
					'emoji' => '😢',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Was saddened by %s', 'flaghoist-log' ),
				),
				'angry'      => array(
					'label' => __( 'Angry', 'flaghoist-log' ),
					'emoji' => '😠',
					/* translators: %s: link to the post, e.g. "a post by Jane Doe". */
					'line'  => __( 'Was angered by %s', 'flaghoist-log' ),
				),
			)
		);

		$result = array();
		foreach ( (array) $reactions as $slug => $reaction ) {
			if ( ! is_string( $slug ) || '' === $slug || ! is_array( $reaction ) || empty( $reaction['label'] ) || ! is_string( $reaction['label'] ) ) {
				continue;
			}
			$line = isset( $reaction['line'] ) && is_string( $reaction['line'] ) && false !== strpos( $reaction['line'], '%s' ) ? $reaction['line'] : '';
			if ( '' === $line ) {
				/* translators: 1: the reaction's name, e.g. "Like". 2: link to the post, e.g. "a post by Jane Doe". */
				$line = sprintf( __( 'Reacted "%1$s" to %2$s', 'flaghoist-log' ), $reaction['label'], '%s' );
			}
			$result[ sanitize_key( $slug ) ] = array(
				'label' => $reaction['label'],
				'emoji' => isset( $reaction['emoji'] ) && is_string( $reaction['emoji'] ) ? $reaction['emoji'] : '',
				'line'  => $line,
			);
		}
		return $result;
	}

	/**
	 * Whether a reaction slug is registered.
	 *
	 * @param mixed $slug Reaction slug.
	 * @return bool
	 */
	public static function is_valid( $slug ): bool {
		return is_string( $slug ) && array_key_exists( $slug, self::all() );
	}

	/**
	 * An entry's reaction: its stored slug, or the fallback when it has none or one no longer registered.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function get( int $post_id ): string {
		$slug = (string) get_post_meta( $post_id, self::META, true );
		return self::is_valid( $slug ) ? $slug : self::FALLBACK;
	}

	/**
	 * Stores an entry's reaction.
	 *
	 * @param int    $post_id Post id.
	 * @param string $slug    A registered slug.
	 */
	public static function set( int $post_id, string $slug ): void {
		if ( self::is_valid( $slug ) ) {
			update_post_meta( $post_id, self::META, $slug );
		}
	}

	/**
	 * What an entry's reaction was given to: `comment` or `post`.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function target( int $post_id ): string {
		return 'comment' === get_post_meta( $post_id, self::TARGET_META, true ) ? 'comment' : 'post';
	}

	/**
	 * "a post by {author}" or "a post on {host}" (or "a comment ..."): what the reaction was given to, as plain text.
	 *
	 * @param array<string, mixed> $quoted A copy from Quoted (may be empty).
	 * @param string               $url    Address of the post.
	 * @param string               $target `post` or `comment`.
	 * @return string
	 */
	public static function target_text( array $quoted, string $url, string $target = 'post' ): string {
		$comment = 'comment' === $target;
		$who     = '';
		if ( ! empty( $quoted['author_name'] ) ) {
			$who = $quoted['author_name'];
		} elseif ( ! empty( $quoted['author_handle'] ) ) {
			$who = '@' . $quoted['author_handle'];
		}
		if ( '' !== $who ) {
			/* translators: %s: the author of the comment. */
			$by = __( 'a comment by %s', 'flaghoist-log' );
			if ( ! $comment ) {
				/* translators: %s: the author of the post. */
				$by = __( 'a post by %s', 'flaghoist-log' );
			}
			return sprintf( $by, $who );
		}
		$host = preg_replace( '/^www\./i', '', (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return $comment ? __( 'a comment', 'flaghoist-log' ) : __( 'a post', 'flaghoist-log' );
		}
		/* translators: %s: the site the comment is on, e.g. linkedin.com. */
		$on = __( 'a comment on %s', 'flaghoist-log' );
		if ( ! $comment ) {
			/* translators: %s: the site the post is on, e.g. linkedin.com. */
			$on = __( 'a post on %s', 'flaghoist-log' );
		}
		return sprintf( $on, $host );
	}

	/**
	 * The plain sentence ("Liked a post by Jane Doe"), used as the entry's title.
	 *
	 * @param string               $slug   Reaction slug.
	 * @param array<string, mixed> $quoted A copy from Quoted (may be empty).
	 * @param string               $url    Address of the post.
	 * @param string               $target `post` or `comment`.
	 * @return string
	 */
	public static function sentence( string $slug, array $quoted, string $url, string $target = 'post' ): string {
		$all  = self::all();
		$slug = isset( $all[ $slug ] ) ? $slug : self::FALLBACK;
		$line = isset( $all[ $slug ] ) ? $all[ $slug ]['line'] : '%s';
		return sprintf( $line, self::target_text( $quoted, $url, $target ) );
	}
}
