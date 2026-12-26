<?php
/**
 * Link cards: Open Graph read with the HTML API, the picture copied with its marker and alt text, the transient cache
 * and its failure memory, the Wayback fallback. Every request is mocked.
 *
 * @package Flaghoist\Log
 */

use Flaghoist\Log\Entry;
use Flaghoist\Log\Link_Preview;
use Flaghoist\Log\Media_Alt;

/**
 * @covers \Flaghoist\Log\Link_Preview
 */
class LinkPreviewTest extends Wall_TestCase {

	/** A 1×1 PNG. */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

	/**
	 * Answers by address prefix.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $routes = array();

	/**
	 * Requests sent: { url, args }.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private array $requests = array();

	/**
	 * Attachments made by a test (their files are deleted afterwards).
	 *
	 * @var list<int>
	 */
	private array $attachments = array();

	public function set_up(): void {
		parent::set_up();
		$this->routes      = array();
		$this->requests    = array();
		$this->attachments = array();
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
		add_filter( 'flaghoist_log_wayback_interval', '__return_zero' );
	}

	public function tear_down(): void {
		foreach ( $this->attachments as $id ) {
			if ( get_post( $id ) ) {
				wp_delete_attachment( $id, true );
			}
		}
		remove_filter( 'pre_http_request', array( $this, 'answer' ), 10 );
		remove_filter( 'flaghoist_log_wayback_interval', '__return_zero' );
		parent::tear_down();
	}

