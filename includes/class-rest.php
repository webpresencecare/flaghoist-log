<?php
/**
 * The admin's REST routes (namespace `flaghoist-log/v1`). Every route asks for `manage_options` on the current site,
 * except the network settings (`manage_network_options`, only when the plugin is activated for the whole network).
 * Nonces are core's (`wp_rest`, sent by api-fetch).
 *
 * - `networks`, `networks/<id>`: list, create, change (with the icon picture), delete.
 * - `accounts`, `accounts/<id>`: list, create, change, delete; `accounts/<id>/retired`: retire or bring back;
 *   `accounts/<id>/connection`: connection details, write-only (set or clear fields). Answers say which fields are
 *   set, never their values.
 * - `projects`, `projects/<id>`: list, create, change, delete.
 * - `settings` (the site's), `network-settings` (the network's).
 * - `log/read`: a post's address → a draft to check (nothing saved); `log/save`: the checked draft → a new entry.
 * - `link-card`: the link card of an address (its picture is copied into the Media Library, once per address).
 * - `incoming`: posts sent from another site's Flaghoist Outbound (Incoming).
 *
 * Input is checked by each route's schema, then again by the class that stores it.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

namespace Flaghoist\Log;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's REST routes.
 */
final class Rest {

	/** Namespace. */
	public const REST_NAMESPACE = 'flaghoist-log/v1';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function routes(): void {
		$site = array( __CLASS__, 'can_manage' );
		$id   = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);

