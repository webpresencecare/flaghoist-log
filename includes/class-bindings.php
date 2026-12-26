<?php
/**
 * Block bindings source `flaghoist-log/entry`: any core block (Paragraph, Heading, Button, Image...) can show a value
 * of the timeline entry in context, bound to `{ "key": "<key>" }`. For example a Button whose address is the post on
 * its platform: `"metadata":{"bindings":{"url":{"source":"flaghoist-log/entry","args":{"key":"remote_url"}}}}`.
 *
 * The values are the ones the timeline's blocks already show publicly; nothing private (account ids, connection
 * details, audience notes) is offered. The editor side is src/editor/bindings (field list and real values), built into
 * build/editor/ and loaded in the block editor here.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Block;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The bindings source.
 */
final class Bindings {

	public const SOURCE = 'flaghoist-log/entry';

	/** Handle of the editor script. */
	public const HANDLE = 'flaghoist-log-bindings';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_editor' ) );
	}

	/**
	 * Registers the source.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_block_bindings_source(
			self::SOURCE,
			array(
				'label'              => __( 'Timeline post', 'flaghoist-log' ),
				'get_value_callback' => array( __CLASS__, 'get_value' ),
				'uses_context'       => array( 'postId', 'postType' ),
			)
		);
	}

	/**
	 * Loads the source's editor part in the block editor.
	 *
	 * @return void
	 */
	public static function enqueue_editor(): void {
		$asset_file = FLAGHOIST_LOG_DIR . '/build/editor/bindings.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		$deps  = is_array( $asset ) && is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array();
		$ver   = is_array( $asset ) && is_string( $asset['version'] ?? null ) ? $asset['version'] : FLAGHOIST_LOG_VERSION;
		wp_enqueue_script( self::HANDLE, plugins_url( 'build/editor/bindings.js', FLAGHOIST_LOG_FILE ), $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'flaghoist-log', FLAGHOIST_LOG_DIR . '/languages' );
	}

	/** The keys a binding may ask for (the editor's field list, with their labels, is in src/editor/bindings). */
	public const KEYS = array( 'remote_url', 'network', 'account', 'account_url', 'project', 'link_url', 'link_title', 'link_description', 'link_image', 'video_url', 'reference_url', 'reference_author' );

	/**
	 * Every value of one entry (the editor's preview; private entries included: the caller decides who sees it).
	 *
	 * @param int $post_id Entry.
	 * @return array<string, string>
	 */
	public static function values( int $post_id ): array {
		$values = array();
		foreach ( self::KEYS as $key ) {
			$values[ $key ] = self::value( $post_id, $key );
		}
		return $values;
	}

	/**
	 * One value of one entry: only what that key needs is read.
	 *
	 * @param int    $post_id Entry.
	 * @param string $key     One of KEYS.
	 * @return string
	 */
	public static function value( int $post_id, string $key ): string {
		switch ( $key ) {
			case 'network':
				$network = Entry::network( $post_id );
				return $network ? $network['label'] : '';
			case 'account':
				$account = Entry::account( $post_id );
				return $account ? Accounts::display_name( $account ) : '';
			case 'account_url':
				$account = Entry::account( $post_id );
				$network = $account ? Networks::get( (int) $account['network_id'] ) : null;
				return $account && $network ? Accounts::profile_url_for( $account, $network ) : '';
			case 'project':
				$projects = get_the_terms( $post_id, Taxonomies::WORKSPACE );
				return is_array( $projects ) && $projects ? $projects[0]->name : '';
			case 'link_image':
				$image_id = (int) get_post_meta( $post_id, Entry::META_LINK_IMAGE_ID, true );
				$image    = $image_id > 0 ? wp_get_attachment_image_url( $image_id, 'large' ) : false;
				return is_string( $image ) ? $image : '';
			case 'reference_url':
				$reference = (string) get_post_meta( $post_id, Entry::META_REFERENCE_URL, true );
				return '' !== $reference ? $reference : (string) ( Quoted::read( $post_id )['url'] ?? '' );
			case 'reference_author':
				return Blocks::quoted_author( Quoted::read( $post_id ) );
		}//end switch
		$meta = array(
			'remote_url'       => Entry::META_REMOTE_URL,
			'link_url'         => Entry::META_LINK_URL,
			'link_title'       => Entry::META_LINK_TITLE,
			'link_description' => Entry::META_LINK_DESCRIPTION,
			'video_url'        => Entry::META_VIDEO_URL,
		);
		return isset( $meta[ $key ] ) ? (string) get_post_meta( $post_id, $meta[ $key ], true ) : '';
	}

	/**
	 * The bound value.
	 *
	 * @param array<string, mixed> $source_args    `key`.
	 * @param WP_Block             $block_instance The block using the binding.
	 * @return string|null Null when there is no entry, the visitor may not see it (yet: a password), or the key is unknown.
	 */
	public static function get_value( $source_args, $block_instance ): ?string {
		$key = is_array( $source_args ) && is_string( $source_args['key'] ?? null ) ? sanitize_key( $source_args['key'] ) : '';
		if ( ! in_array( $key, self::KEYS, true ) ) {
			return null;
		}
		$post_id = $block_instance instanceof WP_Block && isset( $block_instance->context['postId'] ) ? (int) $block_instance->context['postId'] : (int) get_the_ID();
		if ( $post_id <= 0 || Post_Type::NAME !== get_post_type( $post_id ) ) {
			return null;
		}
		// Only what the visitor may see: a published entry, or one the current user can read.
		if ( 'publish' !== get_post_status( $post_id ) && ! current_user_can( 'read_post', $post_id ) ) {
			return null;
		}
		// Nothing of a password-protected entry until the visitor gives the password.
		if ( post_password_required( $post_id ) ) {
			return null;
		}
		return self::value( $post_id, $key );
	}
}
