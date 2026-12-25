<?php
/**
 * The RSS feeds of log posts, switched off on their own.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Feeds;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Settings;
use Flaghoist\Log\Taxonomies;
use Flaghoist\Log\Wall;

/**
 * @covers \Flaghoist\Log\Feeds
 * @covers \Flaghoist\Log\Settings
 */
class FeedsTest extends Wall_TestCase {

	/**
	 * A published log post.
	 *
	 * @var int
	 */
	private int $entry = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		$this->entry = $this->entry( $this->account() );
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * Opens an address, then runs the plugin's `template_redirect` step.
	 *
	 * @param string $url Address.
	 * @return WP_Query The main query afterwards.
	 */
	private function open( string $url ): WP_Query {
		$this->go_to( $url );
		Feeds::refuse();
		return $GLOBALS['wp_query'];
	}

	/**
	 * The feeds of log posts: the timeline's, a kind archive's, an entry's comments feed.
	 *
	 * @return array<string, string>
	 */
	private function log_feeds(): array {
		$kind = get_term_by( 'slug', 'post', Taxonomies::KIND );
		$this->assertInstanceOf( WP_Term::class, $kind );
		// Plain addresses in the tests: core's feed links escape their `&`.
		return array_map(
			'html_entity_decode',
			array(
				'timeline' => (string) get_post_type_archive_feed_link( Post_Type::NAME ),
				'kind'     => (string) get_term_feed_link( $kind->term_id, Taxonomies::KIND ),
				'comments' => (string) get_post_comments_feed_link( $this->entry ),
			)
		);
	}

	/**
	 * The `<link rel="alternate">` tags core prints on the current page.
	 *
	 * @return string
	 */
	private function alternate_links(): string {
		add_theme_support( 'automatic-feed-links' );
		ob_start();
		feed_links();
		feed_links_extra();
		return (string) ob_get_clean();
	}

	public function test_feeds_are_on_by_default_and_kept_by_older_settings(): void {
		$this->assertTrue( Settings::values()['feeds'] );
		update_option( Settings::OPTION, array( 'wall_slug' => 'wall' ) );
		$this->assertTrue( Settings::values()['feeds'], 'Settings saved before the switch existed keep the feeds.' );
		$this->assertFalse( Settings::update( array( 'feeds' => false ) )['feeds'] );
		$this->assertFalse( Settings::values()['feeds'] );
		$this->assertSame( 'wall', Settings::values()['wall_slug'], 'The other settings stay.' );
		$this->assertTrue( Settings::update( array( 'feeds' => '1' ) )['feeds'] );
	}

	public function test_the_switch_is_saved_through_the_settings_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/flaghoist-log/v1/settings' );
		$request->set_body_params( array( 'feeds' => false ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['feeds'] );
		$this->assertFalse( Settings::values()['feeds'] );
	}

	public function test_feeds_of_log_posts_answer_while_on(): void {
		foreach ( $this->log_feeds() as $name => $url ) {
			$query = $this->open( $url );
			$this->assertTrue( $query->is_feed(), $name );
			$this->assertFalse( $query->is_404(), $name );
		}
	}

	public function test_feeds_of_log_posts_are_not_found_while_off(): void {
		Settings::update( array( 'feeds' => false ) );
		foreach ( $this->log_feeds() as $name => $url ) {
			$query = $this->open( $url );
			$this->assertTrue( $query->is_404(), $name );
			$this->assertFalse( $query->is_feed(), $name . ': the template loader must not serve the feed.' );
		}
	}

	/**
	 * Opens an address as a feed reader that has an older copy does ("changed since?"). The validators are stale on
	 * purpose: with current ones core would answer "not modified" and stop the request, and the test run with it.
	 *
	 * @param string $url Address.
	 * @return WP_Query The main query afterwards.
	 */
	private function open_as_a_reader_with_a_copy( string $url ): WP_Query {
		$_SERVER['HTTP_IF_NONE_MATCH']     = '"an-older-copy"';
		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'Thu, 01 Jan 2015 00:00:00 GMT';
		return $this->open( $url );
	}

	public function test_a_reader_with_a_copy_is_not_told_not_modified_while_off(): void {
		$this->assertNotFalse( has_filter( 'pre_handle_404', array( Feeds::class, 'no_not_modified' ) ) );
		Settings::update( array( 'feeds' => false ) );
		foreach ( $this->log_feeds() as $name => $url ) {
			$query = $this->open_as_a_reader_with_a_copy( $url );
			$this->assertArrayNotHasKey( 'HTTP_IF_NONE_MATCH', $_SERVER, $name . ': WordPress would answer “not modified” before the feed is refused.' );
			$this->assertArrayNotHasKey( 'HTTP_IF_MODIFIED_SINCE', $_SERVER, $name );
			$this->assertTrue( $query->is_404(), $name );
		}
	}

