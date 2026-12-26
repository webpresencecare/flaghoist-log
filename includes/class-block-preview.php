<?php
/**
 * What the editor shows inside the timeline's blocks: the real entries, rendered by the same code as the site.
 *
 * `GET /flaghoist-log/v1/block-preview?ids=1,2,3` (people who can edit log posts only) answers, for each entry,
 * the parts of every entry block (wrapper tag, classes, attributes, inner HTML: Blocks::build_*()), the values of the
 * bindings source and what the date and thread blocks need. One request serves every block of every entry a Query
 * Loop shows (src/blocks/shared/store.js gathers them). `GET /flaghoist-log/v1/block-preview/years` answers the year
 * index.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The editor's preview routes.
 */
final class Block_Preview {

	public const ROUTE_NAMESPACE = 'flaghoist-log/v1';

	/** Most entries per request. */
	public const MAX_IDS = 50;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/block-preview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'preview' ),
				'permission_callback' => array( __CLASS__, 'can_preview' ),
				'args'                => array(
					'ids' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/block-preview/years',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'years' ),
				'permission_callback' => array( __CLASS__, 'can_preview' ),
			)
		);
	}

	/**
	 * Who may see previews: whoever can edit log posts.
	 *
	 * @return bool
	 */
	public static function can_preview(): bool {
		$type = get_post_type_object( Post_Type::NAME );
		return null !== $type && current_user_can( $type->cap->edit_posts );
	}

	/**
	 * The previews of the entries asked for (null for an id that is not a timeline entry the user may read).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function preview( WP_REST_Request $request ): WP_REST_Response {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', explode( ',', (string) $request->get_param( 'ids' ) ) ) ) ) ), 0, self::MAX_IDS );
		$out = array();
		foreach ( $ids as $id ) {
			// A password-protected entry only for whoever may edit it (core's REST route hides its content from the others).
			$out[ $id ] = Post_Type::NAME === get_post_type( $id ) && current_user_can( 'read_post', $id )
				&& ( '' === get_post_field( 'post_password', $id ) || current_user_can( 'edit_post', $id ) ) ? self::entry( $id ) : null;
		}
		return new WP_REST_Response( (object) $out );
	}

	/**
	 * The year index, as the site shows it.
	 *
	 * @return WP_REST_Response
	 */
	public static function years(): WP_REST_Response {
		return new WP_REST_Response( array( 'parts' => Blocks::build_wall_year_index() ) );
	}

	/**
	 * Everything the editor needs for one entry.
	 *
	 * @param int $id Entry.
	 * @return array<string, mixed>
	 */
	public static function entry( int $id ): array {
		global $post;
		$saved = $post;
		$post  = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- rendered as the entry, put back below.
		if ( $post instanceof WP_Post ) {
			setup_postdata( $post );
		}

		$root   = Blocks::thread_root( $id );
		$thread = Blocks::thread_posts( $root );
		$data   = array(
			'id'       => $id,
			'parts'    => array(
				'post-text'      => Blocks::build_post_text( $id ),
				'posted-on'      => Blocks::build_posted_on( $id, array( 'showIcon' => true ) ),
				'posted-on-bare' => Blocks::build_posted_on( $id, array( 'showIcon' => false ) ),
				'media'          => Blocks::build_media( $id ),
				'link-card'      => Blocks::build_link_card( $id ),
				'video'          => Blocks::build_video( $id ),
				'reference'      => Blocks::build_reference( $id ),
				'quoted-post'    => Blocks::build_quoted_post( $id ),
				'also-posted-to' => Blocks::build_also_posted_to( $id ),
				'thread'         => $root === $id ? Blocks::build_thread_label( $id, $thread ) : null,
			),
			'date'     => (string) get_post_time( 'c', true, $id ),
			'link'     => (string) get_permalink( $id ),
			'remote'   => (string) get_post_meta( $id, Entry::META_REMOTE_URL, true ),
			'thread'   => array(
				'root'     => $root,
				'posts'    => $thread,
				'isRoot'   => $root === $id,
				'children' => $root === $id ? $thread : array(),
			),
			'bindings' => Bindings::values( $id ),
		);

		$post = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back.
		if ( $saved instanceof WP_Post ) {
			setup_postdata( $saved );
		} else {
			wp_reset_postdata();
		}
		return $data;
	}
}
