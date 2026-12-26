<?php
/**
 * Core's posts list of the timeline: columns, filters, and the private entries review (bulk actions "Make public" and
 * "Keep private (reviewed)", Audience).
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Admin;
use Flaghoist\Log\Audience;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Taxonomies;

/**
 * @covers \Flaghoist\Log\Admin
 * @covers \Flaghoist\Log\Audience
 */
class AdminTest extends Wall_TestCase {

	/**
	 * A private entry with an audience note.
	 *
	 * @param int    $account Account id.
	 * @param string $note    Audience note.
	 * @return int Entry id.
	 */
	private function private_entry( int $account, string $note ): int {
		return $this->entry(
			$account,
			array(
				'status'   => 'private',
				'audience' => $note,
			)
		);
	}

	public function test_columns_come_before_the_date(): void {
		$columns = Admin::columns(
			array(
				'cb'    => '<input type="checkbox" />',
				'title' => 'Title',
				'date'  => 'Date',
			)
		);
		$this->assertSame( array( 'cb', 'title', 'flaghoist_log_network', 'flaghoist_log_kind', 'flaghoist_log_hashtags', 'flaghoist_log_origin', Admin::AUDIENCE_ARG, 'date' ), array_keys( $columns ) );
		$this->assertArrayHasKey( Admin::AUDIENCE_ARG, Admin::columns( array( 'title' => 'Title' ) ), 'Without a date column they are added at the end.' );
	}

	public function test_cells_show_terms_origin_and_audience(): void {
		$account = $this->account();
		$public  = $this->entry( $account );
		$private = $this->private_entry( $account, 'Friends' );
		update_post_meta( $private, Entry::META_AUDIENCE, 'Friends <b>only</b>' );
		update_post_meta( $private, Entry::META_AUDIENCE_REVIEWED, '2026-01-01 00:00:00' );

		$cell = static function ( string $column, int $post_id ): string {
			ob_start();
			Admin::column( $column, $post_id );
			return (string) ob_get_clean();
		};
		$this->assertSame( 'Fediverse', $cell( 'flaghoist_log_network', $public ) );
		$this->assertSame( 'Post', $cell( 'flaghoist_log_kind', $public ) );
		$this->assertSame( 'WordPress', $cell( 'flaghoist_log_hashtags', $public ) );
		$this->assertSame( 'Logged by hand', $cell( 'flaghoist_log_origin', $public ) );
		$this->assertSame( '&#8212;', $cell( Admin::AUDIENCE_ARG, $public ) );
		$audience = $cell( Admin::AUDIENCE_ARG, $private );
		$this->assertStringContainsString( 'Friends &lt;b&gt;only&lt;/b&gt;', $audience, 'The note is shown as text.' );
		$this->assertStringContainsString( 'Reviewed: kept private', $audience );
	}

