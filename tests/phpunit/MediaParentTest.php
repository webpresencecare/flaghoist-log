<?php
/**
 * Copied pictures follow their entry's visibility: attached to the entry that shows them, kept out of the media REST
 * route for visitors unless their entry is public, detached when their entry is deleted, attached in bulk by the
 * command.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Entry;
use Flaghoist\Log\Media_Parent;

/**
 * @covers \Flaghoist\Log\Media_Parent
 */
class MediaParentTest extends Wall_TestCase {

	/**
	 * An image attachment (no file), marked as copied when asked.
	 *
	 * @param string $copied Marker value, '' for an uploaded picture.
	 * @param int    $parent_id Parent id.
	 * @return int
	 */
	private function picture( string $copied = 'import', int $parent_id = 0 ): int {
		$file = 'flaghoist-parent-' . wp_generate_password( 6, false ) . '.jpg';
		$id   = self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => 'image/jpeg',
				'post_title'     => $file,
				'post_parent'    => $parent_id,
			)
		);
		if ( '' !== $copied ) {
			update_post_meta( $id, Entry::META_COPIED, $copied );
		}
		return $id;
	}

	/**
	 * The parent of an attachment, read from the database.
	 *
	 * @param int $id Attachment id.
	 * @return int
	 */
	private function parent_of( int $id ): int {
		clean_post_cache( $id );
		return (int) get_post_field( 'post_parent', $id );
	}

	/**
	 * Ids the media REST collection gives the current user.
	 *
	 * @return list<int>
	 */
	private function listed(): array {
		$request = new WP_REST_Request( 'GET', '/wp/v2/media' );
		$request->set_param( 'per_page', 100 );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		return array_map( 'intval', wp_list_pluck( $response->get_data(), 'id' ) );
	}

	/**
	 * Status of the single media route for the current user.
	 *
	 * @param int $id Attachment id.
	 * @return int
	 */
	private function single( int $id ): int {
		return rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $id ) )->get_status();
	}

	public function test_copied_pictures_are_attached_to_the_entry_that_shows_them(): void {
		$media     = $this->picture();
		$card      = $this->picture( 'card' );
		$quoted    = $this->picture( 'card' );
		$uploaded  = $this->picture( '' );
		$page      = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$elsewhere = $this->picture( 'import', $page );
		$entry     = $this->entry(
			$this->account(),
			array(
				'media_ids'     => array( $media, $uploaded, $elsewhere ),
				'link'          => array(
					'url'      => 'https://example.com/',
					'title'    => 'Example',
					'image_id' => $card,
				),
				'reference_url' => 'https://social.example/@jane/1',
				'quoted'        => array(
					'author_name'  => 'Jane',
					'content_html' => '<p>Hi</p>',
					'image_ids'    => array( $quoted ),
				),
			)
		);

		$this->assertSame( $entry, $this->parent_of( $media ) );
		$this->assertSame( $entry, $this->parent_of( $card ), 'The link card picture.' );
		$this->assertSame( $entry, $this->parent_of( $quoted ), 'The quoted post\'s picture.' );
		$this->assertSame( 0, $this->parent_of( $uploaded ), 'A picture the wall did not copy is left alone.' );
		$this->assertSame( $page, $this->parent_of( $elsewhere ), 'A picture already attached keeps its parent.' );

		$second = $this->entry( $this->account(), array( 'media_ids' => array( $media ) ) );
		$this->assertNotSame( $second, $this->parent_of( $media ), 'A shared picture stays with the first entry.' );
	}

	public function test_a_private_entrys_picture_is_not_in_the_media_route_for_visitors(): void {
		$account   = $this->account();
		$public    = $this->picture();
		$private   = $this->picture();
		$password  = $this->picture();
		$orphan    = $this->picture();
		$uploaded  = $this->picture( '' );
		$protected = $this->entry( $account, array( 'media_ids' => array( $password ) ) );
		$this->entry( $account, array( 'media_ids' => array( $public ) ) );
		$this->entry(
			$account,
			array(
				'media_ids' => array( $private ),
				'status'    => 'private',
			)
		);
		wp_update_post(
			array(
				'ID'            => $protected,
				'post_password' => 'secret',
			)
		);

		wp_set_current_user( 0 );
		$listed = $this->listed();
		$this->assertContains( $public, $listed, 'A published entry\'s picture is public.' );
		$this->assertContains( $uploaded, $listed, 'The site\'s own uploads are not touched.' );
		$this->assertNotContains( $private, $listed, 'A private entry\'s picture is not listed to visitors.' );
		$this->assertNotContains( $password, $listed, 'Nor a password-protected entry\'s.' );
		$this->assertNotContains( $orphan, $listed, 'Nor a copied picture no published entry holds.' );
		$this->assertSame( 200, $this->single( $public ) );
		$this->assertContains( $this->single( $private ), array( 401, 403, 404 ), 'Nor given by its id.' );
		$this->assertSame( 404, $this->single( $password ) );
		$this->assertSame( 404, $this->single( $orphan ) );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertNotContains( $private, $this->listed(), 'A logged-in subscriber is no different.' );

		wp_set_current_user( $this->user( 'administrator' ) );
		$listed = $this->listed();
		foreach ( array( $public, $private, $password, $orphan ) as $id ) {
			$this->assertContains( $id, $listed, 'Someone who can upload files sees every picture.' );
		}
	}

	public function test_deleting_a_reply_does_not_move_its_pictures_to_the_thread(): void {
		$account = $this->account();
		$shared  = $this->picture();
		$own     = $this->picture();
		$root    = $this->entry( $account );
		$reply   = $this->entry(
			$account,
			array(
				'parent_post_id' => $root,
				'media_ids'      => array( $shared, $own ),
				'published_gmt'  => '2024-03-15T10:20:00Z',
			)
		);
		$this->entry(
			$account,
			array(
				'media_ids' => array( $shared ),
				'status'    => 'private',
			)
		);
		$this->assertSame( $reply, $this->parent_of( $shared ) );

		wp_delete_post( $reply, true );
		$this->assertNull( get_post( $own ), 'A picture nothing else uses goes with its entry.' );
		$this->assertSame( 0, $this->parent_of( $shared ), 'A kept picture is detached, not moved to the thread\'s first post.' );
		wp_set_current_user( 0 );
		$this->assertNotContains( $shared, $this->listed() );
	}

	public function test_attach_all_attaches_pictures_copied_before_and_a_dry_run_changes_nothing(): void {
		$account = $this->account();
		$first   = $this->picture();
		$second  = $this->picture( 'card' );
		$alone   = $this->picture();
		$public  = $this->entry( $account, array( 'media_ids' => array( $first ) ) );
		$private = $this->entry(
			$account,
			array(
				'media_ids' => array( $second ),
				'status'    => 'private',
			)
		);
		// As before this version: copied, never attached.
		foreach ( array( $first, $second ) as $id ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_parent' => 0,
				)
			);
		}
		$this->assertSame( 0, $this->parent_of( $first ) );

		$dry = Media_Parent::attach_all( true );
		$this->assertEquals(
			array(
				$first  => $public,
				$second => $private,
			),
			$dry['attached'],
			'Each picture to the entry that shows it.'
		);
		$this->assertSame( 0, $this->parent_of( $first ), 'A dry run changes nothing.' );
		$this->assertGreaterThanOrEqual( 3, $dry['unattached'] );
		$this->assertGreaterThanOrEqual( $dry['unattached'], $dry['copied'] );

		$done = Media_Parent::attach_all();
		$this->assertEquals( $dry['attached'], $done['attached'] );
		$this->assertSame( $public, $this->parent_of( $first ) );
		$this->assertSame( $private, $this->parent_of( $second ) );
		$this->assertSame( 0, $this->parent_of( $alone ), 'No entry shows it: it stays as it is.' );
		$this->assertSame( array(), Media_Parent::attach_all()['attached'], 'A second run has nothing to do.' );
	}
}
