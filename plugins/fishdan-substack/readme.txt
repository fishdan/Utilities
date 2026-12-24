=== fishdan Substack Publisher ===
Contributors: fishdan
Tags: substack, newsletter, publishing
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Creates a Substack draft from a new WordPress post, and optionally publishes it with subscriber email.

== Description ==

fishdan Substack Publisher connects one WordPress site to one Substack publication. When a selected post type is published for the first time, the plugin converts supported Gutenberg blocks to Substack's document format and creates a draft. It can also set the featured image as the Substack cover.

The default mode is drafts only. Publishing and emailing subscribers is a separate, explicit setting.

This plugin does not update or delete Substack posts. Editing a WordPress post after it has been sent does not send another email.

**Important:** Substack does not offer a public API for this. The plugin uses the private endpoints used by Substack's own editor, authenticated with your browser session cookie. Those endpoints can change, and cookies expire. Only use this with a publication you own, and review Substack's current terms before relying on it.

**Supported content**

* Paragraphs, headings, lists, quotes, code blocks, preformatted text, separators, and groups/columns.
* Bold, italic, links, inline code, and line breaks.
* Featured images.

Unsupported blocks stop the automatic publish and mark the post for review. The plugin does not send a partial article to subscribers.

== Installation ==

1. After the plugin has a dedicated repository under the fishdan-plugins organization, download fishdan-substack.zip from that repository's GitHub release and upload it in Plugins > Add New > Upload Plugin. WordPress installs it as wp-content/plugins/fishdan-substack.
2. Activate the plugin.
3. Go to Settings > Substack Publisher.
4. Enter your publication URL and session cookie.
5. Save and use Test connection.
6. Leave the mode as drafts only until you have checked the generated drafts.
7. To email subscribers, explicitly select Publish and email subscribers.

The first installed copy must already include the GitHub update checker. Later versions can then be installed from Dashboard > Updates or the Plugins screen when a newer release of the configured repository publishes fishdan-substack.zip.

== Updates ==

This plugin checks GitHub releases of a configurable repository. Set DFISH_SUBSTACK_GITHUB_REPO, or the dfish_substack_github_repo filter, to owner/name of the dedicated fishdan-plugins repository. Do not point updates at fishdan/Utilities. That repository holds several plugins and a shared release stream.

The checker ignores releases that do not include the asset fishdan-substack.zip. When a matching release has a newer version, WordPress offers the update on Dashboard > Updates and on Plugins.

Do not create a fishdan/Utilities tag or release for this plugin. After the dedicated repository exists, set the plugin header Version, DFISH_SUBSTACK_VERSION, and Stable tag to the same number, set DFISH_SUBSTACK_GITHUB_REPO and the workflow RELEASE_REPOSITORY to that owner/name, and create a GitHub release tagged vMAJOR.MINOR.PATCH such as v0.1.1. The workflow attaches fishdan-substack.zip. The workflow fails if those version strings do not match the tag.

The session cookie is usually named substack.sid, or connect.sid on older sessions. Copy the value from DevTools > Application > Cookies for your publication domain in a browser where you are signed in. Leave Show URL-decoded unchecked. It is a password and is stored encrypted using your WordPress security salts. The settings page shows the saved value to administrators.

== Frequently Asked Questions ==

= Does this use an official Substack API? =

No. Substack does not provide a public API for creating posts. The plugin relies on private endpoints and a browser session cookie.

= Will publishing a WordPress post email subscribers? =

Only when Publish and email subscribers is selected. Drafts-only mode never calls Substack's publish endpoint.

= What happens when the cookie expires? =

The plugin stops and shows a connection error. Sign in to Substack again, copy a fresh substack.sid cookie, and test the connection.

= What happens to unsupported blocks? =

The post is marked as needing review and nothing is sent to Substack. This prevents subscribers from receiving an incomplete article.

= Can it update a post that is already live? =

No. This version only handles first publication. It never rewrites a live Substack post.

== Troubleshooting ==

= WordPress says the plugin file does not exist =

The web server cannot read the plugin files. Owner-only permissions such as 700/600 cause WordPress to deactivate the plugin. Make the files readable by the web server user, then activate again.

= I only see substack.sid, not connect.sid =

Copy substack.sid. Current Substack sessions use that name. Do not copy substack.lli.

= Which publication URL should I use? =

Use the publication homepage, such as https://yourname.substack.com. Do not use the profile URL https://substack.com/@yourhandle, and do not use https://substack.com.

= Test connection says Subscription not found =

That message came from the reader-subscription endpoint. Current plugin versions look up the publication and signed-in profile instead. Update the plugin if you still see it.

= Test connection says the session cookie was rejected =

Paste the full substack.sid value, click Save connection, confirm the saved value still starts with s%3A, then click Test connection. Test connection uses the last saved cookie. WordPress sanitize_text_field() must not be used on the cookie, because it strips %xx sequences.

= I published a post and no Substack draft appeared =

The plugin queues WP-Cron. Cron runs when someone loads the WordPress site, and the site hostname must resolve on the server. Check the Substack box on the post editor for Queued, Needs review, or Connection needed.

= Does every WordPress user trigger a Substack draft? =

Any user who can publish an enabled post type can trigger it. By default only Posts are enabled. The Substack byline is the connected Substack account.

== Changelog ==

= 0.1.1 =
* Adds a Publish on Substack button on the post edit screen for users who can publish posts. The button opens the stored Substack draft, or the publication drafts list, in a new tab. It does not publish or email.
* Checks a configurable GitHub repository for fishdan-substack.zip and offers WordPress dashboard updates. The repository must be the dedicated fishdan-plugins repo, not fishdan/Utilities.

= 0.1.0 =
* Initial release.
* Gutenberg block conversion.
* Encrypted connection settings.
* Drafts-only and publish-and-email modes.
* Per-post status and error reporting.