	public function test_the_question_is_left_alone_for_other_feeds_and_while_on(): void {
		Settings::update( array( 'feeds' => false ) );
		$query = $this->open_as_a_reader_with_a_copy( (string) get_feed_link() );
		$this->assertTrue( $query->is_feed() );
		$this->assertArrayHasKey( 'HTTP_IF_NONE_MATCH', $_SERVER, 'The site’s main feed keeps its “not modified” answers.' );
		$this->assertArrayHasKey( 'HTTP_IF_MODIFIED_SINCE', $_SERVER );

		Settings::update( array( 'feeds' => true ) );
		foreach ( $this->log_feeds() as $name => $url ) {
			$query = $this->open_as_a_reader_with_a_copy( $url );
			$this->assertTrue( $query->is_feed(), $name );
			$this->assertArrayHasKey( 'HTTP_IF_NONE_MATCH', $_SERVER, $name );
		}
	}

	public function test_the_other_feeds_of_the_site_stay(): void {
		Settings::update( array( 'feeds' => false ) );
		$post = self::factory()->post->create( array( 'post_title' => 'A blog post about tea' ) );

		$query = $this->open( get_feed_link() );
		$this->assertTrue( $query->is_feed() );
		$this->assertFalse( $query->is_404(), 'As a section, the site’s main feed is not a feed of log posts.' );
		$this->assertNotContains( $this->entry, wp_list_pluck( $query->posts, 'ID' ) );

		$category = (int) get_option( 'default_category' );
		$this->assertFalse( $this->open( html_entity_decode( (string) get_term_feed_link( $category, 'category' ) ) )->is_404() );
		$this->assertFalse( $this->open( html_entity_decode( (string) get_post_comments_feed_link( $post ) ) )->is_404() );
	}

	public function test_the_search_feed_leaves_log_posts_out_while_off(): void {
		$post = self::factory()->post->create( array( 'post_title' => 'Tea notes' ) );
		wp_update_post(
			array(
				'ID'         => $this->entry,
				'post_title' => 'Tea timeline',
			)
		);

		$query = $this->open( html_entity_decode( get_search_feed_link( 'tea' ) ) );
		$this->assertContains( $this->entry, wp_list_pluck( $query->posts, 'ID' ), 'On: the search feed lists log posts as the search does.' );

		Settings::update( array( 'feeds' => false ) );
		$query = $this->open( html_entity_decode( get_search_feed_link( 'tea' ) ) );
		$this->assertFalse( $query->is_404() );
		$this->assertTrue( $query->is_feed() );
		$ids = wp_list_pluck( $query->posts, 'ID' );
		$this->assertContains( $post, $ids );
		$this->assertNotContains( $this->entry, $ids );

		$this->go_to( get_search_link( 'tea' ) );
		$this->assertContains( $this->entry, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), 'The search page itself still finds log posts.' );
	}

	public function test_main_mode_turns_off_the_date_and_search_feeds(): void {
		Settings::update(
			array(
				'wall_location' => Wall::LOCATION_MAIN,
				'feeds'         => false,
			)
		);
		foreach ( array( html_entity_decode( get_search_feed_link( 'tea' ) ), add_query_arg( 'feed', 'rss2', get_year_link( (int) gmdate( 'Y' ) ) ) ) as $url ) {
			$this->assertTrue( $this->open( $url )->is_404(), $url );
		}
		$query = $this->open( get_feed_link() );
		$this->assertFalse( $query->is_404(), 'The site’s main feed lists blog posts, never log posts, in both places.' );
		$this->assertNotContains( $this->entry, wp_list_pluck( $query->posts, 'ID' ) );
		$this->go_to( home_url( '/' ) );
		$this->assertFalse( $GLOBALS['wp_query']->is_404(), 'The home page itself stays.' );
	}

	public function test_pages_do_not_announce_the_feeds_while_off(): void {
		$timeline = (string) get_post_type_archive_feed_link( Post_Type::NAME );

		$this->go_to( (string) get_post_type_archive_link( Post_Type::NAME ) );
		$this->assertStringContainsString( esc_url( $timeline ), $this->alternate_links(), 'On: the timeline announces its feed.' );

		Settings::update( array( 'feeds' => false ) );
		$this->go_to( (string) get_post_type_archive_link( Post_Type::NAME ) );
		$links = $this->alternate_links();
		$this->assertStringNotContainsString( esc_url( $timeline ), $links );
		$this->assertStringContainsString( esc_url( get_feed_link() ), $links, 'As a section, the site’s own feed is still announced.' );

		$kind = get_term_by( 'slug', 'post', Taxonomies::KIND );
		$this->assertInstanceOf( WP_Term::class, $kind );
		$this->go_to( (string) get_term_link( $kind ) );
		$this->assertStringNotContainsString( esc_url( (string) get_term_feed_link( $kind->term_id, Taxonomies::KIND ) ), $this->alternate_links() );

		$this->go_to( html_entity_decode( get_search_link( 'tea' ) ) );
		$this->assertStringContainsString( esc_url( get_search_feed_link() ), $this->alternate_links(), 'As a section, the search feed leaves log posts out and is announced.' );
		Settings::update( array( 'wall_location' => Wall::LOCATION_MAIN ) );
		$this->go_to( html_entity_decode( get_search_link( 'tea' ) ) );
		$this->assertStringNotContainsString( esc_url( get_search_feed_link() ), $this->alternate_links(), 'Main content: the search feed lists log posts.' );
	}
}
