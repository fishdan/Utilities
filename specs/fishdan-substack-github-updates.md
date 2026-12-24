# fishdan Substack GitHub release updates

Let WordPress sites that have `plugins/fishdan-substack` installed detect a newer version published as a GitHub release and offer the upgrade on the Plugins and Updates screens.

This branch starts from latest `main` after pull request #13, so the plugin already includes the Publish on Substack button and version `0.1.1`.

## Purpose

WordPress does not update plugins from GitHub by itself. The installed plugin must check a GitHub repository's releases, compare versions, and install a zip whose top-level folder is `fishdan-substack`.

`fishdan/Utilities` is the wrong release repository. It holds several plugins and a shared release stream. After this work, the plan is to move `fishdan-substack` into its own dedicated repository under the `fishdan-plugins` organization. This branch does not create that repository, does not move the plugin, and does not create a Utilities tag or release.

## Current state

- The plugin has no update checker, no `Update URI` header, and no Plugin Update Checker copy.
- `plugins/wikisearch` already vendors Plugin Update Checker and calls `enableReleaseAssets()`. That copy is library 5.6 and lives in a different plugin directory, so it cannot serve this plugin's zip.
- `plugins/plugin-release.yml` is an unused template. GitHub Actions only runs workflows under `.github/workflows/`, and this repo has none.
- GitHub's auto-generated source zip of a repository is the wrong install package. WordPress must install `fishdan-substack.zip`.

## Behavior

- Vendor Plugin Update Checker 6.0 (MIT, current stable, PHP 7.4+) into `plugins/fishdan-substack/plugin-update-checker/`. Do not reuse the WikiSearch 5.6 tree.
- Make the GitHub repository configurable:
  - `DFISH_SUBSTACK_GITHUB_REPO` as `owner/name`
  - filter `dfish_substack_github_repo`
- Leave the default empty until the dedicated `fishdan-plugins` repository exists.
- Reject `fishdan/Utilities` even if it is configured.
- Add plugin header `Update URI: https://github.com/fishdan-plugins`.
- Examine recent GitHub releases of the configured repository and accept a release only when it has an asset named exactly `fishdan-substack.zip`.
- Require that zip asset. Do not fall back to a repository source archive, tags, or branches.
- Compare the release tag, after stripping a leading `v`, with the installed plugin `Version`.
- When a newer version exists, WordPress shows the usual update notice on **Dashboard > Updates** and **Plugins**. Installing it replaces `wp-content/plugins/fishdan-substack`.
- Keep plugin version `0.1.1` on this branch.

## Release packaging

- Tag format: `vMAJOR.MINOR.PATCH`, for example `v0.1.1`. The tag without the leading `v` must match the plugin header `Version`, the `DFISH_SUBSTACK_VERSION` constant, and `readme.txt` `Stable tag`.
- Workflow file: `.github/workflows/fishdan-substack-release.yml`.
- While the workflow runs in `fishdan/Utilities`, it only builds `fishdan-substack.zip` as a workflow artifact. It does not create a tag or GitHub release.
- After the plugin moves, set workflow `RELEASE_REPOSITORY` to the dedicated `owner/name`. Publishing then happens only when `github.repository` matches that value.
- A matching tag whose plugin version files do not match fails the workflow.
- Build `fishdan-substack.zip` with a single top-level folder `fishdan-substack/`. The asset name stays `fishdan-substack.zip` on every release.
- `workflow_dispatch` builds the zip as a workflow artifact and does not create a tag or release.

## Documentation

Update `plugins/fishdan-substack/README.md` and `readme.txt` with:

- What gets installed (`wp-content/plugins/fishdan-substack`)
- Where the update appears
- How to configure the GitHub repository
- That releases belong in the future dedicated `fishdan-plugins` repository, not in `fishdan/Utilities`
- The tag format and stable asset name

## Out of scope

- Creating a git tag or GitHub release
- Creating a repository under `fishdan-plugins`
- Moving the plugin out of this repository
- Merging this pull request
- Deploying to fishdan.com, let.live, or any live site
- Changing Substack publishing behavior or the Publish on Substack button

## Checks

- `php -l` on plugin PHP files, including `includes/Updates.php`
- Offline harness: `wp eval-file plugins/fishdan-substack/tests/run.php`
- Local zip build: top-level folder is `fishdan-substack`, asset name is `fishdan-substack.zip`, version mismatch fails
- Confirm the checker stays inactive until a dedicated repository is configured, rejects `fishdan/Utilities`, and ignores releases that lack `fishdan-substack.zip`
