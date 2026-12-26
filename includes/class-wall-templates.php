<?php
/**
 * The timeline's block templates (`register_block_template()`; the active theme's own files and the Site Editor's
 * copies win), the `flaghoist-log/wall-feed` pattern, and the scoping of a Query Loop that asks for it.
 *
 * The markup is in templates/*.html. A plain .html file has no gettext, so its few words are tokens filled in here:
 * `{{NOTHING_HERE}}`, `{{PERMALINK}}`; `{{WALL_FEED}}` pulls in templates/parts/wall-feed.html (filters and feed), so
 * the timeline, the archives and the pattern never drift apart.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Block;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Templates, pattern and Query Loop scoping.
 */
final class Wall_Templates {

	/** Template names start with this (`flaghoist-log//single-flaghoist_log_post`). */
	public const PLUGIN = 'flaghoist-log';

	/** The pattern's name. */
	public const PATTERN = 'flaghoist-log/wall-feed';

	/**
	 * Marker class for a Query Loop of timeline entries that is NOT set to inherit the main query (a theme's own, say)
	 * and wants the timeline's one-entry-per-group scoping: it goes on the loop's Post Template block, the block core's
	 * `query_loop_block_query_vars` filter receives. The plugin's own templates inherit the main query, which Wall
	 * scopes; a Query Loop without this class is never touched, so a theme keeps full control of its own query.
	 */
	public const DEFAULT_QUERY_CLASS = 'flaghoist-log-default-query';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'init', array( __CLASS__, 'register_pattern' ) );
		add_filter( 'query_loop_block_query_vars', array( __CLASS__, 'scope_archive_query' ), 10, 2 );
	}

	/**
	 * The template names: slug → name.
	 *
	 * @return array<string, string>
	 */
	public static function names(): array {
		$names = array(
			'single-' . Post_Type::NAME  => self::PLUGIN . '//single-' . Post_Type::NAME,
			'archive-' . Post_Type::NAME => self::PLUGIN . '//archive-' . Post_Type::NAME,
		);
		foreach ( array_keys( Taxonomies::public_definitions() ) as $taxonomy ) {
			$names[ 'taxonomy-' . $taxonomy ] = self::PLUGIN . '//taxonomy-' . $taxonomy;
		}
		return $names;
	}

	/**
	 * Registers the templates: one entry, the timeline, and one archive per public taxonomy (network, project, kind,
	 * hashtag, language), which share one markup file.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_block_template(
			self::PLUGIN . '//single-' . Post_Type::NAME,
			array(
				'title'       => __( 'Timeline post', 'flaghoist-log' ),
				'description' => __( 'One timeline post: its text, pictures, link card, video, thread and the other networks it was also posted to.', 'flaghoist-log' ),
				'post_types'  => array( Post_Type::NAME ),
				'plugin'      => self::PLUGIN,
				'content'     => self::content( 'single-' . Post_Type::NAME . '.html' ),
			)
		);
		register_block_template(
			self::PLUGIN . '//archive-' . Post_Type::NAME,
			array(
				'title'       => __( 'Timeline', 'flaghoist-log' ),
				'description' => __( 'The timeline: one entry per post, with filters and a year index.', 'flaghoist-log' ),
				'plugin'      => self::PLUGIN,
				'content'     => self::content( 'archive-' . Post_Type::NAME . '.html' ),
			)
		);
		foreach ( Taxonomies::public_definitions() as $taxonomy => $definition ) {
			register_block_template(
				self::PLUGIN . '//taxonomy-' . $taxonomy,
				array(
					/* translators: %s: what the archive lists by, e.g. Network. */
					'title'       => sprintf( __( 'Timeline: %s archive', 'flaghoist-log' ), $definition['singular'] ),
					'description' => __( 'The timeline filtered to one network, project, kind, hashtag or language.', 'flaghoist-log' ),
					'plugin'      => self::PLUGIN,
					'content'     => self::content( 'taxonomy-wall.html' ),
				)
			);
		}
	}

	/**
	 * Registers the pattern: the filters and the feed, for the theme's Blog Home template (when the timeline is the
	 * site's main content) or any page.
	 *
	 * @return void
	 */
	public static function register_pattern(): void {
		register_block_pattern(
			self::PATTERN,
			array(
				'title'       => __( 'Timeline feed', 'flaghoist-log' ),
				'description' => __( 'The timeline: filters, a year index and the feed of entries.', 'flaghoist-log' ),
				'categories'  => array( 'query' ),
				'content'     => self::content( 'parts/wall-feed.html' ),
			)
		);
	}

	/**
	 * One of the plugin's template files, its tokens filled in.
	 *
	 * @param string $filename File name under templates/.
	 * @return string
	 */
	public static function content( string $filename ): string {
		$html = self::read( $filename );
		if ( str_contains( $html, '{{WALL_FEED}}' ) ) {
			$html = str_replace( '{{WALL_FEED}}', self::read( 'parts/wall-feed.html' ), $html );
		}
		return str_replace(
			array( '{{NOTHING_HERE}}', '{{PERMALINK}}' ),
			array( esc_html__( 'Nothing to show here yet.', 'flaghoist-log' ), esc_html__( 'Permalink', 'flaghoist-log' ) ),
			$html
		);
	}

	/**
	 * A template file's markup (read once per request).
	 *
	 * @param string $filename File name under templates/.
	 * @return string
	 */
	private static function read( string $filename ): string {
		static $files = array();
		if ( ! isset( $files[ $filename ] ) ) {
			$path               = FLAGHOIST_LOG_DIR . '/templates/' . $filename;
			$files[ $filename ] = (string) Files::read( $path );
		}
		return $files[ $filename ];
	}

	/**
	 * Leaves the cross-post siblings out of a Query Loop of timeline entries that carries DEFAULT_QUERY_CLASS. Never
	 * touches any other Query Loop.
	 *
	 * @param array<string, mixed> $query Query variables the Query Loop is about to run.
	 * @param WP_Block             $block The Post Template block (its context holds the Query Loop's settings).
	 * @return array<string, mixed>
	 */
	public static function scope_archive_query( $query, $block ): array {
		$query = is_array( $query ) ? $query : array();
		if ( ! $block instanceof WP_Block ) {
			return $query;
		}
		$class_name = $block->parsed_block['attrs']['className'] ?? '';
		$classes    = is_string( $class_name ) ? preg_split( '/\s+/', $class_name, -1, PREG_SPLIT_NO_EMPTY ) : array();
		$post_type  = $block->context['query']['postType'] ?? '';
		if ( Post_Type::NAME !== $post_type || ! is_array( $classes ) || ! in_array( self::DEFAULT_QUERY_CLASS, $classes, true ) ) {
			return $query;
		}
		// By the private flag term (indexed), not by a meta query (reads every row of the key).
		$skip_siblings      = array(
			'taxonomy' => Taxonomies::FLAG,
			'field'    => 'slug',
			'terms'    => array( Taxonomies::FLAG_SIBLING ),
			'operator' => 'NOT IN',
		);
		$existing           = is_array( $query['tax_query'] ?? null ) ? $query['tax_query'] : array();
		$query['tax_query'] = array() === $existing ? array( $skip_siblings ) : array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the indexed term tables.
			'relation' => 'AND',
			$existing,
			$skip_siblings,
		);
		return $query;
	}
}
