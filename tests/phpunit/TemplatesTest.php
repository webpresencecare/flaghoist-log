<?php
/**
 * The timeline's block templates and pattern, registered under the plugin's names, and the Query Loop scoping.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Taxonomies;
use Flaghoist\Log\Wall_Templates;

/**
 * @covers \Flaghoist\Log\Wall_Templates
 */
class TemplatesTest extends Wall_TestCase {

	public function test_templates_are_registered_with_the_new_names(): void {
		$registry = WP_Block_Templates_Registry::get_instance();
		$expected = array(
			'flaghoist-log//single-flaghoist_log_post',
			'flaghoist-log//archive-flaghoist_log_post',
			'flaghoist-log//taxonomy-flaghoist_log_network',
			'flaghoist-log//taxonomy-flaghoist_log_workspace',
			'flaghoist-log//taxonomy-flaghoist_log_kind',
			'flaghoist-log//taxonomy-flaghoist_log_hashtag',
			'flaghoist-log//taxonomy-flaghoist_log_language',
		);
		$this->assertSame( $expected, array_values( Wall_Templates::names() ) );
		foreach ( $expected as $name ) {
			$this->assertTrue( $registry->is_registered( $name ), $name );
			$template = $registry->get_registered( $name );
			$this->assertInstanceOf( WP_Block_Template::class, $template );
			$this->assertSame( 'flaghoist-log', $template->plugin );
			$this->assertStringNotContainsString( '{{', $template->content, $name . ': every token is filled in.' );
			$this->assertStringContainsString( '<!-- wp:template-part {"slug":"header"', $template->content );
		}
		$single = $registry->get_registered( 'flaghoist-log//single-flaghoist_log_post' );
		$this->assertSame( array( Post_Type::NAME ), $single->post_types );
		$this->assertStringContainsString( '<!-- wp:flaghoist-log/thread -->', $single->content );
		$this->assertStringContainsString( '"term":"flaghoist_log_workspace"', $single->content );
		$this->assertStringContainsString( '<!-- wp:flaghoist-log/also-posted-to /-->', $single->content );
	}

	public function test_archives_share_the_feed(): void {
		$archive = Wall_Templates::content( 'archive-' . Post_Type::NAME . '.html' );
		$this->assertStringContainsString( '<!-- wp:flaghoist-log/wall-filters -->', $archive );
		$this->assertStringContainsString( '"postType":"flaghoist_log_post"', $archive );
		$this->assertStringContainsString( '"inherit":true', $archive );
		$this->assertStringContainsString( 'flaghoist-log-entry', $archive );
		$this->assertStringContainsString( '"content":"Permalink","className":"flaghoist-log-permalink"', $archive );
		$this->assertStringContainsString( 'Nothing to show here yet.', $archive );
		$this->assertSame( $archive, Wall_Templates::content( 'taxonomy-wall.html' ) );
	}

	public function test_feed_pattern_is_registered(): void {
		$registry = WP_Block_Patterns_Registry::get_instance();
		$this->assertTrue( $registry->is_registered( 'flaghoist-log/wall-feed' ) );
		$pattern = $registry->get_registered( 'flaghoist-log/wall-feed' );
		$this->assertContains( 'query', $pattern['categories'] );
		$this->assertStringStartsWith( '<!-- wp:flaghoist-log/wall-filters -->', $pattern['content'] );
	}

	public function test_every_block_in_the_templates_is_registered(): void {
		$markup   = Wall_Templates::content( 'single-' . Post_Type::NAME . '.html' ) . Wall_Templates::content( 'parts/wall-feed.html' );
		$registry = WP_Block_Type_Registry::get_instance();
		$found    = 0;
		$scan     = new WP_Block_Processor( $markup );
		while ( $scan->next_block() ) {
			$name = (string) $scan->get_printable_block_type();
			if ( str_starts_with( $name, 'flaghoist-log/' ) ) {
				++$found;
				$this->assertTrue( $registry->is_registered( $name ), $name );
			}
		}
		$this->assertGreaterThan( 20, $found );
	}

	/**
	 * A Post Template block of a Query Loop.
	 *
	 * @param string $class_name Its class.
	 * @param string $post_type  The loop's post type.
	 * @return WP_Block
	 */
	private function post_template( string $class_name, string $post_type ): WP_Block {
		return new WP_Block(
			array(
				'blockName'    => 'core/post-template',
				'attrs'        => array( 'className' => $class_name ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			array( 'query' => array( 'postType' => $post_type ) )
		);
	}

	public function test_marked_query_loop_leaves_out_siblings(): void {
		$sibling = array(
			'taxonomy' => Taxonomies::FLAG,
			'field'    => 'slug',
			'terms'    => array( Taxonomies::FLAG_SIBLING ),
			'operator' => 'NOT IN',
		);

		$scoped = Wall_Templates::scope_archive_query( array( 'post_type' => Post_Type::NAME ), $this->post_template( 'big ' . Wall_Templates::DEFAULT_QUERY_CLASS, Post_Type::NAME ) );
		$this->assertSame( array( $sibling ), $scoped['tax_query'] );

		$existing = array(
			array(
				'taxonomy' => Taxonomies::KIND,
				'field'    => 'slug',
				'terms'    => array( 'post' ),
			),
		);
		$input    = array( 'tax_query' => $existing ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- test input, no query runs.
		$combined = Wall_Templates::scope_archive_query( $input, $this->post_template( Wall_Templates::DEFAULT_QUERY_CLASS, Post_Type::NAME ) );
		$this->assertSame(
			array(
				'relation' => 'AND',
				$existing,
				$sibling,
			),
			$combined['tax_query']
		);

		$plain = array( 'post_type' => Post_Type::NAME );
		$this->assertSame( $plain, Wall_Templates::scope_archive_query( $plain, $this->post_template( 'other-class', Post_Type::NAME ) ), 'Unmarked loops are left alone.' );
		$this->assertSame( $plain, Wall_Templates::scope_archive_query( $plain, $this->post_template( Wall_Templates::DEFAULT_QUERY_CLASS . '-not', Post_Type::NAME ) ) );
		$this->assertSame( $plain, Wall_Templates::scope_archive_query( $plain, $this->post_template( Wall_Templates::DEFAULT_QUERY_CLASS, 'post' ) ), 'Other post types are left alone.' );
	}
}
