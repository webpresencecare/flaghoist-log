<?php
/**
 * The RSS feeds of log posts, switched off on their own (Settings, `feeds`), whatever WordPress's Settings, Reading
 * say: the timeline's feed (`/timeline/feed/`), its archives' feeds (network, project, kind, hashtag, language), an
 * entry's comments feed, and, when the timeline is the site's main content, the date and search feeds (they list log
 * posts then; the site's main feed lists blog posts in both places, so it stays). Those addresses answer "not found", with the theme's 404 template, and pages no longer
 * announce them in their `<link rel="alternate">` tags. The site's other feeds stay; a search feed of the site (the
 * timeline being a section) lists the rest of the site without log posts.
 *
 * A feed reader asking "changed since?" gets the 404 too: core answers that question with "not modified" when it sends
 * the headers, before the template step, so while the feeds are off a request for one of them is read as a plain
 * request (no_not_modified()).
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feeds of log posts.
 */
final class Feeds {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		// After core's redirect_canonical (10): it would send a "not found" entry feed to the entry's page. The template
		// loader, which serves feeds, runs after every callback of this action.
		add_action( 'template_redirect', array( __CLASS__, 'refuse' ), 11 );
		add_filter( 'pre_handle_404', array( __CLASS__, 'no_not_modified' ), 10, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'leave_out_of_search_feed' ) );
		foreach ( array( 'feed_links_extra_show_post_type_archive_feed', 'feed_links_extra_show_tax_feed', 'feed_links_extra_show_post_comments_feed', 'feed_links_extra_show_search_feed' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'show_link' ) );
		}
	}

	/**
	 * Whether the feeds of log posts are on.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return Settings::values()['feeds'];
	}

	/**
	 * Whether a query lists log posts in a feed, or would if it were one: a timeline view (the timeline, its archives,
	 * and in main mode the home page, dates and search), a log post's own page, or a query asking for log posts.
	 *
	 * @param WP_Query $query The query.
	 * @return bool
	 */
	public static function lists_log_posts( WP_Query $query ): bool {
		if ( '' !== Wall::view_of( $query ) || $query->is_singular( Post_Type::NAME ) ) {
			return true;
		}
		// An entry's comments feed by its id (`?p=<id>&feed=rss2`): the query has no post type and no queried object.
		$id = (int) $query->get( 'p' );
		return in_array( Post_Type::NAME, (array) $query->get( 'post_type' ), true ) || ( $id > 0 && Post_Type::NAME === get_post_type( $id ) );
	}

	/**
	 * `pre_get_posts`: the site's search feed (not a timeline view) lists every searchable post type, log posts
	 * included; while their feeds are off it lists the others only.
	 *
	 * @param WP_Query $query The query about to run.
	 * @return void
	 */
	public static function leave_out_of_search_feed( WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_feed() || ! $query->is_search() || self::enabled() ) {
			return;
		}
		$types = $query->get( 'post_type' );
		if ( '' !== $types && 'any' !== $types && array() !== $types ) {
			return;
		}
		if ( '' !== Wall::view_of( $query ) ) {
			return;
		}
		$query->set( 'post_type', array_values( array_diff( get_post_types( array( 'exclude_from_search' => false ) ), array( Post_Type::NAME ) ) ) );
	}

	/**
	 * `pre_handle_404` (after the main query, before core sends the headers): core answers a feed reader's "changed
	 * since?" (`If-None-Match`, `If-Modified-Since`) with "not modified" and stops there (WP::send_headers()), so
	 * refuse() would never run. While the feeds of log posts are off, a request for one of them drops those two
	 * headers: core then goes on, and refuse() answers "not found".
	 *
	 * @param mixed $preempt Whether another plugin handles the 404 itself: returned as it came.
	 * @param mixed $query   The main query.
	 * @return mixed
	 */
	public static function no_not_modified( $preempt, $query = null ) {
		if ( ! self::enabled() && $query instanceof WP_Query && $query->is_feed() && self::lists_log_posts( $query ) ) {
			unset( $_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
		}
		return $preempt;
	}

	/**
	 * `template_redirect`: a feed of log posts, while they are off, becomes a "not found" page.
	 *
	 * @return void
	 */
	public static function refuse(): void {
		global $wp_query;
		if ( self::enabled() || ! $wp_query instanceof WP_Query || ! $wp_query->is_feed() || ! self::lists_log_posts( $wp_query ) ) {
			return;
		}
		$wp_query->set_404();
		// set_404() keeps the feed flag; without it the template loader would still serve the feed.
		$wp_query->is_feed = false;
		if ( ! headers_sent() ) {
			status_header( 404 );
			nocache_headers();
			// Core already announced a feed (WP::send_headers()); the theme's 404 page is HTML.
			header( 'Content-Type: ' . get_option( 'html_type' ) . '; charset=' . get_option( 'blog_charset' ) );
		}
	}

	/**
	 * Core's feed link filters (`feed_links_extra_show_*`, run on the page whose feed they announce): no
	 * `<link rel="alternate">` to a feed of log posts while they are off.
	 *
	 * @param mixed $show Whether core shows the link.
	 * @return bool
	 */
	public static function show_link( $show ): bool {
		global $wp_query;
		if ( ! $show || self::enabled() ) {
			return (bool) $show;
		}
		return ! ( $wp_query instanceof WP_Query && self::lists_log_posts( $wp_query ) );
	}
}
