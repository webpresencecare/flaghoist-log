<?php
/**
 * The incoming route: who may use it (an Author, not a Contributor), how the receiving account is found, duplicates
 * (same account or another one), pictures (and their cleanup), kses, titles, the cross-post group and how a received
 * entry is drawn.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Blocks;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Incoming;
use Flaghoist\Log\Media_Alt;
use Flaghoist\Log\Rest;
use Flaghoist\Log\Taxonomies;

/**
 * @covers \Flaghoist\Log\Incoming
 */
class IncomingTest extends Wall_TestCase {

	public function set_up(): void {
		parent::set_up();
		// A fresh server, so the routes are registered for this test.
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Sends a request to the route.
	 *
	 * @param string               $method Method.
	 * @param array<string, mixed> $body   JSON body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . Rest::REST_NAMESPACE . '/incoming' );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * A sent post as Outbound sends it.
	 *
	 * @param array<string, mixed> $fields Fields to change.
	 * @return array<string, mixed>
	 */
	private function post( array $fields = array() ): array {
		return array_merge(
			array(
				'network_key'     => 'fedi',
				'handle'          => 'me@social.example',
				'content_html'    => '<!-- wp:paragraph --><p>Sent from elsewhere #Outbound</p><!-- /wp:paragraph -->',
				'published_gmt'   => '2026-11-01T09:30:00Z',
				'remote_post_id'  => 'https://social.example/objects/incoming-1',
				'remote_post_url' => 'https://social.example/@me/incoming-1',
				'group'           => 'outbound-writing.example-42',
			),
			$fields
		);
	}

