<?php
/**
 * Pictures of entries: default alt text, and deleting an entry deleting only the copied pictures nothing else uses.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Media_Alt;
use Flaghoist\Log\Media_Cleanup;
use Flaghoist\Log\Networks;

/**
 * @covers \Flaghoist\Log\Media_Alt
 * @covers \Flaghoist\Log\Media_Cleanup
 */
class MediaTest extends Wall_TestCase {

	/**
	 * An image attachment (no file), marked as copied when asked.
	 *
	 * @param string $file   File name.
	 * @param string $copied Marker value, '' for an uploaded picture.
	 * @return int
	 */
	private function picture( string $file, string $copied = '' ): int {
		$id = self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => 'image/jpeg',
				'post_title'     => $file,
			)
		);
		if ( '' !== $copied ) {
			update_post_meta( $id, Entry::META_COPIED, $copied );
		}
		return $id;
	}

	public function test_every_picture_gets_alt_text_and_typed_alt_text_stays(): void {
		$kept  = $this->picture( 'flaghoist-kept.jpg' );
		$empty = $this->picture( 'flaghoist-empty.jpg' );
		$card  = $this->picture( 'flaghoist-card.jpg', 'card' );
		update_post_meta( $kept, Media_Alt::META, 'Typed by hand' );
		$entry = $this->entry(
			$this->account(),
			array(
				'media_ids' => array( $kept, $empty ),
				'link'      => array(
					'url'      => 'https://example.com/',
					'title'    => 'Example',
					'image_id' => $card,
				),
			)
		);

		$default = Media_Alt::default_text( $entry );
		$this->assertSame( sprintf( 'Image for post "%s" on Fediverse', get_post_field( 'post_title', $entry ) ), $default );
		$this->assertSame( 'Typed by hand', get_post_meta( $kept, Media_Alt::META, true ) );
		$this->assertSame( $default, get_post_meta( $empty, Media_Alt::META, true ), 'The archive API fills it on insert.' );
		$this->assertSame( $default, get_post_meta( $card, Media_Alt::META, true ) );
		$this->assertEqualsCanonicalizing( array( $kept, $empty, $card ), Media_Alt::attachment_ids( $entry ) );

		delete_post_meta( $empty, Media_Alt::META );
		$this->assertSame( array( $empty ), Media_Alt::ensure_for_post( $entry, true ) );
		$this->assertSame( '', get_post_meta( $empty, Media_Alt::META, true ), 'A dry run writes nothing.' );
		$fixed = Media_Alt::fix_all();
		$this->assertContains( $empty, $fixed['attachments'] );
		$this->assertGreaterThanOrEqual( 1, $fixed['posts'] );
		$this->assertSame( $default, get_post_meta( $empty, Media_Alt::META, true ) );
		$this->assertSame( array(), Media_Alt::ensure_for_post( $kept ), 'Not an entry.' );
	}

	public function test_deleting_an_entry_deletes_only_its_unused_copied_pictures(): void {
		$unused   = $this->picture( 'flaghoist-unused.jpg', 'card' );
		$imported = $this->picture( 'flaghoist-imported.jpg', 'import' );
		$shared   = $this->picture( 'flaghoist-shared.jpg', 'import' );
		$quoted   = $this->picture( 'flaghoist-quoted.jpg', 'card' );
		$uploaded = $this->picture( 'flaghoist-uploaded.jpg' );
		$icon     = $this->picture( 'flaghoist-icon.jpg', 'card' );
		$card     = $this->picture( 'flaghoist-linkcard.jpg', 'card' );
		$account  = $this->account();
		$this->assertTrue( Networks::set_icon_image( (int) Accounts::get( $account )['network_id'], $icon ) );
		$entry = $this->entry(
			$account,
			array(
				'media_ids' => array( $unused, $imported, $shared, $quoted, $uploaded, $icon ),
				'link'      => array(
					'url'      => 'https://example.com/',
					'title'    => 'Example',
					'image_id' => $card,
				),
			)
		);
		$this->entry( $account, array( 'media_ids' => array( $shared ) ) );
		$this->entry(
			$account,
			array(
				'reference_url' => 'https://example.social/@jane/1',
				'quoted'        => array(
					'author_name'  => 'Jane',
					'content_html' => '<p>Hi</p>',
					'image_ids'    => array( $quoted ),
				),
			)
		);
		$all = array( $unused, $imported, $shared, $quoted, $uploaded, $icon, $card );

		wp_trash_post( $entry );
		foreach ( $all as $id ) {
			$this->assertInstanceOf( WP_Post::class, get_post( $id ), 'The Trash deletes nothing.' );
		}

		wp_delete_post( $entry, true );
		foreach ( array( $unused, $imported, $card ) as $id ) {
			$this->assertNull( get_post( $id ), "Copied picture $id, used by nothing else, is deleted." );
		}
		$this->assertInstanceOf( WP_Post::class, get_post( $shared ), 'Another entry shows it.' );
		$this->assertInstanceOf( WP_Post::class, get_post( $quoted ), 'Another entry\'s quoted copy shows it.' );
		$this->assertInstanceOf( WP_Post::class, get_post( $uploaded ), 'Not copied by the wall.' );
		$this->assertInstanceOf( WP_Post::class, get_post( $icon ), 'A network icon.' );
	}

	public function test_filters_can_keep_the_pictures(): void {
		$account = $this->account();
		$first   = $this->picture( 'flaghoist-filter-one.jpg', 'card' );
		$second  = $this->picture( 'flaghoist-filter-two.jpg', 'card' );

		add_filter( 'flaghoist_log_delete_unused_pictures', '__return_false' );
		wp_delete_post( $this->entry( $account, array( 'media_ids' => array( $first ) ) ), true );
		remove_filter( 'flaghoist_log_delete_unused_pictures', '__return_false' );
		$this->assertInstanceOf( WP_Post::class, get_post( $first ) );

		$keep = static fn( bool $in_use, int $attachment_id ): bool => $in_use || $attachment_id === $second;
		add_filter( 'flaghoist_log_picture_in_use', $keep, 10, 2 );
		wp_delete_post( $this->entry( $account, array( 'media_ids' => array( $first, $second ) ) ), true );
		remove_filter( 'flaghoist_log_picture_in_use', $keep, 10 );
		$this->assertNull( get_post( $first ) );
		$this->assertInstanceOf( WP_Post::class, get_post( $second ) );
	}

	public function test_in_use_matches_the_exact_id_only(): void {
		$picture = $this->picture( 'flaghoist-exact.jpg', 'card' );
		$other   = $this->entry( $this->account() );

		update_post_meta( $other, Entry::META_MEDIA_IDS, '[' . ( $picture * 10 + 1 ) . ',' . ( $picture + 100000 ) . ']' );
		$this->assertFalse( Media_Cleanup::in_use( $picture ), 'A longer number is another picture.' );
		update_post_meta( $other, Entry::META_MEDIA_IDS, '["' . $picture . '"]' );
		$this->assertTrue( Media_Cleanup::in_use( $picture ), 'A list of strings counts too.' );
		delete_post_meta( $other, Entry::META_MEDIA_IDS );
		$this->assertFalse( Media_Cleanup::in_use( $picture ) );

		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<!-- wp:image {"id":' . $picture . '} --><figure class="wp-block-image"><img src="https://example.com/x.jpg" class="wp-image-' . $picture . '"/></figure><!-- /wp:image -->',
			)
		);
		$this->assertTrue( Media_Cleanup::in_use( $picture ), 'An image block shows it.' );
		$this->assertFalse( Media_Cleanup::in_use( $picture, $page ), 'The post being deleted does not count.' );
		wp_update_post(
			array(
				'ID'           => $page,
				'post_content' => '<p>Nothing</p>',
			)
		);

		update_post_meta( $page, '_thumbnail_id', $picture );
		$this->assertTrue( Media_Cleanup::in_use( $picture ), 'A featured image.' );
		delete_post_meta( $page, '_thumbnail_id' );
		$this->assertFalse( Media_Cleanup::in_use( $picture ) );
		$this->assertFalse( Media_Cleanup::is_copied( $this->picture( 'flaghoist-mine.jpg' ) ) );
		$this->assertTrue( Media_Cleanup::is_copied( $picture ) );
	}
}
