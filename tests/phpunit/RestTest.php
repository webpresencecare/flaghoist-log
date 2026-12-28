<?php
/**
 * The admin's REST routes: who may use them, what they accept, what they never answer (connection details), and Log
 * existing post (nothing saved before the save step).
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Link_Preview;
use Flaghoist\Log\Networks;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Rest;
use Flaghoist\Log\Settings;
use Flaghoist\Log\Workspaces;

/**
 * @covers \Flaghoist\Log\Rest
 * @covers \Flaghoist\Log\Log_Post
 */
class RestTest extends Wall_TestCase {

	public function set_up(): void {
		parent::set_up();
		// A fresh server, so the routes and the entry field are registered for this test.
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Sends a request to one of the plugin's routes.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route, without the namespace.
	 * @param array<string, mixed> $body   JSON body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . Rest::REST_NAMESPACE . '/' . ltrim( $route, '/' ) );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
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

	public function test_visitors_subscribers_and_editors_are_refused_administrators_allowed(): void {
		$routes = array(
			array( 'GET', 'networks', array() ),
			array( 'GET', 'accounts', array() ),
			array( 'GET', 'projects', array() ),
			array( 'GET', 'settings', array() ),
			array(
				'POST',
				'networks',
				array(
					'network_key' => 'mast',
					'label'       => 'Mastodon',
				),
			),
			array( 'POST', 'projects', array( 'name' => 'Refused' ) ),
			array( 'POST', 'log/read', array( 'account_id' => 1 ) ),
			array( 'POST', 'link-card', array( 'url' => 'https://example.com/' ) ),
		);
		wp_set_current_user( 0 );
		foreach ( $routes as list( $method, $route, $body ) ) {
			$this->assertSame( 401, $this->call( $method, $route, $body )->get_status(), "Visitor, {$method} {$route}." );
		}
		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			wp_set_current_user( $this->user( $role ) );
			foreach ( $routes as list( $method, $route, $body ) ) {
				$this->assertSame( 403, $this->call( $method, $route, $body )->get_status(), "{$role}, {$method} {$route}." );
			}
		}
		$this->assertNull( Networks::get_by_key( 'mast' ), 'Nothing was created by a refused request.' );

