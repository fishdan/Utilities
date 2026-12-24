# fishdan Substack Publisher

WordPress plugin that creates a Substack draft when a selected post type is published for the first time. Publish-and-email is a separate explicit setting.

Substack has no public API for creating posts. This plugin uses the same private editor endpoints as the Substack website, authenticated with your browser session cookie. Those endpoints can change. Only connect a publication you own.

## Install

1. After the plugin has a dedicated repository under the `fishdan-plugins` organization, download `fishdan-substack.zip` from that repository's GitHub release.
2. In WordPress, open **Plugins > Add New > Upload Plugin**, choose that zip, and install it. WordPress unpacks the archive to `wp-content/plugins/fishdan-substack`.
3. You can also copy this folder to `wp-content/plugins/fishdan-substack`.
4. Make sure the web server user can read the plugin files and enter the plugin directories. Owner-only permissions such as `700` / `600` make WordPress report `Plugin file does not exist` and deactivate the plugin.
5. Activate **fishdan Substack Publisher**.
6. Open **Settings > Substack Publisher**.

The first install must be a version that already contains the GitHub update checker. After that, newer GitHub releases appear as plugin updates.

## Updates

WordPress does not check GitHub on its own. This plugin uses Plugin Update Checker to read releases of a configured GitHub repository.

`fishdan/Utilities` is the wrong release source. That repository holds several plugins and a shared release stream. The plugin is planned to move to its own repository under the `fishdan-plugins` organization. Until that repository exists, leave `DFISH_SUBSTACK_GITHUB_REPO` empty. Do not create a Utilities tag or release for this plugin.

Configure the target repository in one of these ways:

- Set `DFISH_SUBSTACK_GITHUB_REPO` in `fishdan-substack.php` to `owner/name`, for example `fishdan-plugins/fishdan-substack` once that repository exists.
- Or add a `dfish_substack_github_repo` filter that returns the same `owner/name` value.

The checker ignores `fishdan/Utilities` even if that value is supplied.

- The checker looks through recent releases of the configured repository and accepts only a release that has the asset `fishdan-substack.zip`.
- It compares that release tag, without a leading `v`, to the installed plugin version.
- When a newer version exists, WordPress shows the update on **Dashboard > Updates** and on **Plugins**, next to **fishdan Substack Publisher**. Use **Update now** or the Plugins screen update link. WordPress replaces `wp-content/plugins/fishdan-substack` with the zip contents.
- **View details** uses this plugin's `readme.txt` changelog.

Sites need outbound HTTPS to `api.github.com` and `github.com`.

## Publish a release

Do not publish this plugin from `fishdan/Utilities`. After the dedicated `fishdan-plugins` repository exists:

1. Set the same version in the plugin header `Version`, `DFISH_SUBSTACK_VERSION`, and `readme.txt` `Stable tag`.
2. Set `DFISH_SUBSTACK_GITHUB_REPO` to that repository's `owner/name`.
3. In `.github/workflows/fishdan-substack-release.yml`, set `RELEASE_REPOSITORY` to the same `owner/name`.
4. Create a GitHub release whose tag is `v` plus that version, for example `v0.1.1`. You can also push that tag.
5. The workflow builds `fishdan-substack.zip` from the plugin folder and attaches it to the release. The zip contains one top-level folder, `fishdan-substack`.
6. The workflow fails if the tag is `vMAJOR.MINOR.PATCH` and the plugin version files do not match the tag.

While the plugin still lives in `fishdan/Utilities`, the workflow only builds `fishdan-substack.zip` as a workflow artifact. It does not create a tag or GitHub release.

Do not rename the asset. The update checker looks for `fishdan-substack.zip`.

## Connect

1. Set **Publication URL** to the publication homepage, for example `https://yourname.substack.com`.
2. Sign in to Substack in a browser.
3. Open that publication, then **DevTools > Application > Cookies**.
4. Copy the full **`substack.sid`** value. If that cookie is missing, copy `connect.sid`.
5. Leave **Show URL-decoded** unchecked. The value normally starts with `s%3A`.
6. Paste it into **Substack session cookie**, click **Save connection**, then **Test connection**.

The settings page shows the saved cookie so you can confirm it matches DevTools. The value is stored encrypted with WordPress salts.

Closing the browser is fine. WordPress keeps its own copy. The cookie is tied to the Substack login session you copied from, not to the browser you use to open WordPress. You need a new cookie after you sign out of that Substack session, or when Substack expires it.

## Troubleshooting

### WordPress says the plugin file does not exist

The plugin is installed, but PHP cannot read it. This happened when the plugin directory was `drwx------` and the files were `-rw-------`. Apache/`www-data` could not enter the folder, so WordPress treated the main file as missing and deactivated the plugin.

Fix the permissions so the web server can read the files, then activate the plugin again. A typical layout is directories `755` and files `644`, or group-readable files if the plugin is owned by your user and group `www-data`.

### I only see `substack.sid`, not `connect.sid`

