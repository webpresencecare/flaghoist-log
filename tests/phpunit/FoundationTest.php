<?php
/**
 * The data layer: titles, the duplicate index, accounts (moves, connection details), protected fields, private
 * hashtags in REST.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Archive_Api;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Remote_Ids;
use Flaghoist\Log\Secrets;
use Flaghoist\Log\Taxonomies;

/**
 * Foundation tests.
 */
class FoundationTest extends Wall_TestCase {

	public function test_a_title_made_from_words_holding_a_tag_is_stored_escaped(): void {
		$id    = $this->entry( $this->account(), array( 'content_html' => '<p>Use the &lt;details&gt; element &amp; more</p>' ) );
		$title = get_post_field( 'post_title', $id, 'raw' );
		$this->assertStringNotContainsString( '<', $title );
		$this->assertStringContainsString( '&lt;details&gt;', $title );
		$this->assertStringNotContainsString( '&amp;amp;', $title, 'Not encoded twice.' );
	}

	public function test_a_bare_repost_of_a_strangers_markup_gets_no_live_tag_in_its_title(): void {
		$id = $this->entry(
			$this->account(),
			array(
				'content_html' => '',
				'kind'         => 'repost',
				'quoted'       => array(
					'author_name'  => 'Stranger',
					'content_html' => '<p>&lt;img src=x onerror=alert(1)&gt;</p>',
				),
			)
		);
		$this->assertStringNotContainsString( '<img', get_post_field( 'post_title', $id, 'raw' ) );
	}

	public function test_the_index_decides_when_two_saves_of_one_platform_id_overlap(): void {
		$account = $this->account();
		$first   = $this->entry( $account );
		$remote  = 'https://social.example/objects/race';
		// Another request registers the same platform id for the first entry between the check and the insert.
		$hook = static function () use ( $first, $remote ): void {
			Remote_Ids::register( $first, 'fedi', $remote );
		};
		add_action( 'save_post_' . Post_Type::NAME, $hook, 1 );
		$before = (int) wp_count_posts( Post_Type::NAME )->publish;
		$result = Archive_Api::insert(
			array(
				'account_id'     => $account,
				'network_key'    => 'fedi',
				'published_gmt'  => '2024-01-01T00:00:00Z',
				'remote_post_id' => $remote,
				'content_html'   => '<p>Late</p>',
			)
		);
		remove_action( 'save_post_' . Post_Type::NAME, $hook, 1 );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_duplicate', $result->get_error_code() );
		$this->assertSame( $first, $result->get_error_data()['existing_id'] ?? 0 );
		wp_cache_flush();
		$this->assertSame( $before, (int) wp_count_posts( Post_Type::NAME )->publish, 'The losing entry deleted itself.' );
	}

	public function test_the_index_rebuild_keeps_holders_and_drops_stale_rows(): void {
		$account = $this->account();
		$id      = $this->entry( $account );
		$remote  = (string) get_post_meta( $id, Entry::META_REMOTE_ID, true );
		update_post_meta( $id, Entry::META_REMOTE_ID, 'https://social.example/objects/changed' );
		Remote_Ids::rebuild();
		$this->assertSame( 0, Remote_Ids::find( 'fedi', $remote ) );
		$this->assertSame( $id, Remote_Ids::find( 'fedi', 'https://social.example/objects/changed' ) );
	}

	public function test_deleting_another_post_type_leaves_the_index_alone(): void {
		$id   = $this->entry( $this->account() );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_delete_post( $page, true );
		$this->assertSame( $id, Remote_Ids::find( 'fedi', (string) get_post_meta( $id, Entry::META_REMOTE_ID, true ) ) );
		wp_delete_post( $id, true );
		$this->assertSame( 0, Remote_Ids::find( 'fedi', 'https://social.example/objects/x' ) );
	}

	public function test_moving_an_account_moves_its_entries_and_counts(): void {
		$account = $this->account();
		$entries = array( $this->entry( $account ), $this->entry( $account ) );
		$other   = $this->workspace( 'Other project' );
		$this->assertTrue( Accounts::update( $account, array( 'workspace_id' => $other ) ) );
		foreach ( $entries as $id ) {
			clean_object_term_cache( $id, Post_Type::NAME );
			$this->assertTrue( has_term( $other, Taxonomies::WORKSPACE, $id ) );
		}
		$this->assertSame( 2, (int) get_term( $other, Taxonomies::WORKSPACE )->count );
	}

