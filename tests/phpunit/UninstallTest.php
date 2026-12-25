<?php
/**
 * Uninstall on a network: nothing without the opt-in; a site's opt-in covers that site only; the network's covers
 * every site. Copied pictures go unless something else uses them; uploads and other posts stay; secrets go.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Schema;
use Flaghoist\Log\Secrets;
use Flaghoist\Log\Settings;
use Flaghoist\Log\Uninstall;

/**
 * Uninstall tests.
 */
class UninstallTest extends Wall_TestCase {

	/**
	 * A picture, marked as copied or not.
	 *
	 * @param bool $copied Marked.
	 * @return int
	 */
	private function picture( bool $copied ): int {
		$id = self::factory()->attachment->create_object( 'picture-' . wp_generate_password( 6, false ) . '.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		if ( $copied ) {
			update_post_meta( $id, Entry::META_COPIED, 'card' );
		}
		return $id;
	}

	public function test_only_the_connection_details_go_without_the_opt_in(): void {
		$account = $this->account();
		$entry   = $this->entry( $account );
		$this->assertTrue( Accounts::set_connection( $account, array( 'access_token' => 'tok' ) ) );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Schema::install();
		$there = $this->account();
		$this->assertTrue( Accounts::set_connection( $there, array( 'app_password' => 'pass' ) ) );
		restore_current_blog();

		Uninstall::run();

		$this->assertSame( Post_Type::NAME, get_post_type( $entry ) );
		$this->assertIsArray( Accounts::get( $account ), 'The account stays, and asks for its details again.' );
		$this->assertFalse( get_option( Secrets::option( Accounts::secret_name( $account ) ) ), 'A credential never outlives the plugin.' );
		$this->assertFalse( Accounts::has_connection( $account ) );
		switch_to_blog( $site );
		$this->assertFalse( get_option( Secrets::option( Accounts::secret_name( $there ) ) ), 'On every site.' );
		$this->assertIsArray( Accounts::get( $there ) );
		restore_current_blog();
	}

	/**
	 * Whether a site's duplicate index can be read.
	 *
	 * @param int $site Site id.
	 * @return bool
	 */
	private function has_index_table( int $site ): bool {
		global $wpdb;
		$table    = $wpdb->get_blog_prefix( $site ) . 'flaghoist_log_remote_ids';
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( "SELECT 1 FROM `{$table}` LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a test's own table name.
		$found = '' === $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		return $found;
	}

	public function test_a_site_deleted_from_the_network_takes_its_duplicate_index_with_it(): void {
		$this->assertNotFalse( has_filter( 'wpmu_drop_tables', array( Schema::class, 'drop_with_site' ) ) );
		$other = self::factory()->blog->create();
		$site  = self::factory()->blog->create();
		foreach ( array( $other, $site ) as $blog ) {
			switch_to_blog( $blog );
			Schema::install();
			restore_current_blog();
			$this->assertTrue( $this->has_index_table( $blog ) );
		}

		$this->assertInstanceOf( WP_Site::class, wp_delete_site( $site ) );

		$this->assertFalse( $this->has_index_table( $site ) );
		$this->assertTrue( $this->has_index_table( $other ), 'Only the deleted site’s table.' );
		$this->assertTrue( $this->has_index_table( get_current_blog_id() ) );
	}

	public function test_a_sites_opt_in_covers_that_site_only(): void {
		$here = $this->entry( $this->account() );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Schema::install();
		$there = $this->entry( $this->account() );
		restore_current_blog();

		Settings::update( array( 'delete_data' => true ) );
		Uninstall::run();

		$this->assertNull( get_post( $here ) );
		switch_to_blog( $site );
		$this->assertSame( Post_Type::NAME, get_post_type( $there ), 'The other site did not opt in.' );
		restore_current_blog();
	}

	public function test_the_networks_opt_in_covers_every_site(): void {
		$this->activate_for_network();
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Schema::install();
		$there = $this->entry( $this->account() );
		restore_current_blog();

		Settings::update_network( array( 'delete_data' => true ) );
		Uninstall::run();

		switch_to_blog( $site );
		$this->assertNull( get_post( $there ) );
		restore_current_blog();
		$this->assertFalse( get_site_option( Settings::NETWORK_OPTION ) );
	}

	public function test_pictures_uploads_pages_and_secrets(): void {
		$account = $this->account();
		Accounts::set_connection( $account, array( 'access_token' => 'tok' ) );
		$this->assertTrue( Secrets::set( 'orphan-1', 'left without its account' ) );
		$copied = $this->picture( true );
		$shown  = $this->picture( true );
		$upload = $this->picture( false );
		$this->entry( $account, array( 'media_ids' => array( $copied, $shown, $upload ) ) );
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<!-- wp:image {"id":' . $shown . '} --><figure class="wp-block-image"><img class="wp-image-' . $shown . '"/></figure><!-- /wp:image -->',
			)
		);

		Settings::update( array( 'delete_data' => true ) );
		Uninstall::run();

		$this->assertNull( get_post( $copied ), 'A copied picture nothing else uses goes.' );
		$this->assertNotNull( get_post( $shown ), 'A copied picture a page shows stays.' );
		$this->assertNotNull( get_post( $upload ), 'The site’s own upload stays.' );
		$this->assertSame( 'page', get_post_type( $page ) );
		$this->assertFalse( get_option( Secrets::option( Accounts::secret_name( $account ) ) ) );
		$this->assertFalse( get_option( Secrets::option( 'orphan-1' ) ), 'Every secret of the site goes.' );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_the_object_cache_is_not_emptied_and_deleted_entries_are_forgotten(): void {
		$entry = $this->entry( $this->account() );
		$this->assertInstanceOf( WP_Post::class, get_post( $entry ) );
		wp_cache_set( 'kept', 'value', 'flaghoist-uninstall-test' );

		Settings::update( array( 'delete_data' => true ) );
		Uninstall::run();

		$this->assertSame( 'value', wp_cache_get( 'kept', 'flaghoist-uninstall-test' ), 'Other caches of the network stay.' );
		$this->assertNull( get_post( $entry ), 'The deleted entry is not served from the cache.' );
	}
}