	public function test_filters_offer_years_networks_kinds_and_audiences(): void {
		$account = $this->account();
		$this->entry( $account );
		$this->private_entry( $account, Entry::UNKNOWN_AUDIENCE . ' (no audience given)' );
		ob_start();
		Admin::filters( Post_Type::NAME, 'top' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<option value="2024"', $html );
		$this->assertStringContainsString( 'name="' . Taxonomies::NETWORK . '"', $html );
		$this->assertStringContainsString( 'name="' . Taxonomies::KIND . '"', $html );
		$this->assertStringContainsString( 'name="' . Admin::AUDIENCE_ARG . '"', $html );
		$this->assertStringContainsString( 'value="' . Audience::TO_REVIEW . '"', $html );
		$this->assertTrue( Admin::disable_months( false, Post_Type::NAME ), 'Years replace the month list.' );
		$this->assertFalse( Admin::disable_months( false, 'post' ) );

		ob_start();
		Admin::filters( 'post', 'top' );
		$this->assertSame( '', ob_get_clean(), 'Other lists are left alone.' );
	}

	public function test_the_audience_option_is_a_text_of_its_own_for_translators(): void {
		$this->private_entry( $this->account(), 'Friends' );
		add_filter(
			'gettext_with_context_flaghoist-log',
			static fn ( string $translation, string $text, string $context ): string => 'audience and number of entries' === $context && '%1$s (%2$s)' === $text ? '%1$s [%2$s]' : $translation,
			10,
			3
		);
		ob_start();
		Admin::filters( Post_Type::NAME, 'top' );
		$this->assertStringContainsString( '>Friends [1]</option>', (string) ob_get_clean(), 'A translation of the audience with its number of entries changes this text and no other.' );
	}

	public function test_to_review_finds_unknown_audiences_not_reviewed_yet(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$account  = $this->account();
		$unknown  = $this->private_entry( $account, Entry::UNKNOWN_AUDIENCE . ' (no audience given)' );
		$reviewed = $this->private_entry( $account, Entry::UNKNOWN_AUDIENCE . ' (no audience given)' );
		$friends  = $this->private_entry( $account, 'Friends' );
		Audience::keep_private( array( $reviewed ) );

		$counts = Audience::counts();
		$this->assertSame( 1, $counts['to_review'] );
		$this->assertSame( 2, $counts['values'][ Entry::UNKNOWN_AUDIENCE . ' (no audience given)' ] );
		$this->assertSame( 1, $counts['values']['Friends'] );

		$query = new WP_Query(
			array(
				'post_type'   => Post_Type::NAME,
				'post_status' => 'any',
				'fields'      => 'ids',
				'meta_query'  => Audience::meta_query_for( Audience::TO_REVIEW ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a test.
			)
		);
		$this->assertSame( array( $unknown ), array_map( 'intval', $query->posts ) );
		$this->assertNotContains( $friends, array_map( 'intval', $query->posts ) );
	}

	public function test_make_public_releases_the_note_and_counts_the_terms(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$account = $this->account();
		$private = $this->private_entry( $account, 'Friends' );
		$public  = $this->entry( $account );
		update_post_meta( $private, Entry::META_AUDIENCE_REVIEWED, '2026-01-01 00:00:00' );
		$tag = get_term_by( 'slug', sanitize_title( 'WordPress' ), Taxonomies::HASHTAG );
		$this->assertInstanceOf( WP_Term::class, $tag );
		$this->assertSame( 1, $tag->count, 'Only the published entry counts.' );

		$redirect = Admin::handle_bulk( 'https://example.org/wp-admin/edit.php?post_type=' . Post_Type::NAME, Admin::ACTION_PUBLIC, array( $private, $public ) );

		$this->assertSame( 'publish', get_post_status( $private ) );
		$this->assertSame( '', get_post_meta( $private, Entry::META_AUDIENCE, true ) );
		$this->assertSame( 'Friends', get_post_meta( $private, Entry::META_AUDIENCE_RELEASED, true ), 'The note is kept, so an importer does not overrule the decision.' );
		$this->assertSame( '', get_post_meta( $private, Entry::META_AUDIENCE_REVIEWED, true ) );
		$this->assertSame( 2, get_term( $tag->term_id, Taxonomies::HASHTAG )->count, 'Term counts follow.' );

		parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $args );
		$this->assertSame( '1', $args['flaghoist_log_made_public'] );
		$this->assertSame( '1', $args['flaghoist_log_unchanged'], 'The public entry was left as it was.' );
	}

	public function test_keep_private_marks_reviewed_entries_only(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$account = $this->account();
		$noted   = $this->private_entry( $account, Entry::UNKNOWN_AUDIENCE . ' (no audience given)' );
		$plain   = $this->entry( $account, array( 'status' => 'private' ) );

		$redirect = Admin::handle_bulk( 'https://example.org/wp-admin/edit.php', Admin::ACTION_PRIVATE, array( $noted, $plain ) );

		$this->assertSame( 'private', get_post_status( $noted ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) get_post_meta( $noted, Entry::META_AUDIENCE_REVIEWED, true ) );
		$this->assertSame( '', get_post_meta( $plain, Entry::META_AUDIENCE_REVIEWED, true ), 'Nothing to review without a note.' );
		parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $args );
		$this->assertSame( '1', $args['flaghoist_log_kept_private'] );
		$this->assertSame( '1', $args['flaghoist_log_unchanged'] );
	}

