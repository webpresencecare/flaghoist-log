<?php
/**
 * The entry's sidebar panels: the REST field is for site administrators in the edit context only, and a save that
 * would break something is refused whole before anything is written.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Entry;
use Flaghoist\Log\Entry_Editor;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Quoted;
use Flaghoist\Log\Remote_Ids;
use Flaghoist\Log\Taxonomies;

/**
 * @covers \Flaghoist\Log\Entry_Editor
 */
class EntryEditorTest extends Wall_TestCase {

	public function set_up(): void {
		parent::set_up();
		// A fresh server, so the entry field is registered for this test.
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Reads an entry through core's posts route.
	 *
	 * @param int    $post_id Entry id.
	 * @param string $context view or edit.
	 * @return WP_REST_Response
	 */
	private function read( int $post_id, string $context = 'edit' ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/wp/v2/' . Post_Type::NAME . '/' . $post_id );
		$request->set_param( 'context', $context );
		return rest_do_request( $request );
	}

	/**
	 * Saves an entry through core's posts route, as the block editor does.
	 *
	 * @param int                  $post_id Entry id.
	 * @param array<string, mixed> $body    JSON body.
	 * @return WP_REST_Response
	 */
	private function save( int $post_id, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Post_Type::NAME . '/' . $post_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * The field as the editor has it.
	 *
	 * @param int $post_id Entry id.
	 * @return array<string, mixed>
	 */
	private function field( int $post_id ): array {
		$data = $this->read( $post_id )->get_data();
		$this->assertIsArray( $data[ Entry_Editor::FIELD ] );
		return $data[ Entry_Editor::FIELD ];
	}

	public function test_field_is_for_administrators_in_the_edit_context_only(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$account = $this->account();
		$entry   = $this->entry( $account );

		$field = $this->field( $entry );
		$this->assertSame( $account, $field['account_id'] );
		$this->assertSame( 'post', $field['kind'] );
		$this->assertSame( get_post_meta( $entry, Entry::META_REMOTE_ID, true ), $field['remote_post_id'] );
		$this->assertSame( 'logged', $field['origin'] );
		$this->assertArrayNotHasKey( Entry_Editor::FIELD, $this->read( $entry, 'view' )->get_data(), 'Never in a public answer.' );

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertNull( $this->read( $entry )->get_data()[ Entry_Editor::FIELD ], 'Editors may edit the text, not where it was posted.' );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->read( $entry )->get_status() );
	}

	public function test_editor_sending_the_field_is_refused_whole(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$entry = $this->entry( $this->account() );
		$title = get_the_title( $entry );

		wp_set_current_user( $this->user( 'editor' ) );
		$refused = $this->save(
			$entry,
			array(
				'title'             => 'Changed by an editor',
				Entry_Editor::FIELD => array( 'remote_post_url' => 'https://example.com/elsewhere' ),
			)
		);
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( $title, get_the_title( $entry ), 'Nothing was saved.' );
	}

	public function test_platform_id_of_another_entry_refuses_the_whole_save(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$account = $this->account();
		$first   = $this->entry( $account );
		$second  = $this->entry( $account );
		$title   = get_the_title( $second );
		$taken   = (string) get_post_meta( $first, Entry::META_REMOTE_ID, true );

		$refused = $this->save(
			$second,
			array(
				'title'             => 'Changed title',
				Entry_Editor::FIELD => array_merge( $this->field( $second ), array( 'remote_post_id' => $taken ) ),
			)
		);
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'flaghoist_log_entry_invalid', $refused->get_data()['code'] );
		$this->assertStringContainsString( 'Nothing was saved.', $refused->get_data()['message'] );
		$this->assertSame( $title, get_the_title( $second ), 'The title was not saved either.' );
		$this->assertSame( $first, Remote_Ids::find( 'fedi', $taken ) );
	}

