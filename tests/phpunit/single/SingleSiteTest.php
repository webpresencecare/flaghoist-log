<?php
/**
 * On a single site (phpunit-single.xml.dist): settings, an entry on the timeline, uninstall with and without the
 * opt-in.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Schema;
use Flaghoist\Log\Settings;
use Flaghoist\Log\Uninstall;

/**
 * Single site tests.
 */
class SingleSiteTest extends Wall_TestCase {

	public function test_settings_are_the_sites_own(): void {
		$this->assertFalse( is_multisite() );
		$this->assertFalse( Settings::network_wide() );
		Settings::update( array( 'wall_slug' => 'Social Posts' ) );
		$this->assertSame( 'social-posts', Settings::wall_slug() );
		$this->assertFalse( Settings::network_values()['delete_data'] );
	}

	public function test_an_entry_reaches_the_wall(): void {
		$id = $this->entry( $this->account() );
		$this->assertSame( Post_Type::NAME, get_post_type( $id ) );
		$this->assertTrue( Schema::table_exists() );
	}

	public function test_uninstall_keeps_everything_without_the_opt_in(): void {
		$id = $this->entry( $this->account() );
		Uninstall::run();
		$this->assertSame( Post_Type::NAME, get_post_type( $id ) );
	}

	public function test_uninstall_with_the_opt_in_removes_the_wall_only(): void {
		$id   = $this->entry( $this->account() );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		Settings::update( array( 'delete_data' => true ) );
		Uninstall::site();
		$this->assertNull( get_post( $id ) );
		$this->assertSame( 'page', get_post_type( $page ) );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}
}
