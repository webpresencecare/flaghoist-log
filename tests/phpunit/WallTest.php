<?php
/**
 * The timeline's query: which entries a timeline view lists (hidden kinds, cross-post siblings, threads collapsed, the
 * visitor's filters), the year counts, and the address word checks.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Archive_Api;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Settings;
use Flaghoist\Log\Taxonomies;
use Flaghoist\Log\Wall;
use Flaghoist\Log\Wall_Query;

/**
 * @covers \Flaghoist\Log\Wall
 * @covers \Flaghoist\Log\Wall_Query
 */
class WallTest extends Wall_TestCase {

	/**
	 * Entries of one feed: a thread start, its reply, a sibling, a repost and a plain post.
	 *
	 * @var array<string, int>
	 */
	private array $feed = array();

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_transient( Archive_Api::YEAR_COUNTS_TRANSIENT );
	}

	public function tear_down(): void {
		delete_option( Settings::OPTION );
		delete_transient( Archive_Api::YEAR_COUNTS_TRANSIENT );
		parent::tear_down();
	}

	/**
	 * Builds the feed: `root` (2023, starts a thread), `reply` (its reply), `sibling` (flagged), `repost`, `plain`.
	 *
	 * @return array<string, int>
	 */
	private function make_feed(): array {
		$account    = $this->account();
		$root       = $this->entry( $account, array( 'published_gmt' => '2023-06-01T09:00:00Z' ) );
		$this->feed = array(
			'root'    => $root,
			'reply'   => $this->entry(
				$account,
				array(
					'parent_post_id' => $root,
					'published_gmt'  => '2023-06-01T09:05:00Z',
				)
			),
			'sibling' => $this->entry( $account, array( 'published_gmt' => '2024-01-02T09:00:00Z' ) ),
			'repost'  => $this->entry(
				$account,
				array(
					'kind'          => 'repost',
					'content_html'  => '',
					'reference_url' => 'https://example.org/@jane/1',
					'quoted'        => array(
						'url'          => 'https://example.org/@jane/1',
						'author_name'  => 'Jane Doe',
						'content_html' => '<p>The original</p>',
					),
					'published_gmt' => '2024-02-03T09:00:00Z',
				)
			),
			'plain'   => $this->entry( $account, array( 'published_gmt' => '2024-03-04T09:00:00Z' ) ),
		);
		Taxonomies::set_sibling( $this->feed['sibling'], true );
		return $this->feed;
	}

	/**
	 * The ids the main query found.
	 *
	 * @return list<int>
	 */
	private function found(): array {
		$ids = array_map( static fn( $post ): int => (int) ( $post instanceof WP_Post ? $post->ID : $post ), $GLOBALS['wp_query']->posts );
		sort( $ids );
		return $ids;
	}

	/**
	 * Sorted ids.
	 *
	 * @param int ...$ids Ids.
	 * @return list<int>
	 */
	private function ids( int ...$ids ): array {
		sort( $ids );
		return $ids;
	}

	private function archive_url( array $args = array() ): string {
		$url = get_post_type_archive_link( Post_Type::NAME );
		$this->assertIsString( $url );
		return add_query_arg( $args, $url );
	}

	public function test_build_leaves_out_siblings_and_thread_replies(): void {
		$vars = Wall_Query::build( array() );
		$this->assertSame( Post_Type::NAME, $vars['post_type'] );
		$this->assertSame( 0, $vars['post_parent'] );
		$this->assertSame( 20, $vars['posts_per_page'] );
		$this->assertContains(
			array(
				'taxonomy' => Taxonomies::FLAG,
				'field'    => 'slug',
				'terms'    => array( Taxonomies::FLAG_SIBLING ),
				'operator' => 'NOT IN',
			),
			$vars['tax_query']
		);
	}

	public function test_build_hides_hidden_kinds_unless_asked_for(): void {
		$hidden = array(
			'taxonomy' => Taxonomies::KIND,
			'field'    => 'slug',
			'terms'    => array( 'repost' ),
			'operator' => 'NOT IN',
		);
		$this->assertContains( $hidden, Wall_Query::build( array(), array( 'hidden_kinds' => array( 'repost' ) ) )['tax_query'] );
		$this->assertNotContains( $hidden, Wall_Query::build( array( 'kind' => 'repost' ), array( 'hidden_kinds' => array( 'repost' ) ) )['tax_query'] );
		$this->assertNotContains(
			$hidden,
			Wall_Query::build(
				array(),
				array(
					'hidden_kinds'    => array( 'repost' ),
					'in_kind_archive' => true,
				)
			)['tax_query']
		);
	}

	public function test_build_adds_the_date_and_text_filters(): void {
		$vars = Wall_Query::build(
			array(
				'year'  => 2024,
				'month' => 3,
				'q'     => 'tea',
			)
		);
		$this->assertSame(
			array(
				array(
					'year'     => 2024,
					'monthnum' => 3,
				),
			),
			$vars['date_query']
		);
		$this->assertSame( 'tea', $vars['s'] );
		$this->assertArrayNotHasKey( 's', Wall_Query::build( array( 'q' => 'tea' ), array( 'searching' => true ) ) );
	}

	public function test_params_from_request_keeps_only_clean_values(): void {
		$this->assertSame(
			array(
				'network' => 'fedi',
				'kind'    => 'reply',
				'year'    => 2024,
				'month'   => 2,
				'q'       => 'hello world',
			),
			Wall_Query::params_from_request(
				array(
					'network' => 'Fedi',
					'project' => array( 'not', 'a', 'string' ),
					'kind'    => 'reply',
					'yr'      => '2024',
					'mo'      => '2',
					'q'       => '  hello <b>world</b> ',
					'other'   => 'ignored',
				)
			)
		);
		$this->assertSame( array(), Wall_Query::params_from_request( array( 'yr' => '12345' ) ) );
		$this->assertSame( array(), Wall_Query::params_from_request( array( 'mo' => '3' ) ), 'A month without a year is dropped.' );
		$this->assertSame(
			array( 'year' => 2020 ),
			Wall_Query::params_from_request(
				array(
					'yr' => '2020',
					'mo' => '13',
				)
			)
		);
		$this->assertSame( array(), Wall_Query::params_from_request( 'network=fedi' ) );
		$this->assertSame( 100, mb_strlen( Wall_Query::params_from_request( array( 'q' => str_repeat( 'é', 300 ) ) )['q'] ?? '' ) );
	}

	public function test_wall_lists_one_entry_per_post_without_hidden_kinds(): void {
		$feed = $this->make_feed();
		Settings::update( array( 'hidden_kinds' => array( 'repost' ) ) );

		$this->go_to( $this->archive_url() );
		$this->assertTrue( is_post_type_archive( Post_Type::NAME ) );
		$this->assertSame( $this->ids( $feed['root'], $feed['plain'] ), $this->found() );
	}

	public function test_wall_shows_everything_but_siblings_and_replies_by_default(): void {
		$feed = $this->make_feed();
		$this->go_to( $this->archive_url() );
		$this->assertSame( $this->ids( $feed['root'], $feed['repost'], $feed['plain'] ), $this->found() );
	}

	public function test_asking_for_a_hidden_kind_shows_it(): void {
		$feed = $this->make_feed();
		Settings::update( array( 'hidden_kinds' => array( 'repost' ) ) );
		$this->go_to( $this->archive_url( array( 'kind' => 'repost' ) ) );
		$this->assertSame( array( $feed['repost'] ), $this->found() );
	}

	public function test_visitor_filters_by_network_year_and_text(): void {
		$feed      = $this->make_feed();
		$other     = $this->account(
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
				'handle'     => 'me.example',
			)
		);
		$elsewhere = $this->entry(
			$other,
			array(
				'content_html'  => '<p>Tea on Bluesky</p>',
				'published_gmt' => '2022-07-08T09:00:00Z',
			)
		);

		$this->go_to( $this->archive_url( array( 'network' => 'bsky' ) ) );
		$this->assertSame( array( $elsewhere ), $this->found() );

		$this->go_to( $this->archive_url( array( 'yr' => '2023' ) ) );
		$this->assertSame( array( $feed['root'] ), $this->found() );

		$this->go_to( $this->archive_url( array( 'q' => 'Tea' ) ) );
		$this->assertSame( array( $elsewhere ), $this->found() );
	}

	public function test_scope_filter_and_per_page_filter(): void {
		$feed = $this->make_feed();
		add_filter( 'flaghoist_log_wall_per_page', static fn(): int => 1 );
		$this->go_to( $this->archive_url() );
		$this->assertCount( 1, $GLOBALS['wp_query']->posts );
		remove_all_filters( 'flaghoist_log_wall_per_page' );

		add_filter( 'flaghoist_log_scope_wall_query', '__return_false' );
		$this->go_to( $this->archive_url() );
		$this->assertContains( $feed['sibling'], $this->found(), 'Opted out: the wall rules are not applied.' );
		remove_all_filters( 'flaghoist_log_scope_wall_query' );
	}

	public function test_main_mode_makes_the_home_page_the_wall(): void {
		$feed = $this->make_feed();
		$this->go_to( home_url( '/' ) );
		$this->assertNotSame( Post_Type::NAME, $GLOBALS['wp_query']->get( 'post_type' ), 'As a section, the home page is left alone.' );

		Settings::update( array( 'wall_location' => Wall::LOCATION_MAIN ) );
		$this->assertTrue( Wall::is_main_mode() );
		$this->go_to( home_url( '/' ) );
		$this->assertSame( Post_Type::NAME, $GLOBALS['wp_query']->get( 'post_type' ) );
		$this->assertSame( $this->ids( $feed['root'], $feed['repost'], $feed['plain'] ), $this->found() );

		$this->go_to( add_query_arg( 'yr', '2023', home_url( '/' ) ) );
		$this->assertSame( array( $feed['root'] ), $this->found(), 'The year index\'s links filter the home page.' );
	}

	public function test_year_counts_are_cached_and_follow_the_feed_rules(): void {
		$this->make_feed();
		$this->assertSame(
			array(
				2024 => 2,
				2023 => 1,
			),
			Wall_Query::year_counts(),
			'The sibling and the thread reply are not counted.'
		);
		$this->assertIsArray( get_transient( Archive_Api::YEAR_COUNTS_TRANSIENT ) );

		Settings::update( array( 'hidden_kinds' => array( 'repost' ) ) );
		$this->assertFalse( get_transient( Archive_Api::YEAR_COUNTS_TRANSIENT ), 'Changing the hidden kinds clears the counts.' );
		$this->assertSame(
			array(
				2024 => 1,
				2023 => 1,
			),
			Wall_Query::year_counts()
		);
	}

	public function test_year_counts_cleared_when_an_entry_is_unpublished_or_deleted(): void {
		$feed = $this->make_feed();
		Wall_Query::year_counts();
		wp_update_post(
			array(
				'ID'          => $feed['plain'],
				'post_status' => 'private',
			)
		);
		$this->assertFalse( get_transient( Archive_Api::YEAR_COUNTS_TRANSIENT ) );

		Wall_Query::year_counts();
		wp_delete_post( $feed['repost'], true );
		$this->assertFalse( get_transient( Archive_Api::YEAR_COUNTS_TRANSIENT ) );
	}

	public function test_validate_bases_refuses_empty_reserved_and_shared_words(): void {
		$this->assertSame(
			array(),
			Wall::validate_bases(
				array(
					'Wall'    => 'wall',
					'Network' => 'network',
				)
			)
		);
		$errors = Wall::validate_bases(
			array(
				'Wall'    => '',
				'Network' => 'feed',
				'Project' => 'wall',
				'Kind'    => 'wall',
			)
		);
		$this->assertCount( 3, $errors );
		$this->assertStringContainsString( 'Wall cannot be empty', $errors[0] );
		$this->assertStringContainsString( 'reserved', $errors[1] );
		$this->assertStringContainsString( 'Kind and Project', $errors[2] );
	}

	public function test_conflicting_page_finds_a_published_page(): void {
		$this->assertNull( Wall::conflicting_page( 'wall' ) );
		$page  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'wall',
				'post_status' => 'publish',
			)
		);
		$found = Wall::conflicting_page( 'wall' );
		$this->assertInstanceOf( WP_Post::class, $found );
		$this->assertSame( $page, $found->ID );
	}

	public function test_a_logged_in_reader_sees_private_entries_but_not_other_private_statuses(): void {
		register_post_status(
			'flaghoist_test_sched',
			array(
				'public'   => false,
				'private'  => true,
				'internal' => false,
			)
		);
		$account   = $this->account();
		$published = $this->entry( $account );
		$private   = $this->entry( $account, array( 'status' => 'private' ) );
		$waiting   = $this->entry( $account );
		wp_update_post(
			array(
				'ID'          => $waiting,
				'post_status' => 'flaghoist_test_sched',
			)
		);

		wp_set_current_user( $this->user( 'administrator' ) );
		$this->go_to( $this->archive_url() );
		$found = $this->found();
		$this->assertContains( $published, $found );
		$this->assertContains( $private, $found, 'Private entries for someone who may read them.' );
		$this->assertNotContains( $waiting, $found, 'A publisher\'s waiting post is not on the timeline as if posted.' );

		$author = $this->user( 'author' );
		$own    = $this->entry( $account, array( 'status' => 'private' ) );
		wp_update_post(
			array(
				'ID'          => $own,
				'post_author' => $author,
			)
		);
		wp_set_current_user( $author );
		$this->go_to( $this->archive_url() );
		$this->assertSame( $this->ids( $published, $own ), $this->found(), 'An author sees their own private entries only.' );

		wp_set_current_user( 0 );
		$this->go_to( $this->archive_url() );
		$this->assertSame( array( $published ), $this->found() );
		_unregister_post_status( 'flaghoist_test_sched' );
	}
}
