# Publish on Substack button

Add an admin-only **Publish on Substack** control to `plugins/fishdan-substack`. The control is a link to the Substack dashboard. It does not create drafts, publish posts, or email subscribers.

## Behavior

- Show the control on the WordPress post edit screen, in the existing Substack meta box, only when the current user has the `publish_posts` capability.
- Render it as a button-styled link that opens in a new tab (`target="_blank"` and `rel="noopener noreferrer"`). Escape the URL with `esc_url()` and the label with `esc_html()`.
- Choose the link in this order:
  1. The stored `_dfish_substack_edit_url` for that post, when it is a usable URL.
  2. Otherwise, if `_dfish_substack_post_id` is stored and a publication URL is configured, `{publication_url}/publish/post/{draft_id}`.
  3. Otherwise, if a publication URL is configured, the publication drafts list at `{publication_url}/publish/posts/drafts`.
- If no URL can be built, omit the control.
- Keep draft creation, retry, and publish-and-email behavior unchanged.

## Out of scope

- Publishing or emailing from WordPress through this button.
- Changing how Substack drafts are created or stored.
- Deploying to fishdan.com, let.live, or any other live site.

## Checks

- `php -l` on plugin PHP files
- Offline harness: `wp eval-file plugins/fishdan-substack/tests/run.php` from a local WordPress install, using the fake HTTP client in that file
