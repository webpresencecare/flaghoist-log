=== Flaghoist Log - Social Archive ===
Contributors: patricia70
Tags: social media, archive, mastodon, bluesky, block
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 0.3.9
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A timeline on your own site for everything you post on social networks: log or import your posts and show them with filters, blocks and templates.

== Description ==

Your posts on social networks are scattered across platforms that can change their rules, lose your data or close. Flaghoist Log keeps them on your own site, as a public, searchable archive: one entry per post, with its text, pictures, link card, date and a link back to where it was published.

* **Log an existing post**: paste the address of something you posted. Bluesky, Fediverse, LinkedIn and video posts are read for you; anything else is a short form. Nothing is saved before you check it.
* **The timeline**: at /timeline/ or as your site's main content, with archives by network, project, kind, hashtag and language, a filter form and a year index that need no JavaScript. Its RSS feeds can be switched off on their own.
* **Copies of what you answered**: replies, quotes and reposts keep a copy of the original post, in case it is deleted.
* **For your theme**: block templates, fifteen blocks designed like core blocks, a feed pattern and block bindings.
* **Private entries**: posts that were not public stay private, with a review screen.
* **Networks, accounts and projects**: your own accounts, grouped by brand or project. Connection details, only needed to read posts that require a login, are stored encrypted in the site's database (libsodium, with a key derived from the site's security keys and salts in wp-config.php). If those salts change, enter the connection details again. If wp-config.php does not define SECURE_AUTH_KEY and SECURE_AUTH_SALT (or still has the default phrase), WordPress keeps generated ones in the database, and a copy of the database is then enough to read the stored credentials: define them in wp-config.php.

Flaghoist Log Import (imports from export files) and Flaghoist Outbound (publishing) build on it. It works alone. Flaghoist Outbound on another site can also send its posts here, with an application password you give it.

Security: please report vulnerabilities privately through GitHub: https://github.com/webpresencecare/flaghoist-log/security/advisories/new . Never in a public support thread.

== Privacy ==

The timeline shows what you posted publicly. Copies of posts you quoted or answered include other people's names and words, as on the platform. Entries that were not public stay private. The plugin sets no cookies and keeps no visitor data. Settings, Privacy offers a suggested text for your privacy policy.

== External services ==

* When you log a post: the post's platform (Bluesky's public API, the post's Fediverse server or your account's own server, LinkedIn's public post page, the video's oEmbed provider). Sent: the post's address, and to your own server only your access token.
* When a link card is built: the linked page, and the Wayback Machine (https://archive.org, terms https://archive.org/about/terms.php) when the page is gone.
* When a page shows a video entry, also to a visitor, without an administrator asking: the server asks the video provider's oEmbed address for the player (only providers WordPress knows, or hosts the site allowed). Sent: the video's address, nothing about the visitor. The answer is kept for a week (an hour when there is no player), so the provider is asked again when that copy expires. The visitor's browser then loads the player from that provider.
* Updates: about twice a day the GitHub API (api.github.com), and GitHub's download host when you update. Sent: the repository's name and the plugin's name as User-Agent. GitHub terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service, privacy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

== Uninstall ==

Deleting the plugin always deletes the accounts' saved connection details (tokens and app passwords), on every site. It keeps the timeline unless "Delete this site’s timeline when the plugin is deleted" is on in its settings (activated for the whole network, the network's setting covers every site). Then it removes the entries, the pictures it copied, its terms, table and settings; your own posts, pages and uploads are never touched. If you install the plugin again later, the accounts are still there and ask for their connection details again.

== Changelog ==

= 0.3.9 =
* Ready for PHP 8.6: an internal constant has a new name, because PHP 8.6 reports the old one as deprecated. No change in behavior.

= 0.3.8 =
* Translations: texts that were one entry with two meanings are now separate entries for translators, and every hint for translators describes its own text. No change in behavior.

= 0.3.7 =
* French translation (fr_FR): every text of the plugin, in the release zip. No change in behavior.

= 0.3.6 =
* No change in behavior.
* The release zip now holds a translations template (languages/flaghoist-log.pot) and build/third-party-notices.txt: the npm packages inside the built scripts, each with its version and license.
* Docs: the developer docs explain the two names in the code that differ from the screens' (wall for the timeline, workspace for a project); the readme says what the browser tests need. Code comments say what the code does.

= 0.3.5 =
* Comments, docs and test data tidied; the note on who may use the incoming route says what the code does (an Author or above). No change in behavior.

