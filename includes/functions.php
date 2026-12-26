<?php
/**
 * The archive API's public functions, for importers and other plugins. Available once Flaghoist Log is loaded
 * (`flaghoist_log_loaded`); check `function_exists( 'flaghoist_log_archive_api_version' )` first. Contract and fields:
 * docs/developer/archive-api.md.
 *
 * @package Flaghoist\Log
 */

declare( strict_types=1 );

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Archive_Api;
use Flaghoist\Log\Networks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The archive API's version (bumped only for a breaking change).
 *
 * @return int
 */
function flaghoist_log_archive_api_version(): int {
	return Archive_Api::VERSION;
}

/**
 * The entry holding a platform id on a network.
 *
 * @param string $network_key    Network key.
 * @param string $remote_post_id Platform id.
 * @return int Post id, 0 when none.
 */
function flaghoist_log_find_post_by_remote( string $network_key, string $remote_post_id ): int {
	return Archive_Api::find_post_by_remote( $network_key, $remote_post_id );
}

/**
 * Puts a post already published elsewhere on the timeline.
 *
 * @param array<string, mixed> $item The item (docs/developer/archive-api.md).
 * @return int|WP_Error Post id, or an error (flaghoist_log_duplicate carries existing_id).
 */
function flaghoist_log_insert_archived_post( array $item ) {
	return Archive_Api::insert( $item );
}

/**
 * Changes an archived entry (content_html, status, media_ids, link, video, quoted, remote_post_url, audience).
 *
 * @param int                  $post_id Post id.
 * @param array<string, mixed> $fields  Fields.
 * @return true|WP_Error
 */
function flaghoist_log_update_archived_post( int $post_id, array $fields ) {
	return Archive_Api::update( $post_id, $fields );
}

/**
 * The timeline's archive address for a hashtag.
 *
 * @param string $tag Hashtag.
 * @return string
 */
function flaghoist_log_hashtag_url( string $tag ): string {
	return Archive_Api::hashtag_url( $tag );
}

/**
 * A contact's handle on a network, found by name (answered by a publisher's contacts, if any).
 *
 * @param string $name        Name.
 * @param string $network_key Network key.
 * @return array{handle: string, profile_url: string}|null
 */
function flaghoist_log_find_contact_handle_by_name( string $name, string $network_key ): ?array {
	return Archive_Api::find_contact_handle_by_name( $name, $network_key );
}

/**
 * A network by key.
 *
 * @param string $network_key Network key.
 * @return array{id: int, network_key: string, label: string, content_style: string, publisher: string}|null
 */
function flaghoist_log_find_network_by_key( string $network_key ): ?array {
	$network = Networks::get_by_key( $network_key );
	return $network ? array(
		'id'            => $network['id'],
		'network_key'   => $network['network_key'],
		'label'         => $network['label'],
		'content_style' => $network['content_style'],
		'publisher'     => $network['publisher'],
	) : null;
}

/**
 * Creates a network (ask the site owner first: the timeline never creates one silently).
 *
 * @param array<string, mixed> $data network_key and label required; publisher, handle_style, url_template, example, content_style, icon.
 * @return int|WP_Error New network id.
 */
function flaghoist_log_create_network( array $data ) {
	return Networks::insert( $data );
}

/**
 * The site owner's accounts.
 *
 * @param array{network_id?: int, workspace_id?: int, include_retired?: bool} $args Filters.
 * @return list<array<string, mixed>>
 */
function flaghoist_log_get_accounts( array $args = array() ): array {
	return Accounts::get_all( $args );
}

/**
 * An account's connection details for reading (server, access token...), for an importer. Never print or log them.
 *
 * @param int $account_id Account id.
 * @return array<string, string>
 */
function flaghoist_log_get_account_connection( int $account_id ): array {
	return Accounts::connection( $account_id );
}

/**
 * Starts a batch of inserts and updates (term counting waits; batches nest).
 *
 * @return void
 */
function flaghoist_log_archive_begin_batch(): void {
	Archive_Api::begin_batch();
}

/**
 * Ends a batch.
 *
 * @return void
 */
function flaghoist_log_archive_end_batch(): void {
	Archive_Api::end_batch();
}
