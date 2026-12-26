<?php
/**
 * The timeline (`wall` in the code) on the site: which requests are the timeline (its own section, or the site's main
 * content: Log settings, Timeline), the one hook that applies the timeline's rules to the main query of those requests,
 * and the year counts kept fresh.
 *
 * The rules themselves (filters, hidden kinds, cross-post siblings, threads) are in Wall_Query; this class only decides
 * when they apply. It also checks the address words the settings screen offers (reserved words, clashes).
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Timeline views and the main-query hook.
 */
final class Wall {

	/** The timeline has its own address (`/timeline/` unless changed); the site's other content is untouched. */
	public const LOCATION_SECTION = 'section';

	/** The timeline is the site's main content: home page, core date archives and search. */
	public const LOCATION_MAIN = 'main';

	/** Default number of entries per page (filter `flaghoist_log_wall_per_page`). */
	public const PER_PAGE = 20;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'pre_get_posts', array( __CLASS__, 'scope_main_query' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status_change' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted_post' ), 10, 2 );
		// The hidden kinds change what the year index counts.
		add_action( 'add_option_' . Settings::OPTION, array( Archive_Api::class, 'changed' ), 10, 0 );
		add_action( 'update_option_' . Settings::OPTION, array( Archive_Api::class, 'changed' ), 10, 0 );
	}

	/**
	 * Whether the timeline is the site's main content.
	 *
	 * @return bool
	 */
	public static function is_main_mode(): bool {
		return self::LOCATION_MAIN === Settings::wall_location();
	}

	// Address words.

	/**
	 * Words an address word must not be: they already mean something to WordPress. (A word that clashes with one of
	 * the site's own pages is only warned about: conflicting_page().)
	 *
	 * @return list<string>
	 */
	public static function reserved_slugs(): array {
		return array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'wp-login', 'wp-login-php', 'feed', 'rss', 'rss2', 'atom', 'rdf', 'comments', 'embed', 'page', 'search', 'author', 'category', 'tag', 'attachment', 'trackback', 'xmlrpc', 'robots', 'sitemap', 'login', 'admin', 'dashboard' );
	}

	/**
	 * Checks a set of address words (the timeline's and the five archives'), keyed by a label for the messages: each
	 * must be given, not reserved, and different from the others.
	 *
	 * @param array<string, string> $bases Label → word.
	 * @return list<string> Error messages, empty when all is well.
	 */
	public static function validate_bases( array $bases ): array {
		$errors = array();
		$seen   = array();
		foreach ( $bases as $label => $base ) {
			$label = (string) $label;
			if ( '' === $base ) {
				/* translators: %s: which address word, e.g. "Timeline address word". */
				$errors[] = sprintf( __( '%s cannot be empty.', 'flaghoist-log' ), $label );
				continue;
			}
			if ( in_array( $base, self::reserved_slugs(), true ) ) {
				/* translators: 1: which address word, e.g. "Timeline address word". 2: the refused word. */
				$errors[] = sprintf( __( '%1$s: "%2$s" is reserved by WordPress, pick another word.', 'flaghoist-log' ), $label, $base );
			}
			if ( isset( $seen[ $base ] ) ) {
				/* translators: 1: which address word. 2: the other address word. 3: the word both use. */
				$errors[] = sprintf( __( '%1$s and %2$s cannot both be "%3$s".', 'flaghoist-log' ), $label, $seen[ $base ], $base );
			}
			$seen[ $base ] = $label;
		}
		return $errors;
	}

	/**
	 * A published page or post whose address is an address word (one would hide the other).
	 *
	 * @param string $base Address word.
	 * @return WP_Post|null
	 */
	public static function conflicting_page( string $base ): ?WP_Post {
		$page = get_page_by_path( $base, OBJECT, array( 'page', 'post' ) );
		return $page instanceof WP_Post && 'publish' === $page->post_status ? $page : null;
	}

	// Which requests are the timeline.

	/**
	 * The public taxonomies whose archives are timeline views.
	 *
	 * @return list<string>
	 */
	public static function taxonomies(): array {
		return array( Taxonomies::NETWORK, Taxonomies::WORKSPACE, Taxonomies::KIND, Taxonomies::HASHTAG, Taxonomies::LANGUAGE );
	}

	/**
	 * What kind of timeline view a query is.
	 *
	 * @param WP_Query $query The query.
	 * @return string `archive` (the timeline's own archive), `taxonomy`, or, only when the timeline is the site's main
	 *                content, `home`, `date`, `search`; '' when it is not a timeline view.
	 */
	public static function view_of( WP_Query $query ): string {
		if ( $query->is_post_type_archive( Post_Type::NAME ) ) {
			return 'archive';
		}
		if ( $query->is_tax( self::taxonomies() ) ) {
			return 'taxonomy';
		}
		if ( self::is_main_mode() ) {
			if ( $query->is_search() ) {
				return 'search';
			}
			if ( $query->is_date() ) {
				return 'date';
			}
			if ( $query->is_home() ) {
				return 'home';
			}
		}
		return '';
	}

	/**
	 * `pre_get_posts`: applies the timeline's rules to the main query of timeline views, and only there.
	 *
	 * @param WP_Query $query The query about to run.
	 * @return void
	 */
	public static function scope_main_query( WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}
		$view = self::view_of( $query );
		if ( '' === $view ) {
			return;
		}

		/**
		 * Filters whether the timeline's rules (filters, hidden kinds, cross-post siblings left out, threads collapsed)
		 * apply to this main query. A theme or plugin that builds its own query returns false.
		 *
		 * @param bool     $apply Whether to apply them. Default true.
		 * @param WP_Query $query The main query.
		 * @param string   $view  archive, taxonomy, home, date or search.
		 */
		if ( ! apply_filters( 'flaghoist_log_scope_wall_query', true, $query, $view ) ) {
			return;
		}

		$params = Wall_Query::params_from_request( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public, read-only filter form (GET); every value is cleaned to a slug or a number.

		/**
		 * Filters the number of entries per page of the timeline.
		 *
		 * @param int $per_page Entries per page. Default 20.
		 */
		$per_page = (int) apply_filters( 'flaghoist_log_wall_per_page', self::PER_PAGE );

		$vars = Wall_Query::build(
			$params,
			array(
				'hidden_kinds'    => Settings::hidden_kinds(),
				'in_kind_archive' => $query->is_tax( Taxonomies::KIND ),
				'per_page'        => $per_page,
				'searching'       => $query->is_search(),
			)
		);

		foreach ( $vars as $key => $value ) {
			if ( 'tax_query' === $key ) {
				// Other code may already have set one: ours is added as a second group, never replacing theirs.
				$existing = $query->get( $key );
				if ( is_array( $existing ) && array() !== $existing ) {
					$value = array(
						'relation' => 'AND',
						$existing,
						$value,
					);
				}
			}
			$query->set( $key, $value );
		}
	}

	// Year counts.

	/**
	 * An entry enters or leaves the published state: the year counts change.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 * @return void
	 */
	public static function on_status_change( $new_status, $old_status, $post ): void {
		if ( $post instanceof WP_Post && Post_Type::NAME === $post->post_type && ( 'publish' === $new_status || 'publish' === $old_status ) ) {
			Archive_Api::changed();
		}
	}

	/**
	 * An entry was deleted: the year counts change.
	 *
	 * @param int          $post_id Post id.
	 * @param WP_Post|null $post    Post.
	 * @return void
	 */
	public static function on_deleted_post( $post_id, $post = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- hook signature.
		if ( $post instanceof WP_Post && Post_Type::NAME === $post->post_type ) {
			Archive_Api::changed();
		}
	}
}
