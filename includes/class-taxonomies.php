<?php
/**
 * The timeline's taxonomies.
 *
 * Public (archives, filters, REST): network, project (`workspace` in the code), kind, hashtag, language. Private: the
 * account each entry belongs to, and flags (`sibling`: a cross-post that is not the group's shown entry, left out of
 * the feed with an indexed term instead of a slow meta query).
 *
 * Networks, projects and accounts are the plugin's registries (Networks, Workspaces, Accounts): one term each, their
 * fields in term meta. An entry's network and project follow from its account.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the taxonomies and assigns their terms.
 */
final class Taxonomies {

	public const NETWORK   = 'flaghoist_log_network';
	public const WORKSPACE = 'flaghoist_log_workspace';
	public const KIND      = 'flaghoist_log_kind';
	public const HASHTAG   = 'flaghoist_log_hashtag';
	public const LANGUAGE  = 'flaghoist_log_language';
	public const ACCOUNT   = 'flaghoist_log_account';
	public const FLAG      = 'flaghoist_log_flag';

	/** Flag of a cross-post that is not its group's shown entry. */
	public const FLAG_SIBLING = 'sibling';

	/** A hashtag in plain text: `#123`, `page#anchor` and `&#38;` are not hashtags. Group 1 is the tag without #. */
	public const HASHTAG_PATTERN = '/(?<![\p{L}\p{N}_&\/#])#([\p{L}\p{N}_]*\p{L}[\p{L}\p{N}_]*)/u';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'save_post_' . Post_Type::NAME, array( __CLASS__, 'on_save_post' ), 20, 2 );
		add_filter( 'rest_' . self::HASHTAG . '_query', array( __CLASS__, 'hide_unused_terms' ) );
		add_filter( 'rest_' . self::LANGUAGE . '_query', array( __CLASS__, 'hide_unused_terms' ) );
		add_filter( 'rest_prepare_' . self::HASHTAG, array( __CLASS__, 'hide_unused_term' ), 10, 2 );
		add_filter( 'rest_prepare_' . self::LANGUAGE, array( __CLASS__, 'hide_unused_term' ), 10, 2 );
	}

	/**
	 * Hashtags and languages in REST: visitors only get terms of published entries (term counts count those), so the
	 * hashtags of private entries stay private.
	 *
	 * @param array<string, mixed> $args Term query.
	 * @return array<string, mixed>
	 */
	public static function hide_unused_terms( $args ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			$args['hide_empty'] = true;
		}
		return $args;
	}

	/**
	 * The same for one hashtag or language read by its id: one no published entry uses is not found.
	 *
	 * @param mixed $response Response.
	 * @param mixed $term     Term.
	 * @return mixed The response, or a not-found error.
	 */
	public static function hide_unused_term( $response, $term ) {
		if ( $term instanceof \WP_Term && 0 === (int) $term->count && ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error( 'rest_term_invalid', __( 'Term does not exist.', 'flaghoist-log' ), array( 'status' => 404 ) );
		}
		return $response;
	}

	/**
	 * The public taxonomies: address word key (Settings bases) and labels.
	 *
	 * @return array<string, array{base: string, name: string, singular: string, ui: bool}>
	 * @phpstan-return array<lowercase-string&non-falsy-string, array{base: string, name: string, singular: string, ui: bool}>
	 */
	public static function public_definitions(): array {
		return array(
			self::NETWORK   => array(
				'base'     => 'network',
				'name'     => __( 'Networks', 'flaghoist-log' ),
				'singular' => __( 'Network', 'flaghoist-log' ),
				'ui'       => false,
			),
			self::WORKSPACE => array(
				'base'     => 'project',
				'name'     => __( 'Projects', 'flaghoist-log' ),
				'singular' => __( 'Project', 'flaghoist-log' ),
				'ui'       => false,
			),
			self::KIND      => array(
				'base'     => 'kind',
				'name'     => __( 'Kinds', 'flaghoist-log' ),
				'singular' => __( 'Kind', 'flaghoist-log' ),
				'ui'       => false,
			),
			self::HASHTAG   => array(
				'base'     => 'hashtag',
				'name'     => __( 'Hashtags', 'flaghoist-log' ),
				'singular' => __( 'Hashtag', 'flaghoist-log' ),
				'ui'       => true,
			),
			self::LANGUAGE  => array(
				'base'     => 'language',
				'name'     => __( 'Languages', 'flaghoist-log' ),
				'singular' => __( 'Language', 'flaghoist-log' ),
				'ui'       => true,
			),
		);
	}

	/**
	 * A public taxonomy's address word (`network`, `project`... or what the site owner chose).
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string
	 */
	public static function get_base( string $taxonomy ): string {
		$definitions = self::public_definitions();
		$key         = $definitions[ $taxonomy ]['base'] ?? '';
		return '' !== $key ? Settings::base( $key ) : $taxonomy;
	}

	/**
	 * Registers every taxonomy.
	 *
	 * @return void
	 */
	public static function register(): void {
		$private = array(
			'public'             => false,
			'publicly_queryable' => false,
			'hierarchical'       => false,
			'show_ui'            => false,
			'show_in_menu'       => false,
			'show_in_rest'       => false,
			'show_admin_column'  => false,
			'show_in_nav_menus'  => false,
			'show_tagcloud'      => false,
			'query_var'          => false,
			'rewrite'            => false,
		);
		register_taxonomy(
			self::FLAG,
			Post_Type::NAME,
			array_merge(
				$private,
				array(
					'labels' => array(
						'name'          => __( 'Log post flags', 'flaghoist-log' ),
						'singular_name' => __( 'Log post flag', 'flaghoist-log' ),
					),
				)
			)
		);
		register_taxonomy(
			self::ACCOUNT,
			Post_Type::NAME,
			array_merge(
				$private,
				array(
					'labels' => array(
						'name'          => __( 'Accounts', 'flaghoist-log' ),
						'singular_name' => __( 'Account', 'flaghoist-log' ),
					),
				)
			)
		);

		$capabilities = array(
			'manage_terms' => 'manage_options',
			'edit_terms'   => 'manage_options',
			'delete_terms' => 'manage_options',
			'assign_terms' => 'manage_options',
		);
		foreach ( self::public_definitions() as $taxonomy => $definition ) {
			register_taxonomy(
				$taxonomy,
				Post_Type::NAME,
				array(
					'labels'            => array(
						'name'          => $definition['name'],
						'singular_name' => $definition['singular'],
					),
					'public'            => true,
					'hierarchical'      => false,
					// Networks and projects have their own screens, kinds are a fixed list; hashtags and languages are
					// assigned automatically but can be browsed and tidied in Log settings (Hashtags and Languages tabs).
					'show_ui'           => $definition['ui'],
					// Their screens are tabs of Log settings (Admin), not menu entries.
					'show_in_menu'      => false,
					'show_admin_column' => false,
					'show_in_rest'      => true,
					'rewrite'           => array(
						'slug'       => self::get_base( $taxonomy ),
						'with_front' => false,
					),
					'capabilities'      => $capabilities,
				)
			);
		}//end foreach
	}

	// Kinds.

	/**
	 * The kinds of entries: slug → label.
	 *
	 * @return array<string, string>
	 */
	public static function get_kinds(): array {
		/**
		 * Filters the kinds of entries.
		 *
		 * @param array<string, string> $kinds Slug → label.
		 */
		$kinds  = apply_filters(
			'flaghoist_log_kinds',
			array(
				'post'     => __( 'Post', 'flaghoist-log' ),
				'reply'    => __( 'Reply', 'flaghoist-log' ),
				'repost'   => __( 'Repost', 'flaghoist-log' ),
				'quote'    => __( 'Quote', 'flaghoist-log' ),
				'video'    => __( 'Video', 'flaghoist-log' ),
				'article'  => __( 'Article', 'flaghoist-log' ),
				'reaction' => __( 'Reaction', 'flaghoist-log' ),
			)
		);
		$result = array();
		foreach ( (array) $kinds as $slug => $label ) {
			if ( is_string( $slug ) && '' !== $slug && is_string( $label ) ) {
				$result[ sanitize_title( $slug ) ] = $label;
			}
		}
		return $result;
	}

	/**
	 * Whether a kind is registered.
	 *
	 * @param mixed $kind Kind slug.
	 * @return bool
	 */
	public static function is_valid_kind( $kind ): bool {
		return is_string( $kind ) && array_key_exists( $kind, self::get_kinds() );
	}

	/**
	 * Creates the missing kind terms.
	 *
	 * @return void
	 */
	public static function ensure_kind_terms(): void {
		foreach ( self::get_kinds() as $slug => $label ) {
			if ( ! term_exists( $slug, self::KIND ) ) {
				wp_insert_term( $label, self::KIND, array( 'slug' => $slug ) );
			}
		}
	}

	/**
	 * An entry's kind slug ('' when none).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function get_kind( int $post_id ): string {
		$terms = get_the_terms( $post_id, self::KIND );
		return is_array( $terms ) && $terms ? $terms[0]->slug : '';
	}

	/**
	 * Sets an entry's kind.
	 *
	 * @param int    $post_id Post id.
	 * @param string $kind    Kind slug (registered).
	 * @return void
	 */
	public static function set_kind( int $post_id, string $kind ): void {
		self::ensure_kind_terms();
		wp_set_object_terms( $post_id, array( $kind ), self::KIND, false );
	}

	// Accounts and flags.

	/**
	 * An entry's account term id (0 when none).
	 *
	 * @param int $post_id Post id.
	 * @return int
	 */
	public static function account_id( int $post_id ): int {
		$terms = get_the_terms( $post_id, self::ACCOUNT );
		return is_array( $terms ) && $terms ? (int) $terms[0]->term_id : 0;
	}

	/**
	 * Sets an entry's account, then its network, project and network key from it.
	 *
	 * @param int $post_id    Post id.
	 * @param int $account_id Account term id.
	 * @return void
	 */
	public static function set_account( int $post_id, int $account_id ): void {
		wp_set_object_terms( $post_id, array( $account_id ), self::ACCOUNT, false );
		self::assign_from_account( $post_id );
	}

	/**
	 * Whether an entry is a hidden cross-post sibling.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function is_sibling( int $post_id ): bool {
		return has_term( self::FLAG_SIBLING, self::FLAG, $post_id );
	}

	/**
	 * Marks an entry as a hidden cross-post sibling, or not.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $sibling Hidden from the feed.
	 * @return void
	 */
	public static function set_sibling( int $post_id, bool $sibling ): void {
		wp_set_object_terms( $post_id, $sibling ? array( self::FLAG_SIBLING ) : array(), self::FLAG, false );
	}

	// Assignment.

	/**
	 * After an entry is saved (also from the block editor): its terms follow its account and text.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 * @return void
	 */
	public static function on_save_post( $post_id, $post ): void {
		if ( wp_is_post_revision( (int) $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		self::assign( (int) $post_id );
	}

	/**
	 * Network, project and network key from the entry's account.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed>|null The network, or null without an account.
	 */
	public static function assign_from_account( int $post_id ): ?array {
		$account = Entry::account( $post_id );
		$network = $account ? Networks::get( (int) $account['network_id'] ) : null;
		if ( ! $account || ! $network ) {
			return null;
		}
		Entry::stamp_network_key( $post_id, (string) $network['network_key'] );
		wp_set_object_terms( $post_id, array( (int) $network['id'] ), self::NETWORK, false );
		$workspace_id = (int) $account['workspace_id'];
		wp_set_object_terms( $post_id, $workspace_id > 0 ? array( $workspace_id ) : array(), self::WORKSPACE, false );
		return $network;
	}

	/**
	 * Every derived term of an entry: network and project (from the account), kind (an explicit one wins, else the
	 * one it has, else the network's content style's), hashtags (from the text, plus extra ones; an archived entry keeps
	 * the ones it had), language (when given).
	 *
	 * @param int           $post_id        Post id.
	 * @param string|null   $kind           Kind slug.
	 * @param string|null   $language       Language (code or name).
	 * @param array<string> $extra_hashtags Hashtags that are not in the text.
	 * @return void
	 */
	public static function assign( int $post_id, ?string $kind = null, ?string $language = null, array $extra_hashtags = array() ): void {
		if ( $post_id <= 0 || Post_Type::NAME !== get_post_type( $post_id ) ) {
			return;
		}
		$network = self::assign_from_account( $post_id );

		if ( null !== $kind && self::is_valid_kind( $kind ) ) {
			self::set_kind( $post_id, $kind );
		} elseif ( $network && '' === self::get_kind( $post_id ) ) {
			// Never guessed without a network: the first save of a new entry runs before its account is set.
			$style = Content_Styles::for_network( $network );
			self::set_kind( $post_id, self::is_valid_kind( $style['kind'] ) ? (string) $style['kind'] : 'post' );
		}

		if ( Entry::is_archived( $post_id ) ) {
			$existing       = wp_get_object_terms( $post_id, self::HASHTAG, array( 'fields' => 'names' ) );
			$extra_hashtags = array_merge( is_array( $existing ) ? array_map( 'strval', $existing ) : array(), $extra_hashtags );
		}
		self::set_hashtags( $post_id, (string) get_post_field( 'post_content', $post_id ), $extra_hashtags );

		if ( null === $language ) {
			/**
			 * Filters an entry's language when nothing gave one (a publisher knows it).
			 *
			 * @param string|null $language Language code, or null.
			 * @param int         $post_id  Post id.
			 */
			$filtered = apply_filters( 'flaghoist_log_post_language', null, $post_id );
			$language = is_string( $filtered ) ? $filtered : null;
		}
		if ( null !== $language && '' !== trim( $language ) ) {
			self::set_language( $post_id, $language );
		}
	}

	// Hashtags.

	/**
	 * Hashtags in a text (HTML allowed), first spelling of each, in order.
	 *
	 * @param string $text Text.
	 * @return list<string> Without the #.
	 */
	public static function extract_hashtags( string $text ): array {
		$plain = Entry::html_to_text( $text, ' ' );
		if ( ! preg_match_all( self::HASHTAG_PATTERN, $plain, $matches ) ) {
			return array();
		}
		$seen = array();
		foreach ( $matches[1] as $tag ) {
			$key = mb_strtolower( $tag, 'UTF-8' );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = $tag;
			}
		}
		return array_values( $seen );
	}

	/**
	 * Sets an entry's hashtags: the text's and the extra ones.
	 *
	 * @param int           $post_id Post id.
	 * @param string        $text    Text.
	 * @param array<string> $extra   Extra hashtags.
	 * @return void
	 */
	public static function set_hashtags( int $post_id, string $text, array $extra = array() ): void {
		$tags = self::extract_hashtags( $text );
		$seen = array_map( static fn( string $tag ): string => mb_strtolower( $tag, 'UTF-8' ), $tags );
		foreach ( $extra as $name ) {
			$name = ltrim( trim( (string) $name ), '#' );
			if ( '' !== $name && ! in_array( mb_strtolower( $name, 'UTF-8' ), $seen, true ) ) {
				$tags[] = $name;
				$seen[] = mb_strtolower( $name, 'UTF-8' );
			}
		}
		$term_ids = array();
		foreach ( $tags as $tag ) {
			$slug = sanitize_title( mb_strtolower( $tag, 'UTF-8' ) );
			if ( '' === $slug ) {
				continue;
			}
			$term = get_term_by( 'slug', $slug, self::HASHTAG );
			if ( $term instanceof \WP_Term ) {
				$term_ids[] = (int) $term->term_id;
				continue;
			}
			$result = wp_insert_term( $tag, self::HASHTAG, array( 'slug' => $slug ) );
			if ( is_array( $result ) ) {
				$term_ids[] = (int) $result['term_id'];
			}
		}
		wp_set_object_terms( $post_id, $term_ids, self::HASHTAG, false );
	}

	// Languages.

	/**
	 * A language code from a code or an English, French, Spanish, German or Italian name.
	 *
	 * @param string $raw Code or name.
	 * @return string
	 */
	public static function normalize_language( string $raw ): string {
		$raw = trim( mb_strtolower( $raw, 'UTF-8' ) );
		if ( '' === $raw ) {
			return '';
		}
		if ( preg_match( '/^[a-z]{2,3}([-_][a-z0-9]{2,4})?$/', $raw ) ) {
			return str_replace( '_', '-', $raw );
		}
		/**
		 * Filters the language names read in imports: lowercase name → code.
		 *
		 * @param array<string, string> $names Name → code.
		 */
		$names = (array) apply_filters(
			'flaghoist_log_language_names',
			array(
				'english'    => 'en',
				'french'     => 'fr',
				'français'   => 'fr',
				'francais'   => 'fr',
				'spanish'    => 'es',
				'español'    => 'es',
				'german'     => 'de',
				'deutsch'    => 'de',
				'italian'    => 'it',
				'italiano'   => 'it',
				'portuguese' => 'pt',
				'dutch'      => 'nl',
				'swedish'    => 'sv',
				'polish'     => 'pl',
				'russian'    => 'ru',
				'japanese'   => 'ja',
				'chinese'    => 'zh',
				'arabic'     => 'ar',
			)
		);
		return isset( $names[ $raw ] ) && is_string( $names[ $raw ] ) ? $names[ $raw ] : sanitize_title( $raw );
	}

	/**
	 * Sets an entry's language.
	 *
	 * @param int    $post_id Post id.
	 * @param string $raw     Code or name.
	 * @return void
	 */
	public static function set_language( int $post_id, string $raw ): void {
		$slug = self::normalize_language( $raw );
		if ( '' === $slug ) {
			return;
		}
		$term = get_term_by( 'slug', $slug, self::LANGUAGE );
		if ( $term instanceof \WP_Term ) {
			$term_id = (int) $term->term_id;
		} else {
			$result = wp_insert_term( $slug, self::LANGUAGE, array( 'slug' => $slug ) );
			if ( ! is_array( $result ) ) {
				return;
			}
			$term_id = (int) $result['term_id'];
		}
		wp_set_object_terms( $post_id, array( $term_id ), self::LANGUAGE, false );
	}

	/**
	 * An entry's language code ('' when none).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function get_language( int $post_id ): string {
		$terms = get_the_terms( $post_id, self::LANGUAGE );
		return is_array( $terms ) && $terms ? $terms[0]->slug : '';
	}

	// Reindex.

	/**
	 * Recomputes every entry's derived terms and search text, then the duplicate index (`wp flaghoist-log reindex`).
	 *
	 * @param callable|null $progress Called with (done, total) after each batch.
	 * @return array{entries: int, remote_ids: int}
	 */
	public static function reindex( ?callable $progress = null ): array {
		self::ensure_kind_terms();
		$ids   = get_posts(
			array(
				'post_type'      => Post_Type::NAME,
				'post_status'    => array_keys( get_post_stati() ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$total = count( $ids );
		$done  = 0;
		wp_defer_term_counting( true );
		foreach ( array_chunk( $ids, 200 ) as $batch ) {
			_prime_post_caches( $batch, true, true );
			foreach ( $batch as $post_id ) {
				self::assign( (int) $post_id );
				Quoted::sync_excerpt( (int) $post_id );
			}
			// Thousands of entries: what was read for this batch is not needed again.
			wp_cache_flush_runtime();
			$done += count( $batch );
			if ( $progress ) {
				$progress( $done, $total );
			}
		}
		wp_defer_term_counting( false );
		delete_transient( Archive_Api::YEAR_COUNTS_TRANSIENT );
		return array(
			'entries'    => $total,
			'remote_ids' => Remote_Ids::rebuild(),
		);
	}
}
