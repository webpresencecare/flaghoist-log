<?php
/**
 * The incoming route: another site's Flaghoist Outbound puts what it sent onto this timeline.
 *
 * - `GET /flaghoist-log/v1/incoming`: `{ api, version, accounts: [ { network_key, handle, label, retired } ] }`, for
 *   the sender's Test (the password works, these accounts can receive).
 * - `POST /flaghoist-log/v1/incoming`: one sent post. The receiving account is found by network key and handle (the
 *   sender's account ids mean nothing here); the entry is written by the archive API with origin `outbound`. A post
 *   already on the timeline (same network and platform id) answers 200 with its id and `duplicate: true`, so a sender
 *   can retry safely; a new one answers 201.
 *
 * For users who may publish posts and upload files on this site (an Author or above): the sender signs in with an
 * application password of such a user (core authenticates it), never an administrator's. Pictures are uploaded first through core's media
 * route; only attachments of this site the user may edit are accepted. Contract: docs/developer/incoming.md.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Error;
use WP_Post_Type;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Receives sent posts from another site.
 */
final class Incoming {

	/** Version of the route's contract. Bump only for a breaking change. */
	public const API = 1;

	/** Most pictures one post may carry. */
	private const MAX_MEDIA = 20;

	/**
	 * Registers the route (from Rest::routes()).
	 *
	 * @return void
	 */
	public static function routes(): void {
		$text = static fn( int $max, bool $required = false ): array => array(
			'type'      => 'string',
			'maxLength' => $max,
			'required'  => $required,
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/incoming',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'describe' ),
					'permission_callback' => array( __CLASS__, 'can_receive' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'receive' ),
					'permission_callback' => array( __CLASS__, 'can_receive' ),
					'args'                => array(
						'network_key'     => array(
							'type'      => 'string',
							'required'  => true,
							'pattern'   => '^[a-z0-9_-]+$',
							'maxLength' => 60,
						),
						'handle'          => array(
							'type'      => 'string',
							'required'  => true,
							'minLength' => 1,
							'maxLength' => 255,
						),
						'content_html'    => $text( 1000000 ),
						'published_gmt'   => $text( 40, true ),
						'remote_post_id'  => array(
							'type'      => 'string',
							'required'  => true,
							'minLength' => 1,
							'maxLength' => 2000,
						),
						'remote_post_url' => $text( 2000 ),
						'media_ids'       => array(
							'type'     => 'array',
							'maxItems' => self::MAX_MEDIA,
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
						'link'            => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'url'         => $text( 2000 ),
								'title'       => $text( 500 ),
								'description' => $text( 2000 ),
								'image_id'    => array(
									'type'    => 'integer',
									'minimum' => 0,
								),
							),
						),
						'video'           => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'url'           => $text( 2000 ),
								'thumbnail_url' => $text( 2000 ),
								'title'         => $text( 500 ),
							),
						),
						'language'        => $text( 35 ),
						'hashtags'        => array(
							'type'     => 'array',
							'maxItems' => 50,
							'items'    => $text( 100 ),
						),
						'group'           => array(
							'type'      => 'string',
							'pattern'   => '^[A-Za-z0-9._:-]*$',
							'maxLength' => 190,
						),
						'title'           => $text( 300 ),
						'status'          => array(
							'type'    => 'string',
							'enum'    => array( 'publish' ),
							'default' => 'publish',
						),
					),
				),
			)
		);
	}

	/**
	 * Who may use the route: users who may publish log posts and upload files on this site (an Author or above).
	 * An application password cannot be limited to one route, so a sender never needs an administrator's.
	 *
	 * @return bool
	 */
	public static function can_receive(): bool {
		$type = get_post_type_object( Post_Type::NAME );
		return $type instanceof WP_Post_Type && current_user_can( $type->cap->publish_posts ) && current_user_can( 'upload_files' );
	}

	/**
	 * GET: the route's version and the accounts that can receive.
	 *
	 * @return WP_REST_Response
	 */
	public static function describe(): WP_REST_Response {
		$accounts = array();
		foreach ( Accounts::get_all() as $account ) {
			$handle = Accounts::sanitize_handle( $account['handle'] );
			if ( '' === $handle || '' === $account['network_key'] ) {
				continue;
			}
			$accounts[] = array(
				'network_key' => $account['network_key'],
				'handle'      => $handle,
				'label'       => $account['label'],
				'retired'     => $account['retired'],
			);
		}
		return new WP_REST_Response(
			array(
				'api'      => self::API,
				'version'  => FLAGHOIST_LOG_VERSION,
				'accounts' => $accounts,
			)
		);
	}

	/**
	 * POST: one sent post becomes an entry (or is found already there).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function receive( WP_REST_Request $request ) {
		$network_key = (string) $request['network_key'];
		$handle      = (string) $request['handle'];
		$account     = self::find_account( $network_key, $handle );
		if ( ! $account ) {
			return new WP_Error(
				'flaghoist_log_no_matching_account',
				sprintf(
					/* translators: 1: network key, 2: handle. */
					__( 'This timeline has no account @%2$s on the network “%1$s”. Add it in Flaghoist, Log settings, Accounts, with the same network key and handle.', 'flaghoist-log' ),
					$network_key,
					Accounts::sanitize_handle( $handle )
				),
				array( 'status' => 422 )
			);
		}

		$link     = is_array( $request['link'] ) ? $request['link'] : array();
		$media    = array_values( array_unique( array_map( 'intval', (array) $request['media_ids'] ) ) );
		$pictures = $media;
		if ( ! empty( $link['image_id'] ) ) {
			$pictures[] = (int) $link['image_id'];
		}
		foreach ( $pictures as $picture ) {
			if ( 'attachment' !== get_post_type( $picture ) || ! current_user_can( 'edit_post', $picture ) ) {
				return new WP_Error(
					'flaghoist_log_invalid_media',
					sprintf(
						/* translators: %d: attachment id. */
						__( 'Picture %d is not in this site’s Media Library, or you may not use it.', 'flaghoist-log' ),
						$picture
					),
					array( 'status' => 400 )
				);
			}
		}

		$item = array(
			'account_id'      => $account['id'],
			'network_key'     => $account['network_key'],
			'origin'          => 'outbound',
			'status'          => 'publish',
			'content_html'    => (string) $request['content_html'],
			'published_gmt'   => (string) $request['published_gmt'],
			'remote_post_id'  => (string) $request['remote_post_id'],
			'remote_post_url' => (string) $request['remote_post_url'],
			'media_ids'       => $media,
			'link'            => $link,
			'video'           => is_array( $request['video'] ) ? $request['video'] : array(),
			'language'        => (string) $request['language'],
			'hashtags'        => array_map( 'strval', (array) $request['hashtags'] ),
			'group'           => (string) $request['group'],
			'title'           => (string) $request['title'],
		);
		if ( '' === $item['language'] ) {
			unset( $item['language'] );
		}
		$id = Archive_Api::insert( $item );
		if ( is_wp_error( $id ) ) {
			$data = $id->get_error_data();
			if ( 'flaghoist_log_duplicate' === $id->get_error_code() && is_array( $data ) && ! empty( $data['existing_id'] ) ) {
				$existing = (int) $data['existing_id'];
				if ( Taxonomies::account_id( $existing ) !== (int) $account['id'] ) {
					// Same network and platform id, another account: two senders' ids clash. Never "already there".
					return new WP_Error(
						'flaghoist_log_duplicate_other_account',
						__( 'A post with that network and platform id is already on this timeline, on another account. The sender must give an id that is unique on the network.', 'flaghoist-log' ),
						array( 'status' => 409 )
					);
				}
				return new WP_REST_Response( self::answer( $existing, true ), 200 );
			}
			if ( 'db_insert_error' === $id->get_error_code() ) {
				// A database fault may pass: 500, so the sender tries again later.
				$id->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'status' => 500 ) ) );
			}
			return Rest::error( $id );
		}
		self::mark_pictures( $pictures );
		// Marked only now: attached to the entry, so they follow its visibility.
		Media_Parent::attach_for_post( $id );
		return new WP_REST_Response( self::answer( $id, false ), 201 );
	}

	/**
	 * Marks the pictures uploaded for a new entry as copied by the timeline (`import`), so deleting the entry for good,
	 * or the timeline on uninstall, takes them along (Media_Cleanup still keeps one used elsewhere). Only pictures with
	 * no mark, no parent and uploaded by this user: never one chosen from the Media Library for something else.
	 *
	 * @param int[] $pictures Attachment ids.
	 * @return void
	 */
	private static function mark_pictures( array $pictures ): void {
		$user = get_current_user_id();
		foreach ( array_unique( $pictures ) as $picture ) {
			if ( '' !== (string) get_post_meta( $picture, Entry::META_COPIED, true )
				|| 0 !== (int) get_post_field( 'post_parent', $picture )
				|| (int) get_post_field( 'post_author', $picture ) !== $user ) {
				continue;
			}
			update_post_meta( $picture, Entry::META_COPIED, 'import' );
		}
	}

	/**
	 * The account a sent post belongs to: same network key, same handle (without @, any case). An account in use wins
	 * over a retired one.
	 *
	 * @param string $network_key Network key.
	 * @param string $handle      Handle.
	 * @return array<string, mixed>|null
	 */
	public static function find_account( string $network_key, string $handle ): ?array {
		$wanted = mb_strtolower( Accounts::sanitize_handle( $handle ), 'UTF-8' );
		if ( '' === $wanted || '' === $network_key ) {
			return null;
		}
		$found = null;
		foreach ( Accounts::get_all() as $account ) {
			if ( $network_key !== $account['network_key'] || mb_strtolower( Accounts::sanitize_handle( $account['handle'] ), 'UTF-8' ) !== $wanted ) {
				continue;
			}
			if ( ! $account['retired'] ) {
				return $account;
			}
			$found = $found ?? $account;
		}
		return $found;
	}

	/**
	 * The answer for an entry.
	 *
	 * @param int  $id        Entry id.
	 * @param bool $duplicate Whether it was already there.
	 * @return array{id: int, url: string, duplicate: bool}
	 */
	private static function answer( int $id, bool $duplicate ): array {
		$url = get_permalink( $id );
		return array(
			'id'        => $id,
			'url'       => is_string( $url ) ? $url : '',
			'duplicate' => $duplicate,
		);
	}
}
