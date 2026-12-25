<?php
/**
 * Log a post: reading Bluesky, Fediverse, LinkedIn and video addresses (every request mocked), and the pure
 * parsers that turn what they answer into an item.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Archive_Api;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Linkedin_Page;
use Flaghoist\Log\Networks;
use Flaghoist\Log\Post_Fetcher;
use Flaghoist\Log\Secrets;

/**
 * @covers \Flaghoist\Log\Post_Fetcher
 * @covers \Flaghoist\Log\Linkedin_Page
 */
class PostFetcherTest extends Wall_TestCase {

	/**
	 * Answers by address prefix: prefix => response or callable( array $args ): array|WP_Error.
	 *
	 * @var array<string, mixed>
	 */
	private array $routes = array();

	/**
	 * Requests sent: { url, args }.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		$this->routes   = array();
		$this->requests = array();
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'answer' ), 10 );
		parent::tear_down();
	}

	/**
	 * The mocked HTTP layer: no request leaves the test.
	 *
	 * @param false|array|WP_Error $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Address.
	 * @return array|WP_Error
	 */
	public function answer( $pre, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		// The safeguard against private and internal addresses runs after this filter: every request must ask for it.
		$this->assertTrue( $args['reject_unsafe_urls'] ?? false, $url );
		foreach ( $this->routes as $prefix => $response ) {
			if ( str_starts_with( $url, $prefix ) ) {
				return is_callable( $response ) ? $response( $args ) : $response;
			}
		}
		return new WP_Error( 'unexpected_request', $url );
	}