= 0.3.4 =
* Plugins screen: the automatic updates switch stays in sight while a release the site cannot run is on offer. With 0.3.3 the screen said that automatic updates were disabled; no such release is installed either way.
* Code: the browser tests read WordPress's folder from their settings.

= 0.3.3 =
* A release that needs a newer WordPress or PHP than the site has is not installed: WordPress refuses it where it checks, and the plugin's updater refuses the download in every other case.
* Built with the newest WordPress packages. The lists follow their newer look (neutral colors for selected rows, clearer focus rings).

= 0.3.2 =
* Security: deleting the plugin now always deletes the accounts' saved connection details (tokens and app passwords), on every site, also when "Delete this site’s timeline when the plugin is deleted" is off. The timeline and the accounts still follow that setting; if you install the plugin again, the accounts ask for their connection details again.
* While "RSS feeds of log posts" is off, a feed reader that already has a copy of a feed now gets "not found" too, instead of "not modified".
* On a network, a site that is deleted takes its duplicate index table with it (when the plugin is active for the whole network or on the network's main site).
* Log settings, Timeline: the text under "Delete this site’s timeline when the plugin is deleted" says that the connection details are always deleted with the plugin.
* Docs: the readme says clearly that a video's player is looked up at the video's provider when a page shows a video entry, also for a visitor (the answer is kept for a week); how to report a security problem and how to contribute.

= 0.3.1 =
* Code: translations load through WordPress's own loading (the plugin's Domain Path, WordPress 6.8 and later); the plugin no longer calls load_plugin_textdomain(). Nothing changes on sites.

= 0.3.0 =
* New setting (Log settings, Timeline): "RSS feeds of log posts". On by default, as before. Off, the feeds that list log posts answer "not found" and pages no longer announce them, whatever Settings, Reading say: the timeline's feed (/timeline/feed/), its archives' feeds (network, project, kind, hashtag, language) and an entry's comments feed; when the timeline is the site's main content, also the date and search feeds. The site's other feeds stay, and its search feed then leaves log posts out.

= 0.2.3 =
* Security: pictures copied for log posts are now attached to their log post, so they follow its visibility. The media list of the REST API (`/wp-json/wp/v2/media`) no longer gives visitors the pictures of private, draft or password-protected log posts, nor copied pictures no published log post holds. Pictures copied by earlier versions: run `wp flaghoist-log attach-pictures --dry-run`, then without `--dry-run`, on each site with a timeline. Until then they are hidden from visitors in that list (they still show on the timeline).
* Security: a password-protected log post shows the password form instead of its text, and none of its pictures, link card, quoted post or links, until the visitor gives the password.
* Security: a hashtag or language used only by private log posts can no longer be read by its id in the REST API.
* The timeline no longer shows a logged-in reader the posts that Flaghoist Outbound has scheduled, is sending or failed to send, as if they had been posted. Private log posts still show for those who may read them.
* Deleting the plugin's data on uninstall no longer empties the whole object cache (with Redis, every site's) once per site: only the cached copies of what was deleted go.
* Deleting a reply for good no longer moves its pictures to the thread's first post.

= 0.2.2 =
* Wall templates are read through WordPress's Filesystem API.
* Code: the generated script files (`*.asset.php`, `blocks-manifest.php`) stop when opened directly.

= 0.2.1 =
* Connection details are now stored encrypted by the plugin itself (WordPress 7.2 RC removed its Secrets API). If an account shows them as not saved, enter them again.

= 0.2.0 =
* Receives posts sent with Flaghoist Outbound from another site: a protected route (the application password of a user with the Author role) puts each one on this timeline, on your account with the same network and handle. Sending the same post twice keeps one entry.
* New origin “Sent with Flaghoist Outbound”; the archive API accepts it, and a title for long-form posts.
* Requests (link cards, posts read, video embeds) name the plugin and its version only, never the site's address.
* One **Flaghoist** menu, shared with Flaghoist Log Import and Flaghoist Outbound: All log posts (with a **Log a post** button and a **To review** view), Log settings (tabs: Accounts, Networks, Projects, Hashtags, Languages, Timeline).
* The public page is now called the timeline, at /timeline/ by default; a site that ran an earlier version keeps its address (Log settings, Timeline). Blocks, templates and the pattern are named "Timeline: …".

= 0.1.1 =
* Bluesky: authors who asked to be hidden from logged-out visitors are no longer copied onto the wall (only the address is kept).
* Removed a one-off command that is no longer needed.

= 0.1.0 =
* First version: the wall, its archives and filters, fifteen blocks, templates and bindings; admin screens on DataViews and DataForm; connection details in WordPress's Secrets API.
