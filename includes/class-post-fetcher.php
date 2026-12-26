<?php
/**
 * Reads an existing post off its platform, for Log a post: a Bluesky post address, a Fediverse post address
 * (ActivityPub, with a fallback through the account's own server and its Mastodon-compatible API), a LinkedIn post
 * address (its public page), or a video address (oEmbed). It returns one item that the Log screen shows in an editable
 * form before anything is saved.
 *
 * Which reader runs is decided by the account's network protocol (`publisher`) and content style, never by its key or
 * label: `bluesky`, `fediverse`, `linkedin`, or a `video` style; anything else is entered by hand.
 *
 * The parsers are pure (array in, item out), so they are tested with fixtures; only the thin fetch methods send
 * requests, always through wp_safe_remote_get() and only after an admin action. Only the Fediverse fallback sends a
 * token: the account's own, to the account's own server, over HTTPS, without following redirects. HTML is read with
 * the HTML API.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use Throwable;
use WP_Error;
use WP_HTML_Processor;
use WP_HTML_Tag_Processor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetching and parsing of existing posts.
 *
 * @phpstan-type Node array{tag: string, text: string, href: string, class: string, children: list<int>}
 */
final class Post_Fetcher {

	/** Bluesky's public, unauthenticated read API. */
	public const BLUESKY_API = 'https://public.api.bsky.app';

	/** Most `lnkd.in` links expanded in one post's text (each is one request). */
	public const LINKEDIN_MAX_SHORT_LINKS = 15;

	/** What an ActivityPub request asks for. */
	private const ACTIVITYPUB_ACCEPT = 'application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"';

