<?php
/**
 * The query rules of the timeline (`wall` in the code): request parameters in, WP_Query variables out, so the
 * `pre_get_posts` hook (Wall) and the filter blocks (Blocks) can never disagree.
 *
 * Rules, for a timeline view:
 * - one item per cross-post group: the entries flagged `sibling` (Taxonomies::FLAG_SIBLING) are left out;
 * - only the first post of a self-thread (replies carry `post_parent`);
 * - kinds in the "hidden" setting left out unless asked for;
 * - the visitor's filters: network, project, kind, language, year, month, free text.
 *
 * Built for years of history: thread collapsing uses the indexed `post_parent` column, never a meta lookup; the
 * filters and the sibling exclusion use the (indexed) taxonomy tables; the year counts live in one cached transient.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Timeline query rules.
 *
 * @phpstan-type Params array{network?: string, project?: string, kind?: string, language?: string, year?: int, month?: int, q?: string}
 * @phpstan-type Options array{hidden_kinds?: list<string>, in_kind_archive?: bool, per_page?: int, searching?: bool}
 */
final class Wall_Query {

	/** Longest free-text search, in characters. */
	private const SEARCH_LENGTH = 100;

	/**
	 * Request parameter → taxonomy, for the filters that are taxonomies.
	 *
	 * @return array<string, string>
	 */
	public static function taxonomy_params(): array {
		return array(
			'network'  => Taxonomies::NETWORK,
			'project'  => Taxonomies::WORKSPACE,
			'kind'     => Taxonomies::KIND,
			'language' => Taxonomies::LANGUAGE,
		);
	}

	/**
	 * Reads and cleans the filter parameters of a request (normally `$_GET`, unslashed). Unknown keys are ignored; a
	 * month without a valid year is dropped; a value that is not what its parameter must be (an array, an overlong
	 * string, a year of 12345) is dropped rather than guessed at.
	 *
	 * The date is `yr` and `mo`, not `year`: `year` is a core query var, so `/timeline/?year=2014` would be redirected
	 * to the core date archive. The text is `q`, not `s`: a request with `s` is a core search, which picks the theme's
	 * search template instead of the timeline's.
	 *
	 * @param mixed $request Request parameters.
	 * @return Params
	 */
	public static function params_from_request( $request ): array {
		$params = array();
		if ( ! is_array( $request ) ) {
			return $params;
		}

		$network  = self::slug( $request['network'] ?? null );
		$project  = self::slug( $request['project'] ?? null );
		$kind     = self::slug( $request['kind'] ?? null );
		$language = self::slug( $request['language'] ?? null );
		if ( null !== $network ) {
			$params['network'] = $network;
		}
		if ( null !== $project ) {
			$params['project'] = $project;
		}
		if ( null !== $kind ) {
			$params['kind'] = $kind;
		}
		if ( null !== $language ) {
			$params['language'] = $language;
		}

		$year = self::number( $request['yr'] ?? null, 4, 1970, 2100 );
		if ( null !== $year ) {
			$params['year'] = $year;
			$month          = self::number( $request['mo'] ?? null, 2, 1, 12 );
			if ( null !== $month ) {
				$params['month'] = $month;
			}
		}

		if ( isset( $request['q'] ) && is_string( $request['q'] ) ) {
			$text = trim( sanitize_text_field( $request['q'] ) );
			if ( '' !== $text ) {
				$params['q'] = mb_substr( $text, 0, self::SEARCH_LENGTH, 'UTF-8' );
			}
		}

		return $params;
	}