	/**
	 * The mocked HTTP layer. A streamed download is written to its file, as the real one would be.
	 *
	 * @param false|array|WP_Error $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Address.
	 * @return array|WP_Error
	 */
	public function answer( $pre, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		// The safeguard against private and internal addresses runs after this filter: every request must ask for it.
		$this->assertTrue( $args['reject_unsafe_urls'] ?? false, $url );
		foreach ( $this->routes as $prefix => $response ) {
			if ( str_starts_with( $url, $prefix ) ) {
				if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
					file_put_contents( $args['filename'], $response['body'] );
					$response['filename'] = $args['filename'];
				}
				return $response;
			}
		}
		return new WP_Error( 'unexpected_request', $url );
	}

	private function response( string $body, int $code = 200, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function fixture( string $name ): string {
		return (string) file_get_contents( __DIR__ . '/fixtures/' . $name );
	}

	private function png(): array {
		return $this->response( (string) base64_decode( self::PNG ), 200, array( 'content-type' => 'image/png' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a test picture.
	}

	/**
	 * Requests sent to an address that starts with a prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return int
	 */
	private function sent_to( string $prefix ): int {
		return count( array_filter( $this->requests, static fn( array $request ): bool => str_starts_with( $request['url'], $prefix ) ) );
	}

	public function test_open_graph_read_with_odd_markup(): void {
		$this->assertSame(
			array(
				'title'       => 'Example & Sample\'s best pages',
				'description' => 'Unquoted',
				'image_url'   => '/images/card.png',
				'canonical'   => 'https://www.example.com/page',
			),
			Link_Preview::parse( $this->fixture( 'og-page.html' ) ),
			'Upper-case tags, unquoted and single-quoted attributes, entities, markup in content; comments and scripts ignored; the first og:image wins.'
		);
		$fallback = Link_Preview::parse( '<html><head><title>  Just a   title </title><link rel="image_src" href="https://cdn.example/i.png"></head></html>' );
		$this->assertSame( 'Just a title', $fallback['title'] );
		$this->assertSame( 'https://cdn.example/i.png', $fallback['image_url'] );
		$this->assertSame( '', Link_Preview::parse( '' )['title'] );
	}

	public function test_page_charset_is_honoured(): void {
		$this->assertStringContainsString( 'Café', Link_Preview::to_utf8( "<html><head><meta http-equiv=\"Content-Type\" content=\"text/html; charset=ISO-8859-1\"><title>Caf\xE9</title></head></html>", '' ) );
		$this->assertSame( 'Café', Link_Preview::to_utf8( "Caf\xE9", 'text/html; charset=iso-8859-1' ) );
		$this->assertSame( 'Café', Link_Preview::to_utf8( 'Café', '' ) );
	}

	public function test_card_picture_copied_with_marker_and_alt_text_and_remembered(): void {
		$this->routes = array(
			'https://www.example.com/page'            => $this->response( $this->fixture( 'og-page.html' ), 200, array( 'content-type' => 'text/html; charset=utf-8' ) ),
			'https://www.example.com/images/card.png' => $this->png(),
		);

		$card = Link_Preview::get( 'https://www.example.com/page#comments' );

		$this->assertIsArray( $card );
		$this->attachments[] = $card['image_id'];
		$this->assertSame( 'https://www.example.com/page', $card['url'] );
		$this->assertSame( 'https://www.example.com/page', $card['final_url'] );
		$this->assertSame( 'Example & Sample\'s best pages', $card['title'] );
		$this->assertSame( 'Unquoted', $card['description'] );
		$this->assertSame( 'live', $card['source'] );
		$this->assertGreaterThan( 0, $card['image_id'] );
		$this->assertTrue( wp_attachment_is_image( $card['image_id'] ) );
		$this->assertSame( 'card', get_post_meta( $card['image_id'], Entry::META_COPIED, true ) );
		$this->assertSame( 'Example & Sample\'s best pages', get_post_meta( $card['image_id'], Media_Alt::META, true ) );
		$this->assertSame( 'Flaghoist Log/' . FLAGHOIST_LOG_VERSION, $this->requests[0]['args']['user-agent'] );
		$this->assertSame( 0, $this->requests[0]['args']['redirection'], 'Redirects are followed by hand, each hop checked.' );

		$this->assertIsArray( get_transient( Link_Preview::cache_key( 'https://www.example.com/page' ) ) );
		$sent = count( $this->requests );
		$this->assertSame( $card, Link_Preview::get( 'https://www.example.com/page' ) );
		$this->assertSame( $card, Link_Preview::cached( 'https://www.example.com/page' ) );
		$this->assertCount( $sent, $this->requests, 'A remembered card sends nothing.' );
		$this->assertNull( Link_Preview::cached( 'https://www.example.com/other' ) );
	}

	public function test_failure_remembered_for_a_day(): void {
		$this->routes = array( 'https://dead.example/' => $this->response( 'Gone', 404 ) );

		$first = Link_Preview::get( 'https://dead.example/x' );
		$again = Link_Preview::get( 'https://dead.example/x' );

		$this->assertWPError( $first );
		$this->assertSame( 'flaghoist_log_link_preview_failed', $first->get_error_code() );
		$this->assertWPError( $again );
		$this->assertCount( 1, $this->requests, 'The failure is not retried at once.' );
		$this->assertNull( Link_Preview::cached( 'https://dead.example/x' ) );
		if ( ! wp_using_ext_object_cache() ) {
			$expires = (int) get_option( '_transient_timeout_' . Link_Preview::cache_key( 'https://dead.example/x' ) );
			$this->assertLessThanOrEqual( time() + DAY_IN_SECONDS, $expires );
			$this->assertGreaterThan( time() + DAY_IN_SECONDS - MINUTE_IN_SECONDS, $expires );
		}
		Link_Preview::get( 'https://dead.example/x', array( 'refresh' => true ) );
		$this->assertCount( 2, $this->requests, 'refresh fetches again.' );
	}

	public function test_wayback_fallback_for_an_old_link_after_a_live_failure(): void {
		$this->routes = array(
			'https://gone.example/page'              => $this->response( 'Not found', 404 ),
			'https://archive.org/wayback/available?' => $this->response( $this->fixture( 'wayback-available.json' ) ),
			'https://web.archive.org/web/20150530000000id_/https://gone.example/page' => $this->response( $this->fixture( 'wayback-page.html' ) ),
			'https://web.archive.org/web/20150530000000im_/https://gone.example/old.png' => $this->png(),
		);

		$this->assertWPError( Link_Preview::get( 'https://gone.example/page' ) );
		$this->assertSame( 0, $this->sent_to( 'https://archive.org/' ), 'No date given: no Wayback lookup.' );

		$card = Link_Preview::get( 'https://gone.example/page', array( 'as_of' => '2015-06-01' ) );

		$this->assertIsArray( $card, 'A failure that never tried the Wayback Machine does not block a call that offers it.' );
		$this->attachments[] = $card['image_id'];
		$this->assertSame( 'wayback', $card['source'] );
		$this->assertSame( 'Archived title', $card['title'] );
		$this->assertSame( 'As it was in 2015.', $card['description'] );
		$this->assertGreaterThan( 0, $card['image_id'] );
		$this->assertSame( 'card', get_post_meta( $card['image_id'], Entry::META_COPIED, true ) );
		$this->assertSame( 1, $this->sent_to( 'https://archive.org/wayback/available?url=' . rawurlencode( 'https://gone.example/page' ) . '&timestamp=20150601' ) );
		$this->assertSame( 1, $this->sent_to( 'https://web.archive.org/web/20150530000000im_/' ) );
	}

	public function test_short_link_reuses_the_card_of_the_page_it_leads_to(): void {
		$this->routes = array(
			'https://short.example/abc'               => $this->response( '', 301, array( 'location' => 'https://www.example.com/page' ) ),
			'https://www.example.com/page'            => $this->response( $this->fixture( 'og-page.html' ) ),
			'https://www.example.com/images/card.png' => $this->png(),
		);

		$page  = Link_Preview::get( 'https://www.example.com/page' );
		$short = Link_Preview::get( 'https://short.example/abc' );

		$this->assertIsArray( $page );
		$this->attachments[] = $page['image_id'];
		$this->assertIsArray( $short );
		$this->assertSame( 'https://short.example/abc', $short['url'] );
		$this->assertSame( 'https://www.example.com/page', $short['final_url'] );
		$this->assertSame( $page['image_id'], $short['image_id'] );
		$this->assertSame( 1, $this->sent_to( 'https://www.example.com/images/' ), 'The picture is copied once.' );
	}

	public function test_a_picture_is_copied_once_even_after_the_cache_is_gone(): void {
		$this->routes = array(
			'https://www.example.com/page'            => $this->response( $this->fixture( 'og-page.html' ) ),
			'https://www.example.com/images/card.png' => $this->png(),
		);
		$first        = Link_Preview::get( 'https://www.example.com/page' );
		$this->assertIsArray( $first );
		$this->attachments[] = $first['image_id'];
		$this->assertSame( sha1( 'https://www.example.com/images/card.png' ), get_post_meta( $first['image_id'], Link_Preview::META_SOURCE, true ) );
		$count = (int) wp_count_posts( 'attachment' )->inherit;

		Link_Preview::forget( 'https://www.example.com/page' );
		$second = Link_Preview::get( 'https://www.example.com/page' );

		$this->assertIsArray( $second );
		$this->assertSame( $first['image_id'], $second['image_id'] );
		$this->assertSame( 2, $this->sent_to( 'https://www.example.com/page' ), 'The page is fetched again.' );
		$this->assertSame( 1, $this->sent_to( 'https://www.example.com/images/' ), 'The picture is not downloaded again.' );
		wp_cache_delete( _count_posts_cache_key( 'attachment' ), 'counts' );
		$this->assertSame( $count, (int) wp_count_posts( 'attachment' )->inherit, 'No new attachment.' );

		delete_post_meta( $first['image_id'], Entry::META_COPIED );
		$this->assertSame( 0, Link_Preview::find_copy( 'https://www.example.com/images/card.png' ), 'Only pictures the wall copied are reused.' );
	}

	public function test_a_deleted_picture_is_no_longer_a_card(): void {
		$this->routes = array(
			'https://www.example.com/page'            => $this->response( $this->fixture( 'og-page.html' ) ),
			'https://www.example.com/images/card.png' => $this->png(),
		);
		$card         = Link_Preview::get( 'https://www.example.com/page' );
		$this->assertIsArray( $card );
		wp_delete_attachment( $card['image_id'], true );

		$this->assertNull( Link_Preview::cached( 'https://www.example.com/page' ) );
	}

	public function test_unsafe_addresses_are_refused(): void {
		$this->routes = array( 'https://hop.example/' => $this->response( '', 302, array( 'location' => 'javascript:alert(1)' ) ) );

		$invalid = Link_Preview::get( 'ftp://example.com/file' );
		$this->assertWPError( $invalid );
		$this->assertSame( 'flaghoist_log_link_preview_invalid', $invalid->get_error_code() );
		$this->assertSame( array(), $this->requests );

		$this->assertWPError( Link_Preview::get( 'https://hop.example/x' ) );
		$this->assertCount( 1, $this->requests, 'A redirect to another scheme is not followed.' );

		$this->assertSame( '', Link_Preview::absolute_url( 'data:image/png;base64,AAAA', 'https://example.com/' ) );
		$this->assertSame( 'https://example.com/a/x.png', Link_Preview::absolute_url( '../x.png', 'https://example.com/a/b/c' ) );
		$this->assertSame( 'https://cdn.example/p.png', Link_Preview::absolute_url( '//cdn.example/p.png', 'https://example.com/' ) );
		$this->assertWPError( Link_Preview::sideload_image( 'file:///etc/passwd', 'x' ) );
	}

	public function test_wayback_dates(): void {
		$this->assertSame( '20150601', Link_Preview::normalize_date( '2015-06-01' ) );
		$this->assertSame( '20150601', Link_Preview::normalize_date( '20150601' ) );
		$this->assertSame( '20150601', Link_Preview::normalize_date( 1433116800 ) );
		$this->assertSame( '', Link_Preview::normalize_date( '' ) );
	}
}
