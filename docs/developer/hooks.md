# Hooks

**Names in the code.** Two things have one name on the screens and another in the code, because the code's names are stored on sites and used by other plugins, so they stay. The **timeline** is `wall` in the code: the setting keys `wall_slug` and `wall_location`, the blocks `flaghoist-log/wall-filters`, `wall-filter` and `wall-year-index`, the pattern `flaghoist-log/wall-feed`, the filters `flaghoist_log_scope_wall_query` and `flaghoist_log_wall_per_page`. A **project** is a `workspace` in the code: the taxonomy `flaghoist_log_workspace`, the `workspace_id` of an account, the filter `flaghoist_log_workspace_other_uses`. The REST routes say `projects`.

## Actions

| Action | Arguments | When |
|---|---|---|
| `flaghoist_log_loaded` | none | End of the plugin's boot (`plugins_loaded`, priority 5). Plugins that build on the timeline hook in here. |
| `flaghoist_log_archived_post_inserted` | `int $post_id, array $item, array $account` | After the archive API inserted an entry. |
| `flaghoist_log_archive_batch_ended` | none | When the outermost archive batch ends. |
| `flaghoist_log_network_saved` | `int $id, array $data` | After a network was created or changed (store your own fields as term meta). |
| `flaghoist_log_account_saved` | `int $id, array $data` | After an account was created or changed. |

## Filters

### Content and display

| Filter | Value, arguments | Default |
|---|---|---|
| `flaghoist_log_content_styles` | `array $styles` (key → entry) | `short_text`, `long_form`, `video`. |
| `flaghoist_log_kinds` | `array $kinds` (slug → label) | post, reply, repost, quote, video, article, reaction. |
| `flaghoist_log_reactions` | `array $reactions` (slug → `label`, `emoji`, `line`) | 12 LinkedIn and Facebook reactions. |
| `flaghoist_log_language_names` | `array` (lowercase name → code) | For reading language names in exports. |
| `flaghoist_log_entry_text_html` | `string\|null $html, int $post_id` | `null`: the plugin renders the text. A publisher returns HTML for entries it owns. |
| `flaghoist_log_display_text` | `string $text` | Text before it becomes a plain-text title or excerpt (a publisher turns its mention tokens into names). |
| `flaghoist_log_network_icon_html` | `string $html, array $network` | The network's icon picture; sanitised to an image or a simple inline SVG. |
| `flaghoist_log_video_discover_hosts` | `string[] $hosts` | `[]`. Hosts (PeerTube servers) allowed for oEmbed discovery on public pages. |

### The timeline query

| Filter | Value, arguments | Default |
|---|---|---|
| `flaghoist_log_scope_wall_query` | `bool $apply, WP_Query $query, string $view` | `true`. `false` lets you build your own query for that request. |
| `flaghoist_log_wall_per_page` | `int` | `20`. |

### Data and other plugins

| Filter | Value, arguments | Default, answered by |
|---|---|---|
| `flaghoist_log_post_language` | `string\|null $language, int $post_id` | `null`. A publisher: the post's language. |
| `flaghoist_log_contact_handle_by_name` | `array\|null $found, string $name, string $network_key` | `null`. A publisher's contacts: `{ handle, profile_url }`. |
| `flaghoist_log_network_other_uses` | `int $count, int $network_id` | `0`. A used network cannot be deleted. |
| `flaghoist_log_workspace_other_uses` | `int $count, int $workspace_id` | `0`. A used project cannot be deleted. |
| `flaghoist_log_can_retire_account` | `true\|WP_Error $allowed, int $id` | `true`. A publisher refuses while the account has unsent posts. |
| `flaghoist_log_entry_editor_applies` | `bool $applies, WP_Post $post` | `true`. A publisher keeps its unsent posts out of the entry sidebar. |

### Pictures, requests, diagnostics

| Filter | Value, arguments | Default |
|---|---|---|
| `flaghoist_log_delete_unused_pictures` | `bool $delete, WP_Post $post` | `true`: copied pictures go with a permanently deleted entry. |
| `flaghoist_log_picture_in_use` | `bool $in_use, int $attachment_id, int $deleted_post_id` | `false`. Return `true` to keep a picture your code uses. |
| `flaghoist_log_wayback_interval` | `float $seconds` | `1.0` between Wayback Machine requests. |
| `flaghoist_log_update_checks` | `bool $enabled` | `true` unless the plugin folder is a git working copy. |
| `flaghoist_log_debug` | `bool $enabled` | `false`. Diagnostic lines (hosts and paths, never tokens) in PHP's error log. |

A function that does not know a field never wipes it: `Networks::update()` and `Accounts::update()` change only the keys they are given.