	/**
	 * An image attachment (no file).
	 *
	 * @param string $file File name.
	 * @return int
	 */
	private function picture( string $file ): int {
		return self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => 'image/jpeg',
				'post_title'     => $file,
			)
		);
	}

	/**
	 * The error code of a response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return string
	 */
	private function code( WP_REST_Response $response ): string {
		$data = $response->get_data();
		return is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
	}

	public function test_visitors_and_contributors_are_refused(): void {
		$this->account();
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET' )->get_status() );
		$this->assertSame( 401, $this->call( 'POST', $this->post() )->get_status() );

		foreach ( array( 'subscriber', 'contributor' ) as $role ) {
			wp_set_current_user( $this->user( $role ) );
			$this->assertFalse( Incoming::can_receive(), "A {$role} may not publish or upload." );
			$this->assertSame( 403, $this->call( 'GET' )->get_status(), $role );
			$this->assertSame( 403, $this->call( 'POST', $this->post() )->get_status(), $role );
		}
		$this->assertSame( 0, flaghoist_log_find_post_by_remote( 'fedi', 'https://social.example/objects/incoming-1' ), 'Nothing was written by a refused request.' );
	}

	public function test_an_author_may_send_with_their_own_pictures_only(): void {
		$account = $this->account();
		$other   = $this->user( 'author' );
		wp_set_current_user( $other );
		$not_mine = $this->picture( 'flaghoist-not-mine.jpg' );

		$author = $this->user( 'author' );
		wp_set_current_user( $author );
		$this->assertTrue( Incoming::can_receive() );
		$this->assertSame( 200, $this->call( 'GET' )->get_status() );

		$refused = $this->call( 'POST', $this->post( array( 'media_ids' => array( $not_mine ) ) ) );
		$this->assertSame( 400, $refused->get_status(), 'Another user’s upload is refused.' );
		$this->assertSame( 'flaghoist_log_invalid_media', $this->code( $refused ) );

		$mine     = $this->picture( 'flaghoist-mine.jpg' );
		$response = $this->call( 'POST', $this->post( array( 'media_ids' => array( $mine ) ) ) );
		$this->assertSame( 201, $response->get_status() );
		$id = (int) $response->get_data()['id'];
		$this->assertSame( $account, Taxonomies::account_id( $id ) );
		$this->assertSame( array( $mine ), Entry::media_ids( $id ) );
	}

	public function test_get_gives_the_version_and_the_accounts_with_a_handle(): void {
		$this->account();
		$this->account(
			array(
				'label'  => 'No handle',
				'handle' => '',
			)
		);
		wp_set_current_user( $this->user( 'administrator' ) );
		$response = $this->call( 'GET' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( Incoming::API, $data['api'] );
		$this->assertSame( FLAGHOIST_LOG_VERSION, $data['version'] );
		$this->assertSame(
			array(
				array(
					'network_key' => 'fedi',
					'handle'      => 'me@social.example',
					'label'       => 'Me on the Fediverse',
					'retired'     => false,
				),
			),
			$data['accounts']
		);
	}

	public function test_a_post_lands_on_the_account_with_the_same_network_and_handle(): void {
		$account = $this->account();
		$this->account(
			array(
				'label'      => 'Same handle, other network',
				'network_id' => $this->network(
					array(
						'network_key' => 'other',
						'label'       => 'Other',
					)
				),
			)
		);
		wp_set_current_user( $this->user( 'administrator' ) );

		$response = $this->call( 'POST', $this->post( array( 'handle' => '@ME@Social.Example' ) ) );
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertFalse( $data['duplicate'] );
		$this->assertSame( get_permalink( $data['id'] ), $data['url'] );

		$id = (int) $data['id'];
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( $account, Taxonomies::account_id( $id ) );
		$this->assertSame( 'outbound', Entry::origin( $id ) );
		$this->assertTrue( Entry::is_archived( $id ) );
		$this->assertSame( 'outbound-writing.example-42', get_post_meta( $id, Entry::META_GROUP, true ) );
		$this->assertSame( 'https://social.example/@me/incoming-1', get_post_meta( $id, Entry::META_REMOTE_URL, true ) );
		$this->assertSame( '2026-11-01 09:30:00', get_post_field( 'post_date_gmt', $id ) );
		$this->assertSame( $id, flaghoist_log_find_post_by_remote( 'fedi', 'https://social.example/objects/incoming-1' ) );
		$this->assertSame( 'Sent with Flaghoist Outbound', Entry::origin_label( 'outbound' ) );
	}

	public function test_an_account_in_use_wins_over_a_retired_one(): void {
		$retired = $this->account( array( 'label' => 'Old one' ) );
		$this->assertTrue( Accounts::set_retired( $retired, true ) );
		$in_use = $this->account( array( 'label' => 'New one' ) );
		$found  = Incoming::find_account( 'fedi', 'me@social.example' );
		$this->assertIsArray( $found );
		$this->assertSame( $in_use, $found['id'] );

		$this->assertTrue( Accounts::set_retired( $in_use, true ) );
		$this->assertIsArray( Incoming::find_account( 'fedi', 'me@social.example' ), 'A retired account still receives when it is the only one.' );
	}

	public function test_no_matching_account_is_a_422_naming_network_and_handle(): void {
		$this->account();
		wp_set_current_user( $this->user( 'administrator' ) );
		$response = $this->call( 'POST', $this->post( array( 'handle' => 'someone@else.example' ) ) );
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'flaghoist_log_no_matching_account', $this->code( $response ) );
		$message = (string) $response->get_data()['message'];
		$this->assertStringContainsString( 'fedi', $message );
		$this->assertStringContainsString( '@someone@else.example', $message );
	}

	public function test_the_same_post_twice_answers_200_with_the_existing_entry(): void {
		$this->account();
		wp_set_current_user( $this->user( 'administrator' ) );
		$first = $this->call( 'POST', $this->post() );
		$this->assertSame( 201, $first->get_status() );

		$again = $this->call( 'POST', $this->post( array( 'content_html' => '<p>Changed</p>' ) ) );
		$this->assertSame( 200, $again->get_status() );
		$this->assertTrue( $again->get_data()['duplicate'] );
		$this->assertSame( $first->get_data()['id'], $again->get_data()['id'] );
		$this->assertStringNotContainsString( 'Changed', (string) get_post_field( 'post_content', $first->get_data()['id'] ), 'A duplicate changes nothing.' );
	}

	public function test_the_same_platform_id_on_another_account_is_a_409_never_a_duplicate(): void {
		$this->account();
		$this->account(
			array(
				'label'  => 'My other site',
				'handle' => 'other@social.example',
			)
		);
		wp_set_current_user( $this->user( 'administrator' ) );
		$first = $this->call( 'POST', $this->post( array( 'remote_post_id' => '1234' ) ) );
		$this->assertSame( 201, $first->get_status() );

		$clash = $this->call(
			'POST',
			$this->post(
				array(
					'handle'         => 'other@social.example',
					'remote_post_id' => '1234',
				)
			)
		);
		$this->assertSame( 409, $clash->get_status() );
		$this->assertSame( 'flaghoist_log_duplicate_other_account', $this->code( $clash ) );
		$this->assertArrayNotHasKey( 'id', (array) $clash->get_data(), 'The other account’s entry is not handed out.' );
	}

	public function test_a_database_failure_is_a_500_so_the_sender_tries_again(): void {
		global $wpdb;
		$this->account();
		wp_set_current_user( $this->user( 'administrator' ) );
		$break    = static function ( string $query ) use ( $wpdb ): string {
			return str_starts_with( $query, "INSERT INTO `{$wpdb->posts}`" ) ? 'SELECT * FROM flaghoist_log_no_such_table' : $query;
		};
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$response = $this->call( 'POST', $this->post() );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'db_insert_error', $this->code( $response ) );
	}

	public function test_pictures_of_a_received_post_go_when_it_is_deleted_for_good(): void {
		$this->account();
		$admin = $this->user( 'administrator' );
		wp_set_current_user( $admin );
		$uploaded = $this->picture( 'flaghoist-received.jpg' );
		$library  = $this->picture( 'flaghoist-library.jpg' );
		update_post_meta( $library, Entry::META_COPIED, 'card' );
		$attached = $this->picture( 'flaghoist-attached.jpg' );
		wp_update_post(
			array(
				'ID'          => $attached,
				'post_parent' => self::factory()->post->create(),
			)
		);

		$response = $this->call( 'POST', $this->post( array( 'media_ids' => array( $uploaded, $library, $attached ) ) ) );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'import', get_post_meta( $uploaded, Entry::META_COPIED, true ) );
		$this->assertSame( 'card', get_post_meta( $library, Entry::META_COPIED, true ), 'An existing mark is kept.' );
		$this->assertSame( '', get_post_meta( $attached, Entry::META_COPIED, true ), 'A picture attached to something else is never marked.' );

		$again = $this->call( 'POST', $this->post() );
		$this->assertSame( 200, $again->get_status() );

		wp_delete_post( (int) $response->get_data()['id'], true );
		$this->assertNull( get_post( $uploaded ), 'The received picture went with its entry.' );
		$this->assertNotNull( get_post( $attached ) );
	}

	public function test_a_received_entry_is_drawn_as_html_not_escaped(): void {
		$this->account();
		wp_set_current_user( $this->user( 'administrator' ) );
		$response = $this->call( 'POST', $this->post() );
		$this->assertSame( 201, $response->get_status() );
		$parts = Blocks::build_post_text( (int) $response->get_data()['id'] );
		$this->assertIsArray( $parts );
		$this->assertStringContainsString( '">Sent from elsewhere', $parts['inner'] );
		$this->assertStringStartsWith( '<p', $parts['inner'] );
		$this->assertStringNotContainsString( '&lt;p&gt;', $parts['inner'] );
	}

	public function test_pictures_must_be_attachments_of_this_site_the_user_may_edit(): void {
		$this->account();
		wp_set_current_user( $this->user( 'administrator' ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$not_media = $this->call( 'POST', $this->post( array( 'media_ids' => array( $page ) ) ) );
		$this->assertSame( 400, $not_media->get_status() );
		$this->assertSame( 'flaghoist_log_invalid_media', $this->code( $not_media ) );

		$missing = $this->call(
			'POST',
			$this->post(
				array(
					'link' => array(
						'url'      => 'https://example.com/',
						'image_id' => 999999,
					),
				)
			)
		);
		$this->assertSame( 400, $missing->get_status() );

		$locked = $this->picture( 'flaghoist-locked.jpg' );
		$deny   = static function ( array $caps, string $cap, int $user_id, array $args ) use ( $locked ): array {
			return 'edit_post' === $cap && isset( $args[0] ) && $locked === (int) $args[0] ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 4 );
		$refused = $this->call( 'POST', $this->post( array( 'media_ids' => array( $locked ) ) ) );
		remove_filter( 'map_meta_cap', $deny, 10 );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 0, flaghoist_log_find_post_by_remote( 'fedi', 'https://social.example/objects/incoming-1' ), 'Nothing was written.' );

		$first  = $this->picture( 'flaghoist-first.jpg' );
		$second = $this->picture( 'flaghoist-second.jpg' );
		$card   = $this->picture( 'flaghoist-card.jpg' );
		update_post_meta( $first, Media_Alt::META, 'Typed on the sending site' );
		$created = $this->call(
			'POST',
			$this->post(
				array(
					'media_ids' => array( $first, $second ),
					'link'      => array(
						'url'         => 'https://example.com/article',
						'title'       => 'An article',
						'description' => 'About things',
						'image_id'    => $card,
					),
				)
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$id = (int) $created->get_data()['id'];
		$this->assertSame( array( $first, $second ), Entry::media_ids( $id ) );
		$this->assertSame( $card, (int) get_post_meta( $id, Entry::META_LINK_IMAGE_ID, true ) );
		$this->assertSame( 'https://example.com/article', get_post_meta( $id, Entry::META_LINK_URL, true ) );
		$this->assertSame( 'Typed on the sending site', get_post_meta( $first, Media_Alt::META, true ), 'Alt text given is kept.' );
		$this->assertNotSame( '', get_post_meta( $second, Media_Alt::META, true ), 'An empty alt text gets the default.' );
	}

	public function test_content_passes_kses_and_status_is_publish_only(): void {
		$this->account();
		wp_set_current_user( $this->user( 'administrator' ) );
		$response = $this->call( 'POST', $this->post( array( 'content_html' => '<p>Safe<script>alert(1)</script><a href="https://example.com/" onclick="x()">link</a></p>' ) ) );
		$this->assertSame( 201, $response->get_status() );
		$content = (string) get_post_field( 'post_content', $response->get_data()['id'] );
		$this->assertStringNotContainsString( '<script', $content );
		$this->assertStringNotContainsString( 'onclick', $content );
		$this->assertStringContainsString( 'href="https://example.com/"', $content );

		$draft = $this->call(
			'POST',
			$this->post(
				array(
					'remote_post_id' => 'https://social.example/objects/incoming-2',
					'status'         => 'draft',
				)
			)
		);
		$this->assertSame( 400, $draft->get_status() );
		$this->assertSame( 'rest_invalid_param', $this->code( $draft ) );
	}

	public function test_required_fields_and_bad_dates_are_refused(): void {
		$this->account();
		wp_set_current_user( $this->user( 'administrator' ) );
		$item = $this->post();
		unset( $item['remote_post_id'] );
		$this->assertSame( 400, $this->call( 'POST', $item )->get_status(), 'remote_post_id is required.' );

		$bad = $this->call( 'POST', $this->post( array( 'published_gmt' => 'yesterday' ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'flaghoist_log_invalid_date', $this->code( $bad ) );
	}

	public function test_a_long_form_post_keeps_its_own_title(): void {
		$network = $this->network(
			array(
				'network_key'   => 'blog',
				'label'         => 'Blog',
				'publisher'     => 'wordpress',
				'handle_style'  => 'simple',
				'content_style' => 'long_form',
			)
		);
		$this->account(
			array(
				'label'      => 'My blog',
				'handle'     => 'me',
				'network_id' => $network,
			)
		);
		wp_set_current_user( $this->user( 'administrator' ) );
		$response = $this->call(
			'POST',
			$this->post(
				array(
					'network_key'    => 'blog',
					'handle'         => 'me',
					'title'          => "Why <details>\n beats   JavaScript",
					'remote_post_id' => 'https://blog.example/?p=7',
				)
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'Why &lt;details&gt; beats JavaScript', get_post_field( 'post_title', $response->get_data()['id'] ), 'Words that look like tags are kept, escaped; whitespace is one line.' );
	}
}