	/**
	 * A term slug from a request value (at most 100 characters).
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private static function slug( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$slug = sanitize_title( $value );
		return '' !== $slug && strlen( $slug ) <= 100 ? $slug : null;
	}

	/**
	 * A whole number given as digits only, within bounds.
	 *
	 * @param mixed $value  Raw value.
	 * @param int   $digits Most digits.
	 * @param int   $min    Smallest value.
	 * @param int   $max    Largest value.
	 * @return int|null
	 */
	private static function number( $value, int $digits, int $min, int $max ): ?int {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > $digits || ! ctype_digit( $value ) ) {
			return null;
		}
		$number = (int) $value;
		return $number >= $min && $number <= $max ? $number : null;
	}

	/**
	 * The WP_Query variables of the timeline's rules.
	 *
	 * @param array<string, mixed> $params  From params_from_request().
	 * @param array<string, mixed> $options hidden_kinds (kinds left out unless asked for), in_kind_archive (the request
	 *                                      is already a kind archive: nothing hidden), per_page, searching (the request
	 *                                      is a core search: it already carries `s`).
	 * @return array<string, mixed> `tax_query` is ONE group, to be added to whatever the query already has.
	 *
	 * @phpstan-param Params  $params
	 * @phpstan-param Options $options
	 */
	public static function build( array $params, array $options = array() ): array {
		$hidden   = array_values( array_filter( $options['hidden_kinds'] ?? array(), 'is_string' ) );
		$per_page = max( 1, (int) ( $options['per_page'] ?? 20 ) );

		$vars = array(
			'post_type'           => Post_Type::NAME,
			// Named statuses: left empty, WordPress adds for a logged-in reader every status registered as private,
			// such as a publisher's scheduled or failed posts, as if they had been posted. `readable` limits private
			// entries to their author unless the reader may read every private entry (WordPress's own rule).
			'post_status'         => is_user_logged_in() ? array( 'publish', 'private' ) : 'publish',
			'perm'                => 'readable',
			'post_parent'         => 0,
			'orderby'             => 'date',
			'order'               => 'DESC',
			'ignore_sticky_posts' => true,
			'posts_per_page'      => $per_page,
		);

		// One item per cross-post group: the siblings are left out by a NOT IN on the private flag term, not by a meta
		// query (postmeta has no index on the value: about 300 ms of a 330 ms feed at 50,000 entries, against 17 ms).
		$tax_clauses = array(
			array(
				'taxonomy' => Taxonomies::FLAG,
				'field'    => 'slug',
				'terms'    => array( Taxonomies::FLAG_SIBLING ),
				'operator' => 'NOT IN',
			),
		);
		foreach ( self::taxonomy_params() as $key => $taxonomy ) {
			if ( ! empty( $params[ $key ] ) ) {
				$tax_clauses[] = array(
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => array( $params[ $key ] ),
				);
			}
		}
		if ( $hidden && empty( $params['kind'] ) && empty( $options['in_kind_archive'] ) ) {
			$tax_clauses[] = array(
				'taxonomy' => Taxonomies::KIND,
				'field'    => 'slug',
				'terms'    => $hidden,
				'operator' => 'NOT IN',
			);
		}
		$vars['tax_query'] = array_merge( array( 'relation' => 'AND' ), $tax_clauses ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the indexed term tables, measured at 50,000 entries.

		if ( ! empty( $params['year'] ) ) {
			$date = array( 'year' => (int) $params['year'] );
			if ( ! empty( $params['month'] ) ) {
				$date['monthnum'] = (int) $params['month'];
			}
			$vars['date_query'] = array( $date );
		}

		if ( ! empty( $params['q'] ) && empty( $options['searching'] ) ) {
			$vars['s'] = $params['q'];
		}

		return $vars;
	}

	/**
	 * Published entries per year of the unfiltered feed (siblings, thread replies and hidden kinds left out), newest
	 * year first. Cached in one transient that the archive API clears once per batch and the timeline on any publish,
	 * unpublish, deletion or change of the hidden kinds.
	 *
	 * @return array<int, int> Year → count.
	 */
	public static function year_counts(): array {
		$cached = get_transient( Archive_Api::YEAR_COUNTS_TRANSIENT );
		if ( is_array( $cached ) ) {
			return array_map( 'intval', $cached );
		}

		global $wpdb;

		// The terms the feed leaves out, as term_taxonomy ids: ONE `NOT IN (subquery)`, the shape WP_Query uses.
		$tt_ids  = array();
		$sibling = get_term_by( 'slug', Taxonomies::FLAG_SIBLING, Taxonomies::FLAG );
		if ( $sibling instanceof \WP_Term ) {
			$tt_ids[] = (int) $sibling->term_taxonomy_id;
		}
		foreach ( Settings::hidden_kinds() as $kind ) {
			$term = get_term_by( 'slug', $kind, Taxonomies::KIND );
			if ( $term instanceof \WP_Term ) {
				$tt_ids[] = (int) $term->term_taxonomy_id;
			}
		}

		$sql  = 'SELECT YEAR(p.post_date) AS y, COUNT(*) AS c FROM %i p WHERE p.post_type = %s AND p.post_status = %s AND p.post_parent = 0';
		$args = array( $wpdb->posts, Post_Type::NAME, 'publish' );
		if ( $tt_ids ) {
			$sql .= ' AND p.ID NOT IN ( SELECT object_id FROM %i WHERE term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) ) . ') )';
			$args = array_merge( $args, array( $wpdb->term_relationships ), $tt_ids );
		}
		$sql .= ' GROUP BY y ORDER BY y DESC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared here: placeholders only (%i tables, %s, %d term ids); cached in a transient above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['y'] ] = (int) $row['c'];
		}

		set_transient( Archive_Api::YEAR_COUNTS_TRANSIENT, $counts, DAY_IN_SECONDS );
		return $counts;
	}
}