	/** Elements turned into blocks of their own. */
	private const BLOCK_TAGS = array( 'P', 'UL', 'OL', 'BLOCKQUOTE', 'PRE', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6' );

	/** Elements whose content is read as blocks (the element itself is dropped). */
	private const CONTAINER_TAGS = array( 'DIV', 'SECTION', 'ARTICLE', 'ASIDE', 'HEADER', 'FOOTER', 'MAIN', 'NAV', 'FIGURE', 'FIGCAPTION', 'DETAILS', 'SUMMARY', 'ADDRESS', 'TABLE', 'THEAD', 'TBODY', 'TFOOT', 'TR', 'TD', 'TH', 'DL', 'DT', 'DD', 'LI', 'HR' );

	/** Elements dropped with everything inside them. */
	private const DROPPED_TAGS = array( 'SCRIPT', 'STYLE', 'TEMPLATE', 'NOSCRIPT', 'IFRAME', 'OBJECT', 'SVG', 'MATH', 'TEXTAREA', 'SELECT', 'BUTTON', 'TITLE' );

	/** Inline elements kept (lowercase in the output). */
	private const KEPT_INLINE = array( 'STRONG', 'B', 'EM', 'I', 'CODE' );

	/**
	 * Which reader applies to a network.
	 *
	 * @param array<string, mixed>|null $network Network (Networks::get()).
	 * @return string `video`, `bluesky`, `activitypub`, `linkedin` or `manual`.
	 */
	public static function mode_for_network( ?array $network ): string {
		if ( ! is_array( $network ) ) {
			return 'manual';
		}
		if ( Content_Styles::for_network( $network )['video_url'] ) {
			return 'video';
		}
		return match ( $network['publisher'] ?? '' ) {
			'bluesky'   => 'bluesky',
			'fediverse' => 'activitypub',
			'linkedin'  => 'linkedin',
			default     => 'manual',
		};
	}

	/**
	 * Reads one post.
	 *
	 * @param string                    $url     The post's address.
	 * @param array<string, mixed>|null $account Account (Accounts::get()); its connection details are only used by the
	 *                                           Fediverse fallback.
	 * @param array<string, mixed>|null $network Its network (Networks::get()); the account's when null.
	 * @param bool                      $repost  The address is the original post that was reposted or boosted (a plain
	 *                                           repost has no address of its own on Bluesky or most of the Fediverse):
	 *                                           the result is a repost of it, with no text of its own.
	 * @return array<string, mixed>|WP_Error The item, see item_defaults().
	 */
	public static function fetch( string $url, ?array $account, ?array $network, bool $repost = false ): array|WP_Error {
		$url = Urls::normalize( $url );
		if ( '' === $url ) {
			return new WP_Error( 'flaghoist_log_fetch_url', __( 'That is not a web address (it must start with http:// or https://).', 'flaghoist-log' ) );
		}
		if ( null === $network && is_array( $account ) ) {
			$network = Networks::get( (int) ( $account['network_id'] ?? 0 ) );
		}

		switch ( self::mode_for_network( $network ) ) {
			case 'video':
				return self::fetch_video( $url );
			case 'bluesky':
				$item = self::fetch_bluesky( $url );
				break;
			case 'activitypub':
				$item = self::fetch_activitypub( $url, $account, $repost );
				break;
			case 'linkedin':
				$item = self::fetch_linkedin( $url );
				break;
			default:
				return new WP_Error( 'flaghoist_log_fetch_unsupported', __( 'Nothing can be read automatically from this kind of account: fill the form in by hand.', 'flaghoist-log' ) );
		}
		return ( $repost && ! is_wp_error( $item ) ) ? self::as_repost( $item ) : $item;
	}

	/**
	 * The shape every reader returns.
	 *
	 * @return array<string, mixed>
	 */
	public static function item_defaults(): array {
		return array(
			'text'             => '',
			'content_html'     => '',
			'published_gmt'    => '',
			'kind'             => 'post',
			'language'         => '',
			'remote_post_id'   => '',
			'remote_post_url'  => '',
			'reference_url'    => '',
			'parent_remote_id' => '',
			'hashtags'         => array(),
			'images'           => array(),
			'link'             => array(),
			'video'            => array(),
			'stats'            => array(),
			'author'           => '',
			'quoted'           => array(),
			'original'         => array(),
			'reply_parent_uri' => '',
			'notices'          => array(),
		);
	}

	/**
	 * Turns the item read from the original post's address into a repost of it: no text, pictures, link or hashtags of
	 * its own (they belong to the original, kept as the copy), the original's address as the reference, and no date
	 * (when it was reposted is not in the original). A boost already read as one (an ActivityPub Announce) is kept.
	 *
	 * @param array<string, mixed> $item The item read from the address.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function as_repost( array $item ): array|WP_Error {
		if ( 'repost' === ( $item['kind'] ?? '' ) && ! empty( $item['quoted'] ) ) {
			return $item;
		}
		if ( empty( $item['original'] ) || ! is_array( $item['original'] ) ) {
			return new WP_Error( 'flaghoist_log_fetch_format', __( 'That post could not be read well enough to log it as a repost.', 'flaghoist-log' ) );
		}
		$repost                  = self::item_defaults();
		$repost['kind']          = 'repost';
		$repost['quoted']        = $item['original'];
		$repost['reference_url'] = self::str( $item['original']['url'] ?? $item['remote_post_url'] ?? '' );
		$repost['language']      = self::str( $item['language'] ?? '' );
		$repost['notices']       = array_merge(
			array( __( 'Logged as a repost of this post. Platforms give a repost no address of its own, so the date and time are set to now: change them to when you reposted it, and add the link to your repost if you have one.', 'flaghoist-log' ) ),
			self::arr( $item['notices'] ?? array() )
		);
		return $repost;
	}

	// HTTP.

	/**
	 * GETs a JSON document through the safe HTTP API.
	 *
	 * @param string                $url       Address.
	 * @param array<string, string> $headers   Extra request headers.
	 * @param int                   $redirects Redirects followed (0 for a request that carries a token).
	 * @return array<mixed>|WP_Error Decoded JSON, or a friendly error.
	 */
	public static function get_json( string $url, array $headers = array(), int $redirects = 3 ): array|WP_Error {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => $redirects,
				'limit_response_size' => 2 * MB_IN_BYTES,
				'user-agent'          => Link_Preview::user_agent(),
				'headers'             => array_merge( array( 'Accept' => 'application/json' ), $headers ),
			)
		);
		$host     = (string) wp_parse_url( $url, PHP_URL_HOST );
		$context  = array(
			'host' => $host,
			'path' => (string) wp_parse_url( $url, PHP_URL_PATH ),
		);
		if ( is_wp_error( $response ) ) {
			Logger::log( 'Read failed', $context );
			return new WP_Error(
				'flaghoist_log_fetch_unreachable',
				sprintf(
					/* translators: 1: host name, 2: technical error. */
					__( 'Could not reach %1$s: %2$s', 'flaghoist-log' ),
					$host,
					$response->get_error_message()
				)
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			Logger::log( 'Read refused', array_merge( $context, array( 'code' => $code ) ) );
		}
		if ( 404 === $code || 410 === $code ) {
			/* translators: %s: host name. */
			return new WP_Error( 'flaghoist_log_fetch_missing', sprintf( __( '%s says that post does not exist (it may have been deleted).', 'flaghoist-log' ), $host ) );
		}
		if ( 401 === $code || 403 === $code ) {
			/* translators: %s: host name. */
			return new WP_Error( 'flaghoist_log_fetch_refused', sprintf( __( '%s refused to show it without logging in (the post or the account may be private).', 'flaghoist-log' ), $host ) );
		}
		if ( 200 !== $code ) {
			/* translators: 1: host name, 2: HTTP status code. */
			return new WP_Error( 'flaghoist_log_fetch_http', sprintf( __( '%1$s answered with an error (HTTP %2$d).', 'flaghoist-log' ), $host, $code ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			/* translators: %s: host name. */
			return new WP_Error( 'flaghoist_log_fetch_format', sprintf( __( '%s did not answer with the data expected here.', 'flaghoist-log' ), $host ) );
		}
		return $data;
	}

	// Text and HTML (pure).

	/**
	 * Wraps one paragraph of inline HTML as a core paragraph block.
	 *
	 * @param string $inline_html Inline HTML, already safe.
	 * @return string
	 */
	private static function paragraph( string $inline_html ): string {
		return '<!-- wp:paragraph --><p>' . $inline_html . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * Adds `rel="nofollow"` to links to other sites, read and changed with the HTML API.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function nofollow( string $html ): string {
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( is_string( $href ) && wp_is_internal_link( $href ) ) {
				continue;
			}
			$rel    = $processor->get_attribute( 'rel' );
			$tokens = is_string( $rel ) ? array_filter( explode( ' ', (string) preg_replace( '/\s+/', ' ', strtolower( $rel ) ) ) ) : array();
			if ( ! in_array( 'nofollow', $tokens, true ) ) {
				$tokens[] = 'nofollow';
				$processor->set_attribute( 'rel', implode( ' ', $tokens ) );
			}
		}
		return $processor->get_updated_html();
	}

	/**
	 * Plain text (as typed in the editable form) to paragraph blocks: blank lines separate paragraphs, single line
	 * breaks stay inside one, bare web addresses become links. Round-trips with html_to_text().
	 *
	 * @param string $text Plain text.
	 * @return string Block markup, '' when there is no text.
	 */
	public static function text_to_blocks( string $text ): string {
		$text = trim( str_replace( array( "\r\n", "\r" ), "\n", $text ) );
		if ( '' === $text ) {
			return '';
		}
		$out = '';
		foreach ( preg_split( '/\n{2,}/', $text ) ?: array() as $para ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- preg_split's false.
			$para = trim( $para );
			if ( '' !== $para ) {
				$out .= self::paragraph( str_replace( "\n", '<br>', make_clickable( esc_html( $para ) ) ) );
			}
		}
		return $out;
	}

	/**
	 * Block markup (or HTML) to the plain text shown in the editable form, read with the HTML API: paragraphs end with
	 * a blank line, line breaks stay, list items start with "- ". Round-trips with text_to_blocks().
	 *
	 * @param string $html Block markup or HTML.
	 * @return string
	 */
	public static function html_to_text( string $html ): string {
		if ( '' === $html ) {
			return '';
		}
		$ends      = array( 'P', 'BLOCKQUOTE', 'UL', 'OL', 'PRE', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6' );
		$processor = new WP_HTML_Tag_Processor( $html );
		$text      = '';
		$in_pre    = false;
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#text' === $type ) {
				$chunk = $processor->get_modifiable_text();
				if ( ! $in_pre ) {
					// Whitespace in HTML is one space; none at the start of a line.
					$chunk = (string) preg_replace( '/[ \t\r\n\f]+/', ' ', $chunk );
					if ( '' === $text || str_ends_with( $text, "\n" ) ) {
						$chunk = ltrim( $chunk, ' ' );
					}
				}
				$text .= $chunk;
				continue;
			}
			if ( '#tag' !== $type ) {
				continue;
			}
			$tag    = (string) $processor->get_tag();
			$closer = $processor->is_tag_closer();
			if ( 'PRE' === $tag ) {
				$in_pre = ! $closer;
			}
			if ( 'BR' === $tag ) {
				$text .= "\n";
			} elseif ( 'LI' === $tag ) {
				$text .= $closer ? "\n" : '- ';
			} elseif ( $closer && in_array( $tag, $ends, true ) ) {
				$text .= "\n\n";
			}
		}//end while
		$text = (string) preg_replace( "/[ \t]+\n/", "\n", $text );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	/**
	 * A social network's HTML post (ActivityPub `content`, a Mastodon status) to block markup, read with the HTML API:
	 * paragraphs, lists, quotes, code and headings are kept, everything else becomes inline text; hashtag links become
	 * plain `#tags` (the timeline links hashtags to its own archive), Mastodon's shortened link text becomes the full
	 * address, mention links are kept, the "RE:" line Mastodon adds in front of a quote is dropped, and two line breaks
	 * in a row start a new paragraph.
	 *
	 * @param string $html Post HTML.
	 * @return string Block markup.
	 */
	public static function html_to_blocks( string $html ): string {
		if ( '' === trim( $html ) ) {
			return '';
		}
		$nodes = self::html_tree( $html );
		if ( null === $nodes ) {
			// Markup the HTML API does not support yet: its words, as paragraphs.
			return self::text_to_blocks( self::html_to_text( $html ) );
		}
		return self::blocks_from( $nodes, 0 );
	}

	/**
	 * A small tree of the HTML: node 0 is the root.
	 *
	 * @param string $html HTML fragment.
	 * @return array<int, Node>|null Null when the HTML API cannot read it.
	 */
	private static function html_tree( string $html ): ?array {
		$processor = WP_HTML_Processor::create_fragment( $html );
		if ( null === $processor ) {
			return null;
		}
		/**
		 * The tree, by node id.
		 *
		 * @var array<int, Node> $nodes
		 */
		$nodes = array( self::node( '#root' ) );
		$stack = array( 0 );
		while ( $processor->next_token() ) {
			$type   = $processor->get_token_type();
			$parent = $stack[ count( $stack ) - 1 ];
			if ( '#text' === $type ) {
				$nodes[] = self::node( '#text', $processor->get_modifiable_text() );
				self::adopt( $nodes, $parent, count( $nodes ) - 1 );
				continue;
			}
			if ( '#tag' !== $type ) {
				continue;
			}
			if ( $processor->is_tag_closer() ) {
				if ( count( $stack ) > 1 ) {
					array_pop( $stack );
				}
				continue;
			}
			$tag   = (string) $processor->get_tag();
			$href  = $processor->get_attribute( 'href' );
			$class = $processor->get_attribute( 'class' );
			// A dropped element stays off the tree (its content with it), but is tracked until it closes.
			$dropped = '' === $nodes[ $parent ]['tag'] || 'html' !== $processor->get_namespace() || in_array( $tag, self::DROPPED_TAGS, true );
			$nodes[] = self::node( $dropped ? '' : $tag, '', is_string( $href ) ? $href : '', is_string( $class ) ? $class : '' );
			$id      = count( $nodes ) - 1;
			if ( ! $dropped ) {
				self::adopt( $nodes, $parent, $id );
			}
			if ( $processor->expects_closer() ) {
				$stack[] = $id;
			}
		}//end while
		return null === $processor->get_last_error() ? $nodes : null;
	}

	/**
	 * Adds a child to a node of the tree.
	 *
	 * @param array<int, Node> $nodes     Tree (changed in place).
	 * @param int              $parent_id Parent node.
	 * @param int              $child_id  Child node.
	 * @return void
	 */
	private static function adopt( array &$nodes, int $parent_id, int $child_id ): void {
		$node                = $nodes[ $parent_id ];
		$node['children'][]  = $child_id;
		$nodes[ $parent_id ] = $node;
	}

	/**
	 * A tree node.
	 *
	 * @param string $tag   Tag name, `#text`, `#root`, or '' for a dropped element.
	 * @param string $text  Text of a text node.
	 * @param string $href  The href attribute.
	 * @param string $classes The class attribute.
	 * @return Node
	 */
	private static function node( string $tag, string $text = '', string $href = '', string $classes = '' ): array {
		return array(
			'tag'      => $tag,
			'text'     => $text,
			'href'     => $href,
			'class'    => $classes,
			'children' => array(),
		);
	}

	/**
	 * Whether a class attribute holds a class.
	 *
	 * @param string $class_attribute Class attribute.
	 * @param string $wanted          Class.
	 * @return bool
	 */
	private static function has_class( string $class_attribute, string $wanted ): bool {
		return in_array( $wanted, explode( ' ', (string) preg_replace( '/\s+/', ' ', $class_attribute ) ), true );
	}

	/**
	 * The plain text of a node (line breaks become newlines).
	 *
	 * @param array<int, Node> $nodes Tree.
	 * @param int              $id    Node.
	 * @return string
	 */
	private static function text_of( array $nodes, int $id ): string {
		$node = $nodes[ $id ];
		if ( '#text' === $node['tag'] ) {
			return $node['text'];
		}
		if ( 'BR' === $node['tag'] ) {
			return "\n";
		}
		$text = '';
		foreach ( $node['children'] as $child ) {
			$text .= self::text_of( $nodes, $child );
		}
		return $text;
	}

	/**
	 * Whether a node holds an element with one of these classes (Mastodon's shortened link text).
	 *
	 * @param array<int, Node> $nodes   Tree.
	 * @param int              $id      Node.
	 * @param string[]         $classes Classes.
	 * @return bool
	 */
	private static function holds_class( array $nodes, int $id, array $classes ): bool {
		foreach ( $nodes[ $id ]['children'] as $child ) {
			foreach ( $classes as $class ) {
				if ( self::has_class( $nodes[ $child ]['class'], $class ) ) {
					return true;
				}
			}
			if ( self::holds_class( $nodes, $child, $classes ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Block markup for a node's children.
	 *
	 * @param array<int, Node> $nodes Tree.
	 * @param int              $id    Node.
	 * @return string
	 */
	private static function blocks_from( array $nodes, int $id ): string {
		$out = '';
		$run = array();
		foreach ( $nodes[ $id ]['children'] as $child ) {
			$tag = $nodes[ $child ]['tag'];
			if ( in_array( $tag, self::BLOCK_TAGS, true ) || in_array( $tag, self::CONTAINER_TAGS, true ) ) {
				$out .= self::paragraphs( $nodes, $run );
				$run  = array();
				$out .= self::block( $nodes, $child );
			} else {
				$run[] = $child;
			}
		}
		return $out . self::paragraphs( $nodes, $run );
	}

	/**
	 * Block markup for one block element.
	 *
	 * @param array<int, Node> $nodes Tree.
	 * @param int              $id    Node.
	 * @return string
	 */
	private static function block( array $nodes, int $id ): string {
		$node = $nodes[ $id ];
		switch ( $node['tag'] ) {
			case 'P':
				// Mastodon's "RE: <link>" line in front of a quoted post (the quote is kept as the reference).
				return self::has_class( $node['class'], 'quote-inline' ) ? '' : self::paragraphs( $nodes, $node['children'] );
			case 'UL':
			case 'OL':
				return self::list_block( $nodes, $id, 'OL' === $node['tag'] );
			case 'BLOCKQUOTE':
				$inner = self::blocks_from( $nodes, $id );
				return '' === $inner ? '' : '<!-- wp:quote --><blockquote class="wp-block-quote">' . $inner . '</blockquote><!-- /wp:quote -->';
			case 'PRE':
				$code = trim( self::text_of( $nodes, $id ) );
				return '' === $code ? '' : '<!-- wp:code --><pre class="wp-block-code"><code>' . esc_html( $code ) . '</code></pre><!-- /wp:code -->';
			case 'H1':
			case 'H2':
			case 'H3':
			case 'H4':
			case 'H5':
			case 'H6':
				$words = trim( (string) preg_replace( '/\s+/u', ' ', self::text_of( $nodes, $id ) ) );
				return '' === $words ? '' : self::paragraph( '<strong>' . esc_html( $words ) . '</strong>' );
			default:
				return self::blocks_from( $nodes, $id );
		}//end switch
	}

	/**
	 * Paragraph blocks from a run of inline nodes: two or more line breaks in a row start a new paragraph; line breaks
	 * at a paragraph's start or end are dropped.
	 *
	 * @param array<int, Node> $nodes Tree.
	 * @param int[]            $ids   Inline nodes.
	 * @return string
	 */
	private static function paragraphs( array $nodes, array $ids ): string {
		$chunks  = array( array() );
		$pending = array();
		$breaks  = 0;
		foreach ( $ids as $id ) {
			$tag = $nodes[ $id ]['tag'];
			if ( 'BR' === $tag ) {
				$pending[] = $id;
				++$breaks;
				continue;
			}
			if ( '#text' === $tag && $breaks > 0 && '' === trim( $nodes[ $id ]['text'] ) ) {
				$pending[] = $id;
				continue;
			}
			$last = count( $chunks ) - 1;
			if ( $breaks >= 2 ) {
				$chunks[] = array();
				++$last;
			} elseif ( $chunks[ $last ] ) {
				array_push( $chunks[ $last ], ...$pending );
			}
			$pending           = array();
			$breaks            = 0;
			$chunks[ $last ][] = $id;
		}//end foreach
		$out = '';
		foreach ( $chunks as $chunk ) {
			$text = '';
			foreach ( $chunk as $id ) {
				$text .= self::text_of( $nodes, $id );
			}
			if ( '' !== trim( $text ) ) {
				$out .= self::paragraph( trim( self::inline_html( $nodes, $chunk ) ) );
			}
		}
		return $out;
	}

	/**
	 * Safe inline HTML for nodes: text, line breaks, links (with rel="nofollow" when they leave the site), strong, b,
	 * em, i and code. Anything else keeps only its content; block elements met inline are separated by line breaks.
	 *
	 * @param array<int, Node> $nodes Tree.
	 * @param int[]            $ids   Nodes.
	 * @return string
	 */
	private static function inline_html( array $nodes, array $ids ): string {
		$out        = '';
		$last_block = false;
		foreach ( $ids as $id ) {
			$tag   = $nodes[ $id ]['tag'];
			$block = in_array( $tag, self::BLOCK_TAGS, true ) || in_array( $tag, self::CONTAINER_TAGS, true );
			$html  = $block ? trim( self::inline_html( $nodes, $nodes[ $id ]['children'] ) ) : self::inline_node( $nodes, $id );
			if ( '' === $html ) {
				continue;
			}
			if ( ( $block || $last_block ) && '' !== trim( $out ) ) {
				$out .= '<br>';
			}
			$out       .= $html;
			$last_block = $block;
		}
		return $out;
	}

	/**
	 * Safe inline HTML for one node.
	 *
	 * @param array<int, Node> $nodes Tree.
	 * @param int              $id    Node.
	 * @return string
	 */
	private static function inline_node( array $nodes, int $id ): string {
		$node = $nodes[ $id ];
		switch ( $node['tag'] ) {
			case '#text':
				return esc_html( $node['text'] );
			case 'BR':
				return '<br>';
			case 'A':
				if ( self::has_class( $node['class'], 'hashtag' ) ) {
					return esc_html( self::text_of( $nodes, $id ) );
				}
				$href = Urls::normalize( $node['href'] );
				if ( '' === $href ) {
					return self::inline_html( $nodes, $node['children'] );
				}
				// Shortened link text ("https://" hidden, the rest cut with an ellipsis) becomes the full address.
				$inner = self::holds_class( $nodes, $id, array( 'invisible', 'ellipsis' ) ) ? esc_html( $href ) : self::inline_html( $nodes, $node['children'] );
				return '<a href="' . esc_url( $href ) . '"' . ( wp_is_internal_link( $href ) ? '' : ' rel="nofollow"' ) . '>' . $inner . '</a>';
			default:
				$inner = self::inline_html( $nodes, $node['children'] );
				if ( '' !== $inner && in_array( $node['tag'], self::KEPT_INLINE, true ) ) {
					$name = strtolower( $node['tag'] );
					return '<' . $name . '>' . $inner . '</' . $name . '>';
				}
				return $inner;
		}//end switch
	}

	/**
	 * A list element as core list blocks.
	 *
	 * @param array<int, Node> $nodes   Tree.
	 * @param int              $id      The UL or OL node.
	 * @param bool             $ordered Whether it is ordered.
	 * @return string
	 */
	private static function list_block( array $nodes, int $id, bool $ordered ): string {
		$items = '';
		foreach ( $nodes[ $id ]['children'] as $child ) {
			if ( 'LI' !== $nodes[ $child ]['tag'] || '' === trim( self::text_of( $nodes, $child ) ) ) {
				continue;
			}
			$items .= '<!-- wp:list-item --><li>' . trim( self::inline_html( $nodes, $nodes[ $child ]['children'] ) ) . '</li><!-- /wp:list-item -->';
		}
		if ( '' === $items ) {
			return '';
		}
		$tag = $ordered ? 'ol' : 'ul';
		return '<!-- wp:list ' . ( $ordered ? '{"ordered":true} ' : '' ) . '--><' . $tag . ' class="wp-block-list">' . $items . '</' . $tag . '><!-- /wp:list -->';
	}

	// Bluesky.

	/**
	 * Splits a Bluesky post address into its profile (handle or DID) and record key.
	 *
	 * @param string $url A https://bsky.app/profile/{handle-or-did}/post/{rkey} address, or an at:// URI.
	 * @return array{actor: string, rkey: string}|null
	 */
	public static function parse_bluesky_url( string $url ): ?array {
		$url = trim( $url );
		if ( preg_match( '#^https?://(?:www\.)?bsky\.app/profile/([^/?\#]+)/post/([A-Za-z0-9]+)#i', $url, $m ) || preg_match( '#^at://([^/]+)/app\.bsky\.feed\.post/([A-Za-z0-9]+)$#', $url, $m ) ) {
			return array(
				'actor' => $m[1],
				'rkey'  => $m[2],
			);
		}
		return null;
	}

	/**
	 * An at:// post URI as its bsky.app address.
	 *
	 * @param string $at_uri at://{did}/app.bsky.feed.post/{rkey}.
	 * @param string $actor  The handle to show in the address when known (a DID works too).
	 * @return string '' when the URI is not a post.
	 */
	public static function bluesky_web_url( string $at_uri, string $actor = '' ): string {
		if ( ! preg_match( '#^at://([^/]+)/app\.bsky\.feed\.post/([A-Za-z0-9]+)$#', $at_uri, $m ) ) {
			return '';
		}
		return 'https://bsky.app/profile/' . str_replace( '%3A', ':', rawurlencode( '' !== $actor ? $actor : $m[1] ) ) . '/post/' . $m[2];
	}

	/**
	 * Bluesky post text with its facets (links, mentions, tags, located by UTF-8 byte offsets) as block markup. A facet
	 * that points outside the text, overlaps another, or cuts a character in half is skipped rather than trusted.
	 *
	 * @param string $text   Post text.
	 * @param mixed  $facets The record's `facets`.
	 * @return string
	 */
	public static function bluesky_text_to_blocks( string $text, mixed $facets ): string {
		$length = strlen( $text );
		$usable = array();
		foreach ( self::arr( $facets ) as $facet ) {
			$start   = isset( $facet['index']['byteStart'] ) && is_int( $facet['index']['byteStart'] ) ? $facet['index']['byteStart'] : -1;
			$end     = isset( $facet['index']['byteEnd'] ) && is_int( $facet['index']['byteEnd'] ) ? $facet['index']['byteEnd'] : -1;
			$feature = $facet['features'][0] ?? null;
			if ( $start < 0 || $end <= $start || $end > $length || ! is_array( $feature ) || ! isset( $feature['$type'] ) ) {
				continue;
			}
			if ( ! mb_check_encoding( substr( $text, $start, $end - $start ), 'UTF-8' ) || ! mb_check_encoding( substr( $text, 0, $start ), 'UTF-8' ) ) {
				continue;
			}
			$usable[] = array( $start, $end, $feature );
		}
		usort( $usable, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );

		// Pieces of text, each with its link address ('' for plain text).
		$pieces = array();
		$cursor = 0;
		foreach ( $usable as list( $start, $end, $feature ) ) {
			if ( $start < $cursor ) {
				continue;
			}
			$pieces[] = array( substr( $text, $cursor, $start - $cursor ), '' );
			$href     = '';
			$type     = $feature['$type'];
			$uri      = self::str( $feature['uri'] ?? '' );
			$did      = self::str( $feature['did'] ?? '' );
			if ( 'app.bsky.richtext.facet#link' === $type && '' !== Urls::normalize( $uri ) ) {
				$href = $uri;
			} elseif ( 'app.bsky.richtext.facet#mention' === $type && '' !== $did ) {
				$href = 'https://bsky.app/profile/' . str_replace( '%3A', ':', rawurlencode( $did ) );
			}
			// A tag stays plain text: the timeline links hashtags to its own archive.
			$pieces[] = array( substr( $text, $start, $end - $start ), $href );
			$cursor   = $end;
		}
		$pieces[] = array( substr( $text, $cursor ), '' );

		// Paragraphs on blank lines (in plain text only), single line breaks kept.
		$paragraphs = array( array() );
		foreach ( $pieces as list( $piece, $href ) ) {
			$piece = str_replace( array( "\r\n", "\r" ), "\n", $piece );
			if ( '' !== $href ) {
				$paragraphs[ count( $paragraphs ) - 1 ][] = array(
					'text' => $piece,
					'href' => $href,
				);
				continue;
			}
			foreach ( preg_split( '/\n{2,}/', $piece ) ?: array() as $index => $part ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- preg_split's false.
				if ( $index > 0 ) {
					$paragraphs[] = array();
				}
				$paragraphs[ count( $paragraphs ) - 1 ][] = array(
					'text' => $part,
					'href' => '',
				);
			}
		}

		$out = '';
		foreach ( $paragraphs as $paragraph ) {
			$last  = count( $paragraph ) - 1;
			$html  = '';
			$plain = '';
			foreach ( $paragraph as $index => $piece ) {
				$words = $piece['text'];
				if ( 0 === $index ) {
					$words = ltrim( $words );
				}
				if ( $last === $index ) {
					$words = rtrim( $words );
				}
				$plain  .= $words;
				$escaped = str_replace( "\n", '<br>', esc_html( $words ) );
				$html   .= '' !== $piece['href'] && '' !== $words ? '<a href="' . esc_url( $piece['href'] ) . '">' . $escaped . '</a>' : $escaped;
			}
			if ( '' !== trim( $plain ) ) {
				$out .= self::paragraph( $html );
			}
		}
		return $out;
	}

	/**
	 * The copy of an original post from a Bluesky record view (`app.bsky.embed.record#viewRecord`, or a post view
	 * reshaped by bluesky_quoted_from_post()): who wrote it, what it said, when, its pictures and its link card.
	 *
	 * @param array<mixed> $record { uri, author{handle, displayName}, value{text, facets, createdAt}, embeds[] }.
	 * @return array<string, mixed> A copy, see Quoted::sanitize() (pictures as addresses to copy: `images`).
	 */
	public static function bluesky_quoted( array $record ): array {
		if ( self::bluesky_withheld( $record ) ) {
			// The author asked Bluesky to hide them from logged-out visitors: only the address (by DID, no name) is kept.
			return array(
				'url'         => self::bluesky_web_url( self::str( $record['uri'] ?? '' ) ),
				'unavailable' => true,
			);
		}
		$handle = self::str( $record['author']['handle'] ?? '' );
		$value  = self::arr( $record['value'] ?? array() );
		$name   = self::str( $record['author']['displayName'] ?? '' );
		$text   = self::str( $value['text'] ?? '' );
		$images = array();
		$link   = array();
		foreach ( self::arr( $record['embeds'] ?? array() ) as $embed ) {
			$media = $embed;
			if ( 'app.bsky.embed.recordWithMedia#view' === ( $embed['$type'] ?? '' ) && isset( $embed['media'] ) && is_array( $embed['media'] ) ) {
				$media = $embed['media'];
			}
			$type = $media['$type'] ?? '';
			if ( 'app.bsky.embed.images#view' === $type ) {
				$images = array_merge( $images, self::bluesky_images( $media ) );
			} elseif ( ! $link && 'app.bsky.embed.external#view' === $type && isset( $media['external'] ) && is_array( $media['external'] ) ) {
				$link = self::bluesky_link( $media['external'] );
			}
		}
		return array(
			'url'           => self::bluesky_web_url( self::str( $record['uri'] ?? '' ), $handle ),
			'author_name'   => '' !== $name ? $name : $handle,
			'author_handle' => $handle,
			'author_url'    => '' !== $handle ? 'https://bsky.app/profile/' . rawurlencode( $handle ) : '',
			'published_gmt' => self::normalize_date( $value['createdAt'] ?? '' ),
			'text'          => $text,
			'content_html'  => self::bluesky_text_to_blocks( $text, $value['facets'] ?? array() ),
			'images'        => $images,
			'link'          => $link,
		);
	}

	/**
	 * Whether a Bluesky post's author (or the post) carries the `!no-unauthenticated` label: the author asked Bluesky
	 * not to show them to logged-out visitors, so a public timeline keeps no copy of their words, name or pictures.
	 *
	 * @param array<mixed> $view Post or record view (`author.labels`, `labels`).
	 * @return bool
	 */
	public static function bluesky_withheld( array $view ): bool {
		$author = self::arr( $view['author'] ?? array() );
		$labels = array_merge( self::arr( $author['labels'] ?? array() ), self::arr( $view['labels'] ?? array() ) );
		foreach ( $labels as $label ) {
			if ( is_array( $label ) && '!no-unauthenticated' === ( $label['val'] ?? '' ) && empty( $label['neg'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The pictures of a Bluesky images embed.
	 *
	 * @param array<mixed> $media The embed view.
	 * @return list<array{url: string, alt: string}>
	 */
	private static function bluesky_images( array $media ): array {
		$images = array();
		foreach ( self::arr( $media['images'] ?? array() ) as $image ) {
			$src = self::str( $image['fullsize'] ?? '' );
			if ( '' !== Urls::normalize( $src ) ) {
				$images[] = array(
					'url' => $src,
					'alt' => self::str( $image['alt'] ?? '' ),
				);
			}
		}
		return $images;
	}

	/**
	 * The link card of a Bluesky external embed.
	 *
	 * @param array<mixed> $external The embed's `external`.
	 * @return array{url: string, title: string, description: string, image_url: string}|array{}
	 */
	private static function bluesky_link( array $external ): array {
		$url = self::str( $external['uri'] ?? '' );
		if ( '' === $url ) {
			return array();
		}
		return array(
			'url'         => $url,
			'title'       => self::str( $external['title'] ?? '' ),
			'description' => self::str( $external['description'] ?? '' ),
			'image_url'   => self::str( $external['thumb'] ?? '' ),
		);
	}

	/**
	 * The same copy from a full post view (what getPosts returns, for example the post a reply answers).
	 *
	 * @param mixed $post Post view.
	 * @return array<string, mixed> Empty when it is not a post.
	 */
	public static function bluesky_quoted_from_post( mixed $post ): array {
		if ( ! is_array( $post ) || empty( $post['uri'] ) || empty( $post['record'] ) || ! is_array( $post['record'] ) ) {
			return array();
		}
		return self::bluesky_quoted(
			array(
				'uri'    => $post['uri'],
				'author' => self::arr( $post['author'] ?? array() ),
				'labels' => self::arr( $post['labels'] ?? array() ),
				'value'  => $post['record'],
				'embeds' => isset( $post['embed'] ) ? array( $post['embed'] ) : array(),
			)
		);
	}

	/**
	 * Parses one Bluesky post view (an entry of `app.bsky.feed.getPosts`, same shape as a feed item's `post`).
	 *
	 * @param mixed $post The post view.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function parse_bluesky_post( mixed $post ): array|WP_Error {
		if ( ! is_array( $post ) || empty( $post['uri'] ) || ! is_string( $post['uri'] ) || empty( $post['record'] ) || ! is_array( $post['record'] ) ) {
			return new WP_Error( 'flaghoist_log_fetch_format', __( 'That is not a Bluesky post.', 'flaghoist-log' ) );
		}
		$item   = self::item_defaults();
		$record = $post['record'];
		$handle = self::str( $post['author']['handle'] ?? '' );
		$text   = self::str( $record['text'] ?? '' );
		$langs  = self::arr( $record['langs'] ?? array() );

		$item['remote_post_id']  = $post['uri'];
		$item['remote_post_url'] = self::bluesky_web_url( $post['uri'], $handle );
		$item['author']          = $handle;
		$item['text']            = $text;
		$item['content_html']    = self::bluesky_text_to_blocks( $text, $record['facets'] ?? array() );
		$item['published_gmt']   = self::normalize_date( $record['createdAt'] ?? '' );
		$item['language']        = strtolower( self::str( $langs[0] ?? '' ) );

		$tags = array();
		foreach ( self::arr( $record['facets'] ?? array() ) as $facet ) {
			foreach ( self::arr( $facet['features'] ?? array() ) as $feature ) {
				if ( 'app.bsky.richtext.facet#tag' === ( $feature['$type'] ?? '' ) ) {
					$tags[] = self::str( $feature['tag'] ?? '' );
				}
			}
		}
		foreach ( self::arr( $record['tags'] ?? array() ) as $tag ) {
			$tags[] = self::str( $tag );
		}
		$item['hashtags'] = array_values( array_unique( array_filter( array_map( 'trim', $tags ) ) ) );

		$stats = array();
		foreach ( array(
			'likeCount'   => 'likes',
			'repostCount' => 'reposts',
			'replyCount'  => 'replies',
			'quoteCount'  => 'quotes',
		) as $from => $to ) {
			if ( isset( $post[ $from ] ) && is_numeric( $post[ $from ] ) ) {
				$stats[ $to ] = (int) $post[ $from ];
			}
		}
		$item['stats'] = $stats;

		// A reply: to the author's own earlier post it chains into a self-thread, otherwise it is a reply.
		$parent = self::str( $record['reply']['parent']['uri'] ?? '' );
		if ( '' !== $parent ) {
			$item['reference_url']    = self::bluesky_web_url( $parent );
			$item['kind']             = 'reply';
			$item['reply_parent_uri'] = $parent;
			if ( preg_match( '#^at://([^/]+)/#', $parent, $m ) && self::str( $post['author']['did'] ?? '' ) === $m[1] ) {
				$item['parent_remote_id'] = $parent;
			}
		}

		// Embeds: pictures, a link card, a quoted post, or a quoted post with media.
		$embed      = self::arr( $post['embed'] ?? array() );
		$embed_type = self::str( $embed['$type'] ?? '' );
		$media      = $embed;
		if ( 'app.bsky.embed.recordWithMedia#view' === $embed_type ) {
			$media = self::arr( $embed['media'] ?? array() );
		}
		$type    = self::str( $media['$type'] ?? '' );
		$notices = array();
		if ( 'app.bsky.embed.images#view' === $type ) {
			$item['images'] = self::bluesky_images( $media );
		} elseif ( 'app.bsky.embed.external#view' === $type ) {
			$item['link'] = self::bluesky_link( self::arr( $media['external'] ?? array() ) );
		} elseif ( 'app.bsky.embed.video#view' === $type ) {
			$notices[] = __( 'This post has a video attached. Videos are not imported (keep the post, and add the video’s own address as a link if it lives elsewhere).', 'flaghoist-log' );
		}

		// The quoted post (also inside recordWithMedia), with its author and text.
		$quoted_view = array();
		if ( 'app.bsky.embed.record#view' === $embed_type ) {
			$quoted_view = self::arr( $embed['record'] ?? array() );
		} elseif ( 'app.bsky.embed.recordWithMedia#view' === $embed_type ) {
			$quoted_view = self::arr( $embed['record']['record'] ?? array() );
		}
		$quoted = self::str( $quoted_view['uri'] ?? '' );
		if ( '' !== $quoted && '' !== self::bluesky_web_url( $quoted ) && '' === $item['reference_url'] ) {
			$item['kind']          = 'quote';
			$withheld              = self::bluesky_withheld( $quoted_view );
			$item['reference_url'] = self::bluesky_web_url( $quoted, $withheld ? '' : self::str( $quoted_view['author']['handle'] ?? '' ) );
			if ( $withheld ) {
				$item['quoted'] = self::bluesky_quoted( $quoted_view );
				$notices[]      = __( 'The author of the post you quoted asked Bluesky not to show them to logged-out visitors, so only its address is kept.', 'flaghoist-log' );
			} elseif ( 'app.bsky.embed.record#viewRecord' === ( $quoted_view['$type'] ?? '' ) ) {
				$item['quoted'] = self::bluesky_quoted( $quoted_view );
			} else {
				$notices[] = __( 'The post you quoted is no longer available on Bluesky (deleted, blocked or hidden), so only its address could be kept. Type its author and text into "The original post" if you have them.', 'flaghoist-log' );
			}
		}
		$item['notices'] = $notices;
		return $item;
	}

	/**
	 * Reads a Bluesky post through the public API.
	 *
	 * @param string $url Post address.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function fetch_bluesky( string $url ): array|WP_Error {
		$parts = self::parse_bluesky_url( $url );
		if ( ! $parts ) {
			return new WP_Error( 'flaghoist_log_fetch_url', __( 'That does not look like a Bluesky post address. It should look like https://bsky.app/profile/profile-name.bsky.social/post/3k….', 'flaghoist-log' ) );
		}
		$did = $parts['actor'];
		if ( ! str_starts_with( $did, 'did:' ) ) {
			$resolved = self::get_json( self::BLUESKY_API . '/xrpc/com.atproto.identity.resolveHandle?handle=' . rawurlencode( $did ) );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$did = self::str( $resolved['did'] ?? '' );
			if ( '' === $did ) {
				return new WP_Error( 'flaghoist_log_fetch_missing', __( 'That Bluesky handle does not exist.', 'flaghoist-log' ) );
			}
		}
		$data = self::get_json( self::BLUESKY_API . '/xrpc/app.bsky.feed.getPosts?uris=' . rawurlencode( 'at://' . $did . '/app.bsky.feed.post/' . $parts['rkey'] ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['posts'][0] ) ) {
			return new WP_Error( 'flaghoist_log_fetch_missing', __( 'Bluesky has no public post at that address (it may have been deleted, or the account is not public).', 'flaghoist-log' ) );
		}
		$item = self::parse_bluesky_post( $data['posts'][0] );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		$item['original'] = self::bluesky_quoted_from_post( $data['posts'][0] );
		// For a repost of it (see as_repost()).

		// A reply only makes sense next to what it answered: read the parent too (best effort).
		if ( '' !== $item['reply_parent_uri'] && empty( $item['quoted'] ) ) {
			$parent = self::get_json( self::BLUESKY_API . '/xrpc/app.bsky.feed.getPosts?uris=' . rawurlencode( self::str( $item['reply_parent_uri'] ) ) );
			if ( ! is_wp_error( $parent ) && ! empty( $parent['posts'][0] ) ) {
				$item['quoted'] = self::bluesky_quoted_from_post( $parent['posts'][0] );
				if ( '' !== self::str( $item['quoted']['url'] ?? '' ) ) {
					$item['reference_url'] = $item['quoted']['url'];
				}
			} else {
				$item['notices'][] = __( 'This is a reply, but the post it answered could not be read (deleted, blocked or private). Type its author and text into "The original post" if you have them.', 'flaghoist-log' );
			}
		}
		return $item;
	}

	// LinkedIn (its public pages, read without logging in).

	/**
	 * GETs a LinkedIn page (no login, no cookie).
	 *
	 * @param string $url    Address.
	 * @param bool   $follow Whether to follow redirects (false: a redirect is answered as { location }).
	 * @return string|array{location: string}|WP_Error The page, the redirect not followed, or a friendly error.
	 */
	private static function get_linkedin_page( string $url, bool $follow = true ): string|array|WP_Error {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => $follow ? 3 : 0,
				'limit_response_size' => 2 * MB_IN_BYTES,
				'user-agent'          => Link_Preview::user_agent(),
			)
		);
		if ( is_wp_error( $response ) ) {
			/* translators: %s: technical error. */
			return new WP_Error( 'flaghoist_log_fetch_unreachable', sprintf( __( 'Could not reach LinkedIn: %s', 'flaghoist-log' ), $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( ! $follow && $code >= 300 && $code < 400 ) {
			$location = wp_remote_retrieve_header( $response, 'location' );
			return array( 'location' => is_array( $location ) ? (string) reset( $location ) : $location );
		}
		if ( 404 === $code || 410 === $code ) {
			return new WP_Error( 'flaghoist_log_fetch_missing', __( 'LinkedIn says that post does not exist (it may have been deleted).', 'flaghoist-log' ) );
		}
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'flaghoist_log_fetch_http', sprintf( __( 'LinkedIn answered with an error (HTTP %d). Try again later, or fill the form in by hand.', 'flaghoist-log' ), $code ) );
		}
		return wp_remote_retrieve_body( $response );
	}

	/**
	 * The real address behind a `lnkd.in` link.
	 *
	 * @param string $short The short link.
	 * @return string '' when it cannot be found.
	 */
	public static function expand_linkedin_short_link( string $short ): string {
		$answer = self::get_linkedin_page( $short, false );
		if ( is_wp_error( $answer ) ) {
			return '';
		}
		return is_array( $answer ) ? Linkedin_Page::redirect_target( $answer['location'] ) : Linkedin_Page::parse_short_link_page( $answer );
	}

	/**
	 * Plain text with its `lnkd.in` links replaced by their real addresses (one that cannot be expanded stays).
	 *
	 * @param string                $text  Plain text.
	 * @param array<string, string> $known Short link => address already found (by reference: one request per link).
	 * @return string
	 */
	public static function expand_linkedin_text( string $text, array &$known ): string {
		return (string) preg_replace_callback(
			'#https?://lnkd\.in/[A-Za-z0-9_-]+#i',
			static function ( array $m ) use ( &$known ): string {
				$key = strtolower( $m[0] );
				if ( ! isset( $known[ $key ] ) ) {
					$known[ $key ] = count( $known ) < self::LINKEDIN_MAX_SHORT_LINKS ? self::expand_linkedin_short_link( $m[0] ) : '';
				}
				return '' !== $known[ $key ] ? $known[ $key ] : $m[0];
			},
			$text
		);
	}

	/**
	 * The id a LinkedIn post is known by: the URN in its address (`urn:li:share:N`, `urn:li:ugcPost:N`,
	 * `urn:li:activity:N`), or the activity number of a `/posts/...-activity-N-...` address. The importer's rule too, so
	 * a logged post and an imported one match when LinkedIn gave both the same address.
	 *
	 * @param string $url Address.
	 * @return string '' when none.
	 */
	public static function linkedin_remote_id( string $url ): string {
		$url = rawurldecode( $url );
		if ( preg_match( '/urn:li:(?:share|ugcPost|activity):\d+/', $url, $m ) ) {
			return $m[0];
		}
		return preg_match( '/activity-(\d{10,})/', $url, $m ) ? 'urn:li:activity:' . $m[1] : '';
	}

	/**
	 * The handle in a LinkedIn profile or company address (`/in/name`, `/company/name`).
	 *
	 * @param string $url Profile address.
	 * @return string
	 */
	private static function linkedin_handle( string $url ): string {
		return preg_match( '~linkedin\.com/(?:in|company)/([^/?#]+)~i', $url, $m ) ? rawurldecode( $m[1] ) : '';
	}

	/**
	 * The first address in a plain text that is not LinkedIn's own.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	private static function first_outside_link( string $text ): string {
		if ( preg_match_all( '#https?://[^\s<>"]+#i', $text, $m ) ) {
			foreach ( $m[0] as $url ) {
				$url  = rtrim( $url, '.,;:!?\'")]}' );
				$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
				if ( '' !== $host && ! preg_match( '/(^|\.)(linkedin\.com|lnkd\.in)$/', $host ) ) {
					return $url;
				}
			}
		}
		return '';
	}

	/**
	 * Reads a LinkedIn post from its public page: its text (`lnkd.in` links expanded), date, every picture with its alt
	 * text, the post it quoted or reposted, the link it showed a card for. A repost's own address leads to the post it
	 * shared. Nothing is read when the post is not public.
	 *
	 * @param string $url Post address (`linkedin.com/feed/update/...`, `linkedin.com/posts/...`, or a `lnkd.in` link).
	 * @return array<string, mixed>|WP_Error
	 */
	private static function fetch_linkedin( string $url ): array|WP_Error {
		if ( Linkedin_Page::is_short_link( $url ) ) {
			$real = self::expand_linkedin_short_link( $url );
			$url  = '' !== $real ? $real : $url;
		}
		if ( ! preg_match( '#^https?://([a-z0-9-]+\.)?linkedin\.com/(feed/update|posts)/#i', $url ) ) {
			return new WP_Error( 'flaghoist_log_fetch_url', __( 'That does not look like a LinkedIn post address. Use the post’s own link (… → Copy link to post), which looks like https://www.linkedin.com/posts/… or https://www.linkedin.com/feed/update/urn:li:activity:….', 'flaghoist-log' ) );
		}
		$page = self::get_linkedin_page( $url );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$page = is_string( $page ) ? $page : '';
		$post = Linkedin_Page::parse_post_page( $page );
		$via  = '';
		if ( null === $post ) {
			// A repost's own page shows no post, only the activity it shared.
			$via = Linkedin_Page::shared_activity( $page, $url );
			if ( '' !== $via ) {
				$shared = self::get_linkedin_page( $via );
				$post   = is_string( $shared ) ? Linkedin_Page::parse_post_page( $shared ) : null;
			}
		}
		if ( null === $post ) {
			return new WP_Error( 'flaghoist_log_fetch_refused', __( 'LinkedIn did not show this post without logging in (it may not be public, or LinkedIn asked to sign in). Fill the form in by hand.', 'flaghoist-log' ) );
		}

		$known = array();
		$text  = self::expand_linkedin_text( $post['text'], $known );
		$copy  = static function ( array $source, string $address ) use ( &$known ): array {
			$html = self::text_to_blocks( self::expand_linkedin_text( self::str( $source['text'] ?? '' ), $known ) );
			return array(
				'url'           => $address,
				'author_name'   => self::str( $source['author_name'] ?? '' ),
				'author_handle' => '',
				'author_url'    => self::str( $source['author_url'] ?? '' ),
				'published_gmt' => self::normalize_date( $source['published_gmt'] ?? '' ),
				'text'          => self::html_to_text( $html ),
				'content_html'  => $html,
				'images'        => self::arr( $source['images'] ?? array() ),
				'link'          => array(),
			);
		};

		$item                    = self::item_defaults();
		$item['remote_post_url'] = $url;
		if ( '' !== $via ) {
			// The address was a repost: what was read is the original, so this is a repost of it.
			$item['kind']           = 'repost';
			$item['remote_post_id'] = self::linkedin_remote_id( $url );
			$item['quoted']         = $copy( $post, $via );
			$item['reference_url']  = $via;
			$item['notices']        = array( __( 'This address is a repost: the post it shared is kept as the copy. LinkedIn does not show when it was reposted, so the date is set to now: change it to when you reposted it.', 'flaghoist-log' ) );
			return $item;
		}

		// The address pasted first (an importer keys a post by its export address, often a share URN), else the page's.
		$item['remote_post_id'] = self::linkedin_remote_id( $url );
		if ( '' === $item['remote_post_id'] ) {
			$item['remote_post_id'] = self::linkedin_remote_id( $post['url'] );
		}
		$item['author']        = self::linkedin_handle( $post['author_url'] );
		$item['text']          = $text;
		$item['content_html']  = self::text_to_blocks( $text );
		$item['published_gmt'] = self::normalize_date( $post['published_gmt'] );
		$item['original']      = $copy( $post, $url );
		// For a repost of it (see as_repost()).

		$notices = array();
		if ( null !== $post['shared'] ) {
			// A reshare: the original (without its address) is the copy; the page's pictures are the original's.
			$shared = $post['shared'];
			if ( ! $shared['images'] ) {
				$shared['images'] = $post['images'];
			}
			$item['kind']   = '' !== trim( $text ) ? 'quote' : 'repost';
			$item['quoted'] = $copy( $shared, '' );
			$notices[]      = __( 'LinkedIn does not give the address of the post this one shares: its author and text are kept, without a link.', 'flaghoist-log' );
		} else {
			$item['images'] = $post['images'];
			$link           = $post['link_card'] ? self::first_outside_link( $text ) : '';
			if ( '' !== $link ) {
				$item['link'] = array(
					'url'         => $link,
					'title'       => '',
					'description' => '',
					'image_url'   => '',
				);
			}
			if ( $post['has_video'] ) {
				$notices[] = __( 'This post has a video: only its cover picture is kept (videos are not imported).', 'flaghoist-log' );
			}
		}//end if
		foreach ( $known as $short => $real ) {
			if ( '' === $real ) {
				/* translators: %s: a lnkd.in short link. */
				$notices[] = sprintf( __( 'The short link %s could not be expanded: it is kept as it is.', 'flaghoist-log' ), $short );
			}
		}
		$item['notices'] = $notices;
		return $item;
	}

	// ActivityPub and the Mastodon-compatible API.

	/**
	 * Parses an ActivityPub Note, Article, Page or Question.
	 *
	 * @param mixed $note The object.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function parse_activitypub_note( mixed $note ): array|WP_Error {
		if ( ! is_array( $note ) || '' === self::str( $note['id'] ?? '' ) || ! in_array( $note['type'] ?? '', array( 'Note', 'Article', 'Page', 'Question' ), true ) ) {
			return new WP_Error( 'flaghoist_log_fetch_format', __( 'That address did not give back a Fediverse post.', 'flaghoist-log' ) );
		}
		$item                   = self::item_defaults();
		$item['remote_post_id'] = self::str( $note['id'] );
		$url                    = $note['url'] ?? '';
		if ( is_array( $url ) ) {
			$first = reset( $url );
			$url   = is_array( $first ) ? ( $first['href'] ?? '' ) : $first;
		}
		$url                     = self::str( $url );
		$item['remote_post_url'] = '' !== $url ? $url : $item['remote_post_id'];
		$item['author']          = self::str( $note['attributedTo'] ?? '' );
		$item['published_gmt']   = self::normalize_date( $note['published'] ?? '' );
		$item['content_html']    = self::html_to_blocks( self::str( $note['content'] ?? '' ) );
		$item['text']            = self::html_to_text( $item['content_html'] );
		$content_map             = self::arr( $note['contentMap'] ?? array() );
		if ( $content_map ) {
			$item['language'] = strtolower( (string) array_key_first( $content_map ) );
		}

		$hashtags = array();
		foreach ( self::arr( $note['tag'] ?? array() ) as $tag ) {
			if ( is_array( $tag ) && 'Hashtag' === ( $tag['type'] ?? '' ) ) {
				$hashtags[] = ltrim( self::str( $tag['name'] ?? '' ), '#' );
			}
		}
		$item['hashtags'] = array_values( array_unique( array_filter( $hashtags ) ) );

		$images  = array();
		$link    = array();
		$notices = array();
		foreach ( self::arr( $note['attachment'] ?? array() ) as $attachment ) {
			if ( ! is_array( $attachment ) ) {
				continue;
			}
			$type = self::str( $attachment['type'] ?? '' );
			$src  = is_string( $attachment['url'] ?? null ) ? $attachment['url'] : self::str( $attachment['href'] ?? '' );
			$mime = self::str( $attachment['mediaType'] ?? '' );
			if ( 'Link' === $type && '' !== $src && ! $link ) {
				// Mastodon marks the shared link this way, without title or picture: they are filled in when the
				// entry is saved (from the page itself, or the Wayback Machine for an old link).
				$link = array(
					'url'         => $src,
					'title'       => self::str( $attachment['name'] ?? '' ),
					'description' => '',
					'image_url'   => '',
				);
			} elseif ( '' !== $src && ( 'Image' === $type || str_starts_with( $mime, 'image/' ) ) ) {
				$images[] = array(
					'url' => $src,
					'alt' => self::str( $attachment['name'] ?? '' ),
				);
			} elseif ( in_array( $type, array( 'Video', 'Audio' ), true ) || str_starts_with( $mime, 'video/' ) || str_starts_with( $mime, 'audio/' ) ) {
				$notices[] = __( 'This post has a video or audio file attached. Those are not imported.', 'flaghoist-log' );
			}
		}//end foreach
		$item['images'] = $images;
		$item['link']   = $link;

		$summary = self::str( $note['summary'] ?? '' );
		if ( '' !== $summary && ! empty( $note['sensitive'] ) ) {
			/* translators: %s: the post's content warning. */
			$notices[] = sprintf( __( 'This post had a content warning ("%s"). It is not kept; add it to the text if you want it shown.', 'flaghoist-log' ), Entry::html_to_text( $summary, ' ' ) );
		}
		$item['notices'] = array_values( array_unique( $notices ) );

		// A quote (Mastodon 4.5 and later, Misskey), else a reply.
		$quote = '';
		foreach ( array( 'quoteUri', 'quote', '_misskey_quote' ) as $key ) {
			if ( ! empty( $note[ $key ] ) && is_string( $note[ $key ] ) ) {
				$quote = $note[ $key ];
				break;
			}
		}
		$in_reply_to = self::str( $note['inReplyTo'] ?? '' );
		if ( '' !== $quote ) {
			$item['kind']          = 'quote';
			$item['reference_url'] = $quote;
		} elseif ( '' !== $in_reply_to ) {
			$item['kind']          = 'reply';
			$item['reference_url'] = $in_reply_to;
			// Replying to one's own earlier post chains into a self-thread.
			if ( '' !== $item['author'] && str_starts_with( $in_reply_to, rtrim( $item['author'], '/' ) . '/' ) ) {
				$item['parent_remote_id'] = $in_reply_to;
			}
		}
		return $item;
	}

	/**
	 * Parses a Mastodon-API status (what a Mastodon or Friendica server returns from `/api/v1/statuses/:id` or a search).
	 *
	 * @param mixed                     $status     Status.
	 * @param array<string, mixed>|null $replied_to The status it replies to, when read (for its address and author).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function parse_mastodon_status( mixed $status, ?array $replied_to = null ): array|WP_Error {
		if ( ! is_array( $status ) || '' === self::str( $status['uri'] ?? '' ) || ! isset( $status['content'] ) ) {
			return new WP_Error( 'flaghoist_log_fetch_format', __( 'That is not a Fediverse post.', 'flaghoist-log' ) );
		}
		$item                    = self::item_defaults();
		$item['remote_post_id']  = self::str( $status['uri'] );
		$item['remote_post_url'] = '' !== self::str( $status['url'] ?? '' ) ? self::str( $status['url'] ) : $item['remote_post_id'];
		$item['author']          = self::str( $status['account']['acct'] ?? '' );
		$item['published_gmt']   = self::normalize_date( $status['created_at'] ?? '' );
		$item['language']        = strtolower( self::str( $status['language'] ?? '' ) );
		$item['content_html']    = self::html_to_blocks( self::str( $status['content'] ) );
		$item['text']            = self::html_to_text( $item['content_html'] );

		$hashtags = array();
		foreach ( self::arr( $status['tags'] ?? array() ) as $tag ) {
			$hashtags[] = ltrim( self::str( $tag['name'] ?? '' ), '#' );
		}
		$item['hashtags'] = array_values( array_unique( array_filter( $hashtags ) ) );
		$item['images']   = self::mastodon_images( $status );
		$item['link']     = self::mastodon_card( $status );

		$notices = array();
		foreach ( self::arr( $status['media_attachments'] ?? array() ) as $attachment ) {
			if ( in_array( $attachment['type'] ?? '', array( 'video', 'gifv', 'audio' ), true ) ) {
				$notices[] = __( 'This post has a video or audio file attached. Those are not imported.', 'flaghoist-log' );
			}
		}
		$spoiler = self::str( $status['spoiler_text'] ?? '' );
		if ( '' !== $spoiler ) {
			/* translators: %s: the post's content warning. */
			$notices[] = sprintf( __( 'This post had a content warning ("%s"). It is not kept; add it to the text if you want it shown.', 'flaghoist-log' ), Entry::html_to_text( $spoiler, ' ' ) );
		}

		$reblog = self::arr( $status['reblog'] ?? array() );
		$quoted = self::arr( $status['quote']['quoted_status'] ?? array() );
		if ( $reblog ) {
			// A boost: the post carries nothing of its own, the original is the content.
			$item['kind']          = '' !== trim( $item['text'] ) ? 'quote' : 'repost';
			$item['reference_url'] = '' !== self::str( $reblog['url'] ?? '' ) ? self::str( $reblog['url'] ) : self::str( $reblog['uri'] ?? '' );
			$item['quoted']        = self::quoted_from_mastodon_status( $reblog );
		} elseif ( '' !== self::str( $quoted['url'] ?? '' ) ) {
			$item['kind']          = 'quote';
			$item['reference_url'] = self::str( $quoted['url'] );
			$item['quoted']        = self::quoted_from_mastodon_status( $quoted );
		} elseif ( ! empty( $status['in_reply_to_id'] ) ) {
			$item['kind'] = 'reply';
			if ( is_array( $replied_to ) && '' !== self::str( $replied_to['url'] ?? '' ) ) {
				$item['quoted']        = self::quoted_from_mastodon_status( $replied_to );
				$item['reference_url'] = self::str( $replied_to['url'] );
				$own_account           = self::str( $status['account']['id'] ?? '' );
				if ( '' !== $own_account && self::str( $status['in_reply_to_account_id'] ?? '' ) === $own_account && '' !== self::str( $replied_to['uri'] ?? '' ) ) {
					$item['parent_remote_id'] = self::str( $replied_to['uri'] );
				}
			} else {
				$notices[] = __( 'This post is a reply, but the post it replied to could not be looked up: enter its address as the "replied to" address.', 'flaghoist-log' );
			}
		}//end if
		$item['notices'] = array_values( array_unique( $notices ) );
		return $item;
	}

	/**
	 * The pictures of a Mastodon-API status.
	 *
	 * @param array<mixed> $status Status.
	 * @return list<array{url: string, alt: string}>
	 */
	private static function mastodon_images( array $status ): array {
		$images = array();
		foreach ( self::arr( $status['media_attachments'] ?? array() ) as $attachment ) {
			$url = self::str( $attachment['url'] ?? '' );
			if ( 'image' === ( $attachment['type'] ?? '' ) && '' !== $url ) {
				$images[] = array(
					'url' => $url,
					'alt' => self::str( $attachment['description'] ?? '' ),
				);
			}
		}
		return $images;
	}

	/**
	 * The link card of a Mastodon-API status.
	 *
	 * @param array<mixed> $status Status.
	 * @return array{url: string, title: string, description: string, image_url: string}|array{}
	 */
	private static function mastodon_card( array $status ): array {
		$card = self::arr( $status['card'] ?? array() );
		$url  = self::str( $card['url'] ?? '' );
		if ( '' === $url ) {
			return array();
		}
		return array(
			'url'         => $url,
			'title'       => self::str( $card['title'] ?? '' ),
			'description' => self::str( $card['description'] ?? '' ),
			'image_url'   => self::str( $card['image'] ?? '' ),
		);
	}

	/**
	 * The copy of an original post from a Mastodon-API status (a boosted, quoted or replied-to status).
	 *
	 * @param mixed $status Status.
	 * @return array<string, mixed> Empty when it carries nothing usable.
	 */
	public static function quoted_from_mastodon_status( mixed $status ): array {
		if ( ! is_array( $status ) ) {
			return array();
		}
		$account = self::arr( $status['account'] ?? array() );
		$acct    = self::str( $account['acct'] ?? '' );
		$profile = self::str( $account['url'] ?? '' );
		$host    = (string) wp_parse_url( $profile, PHP_URL_HOST );
		if ( '' !== $acct && ! str_contains( $acct, '@' ) && '' !== $host ) {
			$acct .= '@' . $host;
			// A local account is shown without its server: add it back.
		}
		$html = self::html_to_blocks( self::str( $status['content'] ?? '' ) );
		$url  = self::str( $status['url'] ?? '' );
		$name = self::str( $account['display_name'] ?? '' );
		return array(
			'url'           => '' !== $url ? $url : self::str( $status['uri'] ?? '' ),
			'author_name'   => '' !== $name ? $name : $acct,
			'author_handle' => $acct,
			'author_url'    => $profile,
			'published_gmt' => self::normalize_date( $status['created_at'] ?? '' ),
			'text'          => self::html_to_text( $html ),
			'content_html'  => $html,
			'images'        => self::mastodon_images( $status ),
			'link'          => self::mastodon_card( $status ),
		);
	}

	/**
	 * The copy of an original post from an ActivityPub object and, optionally, its author's actor document.
	 *
	 * @param mixed                     $note  Note, Article or Page.
	 * @param array<string, mixed>|null $actor The author's actor, when it could be read.
	 * @return array<string, mixed> Empty when it is not a post.
	 */
	public static function quoted_from_activitypub_note( mixed $note, ?array $actor = null ): array {
		$parsed = self::parse_activitypub_note( $note );
		if ( is_wp_error( $parsed ) ) {
			return array();
		}
		$actor     = $actor ?? array();
		$handle    = '';
		$preferred = self::str( $actor['preferredUsername'] ?? '' );
		if ( '' !== $preferred ) {
			$host   = (string) wp_parse_url( self::str( $actor['id'] ?? '' ), PHP_URL_HOST );
			$handle = $preferred . ( '' !== $host ? '@' . $host : '' );
		}
		$profile = is_string( $actor['url'] ?? null ) ? $actor['url'] : self::str( $actor['id'] ?? $parsed['author'] );
		$name    = self::str( $actor['name'] ?? '' );
		return array(
			'url'           => $parsed['remote_post_url'],
			'author_name'   => '' !== $name ? $name : $handle,
			'author_handle' => $handle,
			'author_url'    => $profile,
			'published_gmt' => $parsed['published_gmt'],
			'text'          => $parsed['text'],
			'content_html'  => $parsed['content_html'],
			'images'        => $parsed['images'],
			'link'          => $parsed['link'],
		);
	}

	/**
	 * Parses an ActivityPub boost (an Announce) given the object it shares: kind repost, no text of its own, the
	 * original as the copy.
	 *
	 * @param mixed                     $announce The Announce activity.
	 * @param mixed                     $note     The shared object.
	 * @param array<string, mixed>|null $actor    The shared object's author.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function parse_activitypub_announce( mixed $announce, mixed $note, ?array $actor = null ): array|WP_Error {
		$quoted = self::quoted_from_activitypub_note( $note, $actor );
		if ( ! is_array( $announce ) || '' === self::str( $announce['id'] ?? '' ) || ! $quoted ) {
			return new WP_Error( 'flaghoist_log_fetch_format', __( 'That is not a Fediverse boost.', 'flaghoist-log' ) );
		}
		$item                    = self::item_defaults();
		$item['kind']            = 'repost';
		$item['remote_post_id']  = self::str( $announce['id'] );
		$item['remote_post_url'] = $item['remote_post_id'];
		$item['published_gmt']   = self::normalize_date( $announce['published'] ?? '' );
		$item['reference_url']   = $quoted['url'];
		$item['quoted']          = $quoted;
		return $item;
	}

	/**
	 * GETs an ActivityPub object (asks for the ActivityPub form of the address).
	 *
	 * @param string $url Address.
	 * @return array<mixed>|WP_Error
	 */
	private static function get_activitypub( string $url ): array|WP_Error {
		if ( '' === Urls::normalize( $url ) ) {
			return new WP_Error( 'flaghoist_log_fetch_url', __( 'Not a web address.', 'flaghoist-log' ) );
		}
		return self::get_json( $url, array( 'Accept' => self::ACTIVITYPUB_ACCEPT ) );
	}

	/**
	 * The author (actor) of an ActivityPub object, or null.
	 *
	 * @param array<mixed> $note The object.
	 * @return array<mixed>|null
	 */
	private static function get_actor( array $note ): ?array {
		$author = self::str( $note['attributedTo'] ?? '' );
		if ( '' === $author ) {
			return null;
		}
		$actor = self::get_activitypub( $author );
		return is_wp_error( $actor ) ? null : $actor;
	}

	/**
	 * The address of an account's own server for requests that carry its token: https only, no user, query or
	 * fragment; '' when the saved address is not one.
	 *
	 * @param string $server Saved server address.
	 * @return string `https://host[:port][/path]`, without a trailing slash.
	 */
	public static function server_base( string $server ): string {
		$parts = wp_parse_url( Urls::normalize( $server ) );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) ) {
			return '';
		}
		return 'https://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . untrailingslashit( $parts['path'] ?? '' );
	}

	/**
	 * Reads a Fediverse post: as ActivityPub first (works for any server that shows the post publicly), then, if that
	 * fails, through the account's own server (Mastodon-compatible API, with the account's token).
	 *
	 * @param string                    $url     Post address.
	 * @param array<string, mixed>|null $account Account.
	 * @param bool                      $repost  Also read the author, for a repost (see fetch()).
	 * @return array<string, mixed>|WP_Error
	 */
	private static function fetch_activitypub( string $url, ?array $account, bool $repost = false ): array|WP_Error {
		$note = self::get_activitypub( $url );
		$item = null;
		if ( ! is_wp_error( $note ) ) {
			if ( 'Announce' === ( $note['type'] ?? '' ) && is_string( $note['object'] ?? null ) && '' !== $note['object'] ) {
				// A boost: read the post it shares and who wrote it.
				$shared = self::get_activitypub( $note['object'] );
				if ( ! is_wp_error( $shared ) ) {
					$item = self::parse_activitypub_announce( $note, $shared, self::get_actor( $shared ) );
					if ( ! is_wp_error( $item ) ) {
						return $item;
					}
				}
			} else {
				$item = self::parse_activitypub_note( $note );
				if ( ! is_wp_error( $item ) ) {
					if ( $repost ) {
						$item['original'] = self::quoted_from_activitypub_note( $note, self::get_actor( $note ) );
						// One more request, only asked for here.
					}
					// A quote or a reply only makes sense next to the original: read it too (best effort).
					if ( '' !== $item['reference_url'] && in_array( $item['kind'], array( 'quote', 'reply' ), true ) ) {
						$related = self::get_activitypub( self::str( $item['reference_url'] ) );
						if ( ! is_wp_error( $related ) ) {
							$item['quoted'] = self::quoted_from_activitypub_note( $related, self::get_actor( $related ) );
						}
						if ( empty( $item['quoted'] ) ) {
							$item['notices'][] = __( 'The original post could not be read (deleted, private, or its server is down). Type its author and text into "The original post" if you have them.', 'flaghoist-log' );
						}
					}
					return $item;
				}
			}//end if
		}//end if
		$first_error = is_wp_error( $note ) ? $note : ( is_wp_error( $item ) ? $item : new WP_Error( 'flaghoist_log_fetch_format', __( 'That address did not give back a Fediverse post.', 'flaghoist-log' ) ) );

		// Fallback: ask the account's own server to find the address. Its token goes there and nowhere else.
		$connection = is_array( $account ) && ! empty( $account['id'] ) ? Accounts::connection( (int) $account['id'] ) : array();
		$base       = self::server_base( $connection['server'] ?? '' );
		$token      = $connection['access_token'] ?? '';
		if ( '' === $base || '' === $token ) {
			return new WP_Error(
				'flaghoist_log_fetch_failed',
				sprintf(
					/* translators: %s: why the post could not be read (a sentence). */
					__( '%s This account has no HTTPS server address and access token saved, so the other way of reading it (through your own server) is not available either.', 'flaghoist-log' ),
					$first_error->get_error_message()
				)
			);
		}
		$headers = array( 'Authorization' => 'Bearer ' . $token );
		$search  = self::get_json( $base . '/api/v2/search?type=statuses&resolve=true&limit=1&q=' . rawurlencode( $url ), $headers, 0 );
		if ( is_wp_error( $search ) ) {
			return $search;
		}
		$status = $search['statuses'][0] ?? null;
		if ( ! is_array( $status ) ) {
			return new WP_Error( 'flaghoist_log_fetch_missing', __( 'Your own server could not find that post either.', 'flaghoist-log' ) );
		}
		$parent   = null;
		$reply_to = self::str( $status['in_reply_to_id'] ?? '' );
		if ( '' !== $reply_to ) {
			$looked_up = self::get_json( $base . '/api/v1/statuses/' . rawurlencode( $reply_to ), $headers, 0 );
			$parent    = is_wp_error( $looked_up ) ? null : $looked_up;
		}
		$item = self::parse_mastodon_status( $status, $parent );
		if ( ! is_wp_error( $item ) ) {
			$item['original'] = self::quoted_from_mastodon_status( $status );
		}
		return $item;
	}

	// Video.

	/**
	 * The id used to recognise a video again: YouTube's video id, else the address itself.
	 *
	 * @param string $url Video address.
	 * @return string
	 */
	public static function video_id( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? (string) preg_replace( '/^(www\.|m\.)/i', '', strtolower( $parts['host'] ) ) : '';
		$path  = is_array( $parts ) ? ( $parts['path'] ?? '' ) : '';
		if ( 'youtu.be' === $host && preg_match( '#^/([A-Za-z0-9_-]{6,})#', $path, $m ) ) {
			return $m[1];
		}
		if ( in_array( $host, array( 'youtube.com', 'youtube-nocookie.com' ), true ) ) {
			if ( is_array( $parts ) && isset( $parts['query'] ) ) {
				parse_str( $parts['query'], $query );
				if ( ! empty( $query['v'] ) && is_string( $query['v'] ) ) {
					return $query['v'];
				}
			}
			if ( preg_match( '#^/(?:shorts|embed|live|v)/([A-Za-z0-9_-]{6,})#', $path, $m ) ) {
				return $m[1];
			}
		}
		return $url;
	}

	/**
	 * A video's title and thumbnail through WordPress's oEmbed client (an admin action: discovery is allowed). Empty on
	 * any failure (unknown provider, network error, odd answer), so the form falls back to what is typed.
	 *
	 * @param string $url Video address.
	 * @return array{title?: string, thumbnail_url?: string}
	 */
	public static function video_oembed( string $url ): array {
		if ( '' === Urls::normalize( $url ) ) {
			return array();
		}
		try {
			$data = Link_Preview::with_own_agent( static fn() => _wp_oembed_get_object()->get_data( $url, array( 'discover' => true ) ) );
		} catch ( Throwable $e ) {
			Logger::log( 'oEmbed lookup failed', array( 'host' => Urls::host( $url ) ) );
			return array();
		}
		if ( ! is_object( $data ) ) {
			return array();
		}
		$result = array();
		if ( isset( $data->title ) && is_string( $data->title ) && '' !== $data->title ) {
			$result['title'] = sanitize_text_field( $data->title );
		}
		if ( isset( $data->thumbnail_url ) && is_string( $data->thumbnail_url ) && '' !== $data->thumbnail_url ) {
			$result['thumbnail_url'] = esc_url_raw( $data->thumbnail_url );
		}
		return $result;
	}

	/**
	 * Reads a video address: title and thumbnail through oEmbed. The date is not in oEmbed: left for the form.
	 *
	 * @param string $url Video address.
	 * @return array<string, mixed>
	 */
	private static function fetch_video( string $url ): array {
		$item                    = self::item_defaults();
		$oembed                  = self::video_oembed( $url );
		$item['kind']            = 'video';
		$item['remote_post_id']  = self::video_id( $url );
		$item['remote_post_url'] = $url;
		$item['video']           = array(
			'url'           => $url,
			'title'         => $oembed['title'] ?? '',
			'thumbnail_url' => $oembed['thumbnail_url'] ?? '',
		);
		$notices                 = array();
		if ( ! $oembed ) {
			$notices[] = __( 'The video’s title and thumbnail could not be read (the site may not support oEmbed). Type the title yourself.', 'flaghoist-log' );
		}
		$notices[]       = __( 'A video’s publish date is not available automatically: the date below is set to now, change it to the day it was published.', 'flaghoist-log' );
		$item['notices'] = $notices;
		return $item;
	}

	// Small helpers.

	/**
	 * Any of the date formats these services use (Z, +00:00, microseconds, no zone) as ISO 8601 UTC, the form the
	 * archive API takes. Same as Urls::iso_date(); '' when it cannot be read.
	 *
	 * @param mixed $date Date as the service gave it.
	 * @return string
	 */
	public static function normalize_date( mixed $date ): string {
		return Urls::iso_date( self::str( $date ) );
	}

	/**
	 * A JSON value as a string ('' for anything that is not a string or a number).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function str( mixed $value ): string {
		return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : '';
	}

	/**
	 * A JSON value as an array (empty for anything else).
	 *
	 * @param mixed $value Value.
	 * @return array<mixed>
	 */
	private static function arr( mixed $value ): array {
		return is_array( $value ) ? $value : array();
	}
}
