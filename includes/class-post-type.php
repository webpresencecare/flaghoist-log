<?php
/**
 * The timeline's post type: every entry, whatever its origin, is one `flaghoist_log_post`.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the post type and its meta.
 */
final class Post_Type {

	/** Post type name (also the REST base and the template slugs). */
	public const NAME = 'flaghoist_log_post';

	/** Meta shown in REST (public: what a visitor sees on the entry anyway). */
	private const PUBLIC_META = array(
		Entry::META_REMOTE_URL,
		Entry::META_LINK_URL,
		Entry::META_LINK_TITLE,
		Entry::META_LINK_DESCRIPTION,
		Entry::META_VIDEO_URL,
	);

	/**
	 * Meta kept out of REST, and protected (no auth_callback: core then refuses these keys to custom fields and
	 * XML-RPC). The entry editor changes them through its own field, Entry_Editor, with its checks.
	 */
	private const PRIVATE_META = array(
		Entry::META_ORIGIN,
		Entry::META_NETWORK_KEY,
		Entry::META_REMOTE_ID,
		Entry::META_REMOTE_LOCAL_ID,
		Entry::META_REFERENCE_URL,
		Entry::META_VIDEO_THUMBNAIL,
		Entry::META_MEDIA_IDS,
		Entry::META_STATS,
		Entry::META_SENT_AT,
		Entry::META_GROUP,
		Entry::META_AUDIENCE,
		Entry::META_AUDIENCE_REVIEWED,
		Entry::META_AUDIENCE_RELEASED,
		Quoted::META,
		Reactions::META,
		Reactions::TARGET_META,
	);

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'close_comments' ) );
		add_filter( 'rest_prepare_' . self::NAME, array( __CLASS__, 'hide_protected_meta' ), 10, 3 );
	}

	/**
	 * Core's REST route hides a password-protected entry's content, not its meta: the link card, the video and the
	 * original's address go too, unless the request gives the password or the user may edit the entry.
	 *
	 * @param mixed $response Response.
	 * @param mixed $post     Entry.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public static function hide_protected_meta( $response, $post, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post || '' === $post->post_password || current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}
		$given = $request instanceof \WP_REST_Request ? (string) $request->get_param( 'password' ) : '';
		if ( '' !== $given && hash_equals( $post->post_password, $given ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( is_array( $data ) && isset( $data['meta'] ) ) {
			$data['meta'] = array();
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Registers the post type and its meta.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_post_type(
			self::NAME,
			array(
				'labels'          => array(
					// Also the timeline archive's title ("Archives: Timeline"): a public word.
					'name'               => __( 'Timeline', 'flaghoist-log' ),
					'singular_name'      => __( 'Log post', 'flaghoist-log' ),
					'menu_name'          => __( 'Log posts', 'flaghoist-log' ),
					'all_items'          => __( 'All log posts', 'flaghoist-log' ),
					'add_new'            => __( 'Log a post', 'flaghoist-log' ),
					'add_new_item'       => __( 'Log a post', 'flaghoist-log' ),
					'edit_item'          => __( 'Edit log post', 'flaghoist-log' ),
					'view_item'          => __( 'View log post', 'flaghoist-log' ),
					'view_items'         => __( 'View timeline', 'flaghoist-log' ),
					'search_items'       => __( 'Search log posts', 'flaghoist-log' ),
					'not_found'          => __( 'No log posts found.', 'flaghoist-log' ),
					'not_found_in_trash' => __( 'No log posts found in the Trash.', 'flaghoist-log' ),
					'item_published'     => __( 'Log post published.', 'flaghoist-log' ),
					'item_updated'       => __( 'Log post updated.', 'flaghoist-log' ),
				),
				'public'          => true,
				'show_ui'         => true,
				// Under the Flaghoist menu (Admin::MENU), shared with the other Flaghoist plugins.
				'show_in_menu'    => Admin::MENU,
				'show_in_rest'    => true,
				'has_archive'     => true,
				'rewrite'         => array(
					'slug'       => Settings::wall_slug(),
					'with_front' => false,
				),
				'supports'        => array( 'title', 'editor', 'custom-fields' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);

		self::register_meta();
	}

	/**
	 * Registers the entry fields: the public ones in REST, the others not.
	 *
	 * @return void
	 */
	public static function register_meta(): void {
		foreach ( self::PUBLIC_META as $key ) {
			register_post_meta(
				self::NAME,
				$key,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => array( __CLASS__, 'can_edit_meta' ),
				)
			);
		}
		register_post_meta(
			self::NAME,
			Entry::META_LINK_IMAGE_ID,
			array(
				'type'          => 'integer',
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => array( __CLASS__, 'can_edit_meta' ),
			)
		);
		foreach ( self::PRIVATE_META as $key ) {
			register_post_meta(
				self::NAME,
				$key,
				array(
					'type'         => 'string',
					'single'       => true,
					'show_in_rest' => false,
				)
			);
		}
	}

	/**
	 * Who may change an entry's fields through core's meta API: whoever may edit the entry. (The entry editor's own
	 * field asks for `manage_options`, Entry_Editor.)
	 *
	 * @param bool   $allowed  Allowed so far.
	 * @param string $meta_key Meta key.
	 * @param int    $post_id  Post id.
	 * @return bool
	 */
	public static function can_edit_meta( $allowed, $meta_key, $post_id ): bool {
		return current_user_can( 'edit_post', (int) $post_id );
	}

	/**
	 * Entries never take comments or pings.
	 *
	 * @param array<string, mixed> $data Post data about to be saved.
	 * @return array<string, mixed>
	 */
	public static function close_comments( $data ) {
		if ( is_array( $data ) && self::NAME === ( $data['post_type'] ?? '' ) ) {
			$data['comment_status'] = 'closed';
			$data['ping_status']    = 'closed';
		}
		return $data;
	}
}
