<?php
/**
 * The timeline's blocks: registration, what each one renders for real entries, the bindings source and the editor's
 * preview route.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Bindings;
use Flaghoist\Log\Block_Preview;
use Flaghoist\Log\Blocks;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Settings;
use Flaghoist\Log\Wall;

/**
 * @covers \Flaghoist\Log\Blocks
 * @covers \Flaghoist\Log\Bindings
 * @covers \Flaghoist\Log\Block_Preview
 */
class BlocksTest extends Wall_TestCase {

	public function tear_down(): void {
		$_GET = array();
		remove_all_filters( 'pre_oembed_result' );
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Renders a block for an entry, as a Query Loop or the thread would.
	 *
	 * @param string                           $name    Block name without the prefix.
	 * @param int                              $post_id Entry (0: no context).
	 * @param array<string, mixed>             $attrs   Attributes.
	 * @param list<array<string, mixed>>       $inner   Parsed inner blocks.
	 * @return string
	 */
	private function render( string $name, int $post_id, array $attrs = array(), array $inner = array() ): string {
		$block = new WP_Block(
			array(
				'blockName'    => Blocks::PREFIX . $name,
				'attrs'        => $attrs,
				'innerBlocks'  => $inner,
				'innerHTML'    => '',
				'innerContent' => array_fill( 0, count( $inner ), null ),
			),
			$post_id ? array(
				'postId'   => $post_id,
				'postType' => Post_Type::NAME,
			) : array()
		);
		$html  = $block->render();
		return $html;
	}

	/**
	 * A parsed block.
	 *
	 * @param string               $name  Block name with its namespace.
	 * @param array<string, mixed> $attrs Attributes.
	 * @return array<string, mixed>
	 */
	private function parsed( string $name, array $attrs = array() ): array {
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	public function test_every_block_is_registered_from_the_manifest(): void {
		$registry = WP_Block_Type_Registry::get_instance();
		$this->assertCount( 15, Blocks::NAMES );
		foreach ( Blocks::NAMES as $name ) {
			$type = $registry->get_registered( Blocks::PREFIX . $name );
			$this->assertInstanceOf( WP_Block_Type::class, $type, $name );
			$this->assertIsCallable( $type->render_callback, $name );
			$this->assertNotEmpty( $type->editor_script_handles, $name );
			$this->assertNotEmpty( $type->style_handles, $name );
			$this->assertSame( in_array( $name, array( 'thread', 'wall-filters' ), true ), (bool) $type->skip_inner_blocks, $name );
		}
		$filter = $registry->get_registered( 'flaghoist-log/wall-filter' );
		$this->assertSame( array( 'flaghoist-log/wall-filters' ), $filter->parent );
		$this->assertSame( Blocks::FILTER_FIELDS, array_column( $filter->get_variations(), 'name' ) );
		$this->assertSame( array( 'flaghoist-log/wall-filter', 'flaghoist-log/wall-year-index' ), $registry->get_registered( 'flaghoist-log/wall-filters' )->allowed_blocks );
		$this->assertSame( array( 'postId', 'postType' ), $registry->get_registered( 'flaghoist-log/post-text' )->uses_context );
	}

	public function test_post_text_renders_the_text_with_hashtags_linked(): void {
		$entry = $this->entry( $this->account() );
		$html  = $this->render( 'post-text', $entry );
		$this->assertStringContainsString( 'wp-block-flaghoist-log-post-text', $html, 'The block supports reach the wrapper.' );
		$this->assertStringContainsString( 'flaghoist-log-post-text', $html );
		$this->assertMatchesRegularExpression( '#<a class="flaghoist-log-hashtag" href="[^"]*hashtag=[^"]+">\#WordPress</a>#', $html, 'Linked to the hashtag archive (the slug is lowercase).' );
		$this->assertStringNotContainsString( '<!-- wp:', $html );
		$this->assertSame( '', $this->render( 'post-text', 0 ), 'Nothing outside a wall entry.' );
	}

	public function test_post_text_inside_its_own_entry_renders_once(): void {
		$entry = $this->entry(
			$this->account(),
			array( 'content_html' => '<!-- wp:paragraph --><p>Said once</p><!-- /wp:paragraph --><!-- wp:flaghoist-log/post-text /-->' )
		);
		global $post;
		$post = get_post( $entry ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the inner block reads the current post, as on the entry's page.
		setup_postdata( $post );
		$html = $this->render( 'post-text', $entry );
		wp_reset_postdata();
		$this->assertSame( 1, substr_count( $html, 'Said once' ), 'The block inside the text renders nothing.' );
	}

	public function test_link_hashtags_touches_only_text_outside_links(): void {
		$html = Blocks::link_hashtags( '<p><a href="https://example.org/#frag">#Inside</a> and #Outside, page#anchor, #123 &amp; <span title="#Attr">x</span></p>' );
		$this->assertStringContainsString( '<a href="https://example.org/#frag">#Inside</a>', $html );
		$this->assertMatchesRegularExpression( '#<a class="flaghoist-log-hashtag" href="[^"]+">\#Outside</a>#', $html );
		$this->assertStringContainsString( 'page#anchor', $html );
		$this->assertStringContainsString( '#123', $html );
		$this->assertStringContainsString( 'title="#Attr"', $html );
		$this->assertStringContainsString( '&amp;', $html );
		$this->assertSame( 1, substr_count( $html, 'flaghoist-log-hashtag' ) );
		$this->assertSame( '<p>No tags here.</p>', Blocks::link_hashtags( '<p>No tags here.</p>' ) );
	}

	public function test_link_card_is_the_link(): void {
		$entry = $this->entry(
			$this->account(),
			array(
				'link' => array(
					'url'         => 'https://www.example.org/article',
					'title'       => 'Article title',
					'description' => 'What it says',
				),
			)
		);
		$html  = $this->render( 'link-card', $entry );
		$this->assertStringStartsWith( '<a ', $html );
		$this->assertStringContainsString( 'href="https://www.example.org/article"', $html );
		$this->assertStringContainsString( 'rel="nofollow noopener noreferrer"', $html );
		$this->assertStringContainsString( '<strong class="flaghoist-log-link-card-title">Article title</strong>', $html );
		$this->assertStringContainsString( '<span class="flaghoist-log-link-card-host">example.org</span>', $html );
		$this->assertSame( '', $this->render( 'link-card', $this->entry( $this->account() ) ) );
	}

	public function test_quote_shows_its_reference_and_the_copied_post(): void {
		$entry     = $this->entry(
			$this->account(),
			array(
				'kind'          => 'quote',
				'reference_url' => 'https://example.org/@jane/42',
				'quoted'        => array(
					'url'           => 'https://example.org/@jane/42',
					'author_name'   => 'Jane Doe',
					'author_handle' => 'jane@example.org',
					'published_gmt' => '2024-01-02T03:04:05Z',
					'content_html'  => '<!-- wp:paragraph --><p>Original <a href="https://example.com/">words</a></p><!-- /wp:paragraph -->',
				),
			)
		);
		$reference = $this->render( 'reference', $entry );
		$this->assertStringContainsString( 'Quoting <a href="https://example.org/@jane/42" target="_blank" rel="nofollow noopener noreferrer">Jane Doe</a>', $reference );
		$this->assertStringContainsString( '(@jane@example.org)', $reference );
		$this->assertStringNotContainsString( 'flaghoist-log-quoted"', $reference, 'A quote shows the copy below its text, not in the reference line.' );

		$quoted = $this->render( 'quoted-post', $entry );
		$this->assertStringContainsString( '<blockquote', $quoted );
		$this->assertStringContainsString( 'flaghoist-log-quoted', $quoted );
		$this->assertStringContainsString( 'cite="https://example.org/@jane/42"', $quoted );
		$this->assertMatchesRegularExpression( '#<p>Original <a (?=[^>]*href="https://example\.com/")(?=[^>]*rel="nofollow")[^>]*>words</a></p>#', $quoted, 'Links in a copy are nofollow.' );
		$this->assertStringNotContainsString( '<!--', $quoted, 'Block delimiters are dropped.' );
		$this->assertStringContainsString( 'datetime="2024-01-02T03:04:05+00:00"', $quoted );
	}

	public function test_reply_shows_the_copy_above_and_a_deleted_original_is_named(): void {
		$account = $this->account();
		$reply   = $this->entry(
			$account,
			array(
				'kind'          => 'reply',
				'reference_url' => 'https://example.org/@jane/7',
				'quoted'        => array(
					'author_name'  => 'Jane Doe',
					'content_html' => '<p>Question?</p>',
				),
			)
		);
		$html    = $this->render( 'reference', $reply );
		$this->assertStringContainsString( 'Replying to', $html );
		$this->assertStringContainsString( '<p>Question?</p>', $html );
		$this->assertSame( '', $this->render( 'quoted-post', $reply ), 'A reply is not a quote.' );

		$gone = $this->entry(
			$account,
			array(
				'kind'          => 'repost',
				'content_html'  => '',
				'reference_url' => 'https://example.org/@gone/1',
				'quoted'        => array( 'unavailable' => true ),
			)
		);
		$this->assertStringContainsString( 'Reposted a deleted post', $this->render( 'reference', $gone ) );
	}

	public function test_reaction_line(): void {
		$entry = $this->entry(
			$this->account(),
			array(
				'kind'          => 'reaction',
				'reaction'      => 'celebrate',
				'content_html'  => '',
				'reference_url' => 'https://www.linkedin.com/feed/update/1',
			)
		);
		$html  = $this->render( 'reference', $entry );
		$this->assertStringContainsString( 'flaghoist-log-reaction-celebrate', $html );
		$this->assertStringContainsString( '👏', $html );
		$this->assertStringContainsString( 'Celebrated <a href="https://www.linkedin.com/feed/update/1" target="_blank" rel="nofollow noopener noreferrer">a post on linkedin.com</a>', $html );
	}

	public function test_posted_on_names_network_and_account(): void {
		$entry = $this->entry( $this->account() );
		$html  = $this->render( 'posted-on', $entry );
		$this->assertStringContainsString( 'Posted on <a href=', $html );
		$this->assertStringContainsString( '>Fediverse</a> as <a class="flaghoist-log-account" href="https://social.example/@me" target="_blank" rel="me noopener noreferrer">@me@social.example</a>', $html );
		$this->assertStringNotContainsString( 'flaghoist-log-network-icon-wrap', $this->render( 'posted-on', $entry, array( 'showIcon' => false ) ) );

		add_filter( 'flaghoist_log_network_icon_html', static fn(): string => '<svg aria-hidden="true"><path d="M0 0h1v1z"/></svg><script>alert(1)</script>' );
		$icon = $this->render( 'posted-on', $entry );
		remove_all_filters( 'flaghoist_log_network_icon_html' );
		$this->assertStringContainsString( 'flaghoist-log-network-icon-wrap', $icon );
		$this->assertStringContainsString( '<svg', $icon );
		$this->assertStringNotContainsString( '<script', $icon );
	}

	public function test_entry_date_links_where_asked(): void {
		$entry = $this->entry( $this->account() );
		$this->assertStringContainsString( 'href="https://social.example/@me/', $this->render( 'entry-date', $entry ) );
		$this->assertStringContainsString( 'href="' . esc_url( (string) get_permalink( $entry ) ) . '"', $this->render( 'entry-date', $entry, array( 'linkTo' => 'entry' ) ) );
		$none = $this->render(
			'entry-date',
			$entry,
			array(
				'linkTo' => 'none',
				'format' => 'Y',
			)
		);
		$this->assertStringNotContainsString( '<a ', $none );
		$this->assertStringContainsString( '<time datetime="2024-03-15T10:15:30+00:00">2024</time>', $none );
	}

	public function test_remote_link_uses_the_label_as_plain_text(): void {
		$entry = $this->entry( $this->account() );
		$this->assertStringContainsString( 'View on the platform →', $this->render( 'remote-link', $entry ) );
		$html = $this->render( 'remote-link', $entry, array( 'label' => '<b>See it</b>' ) );
		$this->assertStringContainsString( '>See it</a>', $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}

	public function test_media_renders_core_image_blocks(): void {
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$entry = $this->entry( $this->account(), array( 'media_ids' => array( $image ) ) );
		$html  = $this->render( 'media', $entry );
		$this->assertStringContainsString( 'flaghoist-log-media-count-1', $html );
		$this->assertStringContainsString( 'wp-block-image', $html );
		$this->assertStringContainsString( 'wp-image-' . $image, $html );
		$this->assertSame( '', $this->render( 'media', $this->entry( $this->account() ) ) );
	}

	public function test_video_embed_is_filtered_and_falls_back_to_a_link(): void {
		$account = $this->account();
		$video   = $this->entry(
			$account,
			array(
				'kind'  => 'video',
				'video' => array(
					'url'           => 'https://video.example/watch/1',
					'title'         => 'My talk',
					'thumbnail_url' => 'https://video.example/thumb.jpg',
				),
			)
		);
		add_filter( 'pre_oembed_result', static fn(): string => '<iframe src="https://video.example/embed/1" title="My talk"></iframe><script>alert(1)</script>' );
		$html = $this->render( 'video', $video );
		$this->assertStringContainsString( '<iframe src="https://video.example/embed/1"', $html );
		$this->assertStringNotContainsString( '<script', $html );

		remove_all_filters( 'pre_oembed_result' );
		add_filter( 'pre_oembed_result', '__return_false' );
		$other = $this->entry(
			$account,
			array(
				'kind'  => 'video',
				'video' => array(
					'url'           => 'https://video.example/watch/2',
					'thumbnail_url' => 'https://video.example/thumb2.jpg',
				),
			)
		);
		$link  = $this->render( 'video', $other );
		$this->assertStringContainsString( 'flaghoist-log-video-link', $link );
		$this->assertStringContainsString( 'href="https://video.example/watch/2"', $link );
		$this->assertStringContainsString( 'src="https://video.example/thumb2.jpg"', $link );
	}

	public function test_also_posted_to_lists_the_group_on_other_networks(): void {
		$fedi  = $this->account();
		$bsky  = $this->account(
			array(
				'network_id' => $this->network(
					array(
						'network_key'  => 'bsky',
						'label'        => 'Bluesky',
						'publisher'    => 'bluesky',
						'handle_style' => 'simple',
					)
				),
				'label'      => 'Me on Bluesky',
			)
		);
		$here  = $this->entry( $fedi, array( 'group' => 'launch' ) );
		$there = $this->entry( $bsky, array( 'group' => 'launch' ) );
		$same  = $this->entry( $fedi, array( 'group' => 'launch' ) );
		$html  = $this->render( 'also-posted-to', $here );
		$this->assertStringContainsString( 'Also posted to:', $html );
		$this->assertStringContainsString( '<a href="' . esc_url( (string) get_permalink( $there ) ) . '">Bluesky</a>', $html );
		$this->assertStringNotContainsString( esc_url( (string) get_permalink( $same ) ), $html, 'The same network is not "also".' );
		$this->assertSame( '', $this->render( 'also-posted-to', $this->entry( $fedi ) ) );
	}

	public function test_thread_label_in_a_feed_and_whole_thread_on_its_page(): void {
		$account = $this->account();
		$root    = $this->entry( $account );
		$reply   = $this->entry(
			$account,
			array(
				'parent_post_id' => $root,
				'content_html'   => '<p>Second part</p>',
				'published_gmt'  => '2024-03-15T10:20:00Z',
			)
		);
		$this->assertSame( $root, Blocks::thread_root( $reply ) );
		$this->assertSame( array( $reply ), Blocks::thread_posts( $root ) );

		$this->go_to( home_url( '/' ) );
		$feed = $this->render( 'thread', $root );
		$this->assertStringContainsString( 'Thread, 2 posts', $feed );
		$this->assertStringContainsString( esc_url( (string) get_permalink( $root ) ), $feed );
		$this->assertSame( '', $this->render( 'thread', $reply ), 'In a feed only the first post has the label.' );

		$this->go_to( (string) get_permalink( $root ) );
		$this->assertTrue( is_singular( Post_Type::NAME ) );
		$page = $this->render( 'thread', $root );
		$this->assertStringContainsString( '<section', $page );
		$this->assertStringContainsString( '<li id="post-' . $reply . '" class="flaghoist-log-thread-item">', $page );
		$this->assertStringContainsString( 'Second part', $page, 'Saved without inner blocks: the default items.' );

		$only_text = $this->render( 'thread', $root, array(), array( $this->parsed( 'flaghoist-log/post-text' ) ) );
		$this->assertStringContainsString( 'Second part', $only_text );
		$this->assertStringNotContainsString( 'flaghoist-log-date', $only_text, 'Its own inner blocks replace the defaults.' );

		$this->go_to( (string) get_permalink( $reply ) );
		$later = $this->render( 'thread', $reply );
		$this->assertStringContainsString( 'Post 2 of 2 in a thread.', $later );
		$this->assertStringContainsString( 'Read it from the start', $later );
	}

	public function test_thread_does_not_lead_to_a_private_first_post(): void {
		$account = $this->account();
		$root    = $this->entry( $account, array( 'status' => 'private' ) );
		$reply   = $this->entry(
			$account,
			array(
				'parent_post_id' => $root,
				'published_gmt'  => '2024-03-15T10:20:00Z',
			)
		);
		$this->assertSame( $reply, Blocks::thread_root( $reply ), 'The thread starts at the first post visitors can see.' );

		wp_set_current_user( 0 );
		$this->go_to( (string) get_permalink( $reply ) );
		$html = $this->render( 'thread', $reply );
		$this->assertSame( '', $html );
	}

	public function test_post_meta_line_inner_blocks_or_the_legacy_line(): void {
		$entry  = $this->entry( $this->account() );
		$legacy = $this->render( 'post-meta-line', $entry );
		$this->assertStringContainsString( 'flaghoist-log-meta-line-legacy', $legacy );
		$this->assertStringContainsString( 'Posted on', $legacy );
		$this->assertStringContainsString( 'Main project', $legacy );

		$row = $this->render( 'post-meta-line', $entry, array(), array( $this->parsed( 'flaghoist-log/entry-date' ) ) );
		$this->assertStringContainsString( 'flaghoist-log-meta-line', $row );
		$this->assertStringContainsString( 'flaghoist-log-date', $row );
		$this->assertStringNotContainsString( 'Posted on', $row );
	}

	public function test_filters_form_without_javascript(): void {
		$this->entry( $this->account() );
		$html = $this->render( 'wall-filters', 0 );
		$this->assertStringContainsString( '<form class="flaghoist-log-filters-form" method="get"', $html );
		$this->assertStringContainsString( 'action="' . esc_url( Blocks::wall_root_url() ) . '"', $html );
		$this->assertStringContainsString( 'name="network"', $html );
		$this->assertStringContainsString( '<option value="fedi">Fediverse</option>', $html );
		$this->assertStringContainsString( 'name="yr"', $html );
		$this->assertStringContainsString( 'name="q"', $html );
		$this->assertStringContainsString( 'class="wp-element-button"', $html );
		$this->assertStringContainsString( 'flaghoist-log-year-index', $html );
		$this->assertStringNotContainsString( 'name="mo"', $html );
		$this->assertStringNotContainsString( 'flaghoist-log-filter-clear', $html );
		$this->assertStringNotContainsString( '<script', $html );

		$_GET   = array( 'yr' => '2024' );
		$chosen = $this->render( 'wall-filters', 0 );
		$this->assertStringContainsString( 'name="mo"', $chosen, 'The month appears once a year is chosen.' );
		$this->assertStringContainsString( '<option value="2024" selected=\'selected\'>2024</option>', $chosen );
		$this->assertStringContainsString( 'flaghoist-log-filter-clear', $chosen );
		$this->assertStringContainsString( 'aria-current="true"', $chosen );
	}

	public function test_filter_label_and_year_index_links(): void {
		$this->entry( $this->account() );
		$html = $this->render(
			'wall-filter',
			0,
			array(
				'field' => 'search',
				'label' => 'Find <em>it</em>',
			)
		);
		$this->assertStringContainsString( '<label for="flaghoist-log-f-q">Find it</label>', $html );
		// An unknown field is not in the attribute's enum: WordPress gives the default (network).
		$this->assertStringContainsString( 'name="network"', $this->render( 'wall-filter', 0, array( 'field' => 'nonsense' ) ) );

		$index = $this->render( 'wall-year-index', 0 );
		$this->assertStringContainsString( esc_url( add_query_arg( 'yr', 2024, Blocks::wall_root_url() ) ), $index );
		$this->assertStringContainsString( '<span class="flaghoist-log-year-count">(1)</span>', $index );

		// As the site's main content, a year is the same filter on the home page (never core's date archive).
		Settings::update( array( 'wall_location' => Wall::LOCATION_MAIN ) );
		$main = $this->render( 'wall-year-index', 0 );
		$this->assertStringContainsString( esc_url( add_query_arg( 'yr', 2024, home_url( '/' ) ) ), $main );
		$this->assertStringNotContainsString( esc_url( get_year_link( 2024 ) ) . '"', $main );
	}

	public function test_bindings_values_and_visibility(): void {
		$entry  = $this->entry(
			$this->account(),
			array(
				'link' => array(
					'url'   => 'https://example.org/a',
					'title' => 'A',
				),
			)
		);
		$values = Bindings::values( $entry );
		$this->assertSame( Bindings::KEYS, array_keys( $values ) );
		$this->assertSame( 'Fediverse', $values['network'] );
		$this->assertSame( '@me@social.example', $values['account'] );
		$this->assertSame( 'https://social.example/@me', $values['account_url'] );
		$this->assertSame( 'Main project', $values['project'] );
		$this->assertSame( 'https://example.org/a', $values['link_url'] );

		$block = new WP_Block(
			$this->parsed( 'core/paragraph' ),
			array(
				'postId'   => $entry,
				'postType' => Post_Type::NAME,
			)
		);
		// Core hands the source its context only while rendering a bound block; set it as core would.
		$block->context['postId'] = $entry;
		$this->assertSame( 'Fediverse', Bindings::get_value( array( 'key' => 'network' ), $block ) );
		$this->assertNull( Bindings::get_value( array( 'key' => 'secret' ), $block ) );

		$private = $this->entry( $this->account(), array( 'status' => 'private' ) );
		wp_set_current_user( 0 );
		$hidden                    = new WP_Block(
			$this->parsed( 'core/paragraph' ),
			array(
				'postId'   => $private,
				'postType' => Post_Type::NAME,
			)
		);
		$hidden->context['postId'] = $private;
		$this->assertNull( Bindings::get_value( array( 'key' => 'network' ), $hidden ), 'A private entry is not shown to visitors.' );
	}

	public function test_bindings_fill_a_core_paragraph(): void {
		$entry = $this->entry( $this->account() );
		$html  = ( new WP_Block(
			array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array(
					'metadata' => array(
						'bindings' => array(
							'content' => array(
								'source' => Bindings::SOURCE,
								'args'   => array( 'key' => 'network' ),
							),
						),
					),
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '<p></p>',
				'innerContent' => array( '<p></p>' ),
			),
			array(
				'postId'   => $entry,
				'postType' => Post_Type::NAME,
			)
		) )->render();
		$this->assertStringContainsString( '>Fediverse</p>', $html );
	}

	public function test_preview_route_for_people_who_edit_entries(): void {
		$entry   = $this->entry( $this->account() );
		$request = new WP_REST_Request( 'GET', '/' . Block_Preview::ROUTE_NAMESPACE . '/block-preview' );
		$request->set_param( 'ids', $entry . ',' . self::factory()->post->create() . ',abc' );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		wp_set_current_user( $this->user( 'editor' ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = (array) $response->get_data();
		$this->assertCount( 2, $data, 'Ids that are not numbers are dropped.' );
		$this->assertIsArray( $data[ $entry ] );
		$this->assertSame( 'flaghoist-log-post-text', $data[ $entry ]['parts']['post-text']['class'] );
		$this->assertSame( 'Fediverse', $data[ $entry ]['bindings']['network'] );
		$this->assertTrue( $data[ $entry ]['thread']['isRoot'] );
		$this->assertContains( null, $data, 'Another post type answers null.' );

		$years = rest_do_request( new WP_REST_Request( 'GET', '/' . Block_Preview::ROUTE_NAMESPACE . '/block-preview/years' ) );
		$this->assertSame( 200, $years->get_status() );
		$this->assertSame( 'flaghoist-log-year-index', $years->get_data()['parts']['class'] );
	}

	public function test_a_password_protected_entry_shows_the_form_and_none_of_its_content(): void {
		$entry = $this->entry(
			$this->account(),
			array(
				'content_html' => '<p>Only with the password</p>',
				'link'         => array(
					'url'   => 'https://example.org/hidden',
					'title' => 'Hidden link',
				),
			)
		);
		wp_update_post(
			array(
				'ID'            => $entry,
				'post_password' => 'secret',
			)
		);
		wp_set_current_user( 0 );
		$this->go_to( (string) get_permalink( $entry ) );

		$text = $this->render( 'post-text', $entry );
		$this->assertStringNotContainsString( 'Only with the password', $text );
		$this->assertStringContainsString( 'name="post_password"', $text, 'The password form takes its place.' );
		$this->assertSame( '', $this->render( 'link-card', $entry ) );
		$this->assertSame( '', $this->render( 'remote-link', $entry ) );
		$block = new WP_Block(
			$this->parsed( 'core/paragraph' ),
			array(
				'postId'   => $entry,
				'postType' => Post_Type::NAME,
			)
		);
		$this->assertNull( Bindings::get_value( array( 'key' => 'link_url' ), $block ), 'Bindings give nothing either.' );

		$route = '/wp/v2/' . Post_Type::NAME . '/' . $entry;
		$this->assertSame( array(), rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_data()['meta'], 'Core\'s route gives no link either.' );
		$with = new WP_REST_Request( 'GET', $route );
		$with->set_param( 'password', 'secret' );
		$this->assertSame( 'https://example.org/hidden', rest_do_request( $with )->get_data()['meta']['_flaghoist_log_link_url'], 'With the password it does.' );

		$preview = new WP_REST_Request( 'GET', '/' . Block_Preview::ROUTE_NAMESPACE . '/block-preview' );
		$preview->set_param( 'ids', (string) $entry );
		wp_set_current_user( $this->user( 'contributor' ) );
		$this->assertNull( ( (array) rest_do_request( $preview )->get_data() )[ $entry ], 'Nor the editor preview to someone who may not edit it.' );
		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertIsArray( ( (array) rest_do_request( $preview )->get_data() )[ $entry ] );
		wp_set_current_user( 0 );

		wp_update_post(
			array(
				'ID'            => $entry,
				'post_password' => '',
			)
		);
		$this->assertStringContainsString( 'Only with the password', $this->render( 'post-text', $entry ) );
	}
}