		foreach ( array(
			'networks' => array( 'network_schema', 'list_networks', 'create_network', 'update_network', 'delete_network' ),
			'accounts' => array( 'account_schema', 'list_accounts', 'create_account', 'update_account', 'delete_account' ),
			'projects' => array( 'project_schema', 'list_projects', 'create_project', 'update_project', 'delete_project' ),
		) as $base => $callbacks ) {
			$schema = (array) call_user_func( array( __CLASS__, $callbacks[0] ) );
			register_rest_route(
				self::REST_NAMESPACE,
				'/' . $base,
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, $callbacks[1] ),
						'permission_callback' => $site,
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( __CLASS__, $callbacks[2] ),
						'permission_callback' => $site,
						'args'                => rest_get_endpoint_args_for_schema( $schema, WP_REST_Server::CREATABLE ),
					),
					'schema' => array( __CLASS__, $callbacks[0] ),
				)
			);
			register_rest_route(
				self::REST_NAMESPACE,
				'/' . $base . '/(?P<id>\d+)',
				array(
					array(
						'methods'             => WP_REST_Server::EDITABLE,
						'callback'            => array( __CLASS__, $callbacks[3] ),
						'permission_callback' => $site,
						'args'                => array_merge( rest_get_endpoint_args_for_schema( $schema, WP_REST_Server::EDITABLE ), $id ),
					),
					array(
						'methods'             => WP_REST_Server::DELETABLE,
						'callback'            => array( __CLASS__, $callbacks[4] ),
						'permission_callback' => $site,
						'args'                => $id,
					),
					'schema' => array( __CLASS__, $callbacks[0] ),
				)
			);
		}//end foreach

		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts/(?P<id>\d+)/retired',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'retire_account' ),
				'permission_callback' => $site,
				'args'                => array_merge(
					$id,
					array(
						'retired' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					)
				),
			)
		);
		$connection = array();
		foreach ( Accounts::CONNECTION_FIELDS as $field ) {
			$connection[ $field ] = array(
				'type'      => 'string',
				'maxLength' => 2000,
			);
		}
		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts/(?P<id>\d+)/connection',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'set_connection' ),
					'permission_callback' => $site,
					'args'                => array_merge( $id, $connection ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'clear_connection' ),
					'permission_callback' => $site,
					'args'                => $id,
				),
			)
		);

		$settings = self::settings_schema();
		register_rest_route(
			self::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_settings' ),
					'permission_callback' => $site,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'save_settings' ),
					'permission_callback' => $site,
					'args'                => rest_get_endpoint_args_for_schema( $settings, WP_REST_Server::EDITABLE ),
				),
				'schema' => array( __CLASS__, 'settings_schema' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/network-settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_network_settings' ),
					'permission_callback' => array( __CLASS__, 'can_manage_network' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'save_network_settings' ),
					'permission_callback' => array( __CLASS__, 'can_manage_network' ),
					'args'                => array( 'delete_data' => array( 'type' => 'boolean' ) ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/log/read',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'log_read' ),
				'permission_callback' => $site,
				'args'                => array(
					'account_id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					// Not sanitised here: Log_Post::read() decodes the address before sanitising it.
					'url'        => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 2000,
					),
					'relation'   => array(
						'type'    => 'string',
						'enum'    => array( 'own', 'repost' ),
						'default' => 'own',
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/log/save',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'log_save' ),
				'permission_callback' => $site,
				'args'                => self::log_save_args(),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/link-card',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'link_card' ),
				'permission_callback' => $site,
				'args'                => array(
					'url' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 2000,
					),
				),
			)
		);
		// Posts sent with Flaghoist Outbound from another site.
		Incoming::routes();
	}

	// Permissions.

	/**
	 * Every route of the site: its administrators.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * The network settings: network administrators, when the plugin is activated for the whole network.
	 *
	 * @return bool|WP_Error
	 */
	public static function can_manage_network() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return false;
		}
		if ( ! Settings::network_wide() ) {
			return new WP_Error( 'flaghoist_log_not_network_wide', __( 'Flaghoist Log is not activated for the whole network.', 'flaghoist-log' ), array( 'status' => 404 ) );
		}
		return true;
	}

	// Schemas.

	/**
	 * A network.
	 *
	 * @return array<string, mixed>
	 */
	public static function network_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'flaghoist-log-network',
			'type'       => 'object',
			'properties' => array(
				'id'             => self::read_only( 'integer', __( 'Network id (term id).', 'flaghoist-log' ) ),
				'network_key'    => array(
					'description' => __( 'Short unique key: lowercase letters, digits, dashes and underscores. Also the network archive’s address word.', 'flaghoist-log' ),
					'type'        => 'string',
					'pattern'     => '^[a-z0-9_-]+$',
					'maxLength'   => 60,
					'required'    => true,
				),
				'label'          => array(
					'description' => __( 'Name shown on the timeline.', 'flaghoist-log' ),
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
					'required'    => true,
				),
				'publisher'      => array(
					'description' => __( 'Protocol: how a post is read from its address.', 'flaghoist-log' ),
					'type'        => 'string',
					'enum'        => Networks::PROTOCOLS,
				),
				'handle_style'   => array(
					'description' => __( 'How handles are written.', 'flaghoist-log' ),
					'type'        => 'string',
					'enum'        => Networks::HANDLE_STYLES,
				),
				'url_template'   => array(
					'description' => __( 'Profile address pattern with {handle}.', 'flaghoist-log' ),
					'type'        => 'string',
					'maxLength'   => 500,
				),
				'example'        => array(
					'description' => __( 'Example handle.', 'flaghoist-log' ),
					'type'        => 'string',
					'maxLength'   => 200,
				),
				'content_style'  => array(
					'description' => __( 'Content style.', 'flaghoist-log' ),
					'type'        => 'string',
					'enum'        => array_keys( Content_Styles::all() ),
				),
				'icon'           => array(
					'description' => __( 'Icon keyword, for themes and code.', 'flaghoist-log' ),
					'type'        => 'string',
					'maxLength'   => 60,
				),
				'icon_image'     => array(
					'description' => __( 'Icon picture: an image attachment id, 0 for none.', 'flaghoist-log' ),
					'type'        => 'integer',
					'minimum'     => 0,
				),
				'icon_image_url' => self::read_only( 'string', __( 'Address of the icon picture (thumbnail).', 'flaghoist-log' ) ),
				'account_count'  => self::read_only( 'integer', __( 'Accounts on this network.', 'flaghoist-log' ) ),
			),
		);
	}

	/**
	 * An account. Its connection details are never part of it: only which fields are set.
	 *
	 * @return array<string, mixed>
	 */
	public static function account_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'flaghoist-log-account',
			'type'       => 'object',
			'properties' => array(
				'id'                => self::read_only( 'integer', __( 'Account id (term id).', 'flaghoist-log' ) ),
				'label'             => array(
					'description' => __( 'Name of the account, for you.', 'flaghoist-log' ),
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
					'required'    => true,
				),
				'network_id'        => array(
					'description' => __( 'Network id.', 'flaghoist-log' ),
					'type'        => 'integer',
					'minimum'     => 1,
					'required'    => true,
				),
				'workspace_id'      => array(
					'description' => __( 'Project id, 0 for none.', 'flaghoist-log' ),
					'type'        => 'integer',
					'minimum'     => 0,
				),
				'handle'            => array(
					'description' => __( 'Your handle on this account, without the leading @.', 'flaghoist-log' ),
					'type'        => 'string',
					'maxLength'   => 255,
				),
				'profile_url'       => array(
					'description' => __( 'Profile address.', 'flaghoist-log' ),
					'type'        => 'string',
					'maxLength'   => 255,
				),
				'retired'           => array(
					'description' => __( 'No longer used: kept for its entries, not offered for new ones.', 'flaghoist-log' ),
					'type'        => 'boolean',
				),
				'network_key'       => self::read_only( 'string', __( 'Network key.', 'flaghoist-log' ) ),
				'network_label'     => self::read_only( 'string', __( 'Network name.', 'flaghoist-log' ) ),
				'has_connection'    => self::read_only( 'boolean', __( 'Whether connection details are saved.', 'flaghoist-log' ) ),
				'connection_fields' => array(
					'description' => __( 'Which connection fields are saved (never their values).', 'flaghoist-log' ),
					'type'        => 'array',
					'items'       => array(
						'type' => 'string',
						'enum' => Accounts::CONNECTION_FIELDS,
					),
					'readonly'    => true,
				),
				'entry_count'       => self::read_only( 'integer', __( 'Log posts of this account.', 'flaghoist-log' ) ),
			),
		);
	}

	/**
	 * A project.
	 *
	 * @return array<string, mixed>
	 */
	public static function project_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'flaghoist-log-project',
			'type'       => 'object',
			'properties' => array(
				'id'            => self::read_only( 'integer', __( 'Project id (term id).', 'flaghoist-log' ) ),
				'name'          => array(
					'description' => __( 'Name.', 'flaghoist-log' ),
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
					'required'    => true,
				),
				'slug'          => array(
					'description' => __( 'Address word of the project archive (from the name when empty).', 'flaghoist-log' ),
					'type'        => 'string',
					'maxLength'   => 200,
				),
				'color'         => array(
					'description' => __( 'Colour, #rrggbb or empty.', 'flaghoist-log' ),
					'type'        => 'string',
					'pattern'     => '^(#[0-9a-fA-F]{6})?$',
				),
				'account_count' => self::read_only( 'integer', __( 'Accounts in this project.', 'flaghoist-log' ) ),
			),
		);
	}

	/**
	 * The site's settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings_schema(): array {
		$word  = array(
			'type'      => 'string',
			'maxLength' => 100,
		);
		$bases = array();
		foreach ( array_keys( Settings::default_bases() ) as $key ) {
			$bases[ $key ] = $word;
		}
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'flaghoist-log-settings',
			'type'       => 'object',
			'properties' => array(
				'wall_slug'     => array_merge( $word, array( 'description' => __( 'The timeline’s address word.', 'flaghoist-log' ) ) ),
				'wall_location' => array(
					'description' => __( 'Where the timeline lives: its own section, or the site’s main content.', 'flaghoist-log' ),
					'type'        => 'string',
					'enum'        => Settings::LOCATIONS,
				),
				'hidden_kinds'  => array(
					'description' => __( 'Kinds left out of the unfiltered feed.', 'flaghoist-log' ),
					'type'        => 'array',
					'items'       => array(
						'type' => 'string',
						'enum' => array_keys( Taxonomies::get_kinds() ),
					),
				),
				'feeds'         => array(
					'description' => __( 'Whether log posts have RSS feeds: the timeline’s, its archives’, an entry’s comments feed and, when the timeline is the site’s main content, the date and search feeds.', 'flaghoist-log' ),
					'type'        => 'boolean',
				),
				'bases'         => array(
					'description'          => __( 'The archives’ address words.', 'flaghoist-log' ),
					'type'                 => 'object',
					'properties'           => $bases,
					'additionalProperties' => false,
				),
				'delete_data'   => array(
					'description' => __( 'Delete this site’s timeline when the plugin is deleted.', 'flaghoist-log' ),
					'type'        => 'boolean',
				),
				'warnings'      => array(
					'description' => __( 'Address words that are also the address of a page or post.', 'flaghoist-log' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'readonly'    => true,
				),
			),
		);
	}

	/**
	 * A read-only property.
	 *
	 * @param string $type        Type.
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	private static function read_only( string $type, string $description ): array {
		return array(
			'description' => $description,
			'type'        => $type,
			'readonly'    => true,
		);
	}

	/**
	 * Arguments of `log/save` (the draft of Log_Post::draft(); nested values are checked by Log_Post::save()).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function log_save_args(): array {
		$string = array( 'type' => 'string' );
		$args   = array(
			'account_id'      => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
			'published_local' => array(
				'type'     => 'string',
				'required' => true,
			),
			'hashtags'        => array(
				'type'  => 'array',
				'items' => $string,
			),
			'media_ids'       => array(
				'type'  => 'array',
				'items' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'images'          => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'reaction_target' => array(
				'type' => 'string',
				'enum' => array( 'post', 'comment' ),
			),
		);
		foreach ( array( 'text', 'original_text', 'original_html', 'kind', 'reaction', 'language', 'remote_post_id', 'remote_post_url', 'reference_url', 'parent_remote_id' ) as $key ) {
			$args[ $key ] = $string;
		}
		foreach ( array( 'stats', 'link', 'video', 'quoted' ) as $key ) {
			$args[ $key ] = array( 'type' => 'object' );
		}
		return $args;
	}

	// Errors.

	/**
	 * A stored-data error with the HTTP status it means (the registries' errors carry none).
	 *
	 * @param WP_Error $error Error.
	 * @return WP_Error
	 */
	public static function error( WP_Error $error ): WP_Error {
		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['status'] ) ) {
			return $error;
		}
		$code   = (string) $error->get_error_code();
		$status = 400;
		if ( str_contains( $code, '_no_' ) || str_ends_with( $code, '_not_found' ) ) {
			$status = 404;
		} elseif ( str_ends_with( $code, '_in_use' ) || str_ends_with( $code, '_exists' ) || str_ends_with( $code, '_duplicate' ) || 'term_exists' === $code ) {
			$status = 409;
		} elseif ( 'flaghoist_log_connection_not_saved' === $code ) {
			$status = 500;
		}
		$error->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'status' => $status ) ) );
		return $error;
	}

	/**
	 * The given values among a schema's writable properties.
	 *
	 * @param WP_REST_Request      $request Request.
	 * @param array<string, mixed> $schema  Schema.
	 * @return array<string, mixed>
	 */
	private static function changes( WP_REST_Request $request, array $schema ): array {
		$changes = array();
		foreach ( (array) $schema['properties'] as $key => $property ) {
			if ( is_array( $property ) && empty( $property['readonly'] ) && $request->has_param( (string) $key ) ) {
				$changes[ (string) $key ] = $request->get_param( (string) $key );
			}
		}
		return $changes;
	}

	// Networks.

	/**
	 * A network as the screens see it.
	 *
	 * @param array<string, mixed> $network Network (Networks::get()).
	 * @return array<string, mixed>
	 */
	public static function network_data( array $network ): array {
		$image                     = (int) $network['icon_image'];
		$url                       = $image ? wp_get_attachment_image_url( $image, 'thumbnail' ) : '';
		$network['icon_image_url'] = is_string( $url ) ? $url : '';
		$network['account_count']  = count( Accounts::get_all( array( 'network_id' => (int) $network['id'] ) ) );
		return $network;
	}

	/**
	 * GET networks.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_networks(): WP_REST_Response {
		return new WP_REST_Response( array_map( array( __CLASS__, 'network_data' ), Networks::get_all() ) );
	}

	/**
	 * POST networks.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_network( WP_REST_Request $request ) {
		$data = self::changes( $request, self::network_schema() );
		if ( ! empty( $data['icon_image'] ) && ! wp_attachment_is_image( (int) $data['icon_image'] ) ) {
			return new WP_Error( 'flaghoist_log_invalid_icon', __( 'The icon picture must be an image of the Media Library.', 'flaghoist-log' ), array( 'status' => 400 ) );
		}
		$id = Networks::insert( $data );
		if ( is_wp_error( $id ) ) {
			return self::error( $id );
		}
		if ( ! empty( $data['icon_image'] ) ) {
			Networks::set_icon_image( $id, (int) $data['icon_image'] );
		}
		return new WP_REST_Response( self::network_data( (array) Networks::get( $id ) ), 201 );
	}

	/**
	 * POST networks/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_network( WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$data = self::changes( $request, self::network_schema() );
		if ( array_key_exists( 'icon_image', $data ) && (int) $data['icon_image'] > 0 && ! wp_attachment_is_image( (int) $data['icon_image'] ) ) {
			return new WP_Error( 'flaghoist_log_invalid_icon', __( 'The icon picture must be an image of the Media Library.', 'flaghoist-log' ), array( 'status' => 400 ) );
		}
		$result = Networks::update( $id, $data );
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		if ( array_key_exists( 'icon_image', $data ) ) {
			Networks::set_icon_image( $id, (int) $data['icon_image'] );
		}
		return new WP_REST_Response( self::network_data( (array) Networks::get( $id ) ) );
	}

	/**
	 * DELETE networks/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_network( WP_REST_Request $request ) {
		$result = Networks::delete( (int) $request['id'] );
		return is_wp_error( $result ) ? self::error( $result ) : new WP_REST_Response( array( 'deleted' => true ) );
	}

	// Accounts.

	/**
	 * An account as the screens see it: which connection fields are set, never their values.
	 *
	 * @param array<string, mixed> $account Account (Accounts::get()).
	 * @return array<string, mixed>
	 */
	public static function account_data( array $account ): array {
		$fields                       = array_keys( Accounts::connection( (int) $account['id'] ) );
		$account['has_connection']    = (bool) $fields;
		$account['connection_fields'] = array_values( array_intersect( Accounts::CONNECTION_FIELDS, $fields ) );
		$account['entry_count']       = count( Accounts::entry_ids( (int) $account['id'] ) );
		return $account;
	}

	/**
	 * GET accounts (retired ones included).
	 *
	 * @return WP_REST_Response
	 */
	public static function list_accounts(): WP_REST_Response {
		return new WP_REST_Response( array_map( array( __CLASS__, 'account_data' ), Accounts::get_all() ) );
	}

	/**
	 * POST accounts.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_account( WP_REST_Request $request ) {
		$id = Accounts::insert( self::changes( $request, self::account_schema() ) );
		if ( is_wp_error( $id ) ) {
			return self::error( $id );
		}
		return new WP_REST_Response( self::account_data( (array) Accounts::get( $id ) ), 201 );
	}

	/**
	 * POST accounts/<id>. Retiring goes through accounts/<id>/retired (a publisher may refuse it).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_account( WP_REST_Request $request ) {
		$id      = (int) $request['id'];
		$changes = self::changes( $request, self::account_schema() );
		$retired = $changes['retired'] ?? null;
		unset( $changes['retired'] );
		$result = Accounts::update( $id, $changes );
		if ( ! is_wp_error( $result ) && null !== $retired ) {
			$result = Accounts::set_retired( $id, (bool) $retired );
		}
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		return new WP_REST_Response( self::account_data( (array) Accounts::get( $id ) ) );
	}

	/**
	 * POST accounts/<id>/retired.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function retire_account( WP_REST_Request $request ) {
		$id     = (int) $request['id'];
		$result = Accounts::set_retired( $id, (bool) $request['retired'] );
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		return new WP_REST_Response( self::account_data( (array) Accounts::get( $id ) ) );
	}

	/**
	 * DELETE accounts/<id> (only without entries; its connection details go with it).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_account( WP_REST_Request $request ) {
		$result = Accounts::delete( (int) $request['id'] );
		return is_wp_error( $result ) ? self::error( $result ) : new WP_REST_Response( array( 'deleted' => true ) );
	}

	/**
	 * POST accounts/<id>/connection: the fields given replace the saved ones, empty strings remove them. The answer is
	 * the account, which says which fields are set.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function set_connection( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! Accounts::get( $id ) ) {
			return new WP_Error( 'flaghoist_log_no_account', __( 'That account does not exist.', 'flaghoist-log' ), array( 'status' => 404 ) );
		}
		$fields = array();
		foreach ( Accounts::CONNECTION_FIELDS as $field ) {
			if ( $request->has_param( $field ) ) {
				$fields[ $field ] = (string) $request->get_param( $field );
			}
		}
		$result = Accounts::set_connection( $id, $fields );
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		return new WP_REST_Response( self::account_data( (array) Accounts::get( $id ) ) );
	}

	/**
	 * DELETE accounts/<id>/connection: forgets every connection field.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function clear_connection( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! Accounts::get( $id ) ) {
			return new WP_Error( 'flaghoist_log_no_account', __( 'That account does not exist.', 'flaghoist-log' ), array( 'status' => 404 ) );
		}
		Accounts::delete_connection( $id );
		return new WP_REST_Response( self::account_data( (array) Accounts::get( $id ) ) );
	}

	// Projects.

	/**
	 * A project as the screens see it.
	 *
	 * @param array<string, mixed> $project Project (Workspaces::get()).
	 * @return array<string, mixed>
	 */
	public static function project_data( array $project ): array {
		$project['account_count'] = count( Accounts::get_all( array( 'workspace_id' => (int) $project['id'] ) ) );
		return $project;
	}

	/**
	 * GET projects.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_projects(): WP_REST_Response {
		return new WP_REST_Response( array_map( array( __CLASS__, 'project_data' ), Workspaces::get_all() ) );
	}

	/**
	 * POST projects.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_project( WP_REST_Request $request ) {
		$id = Workspaces::insert( self::changes( $request, self::project_schema() ) );
		if ( is_wp_error( $id ) ) {
			return self::error( $id );
		}
		return new WP_REST_Response( self::project_data( (array) Workspaces::get( $id ) ), 201 );
	}

	/**
	 * POST projects/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_project( WP_REST_Request $request ) {
		$id     = (int) $request['id'];
		$result = Workspaces::update( $id, self::changes( $request, self::project_schema() ) );
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		return new WP_REST_Response( self::project_data( (array) Workspaces::get( $id ) ) );
	}

	/**
	 * DELETE projects/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_project( WP_REST_Request $request ) {
		$result = Workspaces::delete( (int) $request['id'] );
		return is_wp_error( $result ) ? self::error( $result ) : new WP_REST_Response( array( 'deleted' => true ) );
	}

	// Settings.

	/**
	 * GET settings.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_settings(): WP_REST_Response {
		return new WP_REST_Response( Settings::values() );
	}

	/**
	 * POST settings: refused whole when an address word is reserved or used twice; saved with warnings when a word is
	 * also a page's or post's address.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_settings( WP_REST_Request $request ) {
		$changes = self::changes( $request, self::settings_schema() );
		$current = Settings::values();
		$next    = Settings::sanitize( array_merge( $current, $changes, array( 'bases' => array_merge( $current['bases'], is_array( $changes['bases'] ?? null ) ? $changes['bases'] : array() ) ) ) );
		$words   = array( __( 'Timeline address word', 'flaghoist-log' ) => $next['wall_slug'] );
		foreach ( Taxonomies::public_definitions() as $definition ) {
			/* translators: %s: archive name (Network, Project, Kind, Hashtag, Language). */
			$words[ sprintf( __( '%s archive address word', 'flaghoist-log' ), $definition['singular'] ) ] = $next['bases'][ $definition['base'] ] ?? $definition['base'];
		}
		$problems = Wall::validate_bases( $words );
		if ( $problems ) {
			return new WP_Error( 'flaghoist_log_invalid_settings', implode( ' ', $problems ), array( 'status' => 400 ) );
		}
		$saved             = Settings::update( $changes );
		$saved['warnings'] = self::word_warnings( array_values( $words ) );
		return new WP_REST_Response( $saved );
	}

	/**
	 * Address words that are also the address of a published page or post (one of the two would not be reachable).
	 *
	 * @param array<int, string> $words Words.
	 * @return list<string>
	 */
	public static function word_warnings( array $words ): array {
		$warnings = array();
		foreach ( array_unique( $words ) as $word ) {
			$page = Wall::conflicting_page( $word );
			if ( $page ) {
				$warnings[] = sprintf(
					/* translators: 1: the address word, 2: the title of the page. */
					__( '“%1$s” is also the address of your page “%2$s”, and one of the two will not be reachable. Pick another word, or rename that page.', 'flaghoist-log' ),
					$word,
					get_the_title( $page )
				);
			}
		}
		return $warnings;
	}

	/**
	 * GET network-settings.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_network_settings(): WP_REST_Response {
		return new WP_REST_Response( Settings::network_values() );
	}

	/**
	 * POST network-settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function save_network_settings( WP_REST_Request $request ): WP_REST_Response {
		$values = Settings::network_values();
		if ( $request->has_param( 'delete_data' ) ) {
			$values = Settings::update_network( array( 'delete_data' => (bool) $request['delete_data'] ) );
		}
		return new WP_REST_Response( $values );
	}

	// Log a post.

	/**
	 * POST log/read: a draft to check. Nothing is saved.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function log_read( WP_REST_Request $request ) {
		$result = Log_Post::read( (int) $request['account_id'], (string) $request['url'], 'repost' === $request['relation'] );
		return is_wp_error( $result ) ? self::error( $result ) : new WP_REST_Response( $result );
	}

	/**
	 * POST log/save: the checked draft becomes an entry.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function log_save( WP_REST_Request $request ) {
		$params = $request->get_params();
		unset( $params['_locale'] );
		$id = Log_Post::save( $params );
		if ( is_wp_error( $id ) ) {
			return self::error( $id );
		}
		$view = get_permalink( $id );
		$edit = get_edit_post_link( $id, 'raw' );
		return new WP_REST_Response(
			array(
				'id'       => $id,
				'title'    => get_the_title( $id ),
				'view_url' => is_string( $view ) ? $view : '',
				'edit_url' => is_string( $edit ) ? $edit : '',
				'list_url' => admin_url( Admin::PARENT ),
			),
			201
		);
	}

	/**
	 * POST link-card: the card of an address (title, description, picture), for a form to fill in.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function link_card( WP_REST_Request $request ) {
		$url = Urls::clean( (string) $request['url'] );
		if ( '' === $url ) {
			return new WP_Error( 'flaghoist_log_invalid_url', __( 'That is not a web address (it must start with http:// or https://).', 'flaghoist-log' ), array( 'status' => 400 ) );
		}
		$card     = Link_Preview::get( $url );
		$image_id = is_array( $card ) ? (int) ( $card['image_id'] ?? 0 ) : 0;
		if ( ! is_array( $card ) || ( '' === (string) ( $card['title'] ?? '' ) && '' === (string) ( $card['description'] ?? '' ) && ! $image_id ) ) {
			return new WP_Error( 'flaghoist_log_no_card', __( 'No preview could be built for this address.', 'flaghoist-log' ), array( 'status' => 404 ) );
		}
		$image_url = $image_id ? wp_get_attachment_image_url( $image_id, 'medium' ) : '';
		return new WP_REST_Response(
			array(
				'url'         => $url,
				'title'       => (string) ( $card['title'] ?? '' ),
				'description' => (string) ( $card['description'] ?? '' ),
				'image_id'    => $image_id,
				'image_url'   => is_string( $image_url ) ? $image_url : '',
				'host'        => Urls::host( $url ),
			)
		);
	}
}
