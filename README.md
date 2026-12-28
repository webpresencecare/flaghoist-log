# Flaghoist Log - Social Archive

A timeline on your own WordPress site for everything you post on social networks: log or import the posts you already made, keep a copy of what you quoted or reposted, and show it all with filters, ready-made blocks and block templates.

Requires WordPress 7.2 and PHP 8.4. Independent plugin: it shares nothing with other plugins.

The family: **Flaghoist Log** (this one: the timeline, works alone), **Flaghoist Log Import** (imports from platform export files) and **Flaghoist Outbound** (writes once, publishes to several networks). Both build on Log; Log needs neither.

## What it does

**On the site**

- The timeline at `/timeline/` (any word you like; a site that ran an earlier version keeps `/wall/`), or as the site's main content; archives by network, project, kind (post, reply, repost, quote, video, article, reaction), hashtag and language (`/network/<key>/`, `/project/<slug>/`...).
- A filter form (network, project, kind, language, year, text) and a year index: plain HTML, no JavaScript, no login, no REST API needed.
- RSS feeds: the timeline's (`/timeline/feed/`) and each archive's, as WordPress makes them. **RSS feeds of log posts** (Log settings, Timeline; on by default) switches them off on their own, whatever Settings, Reading say: then the timeline's and its archives' feeds, an entry's comments feed and, when the timeline is the site's main content, the date and search feeds answer "not found" (the theme's 404 template), and pages no longer announce them (`<link rel="alternate">`). The site's other feeds stay; its search feed then leaves log posts out. The site's main feed never lists log posts.
- Threads collapsed in the feed and shown whole on their first post's page. Replies, quotes and reposts show a copy of the original post (author, text, pictures), kept even if the original is deleted. Reactions ("Liked a post by …"). Link cards with a picture copied to the Media Library, the Wayback Machine for dead links. YouTube and PeerTube videos embedded by address, never copied. Every picture has alt text.

**For the theme**

- Block templates for the timeline, each archive and each entry (`flaghoist-log//single-flaghoist_log_post`, `//archive-flaghoist_log_post`, `//taxonomy-flaghoist_log_<taxonomy>`), editable in the Site Editor; a theme's own templates win.
- Fifteen blocks (`flaghoist-log/post-text`, `media`, `link-card`, `video`, `reference`, `quoted-post`, `also-posted-to`, `posted-on`, `entry-date`, `remote-link`, `post-meta-line`, `thread`, `wall-filters`, `wall-filter`, `wall-year-index`) and the pattern `flaghoist-log/wall-feed`. Designed like core blocks (colour, typography, spacing, border), real entries in the editor (preview route `flaghoist-log/v1/block-preview`). Registered in one call from `build/blocks/blocks-manifest.php`.
- Block bindings source `flaghoist-log/entry`: a core Paragraph, Heading, Button or Image can show an entry's address, network, account, link card, video...
- A normal post type (`flaghoist_log_post`): a Query Loop shows entries like any content. The class `flaghoist-log-default-query` on a loop's Post Template leaves out hidden cross-posts.

**In the admin** (the **Flaghoist** menu, shared with Flaghoist Log Import and Flaghoist Outbound when they are active; `manage_options`)

- **Log a post** (the button at the top of All log posts): paste an address; Bluesky, Fediverse, LinkedIn and video posts are read for you, anything else is a short form. Nothing is saved before you check it.
- **Log settings**, one page with tabs: **Accounts**, **Networks**, **Projects**: DataViews lists and DataForm forms. A network's protocol decides what it can do, never its key or label. An account may hold connection details for reading (server and access token; for Bluesky identifier and app password), needed only for posts that require a login: kept encrypted (see Secrets below), never shown again, never in REST answers or logs. Retired accounts keep their entries. **Hashtags** and **Languages** (core's term screens, with the same tabs). **Timeline**: the timeline's address and place, kinds left out of the unfiltered feed, the RSS feeds of log posts (on or off, see below), the archives' address words, data removal.
- **All log posts** (core's list): Network, Kind, Hashtags, Origin and Audience columns; filters; the private entries review (a **To review** view, the Audience filter, bulk "Make public" and "Keep private (reviewed)").
- **The entry editor**: panels in the block editor's sidebar for every field (account, kind, language, platform address and id, thread, pictures, link card, video, the copy of the original, reaction). A save that would break something (a platform id another entry holds, a thread that loops) is refused whole, with the reason.
- Activated for the whole network: Network Admin, Settings, Flaghoist Log (data removal on every site).
- Deleting an entry permanently also deletes the pictures copied for it when nothing else uses them.
- Copied pictures are attached to the entry that shows them, so they follow its visibility: the REST API's media list never gives visitors the pictures of a private, draft or password-protected entry. A password-protected entry shows the password form instead of its content.

**For developers**

- The archive API (`flaghoist_log_insert_archived_post()` and friends, `docs/developer/archive-api.md`): race-safe duplicate detection through the one table, `{prefix}flaghoist_log_remote_ids`.
- Registries (content styles, kinds, reactions) and filters: `docs/developer/hooks.md`, which also explains the two names in the code that differ from the screens' (`wall` for the timeline, `workspace` for a project).
- The incoming route (`flaghoist-log/v1/incoming`, `docs/developer/incoming.md`): Flaghoist Outbound on another site sends its posts here, signed in with an application password of a user with the Author role on this site (`docs/user/receiving-posts.md`).
- WP-CLI: `wp flaghoist-log reindex`, `wp flaghoist-log fix-alt [--dry-run]`, `wp flaghoist-log attach-pictures [--dry-run]` (attaches pictures copied before 0.2.3 to their log post, so they follow its visibility).

## Data model

| Kind | Name | Notes |
|---|---|---|
| Post type | `flaghoist_log_post` | Public, archive at the timeline's address; comments closed. Address word `YYYYMMDD-HHMMSS-<network key>` (UTC). |
| Taxonomies (public) | `flaghoist_log_network`, `flaghoist_log_workspace` (Project), `flaghoist_log_kind`, `flaghoist_log_hashtag`, `flaghoist_log_language` | Networks: key = slug, term meta `_flaghoist_log_publisher`, `_handle_style`, `_url_template`, `_example`, `_content_style`, `_icon`, `_icon_image`. Projects: `_flaghoist_log_color`. |
| Taxonomies (private) | `flaghoist_log_account`, `flaghoist_log_flag` (term `sibling`) | Accounts: term meta `_flaghoist_log_network`, `_workspace`, `_handle`, `_profile_url`, `_retired`. |
| Post meta | `_flaghoist_log_origin`, `_network_key`, `_remote_id`, `_remote_local_id`, `_remote_url`, `_reference_url`, `_link_url`, `_link_title`, `_link_description`, `_link_image_id`, `_video_url`, `_video_thumbnail_url`, `_media_ids`, `_quoted`, `_reaction`, `_reaction_target`, `_audience`, `_audience_reviewed`, `_audience_released`, `_stats`, `_sent_at`, `_group` | REST: the address, link card and video address only. The rest through the entry editor's field `flaghoist_log_entry` (edit context, `manage_options`). |
| Attachment meta | `_flaghoist_log_copied` (`card` or `import`), `_flaghoist_log_source` | Only marked pictures are ever deleted automatically; a picture is copied once per address. |
| Table | `{prefix}flaghoist_log_remote_ids` | `network_key`, `remote_hash` (SHA-1), `post_id`; unique on the first two. Derived; `reindex` rebuilds it. |
| Secrets | options `flaghoist_log_secret_account_<id>` (not autoloaded) | Accounts' connection details, encrypted (`Secrets`). |
| Options | `flaghoist_log_settings` (`wall_slug`, `wall_location`, `hidden_kinds`, `feeds`, `bases`, `delete_data`), `flaghoist_log_db_version`, `flaghoist_log_flush_rewrite`; network `flaghoist_log_network` | |
| Transients | `flaghoist_log_year_counts`, `flaghoist_log_card_<md5>` (link cards: 30 days, failures 1 day), `flaghoist_log_oe_<md5>` (video embeds), `flaghoist_log_release` (site transient, updates) | |
| REST | `flaghoist-log/v1`: networks, accounts, projects, settings, network settings, log existing post, link card, block preview, incoming (posts sent from another site's Flaghoist Outbound, `docs/developer/incoming.md`) | `manage_options` on the site (network settings: `manage_network_options`); the block preview for people who can edit log posts. |

## Secrets

Accounts' connection details are encrypted with libsodium (`sodium_crypto_secretbox`, bundled with WordPress through sodium_compat, so available on every server), with a random nonce for every write, and stored base64-encoded in one option per account, never autoloaded. The key is derived with `sodium_crypto_generichash` from the site's `SECURE_AUTH_KEY` and `SECURE_AUTH_SALT` (`wp_salt( 'secure_auth' )`) and the option's name. **Changing the site's salts makes the saved details unreadable**: they then read as absent (never an error), and must be entered again in Log settings, Accounts.

If `wp-config.php` does not define `SECURE_AUTH_KEY` and `SECURE_AUTH_SALT` (or still has the default phrase), WordPress keeps generated ones in the database, and a copy of the database is then enough to read the stored credentials: define them in `wp-config.php`.

## Uninstall

Deleting the plugin always deletes the accounts' saved connection details (the encrypted secrets), on every site: a credential never stays behind. Everything else stays unless "Delete this site's timeline when the plugin is deleted" is on (Log settings, Timeline; activated for the whole network, the network's setting covers every site); after a new installation the accounts are there and ask for their connection details again.

On a network, a site that is deleted takes its `flaghoist_log_remote_ids` table with it when the plugin is loaded in the request that deletes the site: activated for the whole network, or active on the network's main site. Otherwise (the plugin active only on other sites) WordPress drops its own tables only and that one table stays in the database: drop it by hand.

## Privacy

The timeline shows what the site owner posted publicly. Copies of the posts they quoted or answered include other people's names and words, as on the platform, kept even if the original is deleted. Entries that were not public on their platform stay private. No cookies, no visitor data. Settings, Privacy has a suggested text.

## Outside services

When an administrator asks (Log a post, a link card, a video):

- The post's platform: Bluesky's public API (`public.api.bsky.app`), the Fediverse server in the address (or, with connection details, the account's own server over HTTPS), LinkedIn's public post page, the video's oEmbed provider.
- The linked page, for a link card; the Wayback Machine (`archive.org`) when the page is gone.

Without anyone asking:

- **When a page shows a video entry, also to a visitor**: the server asks the video's oEmbed provider for the player (the Video block; only the providers WordPress knows, and the hosts `flaghoist_log_video_discover_hosts` allows, whose page is then read to find it). Sent: the video's address, nothing about the visitor. The answer is cached for a week (no player: an hour), so the provider is asked again when that copy expires, not on each view. The visitor's browser then loads the player from the provider.
- **GitHub** (`api.github.com` and its download host): update checks about twice a day, and the download when you update. No site or visitor data is sent. A release that needs a newer WordPress or PHP than the site has is not installed: WordPress refuses it where it checks, and the plugin's updater refuses the download in every other case.

## Development

The blocks, the editor parts and the admin screens are built with `@wordpress/scripts` (`src/` into `build/`, committed: the release zip ships it as built and tested). The blocks build also writes `build/blocks/blocks-manifest.php` (`--blocks-manifest`), which registers every block in one call (`wp_register_block_types_from_metadata_collection()`): a new block is a new folder in `src/blocks/`, nothing to add in PHP. Block icons come from `@wordpress/icons`, menu icons are core icon names (`core/<name>`, `wp-includes/assets/icon-library-manifest.php`). The public timeline needs no JavaScript (the filters are a plain form); front-end behavior, if any is added, uses the Interactivity API. Typography and border supports keep core's `__experimental*` names: core 7.2 has no stable ones yet. DataViews and DataForm (`@wordpress/dataviews/wp`) are bundled: WordPress does not provide it. After every build, `bin/guard-build.mjs` adds the direct access guard to the generated PHP files (`bin/build-zip.sh` refuses a build without it), and `bin/third-party-notices.js` writes `build/third-party-notices.txt`: the npm packages whose code webpack put into the built files (`webpack.config.js` adds that list to wp-scripts' own configuration), each with its version, license and license text.

```
npm install
npm run format
npm run build
npm run lint:js
npm run lint:style
```

PHP checks (`composer install` brings the tools):

```
vendor/bin/phpcs --standard=phpcs.xml.dist
vendor/bin/phpstan analyse -c phpstan.neon.dist
bash bin/install-wp-tests.sh /tmp/wp-tests      # the newest WordPress release and its test library (WP_BUILD=nightly: the nightly); DB_NAME, DB_USER, DB_PASSWORD, DB_HOST
export WP_TESTS_DIR=/tmp/wp-tests/develop/tests/phpunit WP_TESTS_CONFIG_FILE_PATH=/tmp/wp-tests/wp-tests-config.php
vendor/bin/phpunit                              # multisite
vendor/bin/phpunit -c phpunit-single.xml.dist   # single site
```

PHPUnit runs on its own test database, never on a site's data.

**Browser tests.** The Playwright tests in `tests/e2e/` are not run on GitHub, and nothing in this repository installs or configures Playwright. To run them you need `@playwright/test` and `@axe-core/playwright` installed yourself; a Playwright configuration of your own (`testDir` this folder, `baseURL` the site's address, and the stored login of an administrator of that site); and WP-CLI (`wp`) on the same machine, working on that site. The tests read one environment variable, `E2E_WP_PATH` (the WordPress folder; without it WP-CLI finds WordPress from the folder the tests run in). They expect a WordPress site used for tests, never a live one: in English, with pretty permalinks, and Flaghoist Log active with its settings as on a new site (the timeline at its own address, the RSS feeds of log posts on). They create and delete a network, a project, an account and log posts, and put back the settings they change.

**Translations.** `languages/flaghoist-log.pot` is the template translators start from, made with WP-CLI from the PHP files and the built scripts. Refresh it after `npm run build` when texts have changed, from the plugin's folder:

```
wp i18n make-pot . languages/flaghoist-log.pot --exclude=node_modules,vendor,tests,src,bin,stubs,dist --headers='{"Report-Msgid-Bugs-To":"https://github.com/webpresencecare/flaghoist-log/issues"}'
```

**On GitHub** (`.github/workflows/ci.yml`, every push to `main` and every pull request): php -l on PHP 8.4, 8.5 and 8.6, PHPCS, PHPStan (PHP 8.4), JavaScript and style lint with a fresh build equal to the committed `build/`, PHPUnit multisite and single site on PHP 8.4, 8.5 and 8.6 against the newest WordPress release and the nightly (`bin/install-wp-tests.sh`). Playwright stays local (it needs a running WordPress site). Wait for the green tick on the commit before tagging a release: a tag `vX.Y.Z` builds `<slug>.zip` (`bin/build-zip.sh`) and publishes the release.

## Security

Please report vulnerabilities privately, never in a public issue: see [SECURITY.md](SECURITY.md).

## Contributing

Reviews, tests and issues are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

GPL-2.0-or-later. The built scripts contain code of npm packages under their own licenses (most of them MIT): `build/third-party-notices.txt`, also in the release zip, names each one with its version and its license text.