	private function response( string $body, int $code = 200, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function fixture( string $name ): string {
		return (string) file_get_contents( __DIR__ . '/fixtures/' . $name );
	}

	/**
	 * Requests sent to addresses that no route answers.
	 *
	 * @return list<string>
	 */
	private function unexpected(): array {
		$out = array();
		foreach ( $this->requests as $request ) {
			$known = false;
			foreach ( array_keys( $this->routes ) as $prefix ) {
				$known = $known || str_starts_with( $request['url'], $prefix );
			}
			if ( ! $known ) {
				$out[] = $request['url'];
			}
		}
		return $out;
	}

	public function test_bluesky_post_becomes_an_item_the_archive_takes(): void {
		$network      = $this->network(
			array(
				'network_key'  => 'bsky',
				'label'        => 'Bluesky',
				'publisher'    => 'bluesky',
				'handle_style' => 'simple',
			)
		);
		$account      = $this->account(
			array(
				'network_id' => $network,
				'handle'     => 'me.bsky.social',
			)
		);
		$this->routes = array(
			Post_Fetcher::BLUESKY_API . '/xrpc/com.atproto.identity.resolveHandle?handle=me.bsky.social' => $this->response( $this->fixture( 'bluesky-resolve.json' ) ),
			Post_Fetcher::BLUESKY_API . '/xrpc/app.bsky.feed.getPosts?uris=' . rawurlencode( 'at://did:plc:abc123/app.bsky.feed.post/3kabc' ) => $this->response( $this->fixture( 'bluesky-post.json' ) ),
		);

		$item = Post_Fetcher::fetch( 'https://bsky.app/profile/me.bsky.social/post/3kabc', Accounts::get( $account ), Networks::get( $network ) );

		$this->assertIsArray( $item );
		$this->assertSame( array(), $this->unexpected() );
		$this->assertSame( 'post', $item['kind'] );
		$this->assertSame( 'at://did:plc:abc123/app.bsky.feed.post/3kabc', $item['remote_post_id'] );
		$this->assertSame( 'https://bsky.app/profile/me.bsky.social/post/3kabc', $item['remote_post_url'] );
		$this->assertSame( '2024-03-15T10:15:30Z', $item['published_gmt'] );
		$this->assertSame( 'en', $item['language'] );
		$this->assertSame( array( 'WordPress' ), $item['hashtags'] );
		$this->assertSame( '<!-- wp:paragraph --><p>Hello #WordPress see <a href="https://example.com/page">example.com/page</a></p><!-- /wp:paragraph -->', $item['content_html'] );
		$this->assertSame( 'A lighthouse at dusk', $item['images'][0]['alt'] );
		$this->assertSame( 3, $item['stats']['likes'] );
		$this->assertSame( 'Me', $item['original']['author_name'] );

		$post_id = Archive_Api::insert(
			array(
				'account_id'      => $account,
				'network_key'     => 'bsky',
				'origin'          => 'logged',
				'content_html'    => $item['content_html'],
				'published_gmt'   => $item['published_gmt'],
				'remote_post_id'  => $item['remote_post_id'],
				'remote_post_url' => $item['remote_post_url'],
				'language'        => $item['language'],
				'hashtags'        => $item['hashtags'],
			)
		);
		$this->assertIsInt( $post_id );
		$this->assertSame( $item['remote_post_url'], get_post_meta( $post_id, Entry::META_REMOTE_URL, true ) );
		$this->assertSame( '2024-03-15 10:15:30', get_post_field( 'post_date_gmt', $post_id ) );
	}

	public function test_bluesky_repost_keeps_the_original_as_the_copy(): void {
		$network      = $this->network(
			array(
				'network_key' => 'bsky',
				'label'       => 'Bluesky',
				'publisher'   => 'bluesky',
			)
		);
		$this->routes = array(
			Post_Fetcher::BLUESKY_API . '/xrpc/com.atproto.identity.resolveHandle' => $this->response( $this->fixture( 'bluesky-resolve.json' ) ),
			Post_Fetcher::BLUESKY_API . '/xrpc/app.bsky.feed.getPosts' => $this->response( $this->fixture( 'bluesky-post.json' ) ),
		);

		$item = Post_Fetcher::fetch( 'https://bsky.app/profile/me.bsky.social/post/3kabc', null, Networks::get( $network ), true );

		$this->assertIsArray( $item );
		$this->assertSame( 'repost', $item['kind'] );
		$this->assertSame( '', $item['content_html'] );
		$this->assertSame( 'https://bsky.app/profile/me.bsky.social/post/3kabc', $item['reference_url'] );
		$this->assertSame( 'me.bsky.social', $item['quoted']['author_handle'] );
		$this->assertSame( '', $item['published_gmt'], 'When it was reposted is not in the original.' );
	}

	public function test_fediverse_note_read_as_activitypub(): void {
		$account      = $this->account();
		$this->routes = array(
			'https://remote.example/@me/111' => $this->response( $this->fixture( 'mastodon-note.json' ) ),
		);

		$item = Post_Fetcher::fetch( 'https://remote.example/@me/111#replies', Accounts::get( $account ), null );

		$this->assertIsArray( $item );
		$this->assertSame( array(), $this->unexpected() );
		$this->assertStringContainsString( 'application/activity+json', $this->requests[0]['args']['headers']['Accept'] );
		$this->assertArrayNotHasKey( 'Authorization', $this->requests[0]['args']['headers'] );
		$this->assertSame( 'https://remote.example/users/me/statuses/111', $item['remote_post_id'] );
		$this->assertSame( 'https://remote.example/@me/111', $item['remote_post_url'] );
		$this->assertSame( 'fr', $item['language'] );
		$this->assertSame( array( 'WordPress' ), $item['hashtags'] );
		$this->assertSame(
			'<!-- wp:paragraph --><p>Bonjour #WordPress <a href="https://other.example/@bob" rel="nofollow">@bob</a> <a href="https://www.example.com/a/very/long/path" rel="nofollow">https://www.example.com/a/very/long/path</a></p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p>Line one<br>Line two</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Third</p><!-- /wp:paragraph -->',
			$item['content_html']
		);
		$this->assertSame(
			array(
				'url' => 'https://remote.example/media/1.jpg',
				'alt' => 'Un phare',
			),
			$item['images'][0]
		);
		$this->assertCount( 1, $item['notices'], 'The video gets a notice.' );
	}

	public function test_fediverse_fallback_sends_the_token_only_to_the_accounts_own_server(): void {
		$account = $this->account();
		$saved   = Accounts::set_connection(
			$account,
			array(
				'server'       => 'https://my.example',
				'access_token' => 'secret-token',
			)
		);
		$this->assertTrue( $saved );
		$this->routes = array(
			'https://remote.example/@me/222'    => $this->response( '{"error":"Request not signed"}', 401 ),
			'https://my.example/api/v2/search?' => static function ( array $args ): array {
				$authorized = 'Bearer secret-token' === ( $args['headers']['Authorization'] ?? '' );
				return array(
					'headers'  => array(),
					'body'     => $authorized ? (string) file_get_contents( __DIR__ . '/fixtures/mastodon-search.json' ) : '{}',
					'response' => array(
						'code'    => $authorized ? 200 : 401,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
		);

		$item = Post_Fetcher::fetch( 'https://remote.example/@me/222', Accounts::get( $account ), null );
		Accounts::delete_connection( $account );

		$this->assertIsArray( $item );
		$this->assertSame( array(), $this->unexpected() );
		$this->assertSame( 'https://remote.example/users/me/statuses/222', $item['remote_post_id'] );
		$this->assertSame( 'Only for followers #private', $item['text'] );
		$this->assertSame( array( 'private' ), $item['hashtags'] );
		$this->assertSame( 'A chart', $item['images'][0]['alt'] );

		$with_token = 0;
		foreach ( $this->requests as $request ) {
			$this->assertStringNotContainsString( 'secret-token', $request['url'] );
			if ( isset( $request['args']['headers']['Authorization'] ) ) {
				++$with_token;
				$this->assertSame( 'https', wp_parse_url( $request['url'], PHP_URL_SCHEME ) );
				$this->assertSame( 'my.example', wp_parse_url( $request['url'], PHP_URL_HOST ) );
				$this->assertSame( 0, $request['args']['redirection'], 'A request with a token never follows a redirect.' );
			} else {
				$this->assertSame( 'remote.example', wp_parse_url( $request['url'], PHP_URL_HOST ) );
			}
		}
		$this->assertSame( 1, $with_token );
	}

	public function test_fediverse_fallback_refuses_a_server_without_https(): void {
		$account = $this->account();
		$refused = Accounts::set_connection(
			$account,
			array(
				'server'       => 'http://my.example',
				'access_token' => 'secret-token',
			)
		);
		$this->assertWPError( $refused, 'An http server is refused when saved.' );
		// Written past the check (an older value, another writer): the reader still never sends the token there.
		$this->assertTrue(
			Secrets::set(
				Accounts::secret_name( $account ),
				(string) wp_json_encode(
					array(
						'server'       => 'http://my.example',
						'access_token' => 'secret-token',
					)
				)
			)
		);
		$this->routes = array(
			'https://remote.example/@me/222' => $this->response( '', 401 ),
		);

		$item = Post_Fetcher::fetch( 'https://remote.example/@me/222', Accounts::get( $account ), null );
		Accounts::delete_connection( $account );

		$this->assertWPError( $item );
		$this->assertSame( 'flaghoist_log_fetch_failed', $item->get_error_code() );
		$this->assertStringNotContainsString( 'secret-token', $item->get_error_message() );
		$this->assertCount( 1, $this->requests, 'Nothing was sent to the http server.' );
	}

	public function test_linkedin_public_page_becomes_an_item(): void {
		$network      = $this->network(
			array(
				'network_key' => 'li',
				'label'       => 'LinkedIn',
				'publisher'   => 'linkedin',
			)
		);
		$this->routes = array(
			'https://www.linkedin.com/feed/update/urn:li:activity:7212345678901234567' => $this->response( $this->fixture( 'linkedin-post.html' ) ),
			'https://lnkd.in/eAbC123' => $this->response( '', 301, array( 'location' => 'https://example.com/article' ) ),
		);

		$item = Post_Fetcher::fetch( 'https://www.linkedin.com/feed/update/urn:li:activity:7212345678901234567/', null, Networks::get( $network ) );

		$this->assertIsArray( $item );
		$this->assertSame( array(), $this->unexpected() );
		$this->assertSame( 'urn:li:activity:7212345678901234567', $item['remote_post_id'] );
		$this->assertSame( "Hello LinkedIn & friends.\nRead https://example.com/article today.", $item['text'] );
		$this->assertSame( '2024-06-28T09:30:00Z', $item['published_gmt'] );
		$this->assertSame( 'me-example', $item['author'] );
		$this->assertCount( 1, $item['images'] );
		$this->assertSame( 'A whiteboard', $item['images'][0]['alt'] );
		$this->assertSame( 'https://example.com/article', $item['link']['url'], 'LinkedIn showed a card: its link is the first outside address.' );
		$this->assertSame( 'Flaghoist Log/' . FLAGHOIST_LOG_VERSION, $this->requests[0]['args']['user-agent'] );
	}

	public function test_linkedin_page_parsers(): void {
		$this->assertSame( 'https://example.com/a?x=1&y=2', Linkedin_Page::parse_short_link_page( '<html><body><a class="btn" data-tracking-control-name="external_url_click" href="https://example.com/a?x=1&amp;y=2">Go</a>' ) );
		$this->assertSame( '', Linkedin_Page::parse_short_link_page( '<a data-tracking-control-name="external_url_click" href="https://lnkd.in/abc">Loop</a>' ) );
		$this->assertSame(
			'https://www.linkedin.com/feed/update/urn:li:activity:7222222222222222222',
			Linkedin_Page::shared_activity( '<div data-urn="urn:li:activity:7222222222222222222"></div><script>{"self":"urn:li:activity:7111111111111111111"}</script>', 'https://www.linkedin.com/feed/update/urn%3Ali%3Aactivity%3A7111111111111111111' )
		);
		$this->assertSame( '', Linkedin_Page::shared_activity( '<p>urn:li:activity:7222222222222222222 urn:li:activity:7333333333333333333</p>', 'https://www.linkedin.com/feed/update/x' ), 'Two candidates: none is chosen.' );
		$this->assertNull( Linkedin_Page::parse_post_page( '<script type="application/ld+json">{"@type":"WebPage"}</script>' ) );
		$this->assertSame( '', Linkedin_Page::redirect_target( 'https://www.linkedin.com/login?session_redirect=x' ) );
	}

	public function test_video_title_and_thumbnail_through_oembed(): void {
		$network      = $this->network(
			array(
				'network_key'   => 'yt',
				'label'         => 'YouTube',
				'publisher'     => '',
				'content_style' => 'video',
			)
		);
		$this->routes = array(
			'https://www.youtube.com/oembed' => $this->response( $this->fixture( 'youtube-oembed.json' ), 200, array( 'content-type' => 'application/json' ) ),
		);

		$item = Post_Fetcher::fetch( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', null, Networks::get( $network ) );

		$this->assertIsArray( $item );
		$this->assertSame( 'video', $item['kind'] );
		$this->assertSame( 'dQw4w9WgXcQ', $item['remote_post_id'] );
		$this->assertSame( 'A video title', $item['video']['title'] );
		$this->assertSame( 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $item['video']['thumbnail_url'] );
	}

	public function test_other_networks_are_filled_in_by_hand(): void {
		$network = $this->network(
			array(
				'network_key' => 'other',
				'label'       => 'Other',
				'publisher'   => '',
			)
		);
		$item    = Post_Fetcher::fetch( 'https://example.com/post/1', null, Networks::get( $network ) );
		$this->assertWPError( $item );
		$this->assertSame( 'flaghoist_log_fetch_unsupported', $item->get_error_code() );
		$this->assertWPError( Post_Fetcher::fetch( 'ftp://example.com/x', null, Networks::get( $network ) ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_html_to_blocks_reads_odd_markup_with_the_html_api(): void {
		$blocks = Post_Fetcher::html_to_blocks( '<p class="quote-inline">RE: <a href="https://x.example/1">x</a></p>Bare <B>bold</B><br><br>  next<ul><li>one</li><li><a href="javascript:alert(1)">two</a></li></ul><blockquote><p>Quoted</p></blockquote><pre>a  b</pre><h2>Head &amp; more</h2><style>p{}</style><p>Unclosed <em>em' );
		$this->assertSame(
			'<!-- wp:paragraph --><p>Bare <b>bold</b></p><!-- /wp:paragraph --><!-- wp:paragraph --><p>next</p><!-- /wp:paragraph -->'
			. '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>one</li><!-- /wp:list-item --><!-- wp:list-item --><li>two</li><!-- /wp:list-item --></ul><!-- /wp:list -->'
			. '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Quoted</p><!-- /wp:paragraph --></blockquote><!-- /wp:quote -->'
			. '<!-- wp:code --><pre class="wp-block-code"><code>a  b</code></pre><!-- /wp:code -->'
			. '<!-- wp:paragraph --><p><strong>Head &amp; more</strong></p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p>Unclosed <em>em</em></p><!-- /wp:paragraph -->',
			$blocks
		);
		$this->assertSame( '', Post_Fetcher::html_to_blocks( '<img src="https://x.example/a.png">' ) );
	}

	public function test_text_and_blocks_round_trip(): void {
		$text   = "First line\nsecond https://example.com/a?b=1\n\nPara <b>two</b> & more";
		$blocks = Post_Fetcher::text_to_blocks( $text );
		$this->assertStringContainsString( '&lt;b&gt;two&lt;/b&gt;', $blocks );
		$this->assertStringContainsString( 'rel="nofollow"', $blocks );
		$this->assertSame( $text, Post_Fetcher::html_to_text( $blocks ) );
		$this->assertSame( "- a\n- b\n\nAfter", Post_Fetcher::html_to_text( "<ul>\n<li>a</li>\n<li>b</li>\n</ul>\n<p>After</p><!-- a comment -->" ) );
	}

	public function test_bluesky_authors_hidden_from_logged_out_visitors_are_not_copied(): void {
		$hidden = array(
			'$type'  => 'app.bsky.embed.record#viewRecord',
			'uri'    => 'at://did:plc:hidden1/app.bsky.feed.post/3khid',
			'author' => array(
				'did'         => 'did:plc:hidden1',
				'handle'      => 'quiet.example',
				'displayName' => 'Quiet Person',
				'labels'      => array( array( 'val' => '!no-unauthenticated' ) ),
			),
			'value'  => array(
				'text'      => 'Words they keep for logged-in readers',
				'createdAt' => '2024-01-02T03:04:05Z',
			),
		);
		$post   = array(
			'uri'    => 'at://did:plc:abc123/app.bsky.feed.post/3kown',
			'author' => array(
				'did'    => 'did:plc:abc123',
				'handle' => 'me.bsky.social',
			),
			'record' => array(
				'text'      => 'My quote',
				'createdAt' => '2024-01-03T03:04:05Z',
			),
			'embed'  => array(
				'$type'  => 'app.bsky.embed.record#view',
				'record' => $hidden,
			),
		);
		$item   = Post_Fetcher::parse_bluesky_post( $post );
		$this->assertIsArray( $item );
		$this->assertSame( 'quote', $item['kind'] );
		$this->assertTrue( $item['quoted']['unavailable'] ?? false );
		$this->assertStringNotContainsString( 'Quiet', (string) wp_json_encode( $item['quoted'] ) );
		$this->assertStringNotContainsString( 'quiet.example', $item['reference_url'] . (string) wp_json_encode( $item['quoted'] ), 'The address uses the DID, not the handle.' );
		$this->assertStringContainsString( 'did:plc:hidden1', $item['reference_url'] );

		// The same author as the original of a reply (a full post view), and a label someone took back.
		$view = array(
			'uri'    => $hidden['uri'],
			'author' => $hidden['author'],
			'record' => $hidden['value'],
		);
		$copy = Post_Fetcher::bluesky_quoted_from_post( $view );
		$this->assertTrue( $copy['unavailable'] ?? false );
		$this->assertArrayNotHasKey( 'content_html', $copy );
		$view['author']['labels'][0]['neg'] = true;
		$this->assertSame( 'Quiet Person', Post_Fetcher::bluesky_quoted_from_post( $view )['author_name'] ?? '' );
	}

	public function test_bluesky_facets_that_cannot_be_trusted_are_skipped(): void {
		$text   = "Café https://ex.test\n\nNext";
		$facets = array(
			// Cuts "é" in half.
			array(
				'index'    => array(
					'byteStart' => 4,
					'byteEnd'   => 5,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://bad.test/',
					),
				),
			),
			array(
				'index'    => array(
					'byteStart' => 6,
					'byteEnd'   => 21,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://ex.test/',
					),
				),
			),
			// Overlaps the one before.
			array(
				'index'    => array(
					'byteStart' => 10,
					'byteEnd'   => 12,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#mention',
						'did'   => 'did:plc:x',
					),
				),
			),
			// Beyond the text.
			array(
				'index'    => array(
					'byteStart' => 20,
					'byteEnd'   => 999,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://bad.test/',
					),
				),
			),
			// Not a web address.
			array(
				'index'    => array(
					'byteStart' => 0,
					'byteEnd'   => 3,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'javascript:alert(1)',
					),
				),
			),
		);
		$this->assertSame(
			'<!-- wp:paragraph --><p>Café <a href="https://ex.test/">https://ex.test</a></p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Next</p><!-- /wp:paragraph -->',
			Post_Fetcher::bluesky_text_to_blocks( $text, $facets )
		);
	}

	public function test_activitypub_reply_to_own_post_chains_into_a_thread(): void {
		$item = Post_Fetcher::parse_activitypub_note(
			array(
				'id'           => 'https://remote.example/users/me/statuses/2',
				'type'         => 'Note',
				'attributedTo' => 'https://remote.example/users/me',
				'inReplyTo'    => 'https://remote.example/users/me/statuses/1',
				'content'      => '<p>Part two</p>',
				'published'    => '2024-01-01T00:00:00+02:00',
			)
		);
		$this->assertIsArray( $item );
		$this->assertSame( 'reply', $item['kind'] );
		$this->assertSame( 'https://remote.example/users/me/statuses/1', $item['parent_remote_id'] );
		$this->assertSame( '2023-12-31T22:00:00Z', $item['published_gmt'] );
		$this->assertWPError( Post_Fetcher::parse_activitypub_note( array( 'type' => 'Person' ) ) );
	}

	public function test_mastodon_boost_is_a_repost_of_the_original(): void {
		$item = Post_Fetcher::parse_mastodon_status(
			array(
				'uri'        => 'https://my.example/users/me/statuses/9/activity',
				'url'        => 'https://my.example/@me/9',
				'content'    => '',
				'created_at' => '2024-02-02T12:00:00.000Z',
				'account'    => array( 'acct' => 'me' ),
				'reblog'     => array(
					'uri'        => 'https://far.example/users/jane/statuses/5',
					'url'        => 'https://far.example/@jane/5',
					'content'    => '<p>Original words</p>',
					'created_at' => '2024-02-01T12:00:00.000Z',
					'account'    => array(
						'acct'         => 'jane',
						'display_name' => 'Jane',
						'url'          => 'https://far.example/@jane',
					),
				),
			)
		);
		$this->assertIsArray( $item );
		$this->assertSame( 'repost', $item['kind'] );
		$this->assertSame( 'https://far.example/@jane/5', $item['reference_url'] );
		$this->assertSame( 'jane@far.example', $item['quoted']['author_handle'] );
		$this->assertSame( 'Original words', $item['quoted']['text'] );
	}

	public function test_server_base_accepts_https_only(): void {
		$this->assertSame( 'https://my.example/friendica', Post_Fetcher::server_base( 'https://My.Example/friendica/' ) );
		$this->assertSame( '', Post_Fetcher::server_base( 'http://my.example' ) );
		$this->assertSame( '', Post_Fetcher::server_base( 'https://user:pass@my.example' ) );
		$this->assertSame( '', Post_Fetcher::server_base( 'https://my.example/?x=1' ) );
	}
}
