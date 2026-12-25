# Archive API

The stable way for other plugins (Flaghoist Log Import, Flaghoist Outbound, your own code) to put posts on the timeline. It records posts **already published elsewhere**; it never sends anything.

The functions are global and available once Flaghoist Log is loaded (`flaghoist_log_loaded`, on `plugins_loaded` priority 5). Check `function_exists( 'flaghoist_log_archive_api_version' )` first.

## Functions

```php
flaghoist_log_archive_api_version(): int; // 1

flaghoist_log_find_post_by_remote( string $network_key, string $remote_post_id ): int; // post id, or 0
flaghoist_log_insert_archived_post( array $item ): int|WP_Error;
flaghoist_log_update_archived_post( int $post_id, array $fields ): true|WP_Error;
flaghoist_log_hashtag_url( string $tag ): string;
flaghoist_log_find_contact_handle_by_name( string $name, string $network_key ): ?array; // { handle, profile_url }
flaghoist_log_find_network_by_key( string $network_key ): ?array; // { id, network_key, label, content_style, publisher }
flaghoist_log_create_network( array $data ): int|WP_Error; // ask the site owner first
flaghoist_log_get_accounts( array $args = array() ): array; // network_id, workspace_id, include_retired
flaghoist_log_get_account_connection( int $account_id ): array; // server, access_token, identifier, app_password
flaghoist_log_archive_begin_batch(): void;
flaghoist_log_archive_end_batch(): void;
```

Ids of networks, projects and accounts are term ids.

## Inserting

```php
$id = flaghoist_log_insert_archived_post(
	array(
		'account_id'      => 12,
		'network_key'     => 'bluesky',
		'origin'          => 'import',
		'kind'            => 'quote',
		'content_html'    => '<!-- wp:paragraph --><p>Well said. #wordpress</p><!-- /wp:paragraph -->',
		'published_gmt'   => '2024-03-15T10:15:30Z',
		'remote_post_id'  => 'at://did:plc:example/app.bsky.feed.post/3kexample',
		'remote_post_url' => 'https://bsky.app/profile/me.example/post/3kexample',
		'reference_url'   => 'https://bsky.app/profile/someone.example/post/3kother',
		'quoted'          => array(
			'author_name'   => 'Jane Doe',
			'author_handle' => 'someone.example',
			'content_html'  => '<p>The original text.</p>',
		),
		'language'        => 'en',
	)
);
if ( is_wp_error( $id ) && 'flaghoist_log_duplicate' === $id->get_error_code() ) {
	$existing = $id->get_error_data()['existing_id'];
}
```

| Field | Required | Notes |
|---|---|---|
| `account_id` | yes | An existing account (retired ones too). The network always comes from the account. |
| `network_key` | yes | Must match the account's network. |
| `origin` | | `import` (default), `logged` or `outbound` (sent with Flaghoist Outbound). |
| `kind` | | A registered kind; default: the network's content style's kind. |
| `reaction`, `reaction_target` | | Kind `reaction` only: a registered reaction (default `like`); `comment` for a reaction to a comment. |
| `content_html` | | Block markup, mentions already linked; passed through `wp_kses_post()`. |
| `published_gmt` | yes | Strict ISO 8601. A bare date is midnight UTC; no offset means UTC. Impossible and future dates are refused. |
| `status` | | `publish` (default), `private` or `draft`. |
| `remote_post_id`, `remote_post_url`, `remote_local_id` | | The platform's id (what duplicate detection uses), address, and a server-local id when a protocol needs one. |
| `reference_url` | | Replies, quotes, reposts, reactions: the other post's address. |
| `quoted` | | The copy of the other post: `url`, `author_name`, `author_handle`, `author_url`, `published_gmt`, `content_html`, `image_ids`, `link`, `unavailable`. |
| `media_ids` | | Attachment ids already in the Media Library, in order. Mark pictures you copied with the post meta `_flaghoist_log_copied` = `import`, so they go with their entry. |
| `link` | | `{ url, title, description, image_id }`. |
| `video` | | `{ url, thumbnail_url, title }`; required for a video network. |
| `title` | | The post's own title on a long-form network (content style with a title field); else the video's title, else words from the text. Kept as typed on one line (words that look like tags stay, escaped). |
| `hashtags` | | Extra hashtags; those in the text are found automatically. |
| `language` | | Code or English name. |
| `parent_post_id` | | The previous post of a self-thread. |
| `stats_snapshot` | | Counts at import time. |
| `audience` | | Why the entry is private (an importer's note). A note starting with `Unknown` puts the entry in the review queue. |
| `group` | | Cross-post group: entries that are the same post on several networks share it ("Also posted to"). |

Error codes: `flaghoist_log_duplicate` (data: `existing_id`), `flaghoist_log_network_mismatch`, `flaghoist_log_no_account`, `flaghoist_log_no_network`, `flaghoist_log_invalid_item`, `flaghoist_log_invalid_date`.

On insert: title and address word generated, terms assigned (network, project, kind, hashtags, language), the copy stored and its text made searchable, the platform id registered in the duplicate index (the unique index decides; a losing insert deletes its own post), every picture given alt text, then `flaghoist_log_archived_post_inserted` with `( $post_id, $item, $account )`.

## Updating

`flaghoist_log_update_archived_post()` accepts `content_html`, `status`, `media_ids`, `link`, `video`, `quoted`, `remote_post_url` and `audience`, and refuses entries that other plugins wrote (origin not `import`, `logged` or `outbound`). Hashtags already on the entry are kept.

## Receiving from another site

Flaghoist Outbound on another site sends through the REST route `flaghoist-log/v1/incoming`, which calls `flaghoist_log_insert_archived_post()` with origin `outbound`: docs/developer/incoming.md.

## Batches

```php
flaghoist_log_archive_begin_batch();
foreach ( $chunk as $item ) {
	flaghoist_log_insert_archived_post( $item );
}
flaghoist_log_archive_end_batch();
```

Batches nest. Term counting waits for the outermost end; the year index cache is cleared once; then `flaghoist_log_archive_batch_ended`.

## Networks and accounts

The API never creates a network or an account silently. An importer that needs a network asks the site owner, then calls `flaghoist_log_create_network()` (`network_key`, `label`, `publisher`, `handle_style`, `url_template`, `example`, `content_style`, `icon`). An existing key or an unregistered content style is refused.

An account's connection details (for reading posts that need a login) come from `flaghoist_log_get_account_connection()`. They are stored encrypted in the site's options (README, Secrets); never print, log or send them anywhere but the account's own server.