		wp_set_current_user( $this->user( 'administrator' ) );
		foreach ( array( 'networks', 'accounts', 'projects', 'settings' ) as $route ) {
			$this->assertSame( 200, $this->call( 'GET', $route )->get_status(), "Administrator, GET {$route}." );
		}
	}

	public function test_networks_are_created_changed_and_deleted(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$created = $this->call(
			'POST',
			'networks',
			array(
				'network_key'   => 'bsky',
				'label'         => 'Bluesky',
				'publisher'     => 'bluesky',
				'handle_style'  => 'simple',
				'url_template'  => 'https://bsky.app/profile/{handle}',
				'content_style' => 'short_text',
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$network = $created->get_data();
		$this->assertSame( 'bsky', $network['network_key'] );
		$this->assertSame( 'https://bsky.app/profile/{handle}', $network['url_template'] );
		$this->assertSame( 0, $network['account_count'] );

		$this->assertSame(
			409,
			$this->call(
				'POST',
				'networks',
				array(
					'network_key' => 'bsky',
					'label'       => 'Again',
				)
			)->get_status(),
			'Keys are unique.'
		);
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'networks',
				array(
					'network_key' => 'Not a key!',
					'label'       => 'Bad',
				)
			)->get_status(),
			'Keys are checked by the schema.'
		);
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'networks',
				array(
					'network_key' => 'x',
					'label'       => 'X',
					'publisher'   => 'myspace',
				)
			)->get_status(),
			'Protocols are a fixed list.'
		);

		$changed = $this->call( 'POST', 'networks/' . $network['id'], array( 'label' => 'Bluesky social' ) );
		$this->assertSame( 200, $changed->get_status() );
		$this->assertSame( 'Bluesky social', $changed->get_data()['label'] );
		$this->assertSame( 'bluesky', $changed->get_data()['publisher'], 'Fields not given are kept.' );

		$document = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->assertSame( 400, $this->call( 'POST', 'networks/' . $network['id'], array( 'icon_image' => $document ) )->get_status(), 'The icon must be an image.' );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$icon  = $this->call( 'POST', 'networks/' . $network['id'], array( 'icon_image' => $image ) );
		$this->assertSame( $image, $icon->get_data()['icon_image'] );
		$this->assertNotSame( '', $icon->get_data()['icon_image_url'] );
		$this->assertSame( 0, $this->call( 'POST', 'networks/' . $network['id'], array( 'icon_image' => 0 ) )->get_data()['icon_image'], '0 removes it.' );

		$this->account( array( 'network_id' => $network['id'] ) );
		$refused = $this->call( 'DELETE', 'networks/' . $network['id'] );
		$this->assertSame( 409, $refused->get_status(), 'A network with accounts stays.' );
		$this->assertSame( 'flaghoist_log_network_in_use', $this->code( $refused ) );

		$empty = $this->network( array( 'network_key' => 'empty' ) );
		$this->assertSame( 200, $this->call( 'DELETE', 'networks/' . $empty )->get_status() );
		$this->assertNull( Networks::get( $empty ) );
		$this->assertSame( 404, $this->call( 'POST', 'networks/' . $empty, array( 'label' => 'Gone' ) )->get_status() );
	}

	public function test_accounts_are_created_changed_retired_and_deleted(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$network = $this->network();
		$project = $this->workspace( 'Brand' );
		$created = $this->call(
			'POST',
			'accounts',
			array(
				'label'        => 'Me',
				'network_id'   => $network,
				'workspace_id' => $project,
				'handle'       => '@me@social.example',
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$account = $created->get_data();
		$this->assertSame( 'me@social.example', $account['handle'], 'The leading @ goes.' );
		$this->assertFalse( $account['retired'] );
		$this->assertSame( array(), $account['connection_fields'] );

		$this->assertSame(
			404,
			$this->call(
				'POST',
				'accounts',
				array(
					'label'      => 'No network',
					'network_id' => 999999,
				)
			)->get_status()
		);
		$this->assertSame( 400, $this->call( 'POST', 'accounts', array( 'label' => 'No network' ) )->get_status(), 'network_id is required.' );

		$changed = $this->call(
			'POST',
			'accounts/' . $account['id'],
			array(
				'label'        => 'Me again',
				'workspace_id' => 0,
			)
		);
		$this->assertSame( 200, $changed->get_status() );
		$this->assertSame( 'Me again', $changed->get_data()['label'] );
		$this->assertSame( 0, $changed->get_data()['workspace_id'] );

		$this->assertTrue( $this->call( 'POST', 'accounts/' . $account['id'] . '/retired', array( 'retired' => true ) )->get_data()['retired'] );
		$this->assertFalse( $this->call( 'POST', 'accounts/' . $account['id'] . '/retired', array( 'retired' => false ) )->get_data()['retired'] );

		$this->entry( $account['id'] );
		$refused = $this->call( 'DELETE', 'accounts/' . $account['id'] );
		$this->assertSame( 409, $refused->get_status(), 'An account with entries is retired, not deleted.' );
		$this->assertNotNull( Accounts::get( $account['id'] ) );

		$other = $this->account( array( 'network_id' => $network ) );
		$this->assertSame( 200, $this->call( 'DELETE', 'accounts/' . $other )->get_status() );
		$this->assertNull( Accounts::get( $other ) );
	}

	public function test_connection_details_are_write_only(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$account = $this->account();
		$token   = 'secret-token-' . wp_generate_password( 12, false );
		$saved   = $this->call(
			'POST',
			'accounts/' . $account . '/connection',
			array(
				'server'       => 'https://social.example',
				'access_token' => $token,
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( array( 'server', 'access_token' ), $saved->get_data()['connection_fields'] );
		$this->assertTrue( $saved->get_data()['has_connection'] );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $saved->get_data() ), 'The token is never answered.' );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $this->call( 'GET', 'accounts' )->get_data() ) );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $this->call( 'POST', 'accounts/' . $account, array( 'label' => 'Renamed' ) )->get_data() ) );
		$this->assertSame( $token, Accounts::connection( $account )['access_token'], 'It is kept for reading.' );

		$cleared = $this->call( 'POST', 'accounts/' . $account . '/connection', array( 'server' => '' ) );
		$this->assertSame( array( 'access_token' ), $cleared->get_data()['connection_fields'], 'An empty value removes that field only.' );

		$this->assertSame( array(), $this->call( 'DELETE', 'accounts/' . $account . '/connection' )->get_data()['connection_fields'] );
		$this->assertFalse( Accounts::has_connection( $account ) );
	}

	public function test_projects_are_created_changed_and_deleted(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$created = $this->call(
			'POST',
			'projects',
			array(
				'name'  => 'Garden Club',
				'color' => '#2271b1',
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$project = $created->get_data();
		$this->assertSame( 'garden-club', $project['slug'] );
		$this->assertSame( '#2271b1', $project['color'] );

		$this->assertSame(
			400,
			$this->call(
				'POST',
				'projects',
				array(
					'name'  => 'Bad',
					'color' => 'red',
				)
			)->get_status()
		);
		$this->assertSame( '', $this->call( 'POST', 'projects/' . $project['id'], array( 'color' => '' ) )->get_data()['color'], 'Empty removes the colour.' );

		$this->account( array( 'workspace_id' => $project['id'] ) );
		$this->assertSame( 409, $this->call( 'DELETE', 'projects/' . $project['id'] )->get_status(), 'A project with accounts stays.' );
		$empty = $this->workspace( 'Empty' );
		$this->assertSame( 200, $this->call( 'DELETE', 'projects/' . $empty )->get_status() );
		$this->assertNull( Workspaces::get( $empty ) );
	}

	public function test_settings_are_saved_checked_and_warn_about_pages(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$saved = $this->call(
			'POST',
			'settings',
			array(
				'wall_slug'     => 'updates',
				'wall_location' => 'main',
				'hidden_kinds'  => array( 'reaction' ),
				'bases'         => array( 'hashtag' => 'tag-archive' ),
				'delete_data'   => true,
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$values = Settings::values();
		$this->assertSame( 'updates', $values['wall_slug'] );
		$this->assertSame( 'main', $values['wall_location'] );
		$this->assertSame( array( 'reaction' ), $values['hidden_kinds'] );
		$this->assertSame( 'tag-archive', $values['bases']['hashtag'] );
		$this->assertSame( 'network', $values['bases']['network'], 'Words not given are kept.' );
		$this->assertTrue( $values['delete_data'] );
		$this->assertSame( array(), $saved->get_data()['warnings'] );

		$reserved = $this->call( 'POST', 'settings', array( 'wall_slug' => 'feed' ) );
		$this->assertSame( 400, $reserved->get_status(), 'A word WordPress uses is refused.' );
		$this->assertSame( 400, $this->call( 'POST', 'settings', array( 'bases' => array( 'kind' => 'updates' ) ) )->get_status(), 'A word used twice is refused.' );
		$this->assertSame( 400, $this->call( 'POST', 'settings', array( 'hidden_kinds' => array( 'nonsense' ) ) )->get_status() );
		$this->assertSame( 'updates', Settings::values()['wall_slug'], 'A refused save changes nothing.' );

		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'diary',
				'post_status' => 'publish',
				'post_title'  => 'Diary',
			)
		);
		$warned = $this->call( 'POST', 'settings', array( 'bases' => array( 'language' => 'diary' ) ) );
		$this->assertSame( 200, $warned->get_status(), 'A word a page uses is saved, with a warning.' );
		$this->assertCount( 1, $warned->get_data()['warnings'] );
	}

	public function test_network_settings_for_network_administrators_when_network_wide(): void {
		wp_set_current_user( $this->user( 'administrator', true ) );
		$this->assertSame( 404, $this->call( 'GET', 'network-settings' )->get_status(), 'Not network-wide: no network settings.' );

		$this->activate_for_network();
		$saved = $this->call( 'POST', 'network-settings', array( 'delete_data' => true ) );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( array( 'delete_data' => true ), $saved->get_data() );
		$this->assertTrue( Settings::network_values()['delete_data'] );

		wp_set_current_user( $this->user( 'administrator' ) );
		$this->assertSame( 403, $this->call( 'GET', 'network-settings' )->get_status(), 'A site administrator is not a network administrator.' );
	}

	public function test_log_existing_post_by_hand_saves_only_on_the_save_step(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$account = $this->account();
		$count   = static fn(): int => count(
			get_posts(
				array(
					'post_type'   => Post_Type::NAME,
					'post_status' => 'any',
					'fields'      => 'ids',
					'numberposts' => -1,
				)
			)
		);
		$before  = $count();

		$read = $this->call(
			'POST',
			'log/read',
			array(
				'account_id' => $account,
				'url'        => '',
				'relation'   => 'repost',
			)
		);
		$this->assertSame( 200, $read->get_status() );
		$draft = $read->get_data()['item'];
		$this->assertSame( $account, $draft['account_id'] );
		$this->assertSame( 'repost', $draft['kind'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/', $draft['published_local'] );
		$this->assertNotEmpty( $read->get_data()['notices'], 'A repost by hand says what to fill in.' );
		$this->assertSame( $before, $count(), 'Reading saves nothing.' );

		$this->assertSame( 400, $this->call( 'POST', 'log/read', array( 'account_id' => 999999 ) )->get_status(), 'An unknown account is refused.' );

		$empty = $this->call(
			'POST',
			'log/save',
			array(
				'account_id'      => $account,
				'published_local' => '2024-05-10T12:30:00',
				'kind'            => 'post',
				'text'            => '',
			)
		);
		$this->assertSame( 400, $empty->get_status() );
		$this->assertSame( 'flaghoist_log_empty', $this->code( $empty ) );
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'log/save',
				array(
					'account_id'      => $account,
					'published_local' => 'yesterday',
					'text'            => 'Hi',
				)
			)->get_status()
		);
		$this->assertSame( $before, $count(), 'A refused save leaves nothing behind.' );

		$saved = $this->call(
			'POST',
			'log/save',
			array(
				'account_id'      => $account,
				'published_local' => '2024-05-10T12:30:00',
				'kind'            => 'post',
				'text'            => 'Logged by hand #Flaghoist',
				'remote_post_id'  => 'https://social.example/objects/by-hand',
				'remote_post_url' => 'https://social.example/@me/by-hand',
				'hashtags'        => array( '#extra' ),
				'stats'           => array( 'likes' => 3 ),
			)
		);
		$this->assertSame( 201, $saved->get_status() );
		$id = $saved->get_data()['id'];
		$this->assertSame( Post_Type::NAME, get_post_type( $id ) );
		$this->assertSame( 'logged', Entry::origin( $id ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 'https://social.example/@me/by-hand', get_post_meta( $id, Entry::META_REMOTE_URL, true ) );
		$this->assertEqualsCanonicalizing( array( 'Flaghoist', 'extra' ), wp_get_object_terms( $id, 'flaghoist_log_hashtag', array( 'fields' => 'names' ) ) );
		$this->assertSame( $before + 1, $count() );

		$again = $this->call(
			'POST',
			'log/save',
			array(
				'account_id'      => $account,
				'published_local' => '2024-05-10T12:30:00',
				'text'            => 'The same post',
				'remote_post_id'  => 'https://social.example/objects/by-hand',
			)
		);
		$this->assertSame( 409, $again->get_status(), 'A post already on the wall is refused.' );
		$this->assertSame( $id, $again->get_data()['data']['existing_id'] );
		$this->assertSame( $before + 1, $count() );
	}

	public function test_refused_log_save_keeps_a_picture_another_entry_uses(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$account = $this->account();
		$shared  = 'https://social.example/media/shared.jpg';
		// A picture the timeline copied before, used by an older entry: sideload_image() hands it back again.
		$used = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_post_meta( $used, Entry::META_COPIED, 'card' );
		update_post_meta( $used, Link_Preview::META_SOURCE, sha1( $shared ) );
		$this->entry( $account, array( 'media_ids' => array( $used ) ) );
		delete_post_meta( $used, '_wp_attachment_image_alt' );

		$offline = static fn() => new WP_Error( 'http_request_failed', 'No network in the tests.' );
		add_filter( 'pre_http_request', $offline );
		$refused = $this->call(
			'POST',
			'log/save',
			array(
				'account_id'      => $account,
				'published_local' => '2024-05-10T12:30',
				'text'            => 'Quoting my own post',
				'images'          => array(
					array(
						'url'  => $shared,
						'alt'  => 'The shared picture',
						'keep' => true,
					),
					array(
						'url'  => 'https://social.example/media/gone.jpg',
						'alt'  => '',
						'keep' => true,
					),
				),
			)
		);
		remove_filter( 'pre_http_request', $offline );

		$this->assertSame( 422, $refused->get_status(), 'The second picture could not be copied.' );
		$this->assertSame( 'attachment', get_post_type( $used ), 'The older entry keeps its picture.' );
		$this->assertFileExists( (string) get_attached_file( $used ) );
		$this->assertSame( 'The shared picture', get_post_meta( $used, '_wp_attachment_image_alt', true ), 'A reused copy without alt text gets the one typed.' );
	}

	public function test_link_card_refuses_what_is_not_an_address(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$this->assertSame( 400, $this->call( 'POST', 'link-card', array( 'url' => 'javascript:alert(1)' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', 'link-card', array( 'url' => 'ftp://example.com/file' ) )->get_status(), 'Only web addresses.' );
	}
}
