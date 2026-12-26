<?php
/**
 * The timeline's blocks (`flaghoist-log/<name>`): registered in one call from the manifest the build writes
 * (build/blocks/blocks-manifest.php, `npm run build:blocks`), rendered here. Each block's render.php calls render().
 *
 * Their design comes from block supports (colour, typography, spacing, border) on the block's own wrapper, with
 * zero-specificity defaults in each block's style; the editor shows real entries (Block_Preview, src/blocks/shared).
 *
 * - Entry blocks read the entry from the block context (`postId`, inside a Query Loop or a thread) or the current post:
 *   post-text, posted-on, entry-date, media, link-card, video, reference, quoted-post, also-posted-to, remote-link.
 * - Containers: post-meta-line (posted-on, entry-date, the project's Post Terms...), thread (its inner blocks are
 *   repeated for each post of the thread, as core's Post Template does) and wall-filters (wall-filter and
 *   wall-year-index, in a plain GET form: no JavaScript).
 *
 * A container saved without inner blocks renders its default content.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Block;
use WP_Block_Processor;
use WP_Block_Supports;
use WP_Block_Type_Registry;
use WP_HTML_Processor;
use WP_HTML_Tag_Processor;
use WP_Locale;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and renders the timeline's blocks.
 *
 * @phpstan-type Parts array{tag: string, class: string, attrs: array<string, string>, inner: string, after?: string}
 */
final class Blocks {

	/** Blocks that show an entry's content: empty (the text: the password form) while its password is required. */
	private const PROTECTED_PARTS = array( 'post-text', 'media', 'link-card', 'video', 'reference', 'quoted-post', 'remote-link', 'also-posted-to' );

	/** Block name prefix. */
	public const PREFIX = 'flaghoist-log/';

	/** Every block (folder name = block name without the prefix). */
	public const NAMES = array( 'post-text', 'post-meta-line', 'posted-on', 'entry-date', 'media', 'link-card', 'video', 'reference', 'quoted-post', 'thread', 'also-posted-to', 'remote-link', 'wall-filters', 'wall-filter', 'wall-year-index' );

	/** Containers that render their inner blocks themselves (the thread once per post, the filters in the form). */
	private const SELF_RENDERING = array( 'thread', 'wall-filters' );

	/** The filter fields, in their default order. */
	public const FILTER_FIELDS = array( 'network', 'project', 'kind', 'language', 'year', 'search' );

	/** Most pictures shown for one entry. */
	private const MEDIA_LIMIT = 12;

	/** Most posts of a thread read. */
	private const THREAD_LIMIT = 200;

	/**
	 * How deep a thread is being rendered (a thread block inside a thread's posts would loop).
	 *
	 * @var int
	 */
	private static int $thread_depth = 0;