	public function test_a_server_typed_without_https_is_saved_as_https_and_http_is_refused(): void {
		$account = $this->account();
		$this->assertTrue(
			Accounts::set_connection(
				$account,
				array(
					'server'       => 'fedi.example',
					'access_token' => 't',
				)
			)
		);
		$this->assertSame( 'https://fedi.example', Accounts::connection( $account )['server'] ?? '' );
		$refused = Accounts::set_connection( $account, array( 'server' => 'http://fedi.example' ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'https://fedi.example', Accounts::connection( $account )['server'] ?? '', 'Nothing changed.' );
	}

	public function test_an_account_term_deleted_any_way_takes_its_connection_details(): void {
		$account = $this->account();
		Accounts::set_connection( $account, array( 'access_token' => 'secret-token' ) );
		$this->assertTrue( Accounts::has_connection( $account ) );
		wp_delete_term( $account, Taxonomies::ACCOUNT );
		$this->assertFalse( get_option( Secrets::option( Accounts::secret_name( $account ) ) ) );
		$this->assertFalse( Accounts::has_connection( $account ) );
	}

	public function test_an_account_no_longer_reads_its_secret_when_built(): void {
		$account = $this->account();
		Accounts::set_connection( $account, array( 'access_token' => 'secret-token' ) );
		$this->assertArrayNotHasKey( 'has_connection', Accounts::get( $account ) ?? array() );
	}

	public function test_protected_fields_cannot_be_written_as_custom_fields(): void {
		$id = $this->entry( $this->account() );
		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertTrue( is_protected_meta( Entry::META_REMOTE_ID, 'post' ) );
		$this->assertFalse( current_user_can( 'edit_post_meta', $id, Entry::META_REMOTE_ID ) );
		$this->assertFalse( current_user_can( 'add_post_meta', $id, Entry::META_AUDIENCE ) );
		$this->assertTrue( current_user_can( 'edit_post_meta', $id, Entry::META_LINK_URL ), 'Public fields stay editable for editors.' );
	}

	public function test_visitors_get_only_hashtags_of_published_entries_in_rest(): void {
		$account = $this->account();
		$this->entry( $account, array( 'content_html' => '<p>Open #sunshine</p>' ) );
		$this->entry(
			$account,
			array(
				'content_html' => '<p>Only for followers #secretplans</p>',
				'status'       => 'private',
			)
		);
		wp_set_current_user( 0 );
		$names = wp_list_pluck( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Taxonomies::HASHTAG ) )->get_data(), 'name' );
		$this->assertContains( 'sunshine', $names );
		$this->assertNotContains( 'secretplans', $names );
		wp_set_current_user( $this->user( 'administrator' ) );
		$names = wp_list_pluck( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Taxonomies::HASHTAG ) )->get_data(), 'name' );
		$this->assertContains( 'secretplans', $names );
	}

	public function test_a_hashtag_of_private_entries_only_is_not_found_by_its_id(): void {
		$account = $this->account();
		$this->entry( $account, array( 'content_html' => '<p>Open #daylight</p>' ) );
		$this->entry(
			$account,
			array(
				'content_html' => '<p>Only for followers #hiddenplans</p>',
				'status'       => 'private',
			)
		);
		$hidden = get_term_by( 'name', 'hiddenplans', Taxonomies::HASHTAG );
		$open   = get_term_by( 'name', 'daylight', Taxonomies::HASHTAG );
		$this->assertInstanceOf( WP_Term::class, $hidden );
		$this->assertInstanceOf( WP_Term::class, $open );
		$get = static fn( WP_Term $term ): WP_REST_Response => rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Taxonomies::HASHTAG . '/' . $term->term_id ) );

		wp_set_current_user( 0 );
		$this->assertSame( 404, $get( $hidden )->get_status() );
		$this->assertSame( 200, $get( $open )->get_status() );
		wp_set_current_user( $this->user( 'administrator' ) );
		$this->assertSame( 200, $get( $hidden )->get_status() );
	}
}