	public function test_a_thread_that_would_loop_is_refused(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$account = $this->account();
		$start   = $this->entry( $account );
		$reply   = $this->entry( $account );

		$ok = $this->save( $reply, array( Entry_Editor::FIELD => array( 'parent_id' => $start ) ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( $start, (int) get_post_field( 'post_parent', $reply ) );

		$loop = $this->save(
			$start,
			array(
				'title'             => 'Loop',
				Entry_Editor::FIELD => array( 'parent_id' => $reply ),
			)
		);
		$this->assertSame( 400, $loop->get_status() );
		$this->assertSame( 0, (int) get_post_field( 'post_parent', $start ) );
		$this->assertNotSame( 'Loop', get_the_title( $start ) );

		$this->assertSame( 400, $this->save( $start, array( Entry_Editor::FIELD => array( 'parent_id' => $start ) ) )->get_status(), 'Not itself.' );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( 400, $this->save( $start, array( Entry_Editor::FIELD => array( 'parent_id' => $page ) ) )->get_status(), 'Only wall entries.' );
		$this->assertFalse( Entry_Editor::valid_parent( $start, $reply ) );
		$this->assertTrue( Entry_Editor::valid_parent( $reply, $start ) );
	}

	public function test_the_parts_of_an_account_label_are_texts_of_their_own_for_translators(): void {
		$account = $this->account();
		$label   = static function () use ( $account ): string {
			$options = array_column( Entry_Editor::account_options(), 'label', 'value' );
			return (string) $options[ $account ];
		};
		$this->assertSame( 'Main project: Fediverse: Me on the Fediverse (@me@social.example)', $label() );

		// The same two English texts mean other things elsewhere: each meaning has its context.
		$formats = array(
			'project, network and account' => array( '%1$s: %2$s', '%1$s > %2$s' ),
			'account and handle'           => array( '%1$s (%2$s)', '%1$s [%2$s]' ),
		);
		add_filter(
			'gettext_with_context_flaghoist-log',
			static fn ( string $translation, string $text, string $context ): string => isset( $formats[ $context ] ) && $formats[ $context ][0] === $text ? $formats[ $context ][1] : $translation,
			10,
			3
		);
		$this->assertSame( 'Main project > Fediverse > Me on the Fediverse [@me@social.example]', $label() );
	}

	public function test_unknown_account_kind_address_and_date_are_refused(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$entry = $this->entry( $this->account() );
		foreach ( array(
			array( 'account_id' => 999999 ),
			array( 'kind' => 'nonsense' ),
			array( 'remote_post_url' => 'javascript:alert(1)' ),
			array( 'link' => array( 'url' => 'ftp://example.com/' ) ),
			array( 'quoted' => array( 'published' => 'yesterday' ) ),
		) as $value ) {
			$this->assertSame( 400, $this->save( $entry, array( Entry_Editor::FIELD => $value ) )->get_status(), (string) wp_json_encode( $value ) );
		}
		$this->assertSame( array(), Entry_Editor::problems( $entry, $this->field( $entry ) ), 'What the editor reads is valid.' );
	}

	public function test_a_valid_save_moves_the_entry_and_its_platform_id(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$entry   = $this->entry( $this->account() );
		$network = $this->network(
			array(
				'network_key' => 'bsky',
				'label'       => 'Bluesky',
				'publisher'   => 'bluesky',
			)
		);
		$other   = $this->account(
			array(
				'network_id'   => $network,
				'workspace_id' => $this->workspace( 'Other project' ),
				'label'        => 'Me on Bluesky',
			)
		);
		$value   = array_merge(
			$this->field( $entry ),
			array(
				'account_id'      => $other,
				'remote_post_id'  => 'at://did:plc:me/app.bsky.feed.post/1',
				'language'        => 'fr',
				'link'            => array(
					'url'         => 'https://example.com/article',
					'title'       => 'An article',
					'description' => 'About things',
					'image_id'    => 0,
				),
				'stats'           => array(
					'likes'   => 4,
					'reposts' => null,
					'replies' => 1,
				),
				'reference_url'   => 'https://example.com/original',
				'quoted'          => array(
					'author_name' => 'Jane Doe',
					'text'        => 'The original text',
					'published'   => '2024-03-01T10:00',
					'image_ids'   => array(),
					'link'        => array( 'url' => '' ),
				),
				'remote_post_url' => 'https://bsky.app/profile/me/post/1',
			)
		);
		$saved   = $this->save( $entry, array( Entry_Editor::FIELD => $value ) );
		$this->assertSame( 200, $saved->get_status() );

		$this->assertSame( $other, Taxonomies::account_id( $entry ) );
		$this->assertSame( 'bsky', get_post_meta( $entry, Entry::META_NETWORK_KEY, true ) );
		$this->assertTrue( has_term( $network, Taxonomies::NETWORK, $entry ), 'The network follows the account.' );
		$this->assertSame( $entry, Remote_Ids::find( 'bsky', 'at://did:plc:me/app.bsky.feed.post/1' ), 'The duplicate index follows.' );
		$this->assertSame( 'fr', Taxonomies::get_language( $entry ) );
		$this->assertSame( 'https://example.com/article', get_post_meta( $entry, Entry::META_LINK_URL, true ) );
		$this->assertSame(
			array(
				'likes'   => 4,
				'replies' => 1,
			),
			json_decode( (string) get_post_meta( $entry, Entry::META_STATS, true ), true )
		);

		$field = $this->field( $entry );
		$this->assertSame( 'Jane Doe', $field['quoted']['author_name'] );
		$this->assertSame( 'The original text', $field['quoted']['text'] );
		$this->assertSame( '2024-03-01T10:00:00', $field['quoted']['published'], 'Seconds are kept.' );

		$cleared = $this->save(
			$entry,
			array(
				Entry_Editor::FIELD => array_merge(
					$field,
					array(
						'language' => '',
						'link'     => array( 'url' => '' ),
					)
				),
			)
		);
		$this->assertSame( 200, $cleared->get_status() );
		$this->assertSame( '', Taxonomies::get_language( $entry ) );
		$this->assertSame( '', get_post_meta( $entry, Entry::META_LINK_URL, true ), 'An empty address removes the card.' );
	}

	public function test_editing_the_copy_keeps_its_paragraphs(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$entry = $this->entry( $this->account() );
		Quoted::write(
			$entry,
			array(
				'author_name'  => 'Jane Doe',
				'content_html' => '<!-- wp:paragraph --><p>First paragraph.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Second paragraph.</p><!-- /wp:paragraph -->',
			)
		);
		$field = $this->field( $entry );
		$this->assertStringContainsString( "First paragraph.\n\nSecond paragraph.", $field['quoted']['text'], 'A blank line between paragraphs.' );

		$field['quoted']['text'] = str_replace( 'Second', 'Other', $field['quoted']['text'] );
		$this->assertSame( 200, $this->save( $entry, array( Entry_Editor::FIELD => $field ) )->get_status() );
		$html = (string) Quoted::read( $entry )['content_html'];
		$this->assertSame( 2, substr_count( $html, '<p' ), 'Still two paragraphs.' );
		$this->assertStringNotContainsString( '<br', $html );
		$this->assertStringContainsString( 'Other paragraph.', $html );
	}

	public function test_reference_address_falls_back_to_the_copy_and_survives_a_save(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		$entry = $this->entry( $this->account() );
		Quoted::write(
			$entry,
			array(
				'url'          => 'https://social.example/@jane/1',
				'author_name'  => 'Jane Doe',
				'content_html' => '<!-- wp:paragraph --><p>Original.</p><!-- /wp:paragraph -->',
			)
		);
		delete_post_meta( $entry, Entry::META_REFERENCE_URL );
		$field = $this->field( $entry );
		$this->assertSame( 'https://social.example/@jane/1', $field['reference_url'] );

		$field['language'] = 'de';
		$this->assertSame( 200, $this->save( $entry, array( Entry_Editor::FIELD => $field ) )->get_status() );
		$this->assertSame( 'https://social.example/@jane/1', Quoted::read( $entry )['url'], 'An unrelated change keeps the address.' );
	}

	public function test_custom_fields_box_and_applies_filter(): void {
		$this->assertFalse( Entry_Editor::applies( null ) );
		$entry = $this->entry( $this->account() );
		$this->assertTrue( Entry_Editor::applies( get_post( $entry ) ) );
		add_filter( 'flaghoist_log_entry_editor_applies', '__return_false' );
		$this->assertFalse( Entry_Editor::applies( get_post( $entry ) ), 'A publisher can keep its unsent posts to itself.' );
		remove_filter( 'flaghoist_log_entry_editor_applies', '__return_false' );
	}
}