	/**
	 * Entries whose text is being rendered (a post-text block inside an entry's own text would render it forever, as
	 * core's Post Content block guards against).
	 *
	 * @var array<int, true>
	 */
	private static array $text_seen = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'register_block_type_args', array( __CLASS__, 'block_args' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	/**
	 * The thread and the filters render their inner blocks themselves.
	 *
	 * @param array<string, mixed> $args       Block type arguments.
	 * @param string               $block_name Block name.
	 * @return array<string, mixed>
	 */
	public static function block_args( $args, $block_name ): array {
		$args = is_array( $args ) ? $args : array();
		if ( is_string( $block_name ) && str_starts_with( $block_name, self::PREFIX ) && in_array( substr( $block_name, strlen( self::PREFIX ) ), self::SELF_RENDERING, true ) ) {
			$args['skip_inner_blocks'] = true;
		}
		return $args;
	}

	/**
	 * Registers every built block in one call (core reads the manifest, not each block.json), then gives the editor
	 * scripts the plugin's translation folder (core gives them the text domain only).
	 *
	 * @return void
	 */
	public static function register(): void {
		$path     = FLAGHOIST_LOG_DIR . '/build/blocks';
		$manifest = $path . '/blocks-manifest.php';
		if ( ! is_readable( $manifest ) ) {
			return;
		}
		wp_register_block_types_from_metadata_collection( $path, $manifest );
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( self::NAMES as $name ) {
			$type = $registry->get_registered( self::PREFIX . $name );
			foreach ( null === $type ? array() : $type->editor_script_handles as $handle ) {
				wp_set_script_translations( $handle, 'flaghoist-log', FLAGHOIST_LOG_DIR . '/languages' );
			}
		}
	}

	/**
	 * A block's HTML (called by each block's render.php).
	 *
	 * @param string               $name       Block name without the prefix.
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $content    Inner blocks, rendered (post-meta-line).
	 * @param WP_Block             $block      Block instance.
	 * @return string
	 */
	public static function render( string $name, array $attributes, string $content, WP_Block $block ): string {
		switch ( $name ) {
			case 'wall-filters':
				return self::render_wall_filters( $block );
			case 'wall-filter':
				return self::render_wall_filter( $attributes );
			case 'wall-year-index':
				return self::wrap( self::build_wall_year_index(), $name );
			case 'thread':
				return self::render_thread( $block );
		}
		$post_id = self::post_id( $block );
		if ( 0 === $post_id ) {
			return '';
		}
		// A password-protected entry shows the password form instead of its text, and none of its content, until the
		// visitor gives the password (as core's Post Content block does). Dates and the meta line stay.
		if ( in_array( $name, self::PROTECTED_PARTS, true ) && post_password_required( $post_id ) ) {
			return 'post-text' === $name ? get_the_password_form( $post_id ) : '';
		}
		$parts = match ( $name ) {
			'post-text'      => self::build_post_text( $post_id ),
			'also-posted-to' => self::build_also_posted_to( $post_id ),
			'remote-link'    => self::build_remote_link( $post_id, $attributes ),
			'posted-on'      => self::build_posted_on( $post_id, $attributes ),
			'entry-date'     => self::build_entry_date( $post_id, $attributes ),
			'post-meta-line' => self::build_post_meta_line( $post_id, $content, $block ),
			'media'          => self::build_media( $post_id ),
			'link-card'      => self::build_link_card( $post_id ),
			'video'          => self::build_video( $post_id ),
			'reference'      => self::build_reference( $post_id ),
			'quoted-post'    => self::build_quoted_post( $post_id ),
			default          => null,
		};
		return self::wrap( $parts, $name );
	}

	// Shared helpers.

	/**
	 * The entry a block renders for: from its context (Query Loop, thread), else the current post.
	 *
	 * @param WP_Block|null $block Block instance.
	 * @return int 0 when there is none, or it is not a timeline entry.
	 */
	private static function post_id( ?WP_Block $block ): int {
		$post_id = null !== $block && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : (int) get_the_ID();
		return $post_id > 0 && Post_Type::NAME === get_post_type( $post_id ) ? $post_id : 0;
	}

	/**
	 * One block's output before its wrapper: the wrapper's tag, classes and attributes, and what goes inside. The
	 * editor gets the same parts (Block_Preview) and puts them on its own wrapper.
	 *
	 * @param string                $tag     Wrapper tag.
	 * @param string                $classes Wrapper classes.
	 * @param array<string, string> $attrs   Other wrapper attributes (name → raw value; `href` and `cite` are addresses).
	 * @param string                $inner   Inner HTML (escaped).
	 * @return Parts
	 */
	private static function parts( string $tag, string $classes, array $attrs, string $inner ): array {
		return array(
			'tag'   => $tag,
			'class' => $classes,
			'attrs' => $attrs,
			'inner' => $inner,
		);
	}

	/**
	 * The HTML of a block's parts. While WordPress renders that very block, its design settings (block supports) go on
	 * the wrapper; called otherwise (a card inside another block, tests), only the parts' own classes do.
	 *
	 * @param Parts|null $parts Parts, null for nothing.
	 * @param string     $name  Block name without the prefix, '' for none.
	 * @return string
	 */
	private static function wrap( ?array $parts, string $name = '' ): string {
		if ( null === $parts ) {
			return '';
		}
		$tag       = $parts['tag'];
		$class     = $parts['class'];
		$rendering = is_array( WP_Block_Supports::$block_to_render ) ? (string) ( WP_Block_Supports::$block_to_render['blockName'] ?? '' ) : '';
		$wanted    = self::PREFIX . $name;
		if ( '' !== $name && $wanted === $rendering ) {
			$attributes = get_block_wrapper_attributes( array( 'class' => $class ) );
		} else {
			$attributes = '' === $class ? '' : 'class="' . esc_attr( $class ) . '"';
		}
		foreach ( $parts['attrs'] as $key => $value ) {
			$value       = in_array( $key, array( 'href', 'cite' ), true ) ? esc_url( $value ) : esc_attr( $value );
			$attributes .= ' ' . sanitize_key( $key ) . '="' . $value . '"';
		}
		$attributes = trim( $attributes );
		return '<' . $tag . ( '' !== $attributes ? ' ' . $attributes : '' ) . '>' . $parts['inner'] . '</' . $tag . '>';
	}

	/**
	 * A parsed block (as parse_blocks() would give it), for the fallback content of a container saved empty.
	 *
	 * @param string               $name  Block name without the prefix.
	 * @param array<string, mixed> $attrs Attributes.
	 * @return array{blockName: string, attrs: array<string, mixed>, innerBlocks: array<int, mixed>, innerHTML: string, innerContent: array<int, mixed>}
	 */
	private static function parsed( string $name, array $attrs = array() ): array {
		return array(
			'blockName'    => self::PREFIX . $name,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	/**
	 * A link that opens on another site.
	 *
	 * @param string $url      Address.
	 * @param string $html     Link text (escaped).
	 * @param bool   $nofollow Not someone the site vouches for.
	 * @return string
	 */
	private static function external_link( string $url, string $html, bool $nofollow = false ): string {
		return sprintf(
			'<a href="%1$s" target="_blank" rel="%2$s">%3$s</a>',
			esc_url( $url ),
			$nofollow ? 'nofollow noopener noreferrer' : 'noopener noreferrer',
			$html
		);
	}

	/**
	 * Who wrote a copied post: its author's name, else `@handle`, else ''.
	 *
	 * @param array<string, mixed> $quoted A copy (Quoted::read()).
	 * @return string
	 */
	public static function quoted_author( array $quoted ): string {
		if ( ! empty( $quoted['author_name'] ) ) {
			return (string) $quoted['author_name'];
		}
		return ! empty( $quoted['author_handle'] ) ? '@' . $quoted['author_handle'] : '';
	}

	// Text, also posted to, view on the platform.

	/**
	 * The text of an entry. A logged, imported or sent (Flaghoist Outbound) entry stores block markup with its mentions
	 * already linked: it is rendered as blocks. Another plugin's entry (a publisher's) is plain text, unless that plugin
	 * answers `flaghoist_log_entry_text_html`. Hashtags link to their timeline archive.
	 *
	 * @param int $post_id Entry.
	 * @return Parts|null
	 */
	public static function build_post_text( int $post_id ): ?array {
		if ( isset( self::$text_seen[ $post_id ] ) ) {
			return null;
		}
		$content = (string) get_post_field( 'post_content', $post_id );
		if ( Entry::is_archived( $post_id ) ) {
			self::$text_seen[ $post_id ] = true;
			try {
				$html = wp_kses_post( do_blocks( $content ) );
			} finally {
				unset( self::$text_seen[ $post_id ] );
			}
		} else {
			/**
			 * Filters the escaped HTML of an entry's text when it was neither logged nor imported (a publisher's post:
			 * the publisher turns its mention tokens into links). Null means nobody answered: the text is shown as is.
			 *
			 * @param string|null $html    Null, or escaped HTML.
			 * @param int         $post_id Entry.
			 */
			$html = apply_filters( 'flaghoist_log_entry_text_html', null, $post_id );
			$html = wp_kses_post( wpautop( is_string( $html ) ? $html : esc_html( $content ) ) );
		}
		if ( '' === trim( $html ) ) {
			return null;
		}
		return self::parts( 'div', 'flaghoist-log-post-text', array(), self::link_hashtags( $html, $post_id ) );
	}

	/**
	 * "Also posted to: {network}, {network}": the entries of the same cross-post group on other networks, each linked
	 * to its own page.
	 *
	 * @param int $post_id Entry.
	 * @return Parts|null
	 */
	public static function build_also_posted_to( int $post_id ): ?array {
		$group = (string) get_post_meta( $post_id, Entry::META_GROUP, true );
		if ( '' === $group ) {
			return null;
		}
		$others = get_posts(
			array(
				'post_type'      => Post_Type::NAME,
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'post__not_in'   => array( $post_id ),
				'orderby'        => 'date',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one key, read only for entries that have a group (a few per group).
					array(
						'key'   => Entry::META_GROUP,
						'value' => $group,
					),
				),
			)
		);
		$own    = Entry::network( $post_id );
		$seen   = $own ? array( $own['network_key'] => true ) : array();
		$items  = '';
		foreach ( $others as $other ) {
			$other   = (int) $other;
			$network = Entry::network( $other );
			if ( $network && isset( $seen[ $network['network_key'] ] ) ) {
				continue;
			}
			if ( $network ) {
				$seen[ $network['network_key'] ] = true;
			}
			$items .= sprintf(
				'<li><a href="%1$s">%2$s</a></li>',
				esc_url( (string) get_permalink( $other ) ),
				esc_html( $network ? $network['label'] : __( 'Unknown network', 'flaghoist-log' ) )
			);
		}
		if ( '' === $items ) {
			return null;
		}
		return self::parts( 'div', 'flaghoist-log-also-posted-to', array(), '<p>' . esc_html__( 'Also posted to:', 'flaghoist-log' ) . '</p><ul>' . $items . '</ul>' );
	}

	/**
	 * The default text of the "view on the platform" link.
	 *
	 * @return string
	 */
	public static function remote_link_default_label(): string {
		return __( 'View on the platform →', 'flaghoist-log' );
	}

	/**
	 * "View on the platform →", when the entry has an address on its platform.
	 *
	 * @param int                  $post_id    Entry.
	 * @param array<string, mixed> $attributes `label`: the link's text, empty for the default.
	 * @return Parts|null
	 */
	public static function build_remote_link( int $post_id, array $attributes = array() ): ?array {
		$url = (string) get_post_meta( $post_id, Entry::META_REMOTE_URL, true );
		if ( '' === $url ) {
			return null;
		}
		$label = is_string( $attributes['label'] ?? null ) ? trim( wp_strip_all_tags( $attributes['label'] ) ) : '';
		$label = '' !== $label ? $label : self::remote_link_default_label();
		return self::parts( 'p', 'flaghoist-log-remote-link', array(), self::external_link( $url, esc_html( $label ) ) );
	}

	// Hashtags.

	/**
	 * Links every hashtag of some HTML to its timeline archive (not to the platform). Only text is touched, never the
	 * inside of a link or an attribute. Read with the HTML API; markup it cannot read is left as it is.
	 *
	 * @param string $html    HTML.
	 * @param int    $post_id The entry the text is from (its hashtag terms are already in the cache), 0 for none.
	 * @return string
	 */
	public static function link_hashtags( string $html, int $post_id = 0 ): string {
		if ( ! str_contains( $html, '#' ) ) {
			return $html;
		}
		$known = array();
		$terms = $post_id > 0 ? get_the_terms( $post_id, Taxonomies::HASHTAG ) : false;
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$link = get_term_link( $term );
			if ( is_string( $link ) ) {
				$known[ $term->slug ] = $link;
			}
		}
		$processor = WP_HTML_Processor::create_fragment( $html );
		if ( null === $processor ) {
			return $html;
		}
		$out     = '';
		$changed = false;
		while ( $processor->next_token() ) {
			if ( '#text' === $processor->get_token_type() && ! in_array( 'A', (array) $processor->get_breadcrumbs(), true ) ) {
				$linked = self::link_hashtags_in_text( $processor->get_modifiable_text(), $known );
				if ( null !== $linked ) {
					$out    .= $linked;
					$changed = true;
					continue;
				}
			}
			$out .= $processor->serialize_token();
		}
		return $changed && null === $processor->get_last_error() ? $out : $html;
	}

	/**
	 * One text node with its hashtags linked.
	 *
	 * @param string                $text  Plain text.
	 * @param array<string, string> $known Archive addresses already known: slug → address.
	 * @return string|null Escaped HTML, null when it has no hashtag.
	 */
	private static function link_hashtags_in_text( string $text, array $known ): ?string {
		if ( ! str_contains( $text, '#' ) || ! preg_match_all( Taxonomies::HASHTAG_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$escape = static fn( string $plain ): string => htmlspecialchars( $plain, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
		$out    = '';
		$at     = 0;
		foreach ( $matches[0] as $i => $match ) {
			$slug = sanitize_title( mb_strtolower( $matches[1][ $i ][0], 'UTF-8' ) );
			$url  = $known[ $slug ] ?? Archive_Api::hashtag_url( $matches[1][ $i ][0] );
			if ( '' === $url ) {
				continue;
			}
			$out .= $escape( substr( $text, $at, $match[1] - $at ) ) . '<a class="flaghoist-log-hashtag" href="' . esc_url( $url ) . '">' . $escape( $match[0] ) . '</a>';
			$at   = $match[1] + strlen( $match[0] );
		}
		return 0 === $at ? null : $out . $escape( substr( $text, $at ) );
	}

	// Meta line: network and account, date, project.

	/**
	 * "Posted on {icon}{network} as @handle" (or "Posted on {network}"), the network linked to its archive and the
	 * handle to the account's profile.
	 *
	 * @param int  $post_id   Entry.
	 * @param bool $show_icon Whether the network's icon comes first.
	 * @return string HTML, '' when the entry has no known network.
	 */
	private static function network_line( int $post_id, bool $show_icon = true ): string {
		$account = Entry::account( $post_id );
		$network = $account ? Networks::get( (int) $account['network_id'] ) : null;
		if ( ! $account || ! $network ) {
			return '';
		}
		$link = get_term_link( (int) $network['id'], Taxonomies::NETWORK );
		$name = is_string( $link ) ? '<a href="' . esc_url( $link ) . '">' . esc_html( $network['label'] ) . '</a>' : esc_html( $network['label'] );

		// Whose account it was posted from: the handle (or the account's label), linked to the profile.
		$who = Accounts::display_name( $account );
		if ( $who === $network['label'] || '@' . ltrim( $network['label'], '@' ) === $who ) {
			$who = '';
			// "Posted on Bluesky as Bluesky" says nothing.
		}
		if ( '' !== $who ) {
			$profile = Accounts::profile_url_for( $account, $network );
			$who     = '' !== $profile
				? '<a class="flaghoist-log-account" href="' . esc_url( $profile ) . '" target="_blank" rel="me noopener noreferrer">' . esc_html( $who ) . '</a>'
				: '<span class="flaghoist-log-account">' . esc_html( $who ) . '</span>';
			/* translators: 1: the network's name, linked to its archive. 2: the account's handle, linked to its profile. */
			$line = sprintf( esc_html__( 'Posted on %1$s as %2$s', 'flaghoist-log' ), $name, $who );
		} else {
			/* translators: %s: the network's name, linked to its archive. */
			$line = sprintf( esc_html__( 'Posted on %s', 'flaghoist-log' ), $name );
		}
		return ( $show_icon ? self::network_icon_html( $network ) : '' ) . $line;
	}

	/**
	 * The small picture before a network's name: the one chosen for the network, else whatever a theme or plugin
	 * supplies through `flaghoist_log_network_icon_html` (it gets the network, whose `icon` keyword it can map to its
	 * own artwork). Decorative: the name is right next to it.
	 *
	 * @param array<string, mixed> $network Network (Networks::get()).
	 * @return string HTML, '' for none.
	 */
	public static function network_icon_html( array $network ): string {
		$image_id = (int) ( $network['icon_image'] ?? 0 );
		$html     = $image_id > 0 ? wp_get_attachment_image(
			$image_id,
			array( 24, 24 ),
			false,
			array(
				'class'   => 'flaghoist-log-network-icon',
				'alt'     => '',
				'loading' => 'lazy',
			)
		) : '';

		/**
		 * Filters the icon shown before a network's name on the timeline.
		 *
		 * @param string               $html    The picture chosen for the network, or ''.
		 * @param array<string, mixed> $network The network (its `icon` field is a keyword).
		 */
		$html = (string) apply_filters( 'flaghoist_log_network_icon_html', $html, $network );

		return '' === $html ? '' : '<span class="flaghoist-log-network-icon-wrap">' . wp_kses( $html, self::icon_allowed_html() ) . '</span> ';
	}

	/**
	 * What an icon may contain: a picture, or a simple inline SVG a theme draws. No scripts, no event attributes, no
	 * outside references.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function icon_allowed_html(): array {
		$shape = array(
			'class'        => true,
			'fill'         => true,
			'stroke'       => true,
			'stroke-width' => true,
			'transform'    => true,
		);
		return array(
			'img'     => array(
				'src'     => true,
				'srcset'  => true,
				'sizes'   => true,
				'alt'     => true,
				'class'   => true,
				'width'   => true,
				'height'  => true,
				'loading' => true,
			),
			'span'    => array( 'class' => true ),
			'i'       => array(
				'class'       => true,
				'aria-hidden' => true,
			),
			'svg'     => array(
				'xmlns'       => true,
				'viewbox'     => true,
				'width'       => true,
				'height'      => true,
				'class'       => true,
				'fill'        => true,
				'role'        => true,
				'focusable'   => true,
				'aria-hidden' => true,
			),
			'title'   => array(),
			'g'       => $shape,
			'path'    => array_merge( $shape, array( 'd' => true ) ),
			'circle'  => array_merge(
				$shape,
				array(
					'cx' => true,
					'cy' => true,
					'r'  => true,
				)
			),
			'rect'    => array_merge(
				$shape,
				array(
					'x'      => true,
					'y'      => true,
					'width'  => true,
					'height' => true,
					'rx'     => true,
				)
			),
			'polygon' => array_merge( $shape, array( 'points' => true ) ),
		);
	}

	/**
	 * Block `posted-on`.
	 *
	 * @param int                  $post_id    Entry.
	 * @param array<string, mixed> $attributes `showIcon`.
	 * @return Parts|null
	 */
	public static function build_posted_on( int $post_id, array $attributes = array() ): ?array {
		$show = ! isset( $attributes['showIcon'] ) || false !== $attributes['showIcon'];
		$line = self::network_line( $post_id, $show );
		return '' === $line ? null : self::parts( 'div', 'flaghoist-log-network', array(), $line );
	}

	/**
	 * The entry's date as a `<time>` element.
	 *
	 * @param int    $post_id Entry.
	 * @param string $format  PHP date format, '' for the site's.
	 * @return string
	 */
	private static function time_html( int $post_id, string $format = '' ): string {
		return '<time datetime="' . esc_attr( (string) get_post_time( 'c', true, $post_id ) ) . '">' . esc_html( (string) get_the_date( $format, $post_id ) ) . '</time>';
	}

	/**
	 * Block `entry-date`: the date, linked to the post on its platform (default), to the entry's own page, or not.
	 *
	 * @param int                  $post_id    Entry.
	 * @param array<string, mixed> $attributes `linkTo` (platform, entry, none), `format` (PHP date format, '' for the site's).
	 * @return Parts
	 */
	public static function build_entry_date( int $post_id, array $attributes = array() ): array {
		$time = self::time_html( $post_id, is_string( $attributes['format'] ?? null ) ? $attributes['format'] : '' );
		$to   = $attributes['linkTo'] ?? 'platform';
		if ( 'entry' === $to ) {
			$time = '<a href="' . esc_url( (string) get_permalink( $post_id ) ) . '">' . $time . '</a>';
		} elseif ( 'platform' === $to ) {
			$remote = (string) get_post_meta( $post_id, Entry::META_REMOTE_URL, true );
			if ( '' !== $remote ) {
				$time = self::external_link( $remote, $time );
			}
		}
		return self::parts( 'div', 'flaghoist-log-date', array(), $time );
	}

	/**
	 * The one-line "Posted on {network} · {date, linked to the original} · Permalink · {project}" that a post-meta-line
	 * block saved without inner blocks shows. "Legacy" in this method's name and in the wrapper's class
	 * (`flaghoist-log-meta-line-legacy`, a name sites' saved styles may use) means that form of the block: one line made
	 * here, instead of a row of inner blocks.
	 *
	 * @param int $post_id Entry.
	 * @return string
	 */
	public static function legacy_meta_line( int $post_id ): string {
		$pieces = array();
		$line   = self::network_line( $post_id );
		if ( '' !== $line ) {
			$pieces[] = '<span class="flaghoist-log-network">' . $line . '</span>';
		}
		$time   = self::time_html( $post_id );
		$remote = (string) get_post_meta( $post_id, Entry::META_REMOTE_URL, true );
		if ( '' !== $remote ) {
			$time = self::external_link( $remote, $time );
		}
		$pieces[] = '<span class="flaghoist-log-date">' . $time . '</span>';
		if ( ! is_singular( Post_Type::NAME ) ) {
			// In a feed the date goes to the platform, so the entry's own page needs its own link.
			$pieces[] = '<a class="flaghoist-log-permalink" href="' . esc_url( (string) get_permalink( $post_id ) ) . '">' . esc_html__( 'Permalink', 'flaghoist-log' ) . '</a>';
		}
		$projects = get_the_terms( $post_id, Taxonomies::WORKSPACE );
		if ( is_array( $projects ) && $projects ) {
			$link     = get_term_link( $projects[0] );
			$name     = esc_html( $projects[0]->name );
			$pieces[] = '<span class="flaghoist-log-project">' . ( is_string( $link ) ? '<a href="' . esc_url( $link ) . '">' . $name . '</a>' : $name ) . '</span>';
		}
		return '<p class="flaghoist-log-meta-line">' . implode( ' <span aria-hidden="true">·</span> ', $pieces ) . '</p>';
	}

	/**
	 * Block `post-meta-line`: a row of its inner blocks (network and account, date, project...), or, saved without
	 * inner blocks, the one-line legacy_meta_line().
	 *
	 * @param int      $post_id Entry.
	 * @param string   $content Its inner blocks, rendered.
	 * @param WP_Block $block   Block instance.
	 * @return Parts|null
	 */
	private static function build_post_meta_line( int $post_id, string $content, WP_Block $block ): ?array {
		if ( 0 === count( $block->inner_blocks ) ) {
			return self::parts( 'div', 'flaghoist-log-meta-line-legacy', array(), self::legacy_meta_line( $post_id ) );
		}
		return '' === trim( wp_strip_all_tags( $content ) ) ? null : self::parts( 'div', 'flaghoist-log-meta-line', array(), $content );
	}

	// Media, link card, video.

	/**
	 * The pictures of an entry, rendered through core's image block so its lightbox applies.
	 *
	 * @param int $post_id Entry.
	 * @return Parts|null
	 */
	public static function build_media( int $post_id ): ?array {
		$html  = '';
		$count = 0;
		$raw   = json_decode( (string) get_post_meta( $post_id, Entry::META_MEDIA_IDS, true ), true );
		if ( is_array( $raw ) && $raw ) {
			// One query for the pictures and their fields (alt text, sizes) instead of several per picture.
			_prime_post_caches( array_map( 'intval', $raw ), false, true );
		}
		foreach ( array_slice( Entry::media_ids( $post_id ), 0, self::MEDIA_LIMIT ) as $attachment_id ) {
			$src = wp_attachment_is_image( $attachment_id ) ? wp_get_attachment_image_url( $attachment_id, 'large' ) : false;
			if ( ! is_string( $src ) || '' === $src ) {
				continue;
			}
			$figure = sprintf(
				'<figure class="wp-block-image size-large"><img src="%1$s" alt="%2$s" class="wp-image-%3$d"/></figure>',
				esc_url( $src ),
				esc_attr( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ),
				$attachment_id
			);
			$html  .= render_block(
				array(
					'blockName'    => 'core/image',
					'attrs'        => array(
						'id'              => $attachment_id,
						'sizeSlug'        => 'large',
						'linkDestination' => 'none',
						'lightbox'        => array( 'enabled' => true ),
					),
					'innerBlocks'  => array(),
					'innerHTML'    => $figure,
					'innerContent' => array( $figure ),
				)
			);
			++$count;
		}//end foreach
		if ( 0 === $count ) {
			return null;
		}
		return self::parts( 'div', 'flaghoist-log-media flaghoist-log-media-count-' . min( $count, 4 ), array(), wp_filter_content_tags( $html ) );
	}

	/**
	 * The card of the link the entry shared.
	 *
	 * @param int $post_id Entry.
	 * @return Parts|null
	 */
	public static function build_link_card( int $post_id ): ?array {
		$url = (string) get_post_meta( $post_id, Entry::META_LINK_URL, true );
		if ( '' === $url ) {
			return null;
		}
		return self::link_card_parts(
			$url,
			(string) get_post_meta( $post_id, Entry::META_LINK_TITLE, true ),
			(string) get_post_meta( $post_id, Entry::META_LINK_DESCRIPTION, true ),
			(int) get_post_meta( $post_id, Entry::META_LINK_IMAGE_ID, true )
		);
	}

	/**
	 * One link card (the entry's own, or the one inside a copied post): the card is the link.
	 *
	 * @param string $url         Address.
	 * @param string $title       Title.
	 * @param string $description Description.
	 * @param int    $image_id    Its picture (attachment id), 0 for none.
	 * @return Parts|null Null when there is neither a title nor a picture.
	 */
	private static function link_card_parts( string $url, string $title, string $description, int $image_id ): ?array {
		$image = $image_id > 0 && wp_attachment_is_image( $image_id ) ? wp_get_attachment_image(
			$image_id,
			'medium',
			false,
			array(
				'alt'     => '',
				'loading' => 'lazy',
			)
		) : '';
		if ( '' === $title && '' === $image ) {
			return null;
		}
		$inner = ( '' !== $image ? '<span class="flaghoist-log-link-card-image">' . $image . '</span>' : '' )
			. '<span class="flaghoist-log-link-card-body">'
			. ( '' !== $title ? '<strong class="flaghoist-log-link-card-title">' . esc_html( $title ) . '</strong>' : '' )
			. ( '' !== $description ? '<span class="flaghoist-log-link-card-description">' . esc_html( $description ) . '</span>' : '' )
			. '<span class="flaghoist-log-link-card-host">' . esc_html( Urls::host( $url ) ) . '</span>'
			. '</span>';
		return self::parts(
			'a',
			'flaghoist-log-link-card',
			array(
				'href'   => $url,
				'target' => '_blank',
				'rel'    => 'nofollow noopener noreferrer',
			),
			$inner
		);
	}

	/**
	 * The embed of a video address, from the oEmbed providers WordPress knows, cached for a week (a miss for an hour).
	 * Discovery (reading the page to find its oEmbed address, which PeerTube needs: every server is its own host) only
	 * happens for the hosts listed by `flaghoist_log_video_discover_hosts`: a page view never makes the server read an
	 * arbitrary address.
	 *
	 * @param string $url Video address.
	 * @return string The iframe, '' when there is no embed.
	 */
	public static function video_embed_html( string $url ): string {
		$key    = 'flaghoist_log_oe_' . md5( $url );
		$cached = get_transient( $key );
		if ( is_string( $cached ) ) {
			return $cached;
		}

		/**
		 * Filters the video hosts whose pages may be read to discover their embed (PeerTube servers, for example).
		 *
		 * @param list<string> $hosts Host names. Default none.
		 */
		$allowed = array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'flaghoist_log_video_discover_hosts', array() ) ) );
		$host    = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$html    = Link_Preview::with_own_agent( static fn() => wp_oembed_get( $url, array( 'discover' => in_array( $host, $allowed, true ) ) ) );
		$html    = is_string( $html ) ? wp_kses(
			$html,
			array(
				'iframe' => array(
					'src'             => true,
					'width'           => true,
					'height'          => true,
					'title'           => true,
					'allow'           => true,
					'allowfullscreen' => true,
					'frameborder'     => true,
					'loading'         => true,
					'referrerpolicy'  => true,
					'sandbox'         => true,
					'class'           => true,
				),
			)
		) : '';
		set_transient( $key, $html, '' === $html ? HOUR_IN_SECONDS : WEEK_IN_SECONDS );
		return $html;
	}

	/**
	 * A video entry: the embed when there is one, else its thumbnail (a remote address, never copied) and a link.
	 *
	 * @param int $post_id Entry.
	 * @return Parts|null
	 */
	public static function build_video( int $post_id ): ?array {
		$url = (string) get_post_meta( $post_id, Entry::META_VIDEO_URL, true );
		if ( '' === $url || '' === (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return null;
		}
		$embed = self::video_embed_html( $url );
		if ( '' !== $embed ) {
			return self::parts( 'div', 'flaghoist-log-video wp-block-embed__wrapper', array(), $embed );
		}
		$thumb = (string) get_post_meta( $post_id, Entry::META_VIDEO_THUMBNAIL, true );
		$title = get_the_title( $post_id );
		$inner = ( '' !== $thumb ? '<img src="' . esc_url( $thumb ) . '" alt="" loading="lazy" referrerpolicy="no-referrer" />' : '' )
			. '<span>' . esc_html( '' !== $title ? $title : $url ) . '</span>';
		return self::parts( 'p', 'flaghoist-log-video flaghoist-log-video-link', array(), self::external_link( $url, $inner ) );
	}

	// Reference line, reactions, the copied post.

	/**
	 * The address of the post an entry answers, quotes, reposts or reacts to.
	 *
	 * @param int                  $post_id Entry.
	 * @param array<string, mixed> $quoted  Its copy.
	 * @return string
	 */
	private static function reference_url( int $post_id, array $quoted ): string {
		$url = (string) get_post_meta( $post_id, Entry::META_REFERENCE_URL, true );
		return '' !== $url ? $url : (string) ( $quoted['url'] ?? '' );
	}

	/**
	 * "Replying to / Quoting / Reposted from {author}", linked to the original; a reply (and a reaction) is followed by
	 * the copy of the original kept with it (context first). Without a copy it names the original's host.
	 *
	 * @param int $post_id Entry.
	 * @return Parts|null
	 */
	public static function build_reference( int $post_id ): ?array {
		$quoted = Quoted::read( $post_id );
		$url    = self::reference_url( $post_id, $quoted );
		$kind   = Taxonomies::get_kind( $post_id );
		if ( Reactions::KIND === $kind ) {
			return self::parts( 'div', 'flaghoist-log-reference-wrap', array(), self::reaction_html( $post_id, $quoted, $url ) );
		}
		$labels = array(
			/* translators: %s: link to the post being replied to. */
			'reply'  => __( 'Replying to %s', 'flaghoist-log' ),
			/* translators: %s: link to the post being quoted. */
			'quote'  => __( 'Quoting %s', 'flaghoist-log' ),
			/* translators: %s: link to the post being reposted. */
			'repost' => __( 'Reposted from %s', 'flaghoist-log' ),
		);
		// Some sources know whom a post answered but not where (Facebook's export): the name is shown, unlinked.
		if ( ! isset( $labels[ $kind ] ) || ( '' === $url && '' === self::quoted_author( $quoted ) ) ) {
			return null;
		}

		$who = self::quoted_author( $quoted );
		if ( '' === $who && ! empty( $quoted['unavailable'] ) ) {
			// The original is gone and nothing is known of it: said so, unlinked (its address leads nowhere).
			$gone = array(
				'reply'  => __( 'Replying to a deleted post', 'flaghoist-log' ),
				'quote'  => __( 'Quoting a deleted post', 'flaghoist-log' ),
				'repost' => __( 'Reposted a deleted post', 'flaghoist-log' ),
			);
			return self::parts( 'div', 'flaghoist-log-reference-wrap', array(), '<p class="flaghoist-log-reference flaghoist-log-reference-gone">' . esc_html( $gone[ $kind ] ) . '</p>' );
		}
		if ( '' === $who ) {
			$host = Urls::host( $url );
			$who  = '' !== $host ? $host : $url;
		}
		$link = '' !== $url ? self::external_link( $url, esc_html( $who ), true ) : esc_html( $who );
		if ( ! empty( $quoted['author_name'] ) && ! empty( $quoted['author_handle'] ) ) {
			$link .= ' <span class="flaghoist-log-quoted-handle">(@' . esc_html( (string) $quoted['author_handle'] ) . ')</span>';
		}
		// A reply shows what it answered ABOVE its own text; a quote or repost shows the original BELOW it (quoted-post),
		// as every platform does.
		return self::parts(
			'div',
			'flaghoist-log-reference-wrap',
			array(),
			'<p class="flaghoist-log-reference">' . sprintf( esc_html( $labels[ $kind ] ), $link ) . '</p>'
			. ( 'reply' === $kind ? self::wrap( self::quoted_card_parts( $quoted, $url ) ) : '' )
		);
	}

	/**
	 * A reaction's line, "👍 Liked a post by {author}" (or "a post on {host}"), linked to the post, then the copy of
	 * the post when one was kept.
	 *
	 * @param int                  $post_id Entry.
	 * @param array<string, mixed> $quoted  The copy (may be empty).
	 * @param string               $url     Address of the post ('' when unknown).
	 * @return string
	 */
	private static function reaction_html( int $post_id, array $quoted, string $url ): string {
		$all      = Reactions::all();
		$slug     = Reactions::get( $post_id );
		$reaction = $all[ $slug ] ?? array(
			'emoji' => '',
			'line'  => '%s',
		);
		$target   = esc_html( Reactions::target_text( $quoted, $url, Reactions::target( $post_id ) ) );
		if ( '' !== $url ) {
			$target = self::external_link( $url, $target, true );
		}
		$emoji = '' !== $reaction['emoji'] ? '<span class="flaghoist-log-reaction-emoji" aria-hidden="true">' . esc_html( $reaction['emoji'] ) . '</span> ' : '';
		return '<p class="flaghoist-log-reference flaghoist-log-reaction flaghoist-log-reaction-' . esc_attr( $slug ) . '">' . $emoji . sprintf( esc_html( $reaction['line'] ), $target ) . '</p>'
			. self::wrap( self::quoted_card_parts( $quoted, $url ) );
	}

	/**
	 * The copy of a quoted or reposted post, after the entry's own text.
	 *
	 * @param int $post_id Entry.
	 * @return Parts|null
	 */
	public static function build_quoted_post( int $post_id ): ?array {
		if ( ! in_array( Taxonomies::get_kind( $post_id ), array( 'quote', 'repost' ), true ) ) {
			return null;
		}
		$quoted = Quoted::read( $post_id );
		return self::quoted_card_parts( $quoted, self::reference_url( $post_id, $quoted ) );
	}

	/**
	 * The copy of the original post: its text, pictures, link card and date, as a quotation.
	 *
	 * @param array<string, mixed> $quoted A copy (Quoted::read()).
	 * @param string               $url    Address of the original (the quotation's `cite`, and its date's link).
	 * @return Parts|null Null when the copy has nothing to show.
	 */
	private static function quoted_card_parts( array $quoted, string $url ): ?array {
		if ( array() === $quoted ) {
			return null;
		}
		$text      = self::quoted_text( (string) ( $quoted['content_html'] ?? '' ) );
		$images    = '';
		$image_ids = array_map( 'intval', (array) ( $quoted['image_ids'] ?? array() ) );
		if ( $image_ids ) {
			_prime_post_caches( $image_ids, false, true );
		}
		foreach ( $image_ids as $image_id ) {
			$images .= wp_get_attachment_image( (int) $image_id, 'medium_large', false, array( 'loading' => 'lazy' ) );
		}
		$card = '';
		if ( isset( $quoted['link'] ) && is_array( $quoted['link'] ) && ! empty( $quoted['link']['url'] ) ) {
			$card = self::wrap( self::link_card_parts( (string) $quoted['link']['url'], (string) ( $quoted['link']['title'] ?? '' ), (string) ( $quoted['link']['description'] ?? '' ), (int) ( $quoted['link']['image_id'] ?? 0 ) ) );
		}
		if ( '' === $text && '' === $images && '' === $card ) {
			return null;
		}
		$meta = '';
		$time = '' !== (string) ( $quoted['published_gmt'] ?? '' ) ? strtotime( (string) $quoted['published_gmt'] ) : false;
		if ( false !== $time ) {
			$date = '<time datetime="' . esc_attr( gmdate( 'c', $time ) ) . '">' . esc_html( (string) wp_date( (string) get_option( 'date_format' ), $time ) ) . '</time>';
			$meta = '<p class="flaghoist-log-quoted-meta">' . ( '' !== $url ? self::external_link( $url, $date, true ) : $date ) . '</p>';
		}
		return self::parts(
			'blockquote',
			'flaghoist-log-quoted',
			'' !== $url ? array( 'cite' => $url ) : array(),
			$text . ( '' !== $images ? '<div class="flaghoist-log-quoted-media">' . $images . '</div>' : '' ) . $card . $meta
		);
	}

	/**
	 * A copied post's text: its block delimiters dropped (block processor), a small set of inline and list tags kept,
	 * every link `nofollow` (HTML API).
	 *
	 * @param string $markup Block markup.
	 * @return string
	 */
	private static function quoted_text( string $markup ): string {
		if ( '' === trim( $markup ) ) {
			return '';
		}
		$html      = '';
		$processor = new WP_Block_Processor( $markup );
		while ( $processor->next_token() ) {
			if ( $processor->is_html() ) {
				$html .= (string) $processor->get_html_content();
			}
		}
		$html = trim(
			wp_kses(
				$html,
				array(
					'p'          => array(),
					'br'         => array(),
					'a'          => array(
						'href' => true,
						'rel'  => true,
					),
					'strong'     => array(),
					'b'          => array(),
					'em'         => array(),
					'i'          => array(),
					'code'       => array(),
					'pre'        => array(),
					'ul'         => array( 'class' => true ),
					'ol'         => array( 'class' => true ),
					'li'         => array(),
					'blockquote' => array( 'class' => true ),
				)
			)
		);
		if ( '' === $html ) {
			return '';
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$rel    = $tags->get_attribute( 'rel' );
			$tokens = is_string( $rel ) ? preg_split( '/\s+/', strtolower( trim( $rel ) ), -1, PREG_SPLIT_NO_EMPTY ) : array();
			$tokens = is_array( $tokens ) ? $tokens : array();
			if ( ! in_array( 'nofollow', $tokens, true ) ) {
				$tokens[] = 'nofollow';
			}
			$tags->set_attribute( 'rel', implode( ' ', $tokens ) );
		}
		return $tags->get_updated_html();
	}

	// Threads.

	/**
	 * The first post of the self-thread an entry belongs to (the entry itself when it is first).
	 *
	 * @param int $post_id Entry.
	 * @return int
	 */
	public static function thread_root( int $post_id ): int {
		$current = $post_id;
		for ( $guard = 0; $guard < 50; $guard++ ) {
			$parent = (int) get_post_field( 'post_parent', $current );
			// A first post the visitor cannot see is not linked or counted: the thread starts below it.
			if ( $parent <= 0 || Post_Type::NAME !== get_post_type( $parent ) || ! is_post_status_viewable( (string) get_post_status( $parent ) ) ) {
				break;
			}
			$current = $parent;
		}
		return $current;
	}

	/**
	 * Every published post below a thread's first post, oldest first (at most THREAD_LIMIT).
	 *
	 * @param int $root_id First post of the thread.
	 * @return list<int>
	 */
	public static function thread_posts( int $root_id ): array {
		$found = array();
		$queue = array( $root_id );
		$guard = 0;
		$total = 0;
		while ( $queue && $total < self::THREAD_LIMIT && $guard < self::THREAD_LIMIT ) {
			++$guard;
			$children = get_posts(
				array(
					'post_type'      => Post_Type::NAME,
					'post_parent'    => (int) array_shift( $queue ),
					'post_status'    => 'publish',
					'posts_per_page' => 50,
					'orderby'        => 'date',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			foreach ( $children as $child ) {
				$found[] = (int) $child;
				$queue[] = (int) $child;
				++$total;
			}
		}
		_prime_post_caches( $found, false, false );
		usort( $found, static fn( int $a, int $b ): int => (int) get_post_timestamp( $a ) <=> (int) get_post_timestamp( $b ) );
		return array_slice( $found, 0, self::THREAD_LIMIT );
	}

	/**
	 * What each post of a thread shows when the thread block was saved without inner blocks: its date (linked to its
	 * page), reference line, text, pictures, link card and copied post.
	 *
	 * @return list<array<string, mixed>> Parsed blocks.
	 */
	public static function default_thread_items(): array {
		return array(
			self::parsed(
				'entry-date',
				array(
					'linkTo'    => 'entry',
					'className' => 'flaghoist-log-meta-line',
				)
			),
			self::parsed( 'reference' ),
			self::parsed( 'post-text' ),
			self::parsed( 'media' ),
			self::parsed( 'link-card' ),
			self::parsed( 'quoted-post' ),
		);
	}

	/**
	 * "Thread, N posts".
	 *
	 * @param int $total Posts in the thread.
	 * @return string
	 */
	private static function thread_count( int $total ): string {
		/* translators: %d: number of posts in the thread. */
		return sprintf( _n( 'Thread, %d post', 'Thread, %d posts', $total, 'flaghoist-log' ), $total );
	}

	/**
	 * The thread's label in the feed, "Thread, N posts", linked to the first post's page.
	 *
	 * @param int        $root_id The thread's first post.
	 * @param array<int> $thread  Its other posts (thread_posts()).
	 * @return Parts|null Null when there is no other post.
	 *
	 * @phpstan-param list<int> $thread
	 */
	public static function build_thread_label( int $root_id, array $thread ): ?array {
		if ( ! $thread ) {
			return null;
		}
		return self::parts( 'p', 'flaghoist-log-thread-label', array(), '<a href="' . esc_url( (string) get_permalink( $root_id ) ) . '">' . esc_html( self::thread_count( count( $thread ) + 1 ) ) . '</a>' );
	}

	/**
	 * Block `thread`. In a feed: "Thread, N posts" on the first post of a thread. On the first post's own page: the
	 * whole thread, each post shown with the block's inner blocks (or default_thread_items()). On a later post's page:
	 * where it sits, and a link to the start.
	 *
	 * @param WP_Block $block Block instance.
	 * @return string
	 */
	private static function render_thread( WP_Block $block ): string {
		$post_id = self::post_id( $block );
		if ( 0 === $post_id || self::$thread_depth > 0 ) {
			return '';
		}
		$root     = self::thread_root( $post_id );
		$singular = is_singular( Post_Type::NAME );
		if ( ! $singular && $root !== $post_id ) {
			// In a feed only the first post carries the label.
			return '';
		}
		$thread = self::thread_posts( $root );
		if ( ! $thread ) {
			return '';
		}
		$total = count( $thread ) + 1;

		if ( ! $singular ) {
			return self::wrap( self::build_thread_label( $root, $thread ), 'thread' );
		}

		if ( $root !== $post_id ) {
			$position = array_search( $post_id, $thread, true );
			$text     = esc_html(
				sprintf(
					/* translators: 1: this post's position. 2: number of posts in the thread. */
					__( 'Post %1$d of %2$d in a thread.', 'flaghoist-log' ),
					false === $position ? 1 : $position + 2,
					$total
				)
			) . ' <a href="' . esc_url( (string) get_permalink( $root ) ) . '">' . esc_html__( 'Read it from the start', 'flaghoist-log' ) . '</a>';
			return self::wrap( self::parts( 'p', 'flaghoist-log-thread-label', array(), $text ), 'thread' );
		}

		$items = array();
		foreach ( $block->inner_blocks as $inner ) {
			if ( $inner instanceof WP_Block ) {
				$items[] = $inner->parsed_block;
			}
		}
		if ( ! $items ) {
			$items = self::default_thread_items();
		}
		$list = '';
		++self::$thread_depth;
		try {
			foreach ( $thread as $thread_post_id ) {
				$context = array(
					'postId'   => $thread_post_id,
					'postType' => Post_Type::NAME,
				);
				$html    = '';
				foreach ( $items as $item ) {
					$html .= ( new WP_Block( $item, $context ) )->render();
				}
				$list .= '<li id="post-' . $thread_post_id . '" class="flaghoist-log-thread-item">' . $html . '</li>';
			}
		} finally {
			--self::$thread_depth;
		}

		return self::wrap(
			self::parts(
				'section',
				'flaghoist-log-thread',
				array( 'aria-label' => __( 'Thread', 'flaghoist-log' ) ),
				'<p class="flaghoist-log-thread-label">' . esc_html( self::thread_count( $total ) ) . '</p><ol class="flaghoist-log-thread-list">' . $list . '</ol>'
			),
			'thread'
		);
	}

	// Filters.

	/**
	 * Where the filters submit to and "Clear" goes back to: the timeline's root, never a taxonomy archive (filtering
	 * inside /network/bluesky/ by another network would always be empty).
	 *
	 * @return string
	 */
	public static function wall_root_url(): string {
		if ( Wall::is_main_mode() ) {
			return home_url( '/' );
		}
		$link = get_post_type_archive_link( Post_Type::NAME );
		return is_string( $link ) && '' !== $link ? $link : home_url( '/' );
	}

	/**
	 * The visitor's filter choices, and the archive being viewed (its term is the current choice of that filter).
	 *
	 * @return array{params: array<string, int|string>, queried: WP_Term|null}
	 */
	private static function filter_state(): array {
		$params  = Wall_Query::params_from_request( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public, read-only filter form (GET); every value is cleaned.
		$queried = is_tax( Wall::taxonomies() ) ? get_queried_object() : null;
		return array(
			'params'  => $params,
			'queried' => $queried instanceof WP_Term ? $queried : null,
		);
	}

	/**
	 * Default labels of the filter controls.
	 *
	 * @return array<string, string>
	 */
	public static function filter_labels(): array {
		return array(
			'network'  => __( 'Network', 'flaghoist-log' ),
			'project'  => __( 'Project', 'flaghoist-log' ),
			'kind'     => __( 'Kind', 'flaghoist-log' ),
			'language' => __( 'Language', 'flaghoist-log' ),
			'year'     => __( 'Year', 'flaghoist-log' ),
			'search'   => __( 'Search', 'flaghoist-log' ),
		);
	}

	/**
	 * One control of the filter form.
	 *
	 * @param string $field network, project, kind, language, year (with the month once a year is chosen) or search.
	 * @param string $label The label, '' for the default.
	 * @return Parts|null Null when the control has nothing to offer (no terms, no entries).
	 */
	public static function build_wall_filter( string $field, string $label = '' ): ?array {
		$labels = self::filter_labels();
		if ( ! isset( $labels[ $field ] ) ) {
			return null;
		}
		$state  = self::filter_state();
		$params = $state['params'];
		$label  = trim( wp_strip_all_tags( $label ) );
		$label  = esc_html( '' !== $label ? $label : $labels[ $field ] );
		$id     = 'flaghoist-log-f-' . $field;

		if ( 'search' === $field ) {
			return self::parts( 'p', 'flaghoist-log-filter flaghoist-log-filter-search', array(), '<label for="flaghoist-log-f-q">' . $label . '</label><input type="search" id="flaghoist-log-f-q" name="q" value="' . esc_attr( (string) ( $params['q'] ?? '' ) ) . '" />' );
		}

		if ( 'year' === $field ) {
			$counts = Wall_Query::year_counts();
			if ( ! $counts ) {
				return null;
			}
			$chosen  = (int) ( $params['year'] ?? 0 );
			$options = '<option value="">' . esc_html__( 'Any year', 'flaghoist-log' ) . '</option>';
			foreach ( array_keys( $counts ) as $year ) {
				$options .= '<option value="' . (int) $year . '"' . selected( $chosen, $year, false ) . '>' . (int) $year . '</option>';
			}
			$parts = self::parts( 'p', 'flaghoist-log-filter', array(), '<label for="' . esc_attr( $id ) . '">' . $label . '</label><select id="' . esc_attr( $id ) . '" name="yr">' . $options . '</select>' );
			// The month appears once a year is chosen (no JavaScript: choose a year, filter, then narrow).
			if ( $chosen > 0 ) {
				global $wp_locale;
				$month   = (int) ( $params['month'] ?? 0 );
				$options = '<option value="">' . esc_html__( 'Any month', 'flaghoist-log' ) . '</option>';
				for ( $m = 1; $m <= 12; $m++ ) {
					$name     = $wp_locale instanceof WP_Locale ? $wp_locale->get_month( $m ) : (string) $m;
					$options .= '<option value="' . $m . '"' . selected( $month, $m, false ) . '>' . esc_html( $name ) . '</option>';
				}
				$parts['after'] = '<p class="flaghoist-log-filter"><label for="flaghoist-log-f-month">' . esc_html__( 'Month', 'flaghoist-log' ) . '</label><select id="flaghoist-log-f-month" name="mo">' . $options . '</select></p>';
			}
			return $parts;
		}//end if

		$taxonomy = Wall_Query::taxonomy_params()[ $field ] ?? '';
		$terms    = '' !== $taxonomy ? get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => true,
			)
		) : array();
		if ( ! is_array( $terms ) || ! $terms ) {
			return null;
		}
		$queried = $state['queried'];
		$current = (string) ( $params[ $field ] ?? ( $queried && $queried->taxonomy === $taxonomy ? $queried->slug : '' ) );
		$options = '<option value="">' . esc_html__( 'All', 'flaghoist-log' ) . '</option>';
		foreach ( $terms as $term ) {
			if ( $term instanceof WP_Term ) {
				$options .= '<option value="' . esc_attr( $term->slug ) . '"' . selected( $current, $term->slug, false ) . '>' . esc_html( $term->name ) . '</option>';
			}
		}
		return self::parts( 'p', 'flaghoist-log-filter', array(), '<label for="' . esc_attr( $id ) . '">' . $label . '</label><select id="' . esc_attr( $id ) . '" name="' . esc_attr( $field ) . '">' . $options . '</select>' );
	}

	/**
	 * Block `wall-filter` (inside the filters' form).
	 *
	 * @param array<string, mixed> $attributes `field`, `label`.
	 * @return string
	 */
	private static function render_wall_filter( array $attributes ): string {
		$parts = self::build_wall_filter(
			is_string( $attributes['field'] ?? null ) ? $attributes['field'] : 'network',
			is_string( $attributes['label'] ?? null ) ? $attributes['label'] : ''
		);
		if ( null === $parts ) {
			return '';
		}
		$after = $parts['after'] ?? '';
		unset( $parts['after'] );
		return self::wrap( $parts, 'wall-filter' ) . $after;
	}

	/**
	 * The year index: every year with entries and their number, the current one marked.
	 *
	 * @return Parts|null
	 */
	public static function build_wall_year_index(): ?array {
		$counts = Wall_Query::year_counts();
		if ( ! $counts ) {
			return null;
		}
		$chosen = (int) ( self::filter_state()['params']['year'] ?? 0 );
		$root   = self::wall_root_url();
		$items  = '';
		foreach ( $counts as $year => $count ) {
			// A filter in both modes, so the form and the index agree on the chosen year.
			$href   = add_query_arg( 'yr', $year, $root );
			$items .= '<li><a href="' . esc_url( $href ) . '"' . ( $chosen === $year ? ' aria-current="true"' : '' ) . '>' . $year . ' <span class="flaghoist-log-year-count">(' . $count . ')</span></a></li>';
		}
		return self::parts( 'nav', 'flaghoist-log-year-index', array( 'aria-label' => __( 'Years', 'flaghoist-log' ) ), '<ul>' . $items . '</ul>' );
	}

	/**
	 * What a filters block saved without inner blocks holds: every control, then the year index.
	 *
	 * @return list<array<string, mixed>> Parsed blocks.
	 */
	public static function default_filter_items(): array {
		$items = array();
		foreach ( self::FILTER_FIELDS as $field ) {
			$items[] = self::parsed( 'wall-filter', array( 'field' => $field ) );
		}
		$items[] = self::parsed( 'wall-year-index' );
		return $items;
	}

	/**
	 * Block `wall-filters`: a plain GET form (no JavaScript, no REST) holding its `wall-filter` blocks, the Filter
	 * button and "Clear", followed by its other blocks (the year index).
	 *
	 * @param WP_Block $block Block instance.
	 * @return string
	 */
	private static function render_wall_filters( WP_Block $block ): string {
		$children = array();
		foreach ( $block->inner_blocks as $inner ) {
			if ( $inner instanceof WP_Block ) {
				$children[] = $inner;
			}
		}
		if ( ! $children ) {
			foreach ( self::default_filter_items() as $parsed ) {
				$children[] = new WP_Block( $parsed );
			}
		}
		$controls = '';
		$after    = '';
		foreach ( $children as $child ) {
			if ( self::PREFIX . 'wall-filter' === $child->name ) {
				$controls .= $child->render();
			} else {
				$after .= $child->render();
			}
		}

		$state  = self::filter_state();
		$root   = self::wall_root_url();
		$active = array() !== $state['params'] || null !== $state['queried'];
		$form   = '<form class="flaghoist-log-filters-form" method="get" action="' . esc_url( $root ) . '" role="search" aria-label="' . esc_attr__( 'Filter the timeline', 'flaghoist-log' ) . '">'
			. $controls
			// `wp-element-button` is core's button class: the theme's button style (theme.json) applies to it.
			. '<p class="flaghoist-log-filter-actions"><button type="submit" class="wp-element-button">' . esc_html__( 'Filter', 'flaghoist-log' ) . '</button>'
			. ( $active ? '<a class="flaghoist-log-filter-clear" href="' . esc_url( $root ) . '">' . esc_html__( 'Clear', 'flaghoist-log' ) . '</a>' : '' )
			. '</p></form>';

		return self::wrap( self::parts( 'div', 'flaghoist-log-filters', array(), $form . $after ), 'wall-filters' );
	}
}
