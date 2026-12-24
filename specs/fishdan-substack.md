# fishdan Substack Publisher

Import the WordPress plugin currently developed at `/var/www/wpdev/wp-content/plugins/fishdan-substack` into `plugins/fishdan-substack`. Version `0.1.0`. Requires WordPress 6.2+ and PHP 8.0+.

## Purpose

Connect one WordPress site to one Substack publication. When a selected public post type is published for the first time, convert supported Gutenberg content to Substack's document format and create a draft. Optionally publish that draft and email subscribers.

Default mode is drafts only. Publish-and-email is a separate explicit setting.

## Behavior

- Settings live at **Settings > Substack Publisher**. Connection needs an HTTPS publication root URL and the browser session cookie. The current cookie name is `substack.sid`; older sessions may still show `connect.sid`. The plugin sends both cookie names with the same pasted value.
- Test connection reads `GET /api/v1/publication` on the publication host and `GET /api/v1/user/profile/self` on `substack.com`. It does not use `GET /api/v1/subscription`, which is the reader-subscription endpoint and returns 404 when the author is not subscribed as a reader.
- The cookie is stored encrypted with AES-256-GCM using a key derived from WordPress salts. The settings page shows the saved value to administrators so they can confirm what was stored. Saving must preserve `%` encodings such as `%3A`, `%2F`, and `%2B`; WordPress `sanitize_text_field()` strips those sequences and must not be used on the cookie. Changing the publication URL without pasting a new cookie clears the old cookie so it is not sent to a different host.
- First transition to `publish` for an enabled post type queues WP-Cron work. Later edits, republishes, or posts that already have plugin state are not sent again.
- Draft mode creates a Substack draft, sets the slug from the WordPress post name, and never calls the publish endpoint.
- Publish-and-email mode publishes only after Substack confirms the draft is still unpublished. The publish request is not retried automatically. If the response is ambiguous and Substack reports the post live, the plugin records published and does not send again.
- Featured image handling: cover plus first body image, cover only, or omit. Excerpt may be used as the Substack subtitle.
- Unsupported blocks or HTML fail closed: the post is marked needs review and nothing is sent.
- Per-post status appears in a side meta box and a posts-list column. Admins can retry or check Substack status. Retry after a live publish only re-checks status.
- Users with `publish_posts` also see a **Publish on Substack** button in that meta box. It links to the stored draft editor URL, or to a URL built from the stored draft ID and publication URL, or to the publication drafts list. The button does not publish or email. See `specs/fishdan-substack-publish-button.md`.
- Uninstall deletes local options, post meta, and scheduled hooks. It does not change Substack posts.

## Supported conversion

Paragraphs, headings, lists, quotes, code blocks, preformatted text, separators, and groups/columns. Inline bold, italic, links, code, and line breaks. Nested lists, tables, images in the body, embeds, galleries, audio/video, and raw HTML are unsupported in this version.

## Constraints

- Substack has no public API for this. The plugin uses the private editor endpoints with the author's session cookie. Cookies expire. Use only with a publication the site owner controls.
- No update or delete path for Substack posts.
- Substack HTTP goes through the WordPress HTTP API. GitHub update checks use the vendored Plugin Update Checker library.
- Do not commit cookies, salts, or other secrets.

## Out of scope for this import

- WordPress.org packaging. GitHub release updates are specified in `specs/fishdan-substack-github-updates.md`. Local wpdev development uses a symlink from `/var/www/wpdev/wp-content/plugins/fishdan-substack` to this repo copy so there is only one tree to edit.
- Publish-and-email against a real publication. Drafts-only live testing was done on the local wpdev site.

## Checks

- `php -l` on every plugin PHP file
- Offline harness: `wp eval-file plugins/fishdan-substack/tests/run.php` from a WordPress install that can load the plugin, using the fake HTTP client in that file