	public function test_bulk_actions_check_each_entry_against_the_user(): void {
		$account = $this->account();
		$private = $this->private_entry( $account, 'Friends' );
		wp_set_current_user( $this->user( 'subscriber' ) );

		Admin::handle_bulk( 'https://example.org/wp-admin/edit.php', Admin::ACTION_PUBLIC, array( $private ) );

		$this->assertSame( 'private', get_post_status( $private ) );
		$this->assertSame( 'Friends', get_post_meta( $private, Entry::META_AUDIENCE, true ) );
		$this->assertSame( 'https://example.org/wp-admin/edit.php', Admin::handle_bulk( 'https://example.org/wp-admin/edit.php', 'trash', array( $private ) ), 'Other actions are core’s.' );
		$this->assertArrayHasKey( Admin::ACTION_PUBLIC, Admin::bulk_actions( array() ) );
		$this->assertArrayHasKey( Admin::ACTION_PRIVATE, Admin::bulk_actions( array() ) );
		$this->assertContains( 'flaghoist_log_made_public', Admin::removable_args( array() ) );
	}

	public function test_publishing_from_the_editor_releases_the_note_too(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$private = $this->private_entry( $this->account(), 'Only me' );
		wp_update_post(
			array(
				'ID'          => $private,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( '', get_post_meta( $private, Entry::META_AUDIENCE, true ) );
		$this->assertSame( 'Only me', get_post_meta( $private, Entry::META_AUDIENCE_RELEASED, true ) );
	}

	public function test_screens_and_their_configuration(): void {
		$this->assertStringEndsWith( 'admin.php?page=' . Admin::PAGE_LOG, Admin::url( Admin::PAGE_LOG ) );
		$this->assertStringEndsWith( 'admin.php?page=' . Admin::PAGE_SETTINGS . '&tab=projects', Admin::settings_url( 'projects' ) );
		$this->assertStringEndsWith( 'admin.php?page=' . Admin::PAGE_SETTINGS . '&tab=accounts', Admin::settings_url( 'no-such-tab' ) );
		$this->assertStringContainsString( 'edit-tags.php?taxonomy=' . \Flaghoist\Log\Taxonomies::HASHTAG . '&post_type=' . Post_Type::NAME, Admin::settings_url( 'hashtags' ) );
		$registry = Admin::config( 'registry' );
		$this->assertContains( 'fediverse', array_column( $registry['protocols'], 'value' ) );
		$this->assertArrayHasKey( 'defaultBases', Admin::config( 'settings' ) );
		$this->assertArrayNotHasKey( 'kinds', Admin::config( 'network-settings' ) );

		// Log a post gets the accounts' labels from the server, retired ones last.
		$network  = $this->network();
		$retired  = $this->account(
			array(
				'network_id' => $network,
				'label'      => 'Old account',
				'retired'    => true,
			)
		);
		$current  = $this->account(
			array(
				'network_id'   => $network,
				'workspace_id' => $this->workspace( 'Second project' ),
				'label'        => 'Zebra account',
			)
		);
		$accounts = Admin::config( 'log-post' )['accounts'];
		$this->assertSame( array( $current, $retired ), array_column( $accounts, 'value' ) );
		$this->assertSame( 'Second project: Fediverse: Zebra account (@me@social.example)', $accounts[0]['label'] );
		$this->assertStringEndsWith( '(retired)', $accounts[1]['label'] );
	}

	public function test_the_flaghoist_menu_is_made_once_with_log_settings_and_log_a_post_hidden(): void {
		global $menu, $submenu, $admin_page_hooks, $_registered_pages;
		$menu              = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test builds the menu from nothing.
		$submenu           = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test builds the menu from nothing.
		$admin_page_hooks  = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test builds the menu from nothing.
		$_registered_pages = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test builds the menu from nothing.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		Admin::flaghoist_menu();
		Admin::flaghoist_menu(); // A second Flaghoist plugin finds it made.
		$this->assertCount( 1, array_filter( $menu, static fn( array $item ): bool => Admin::MENU === $item[2] ) );

		Admin::site_menu();
		Admin::settings_menu();
		Admin::tidy_menu();
		$entries = array_column( $submenu[ Admin::MENU ] ?? array(), 2 );
		$this->assertContains( Admin::PAGE_SETTINGS, $entries );
		$this->assertNotContains( Admin::PAGE_LOG, $entries, 'Log a post has no menu entry: the list\'s button opens it.' );
		$this->assertNotContains( Admin::MENU, $entries, 'No entry for the menu\'s own empty page.' );
		$this->assertArrayHasKey( get_plugin_page_hookname( Admin::PAGE_LOG, '' ), $_registered_pages, 'Log a post is still a page.' );
	}
}
