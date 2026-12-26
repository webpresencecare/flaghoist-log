# Incoming route

How Flaghoist Outbound on another site puts what it sent onto this timeline. Since Flaghoist Log 0.2.0. Implemented in `includes/class-incoming.php`.

## Authentication and permission

Every request must be made by a user who may publish log posts and upload files on this site (the log post type's `publish_posts`, and `upload_files`: an Author or above; `Incoming::can_receive()`). Senders sign in with an **application password** of that user (core's REST authentication, HTTP Basic over https): use a dedicated user with the Author role, never an administrator, since an application password cannot be limited to one route. Anonymous requests get 401, users without the capabilities (a Contributor, a Subscriber) 403.

## `GET /wp-json/flaghoist-log/v1/incoming`

What the sender's Test reads: the password works, and which accounts can receive.

```json
{
	"api": 1,
	"version": "0.2.0",
	"accounts": [
		{ "network_key": "fedi", "handle": "me@social.example", "label": "Me on the Fediverse", "retired": false }
	]
}
```

`api` changes only for a breaking change. Accounts without a handle are left out (they cannot be matched).

## `POST /wp-json/flaghoist-log/v1/incoming`

One sent post (JSON body). The entry is written by the archive API (`flaghoist_log_insert_archived_post()`) with origin `outbound`, so everything that function does applies: title, slug, terms, duplicate index, alt text, `flaghoist_log_archived_post_inserted`.

| Field | Required | Notes |
|---|---|---|
| `network_key` | yes | The network's key on this timeline (lowercase letters, digits, `-`, `_`). |
| `handle` | yes | The account's handle. Compared with this timeline's accounts on that network without the leading @, in any case; an account in use wins over a retired one. |
| `published_gmt` | yes | Strict ISO 8601 (as the archive API). |
| `remote_post_id` | yes | The platform's id: the duplicate key (with the network). |
| `remote_post_url` | | Where the post is. |
| `content_html` | | The final HTML (block markup); passed through `wp_kses_post()`. |
| `title` | | Long-form networks only (content style with a title field). |
| `media_ids` | | Up to 20 attachment ids **of this site** (upload them first through `POST /wp-json/wp/v2/media`), in order. Each must be an attachment the user may edit. Empty alt text gets the timeline's default. |
| `link` | | `{ url, title, description, image_id }`; `image_id` follows the `media_ids` rule. |
| `video` | | `{ url, thumbnail_url, title }`. |
| `language` | | Code or English name. |
| `hashtags` | | Extra hashtags (those in the text are found anyway). |
| `group` | | The sender's cross-post group, prefixed by the sender so groups of different senders never meet (Outbound: `outbound-<md5 of the sending site's home address>-<broadcast id>`). Letters, digits, `.`, `_`, `:`, `-`. Entries of one group show "Also posted to" each other. |
| `status` | | `publish` only. |

Answers:

| Status | Body | When |
|---|---|---|
| 201 | `{ "id": 123, "url": "https://…", "duplicate": false }` | A new entry. |
| 200 | `{ "id": 99, "url": "https://…", "duplicate": true }` | Already on the timeline (same network and platform id, same account): nothing changed. Retries are safe. |
| 409 | `flaghoist_log_duplicate_other_account` | That network and platform id are already on the timeline, on another account: the sender's ids clash (it must send an id unique on the network). Nothing changed. |
| 422 | `flaghoist_log_no_matching_account` | No account with that network key and handle; the message names both. |
| 400 | `flaghoist_log_invalid_media`, `flaghoist_log_invalid_date`, `flaghoist_log_invalid_item`, `rest_invalid_param` | A picture that is not this site's or not the user's to use; a bad date; a field of the wrong shape. |
| 401, 403 | `rest_forbidden` | Not signed in, or a user who may not publish log posts or upload files (below Author). |
| 500 | `db_insert_error` | The database refused the entry: worth trying again later. |

After a 201, each picture of the post with no parent, uploaded by the same user and not yet marked is marked as copied by the timeline (`_flaghoist_log_copied` = `import`), so deleting the entry for good, or the timeline on uninstall, deletes it when nothing else uses it. Pictures uploaded for a post that is then refused stay in the Media Library; a sender should reuse them on its next try instead of uploading them again (Outbound remembers them per timeline).