That is expected on current Substack sessions. Copy `substack.sid`. The plugin sends both cookie names with the same value.

Do not copy `substack.lli` or other cookies.

### The publication URL is rejected, or Test connection cannot find the publication

Use the publication root URL only:

- Good: `https://yourname.substack.com`
- Bad: `https://substack.com/@yourhandle` (this is the profile URL; the plugin rejects any path)
- Bad: `https://substack.com`
- Bad: a different publication on the same account

If the account has more than one publication, use the homepage of the one you want to post to.

### Test connection says `Subscription not found`

Older plugin code called `GET /api/v1/subscription`, which asks whether you are a **reader** of the publication. Substack returns `404 Subscription not found` there even when the author is signed in. Current code uses the publication and profile endpoints instead. If you still see this message, update the plugin.

### Test connection says the session cookie was rejected

Common causes:

- The cookie was copied incompletely, URL-decoded, or taken from the wrong cookie.
- **Save connection** was not clicked after pasting. **Test connection** uses the last saved value, not unsaved text still sitting in the form.
- An older plugin version ran the cookie through WordPress `sanitize_text_field()`, which strips `%xx` sequences. `%3A` became missing, so `s%3A...` was stored as `s...` and Substack rejected it. After saving, the settings field should still start with `s%3A` and still contain `%2F` or `%2B` if those were in the original value.
- You signed out of Substack in the browser you copied from, or the session expired.

Copy a fresh `substack.sid` value, save, confirm the visible value still matches DevTools, then test again.

### There is no official API key or OAuth login for posting

Substack's official Developer API, Publisher API, and MCP server do not create or email newsletter posts. OAuth scopes currently cover sign-in, Notes, and read-only MCP access. This plugin therefore uses the session cookie. Treat that cookie like a password. Do not commit it, paste it into chat, or leave it in screenshots.

### I published a WordPress post and nothing appeared in Substack drafts

Check the Substack box on the WordPress post editor.

- **Queued**: the plugin scheduled WP-Cron for a few seconds later. WP-Cron runs when someone loads the WordPress site. If nobody loads the site, the job waits.
- The site URL hostname must resolve **on the server**. If WordPress is `http://wpdev.local` and the server cannot resolve `wpdev.local`, the cron loopback request fails even after you reload the post. On the server, map that hostname to `127.0.0.1`. Other computers on the LAN should map it to the server's LAN address.
- **Needs review**: conversion failed. Nothing was sent.
- **Connection needed**: the cookie is missing or rejected.
- **Substack draft created**: open the **Open Substack draft** link, or use **Publish on Substack**. The draft is on the connected publication, not in WordPress.

Users who can publish posts also see **Publish on Substack** in the Substack box on the post edit screen. That control is a link. It opens the stored draft editor URL when one is saved, otherwise it builds `{publication}/publish/post/{draft id}` from the stored draft ID, otherwise it opens `{publication}/publish/posts/drafts`. It does not publish the Substack post or email subscribers.

You can also run the due job with WP-CLI:

```bash
wp cron event run dfish_substack_process_post
```

### A post by another WordPress user did not go to Substack

Any user who can publish an enabled post type can trigger the plugin. By default only `post` is enabled. Pages and other types are ignored unless you check them in the settings. The Substack byline is the connected Substack account, not the WordPress author.

### The post is marked Needs review

The plugin refuses to send unsupported content rather than dropping it. Unsupported items include body images, galleries, embeds, tables, audio, video, raw HTML, and nested lists. Featured images are supported separately. Edit the WordPress post to use supported blocks, then use **Retry**.

### Editing the WordPress post did not update Substack

This version only handles first publication. Later edits, republishing, or posts that already have plugin state are not sent again. The plugin never rewrites or deletes a live Substack post.

### Publish and email subscribers

Leave the mode on **Create drafts only** until you have checked a generated draft. **Publish and email subscribers** sends immediately and cannot be unsent. A retry after a live publish only re-checks status; it does not send a second email.

### DevTools or another debugger is not involved, but the cookie still fails after a salt change

If WordPress security salts change, the saved cookie can no longer be decrypted. Paste the cookie again and save.

### WordPress does not offer a plugin update

The installed copy must already include the GitHub update checker. A tree copied from this repository before that checker existed will not see later releases until you install a checker-enabled zip once.

Confirm `DFISH_SUBSTACK_GITHUB_REPO` names the dedicated `fishdan-plugins` repository, that repository's latest matching release has the asset `fishdan-substack.zip`, and the site can reach `api.github.com`. On **Plugins**, use **Check for updates** if Plugin Update Checker shows that link.

## Supported content

Paragraphs, headings, lists, quotes, code blocks, preformatted text, separators, and groups/columns. Inline bold, italic, links, code, and line breaks. Featured images can be used as the Substack cover, the cover plus the first body image, or omitted.

## Tests

From a WordPress install that can load the plugin:

```bash
wp eval-file wp-content/plugins/fishdan-substack/tests/run.php
```

The harness uses a fake Substack HTTP client. It does not call the real publication.
