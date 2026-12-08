# Versions and releases

## Where the version is set

The game's version is set in one place, [`src/Version.php`](../src/Version.php):

```php
public const CURRENT = '2.1.0';
```

Everything else reads it from there:
- the footer on every page ("BlackNova Traders 2.1.0", linked to the source code);
- Admin -> Dashboard;
- backups (`game_version` in a backup's header);
- the update check;
- `config['game']['version']`.

Because the file is part of the repository, any copy of the code says which version it is. That includes a clone, a branch, and the zip GitHub makes for a release. The version is only shown and compared: whether a database needs upgrading is decided by its migrations (Admin -> Database), never by this string.

## Version numbers

`MAJOR.MINOR.PATCH` ([Semantic Versioning](https://semver.org/)):

| Part | Goes up when | Example |
|------|--------------|---------|
| MAJOR | An upgrade needs more than copying the files and applying the migrations | 2.0.0 -> 3.0.0 |
| MINOR | New features | 2.0.0 -> 2.1.0 |
| PATCH | Fixes only | 2.1.0 -> 2.1.1 |

Two suffixes are allowed:
- `-dev` is for work in progress between releases. After releasing 2.1.0, set it to `2.2.0-dev`, so a copy of `main` never claims to be a release.
- `-rc.N` is for a test build (`2.2.0-rc.1`).

Order: `2.1.0-dev` < `2.1.0-rc.1` < `2.1.0-rc.2` < `2.1.0`.

## Making a release

1. **Pick the number.** Move the `[Unreleased]` entries in [CHANGELOG.md](CHANGELOG.md) under a new heading, `## [2.1.0] - YYYY-MM-DD`.
2. **Set it.** Change `CURRENT` in `src/Version.php` to `2.1.0`.
3. **Test and merge.** Run the tests, then merge this to `main` as a normal pull request.
4. **Tag it.** Tag the merge commit `v2.1.0` and push the tag (`git tag v2.1.0 && git push origin v2.1.0`).
5. **Build the package.** Run `php scripts/build_release.php --ref=v2.1.0`. It writes `dist/bnt-enhanced-2.1.0.zip` and `dist/bnt-enhanced-2.1.0.zip.sha256` (see [the release package](#the-release-package)).
6. **Publish it.** On GitHub, open **Releases -> Draft a new release** and choose the tag `v2.1.0`:
   - **Title:** `BlackNova Traders 2.1.0`.
   - **Notes:** that version's CHANGELOG entries.
   - **Attach** the two files from `dist/`.
   - Leave **Set as a pre-release** unticked for a full release; tick it for an `-rc.N` build, so the update check ignores it.
   - Publish.
7. **Start the next version.** Set `CURRENT` to `2.2.0-dev` on `main`.

The update check looks at GitHub's latest **published, non-pre-release** release. A tag on its own, a draft or a pre-release does not count.

## The release package

`bnt-enhanced-<version>.zip` is what server admins download from the release page instead of cloning the repository. It holds one folder, `bnt-enhanced-<version>/`, which is the game folder to put on the server:

- **What's in it:** every file of the tagged commit, exactly as committed. Local changes, `config/local.php`, `storage/` and anything else Git ignores can't get in, because the script reads the files from Git, not from the folder.
- **What's left out:** what is only for developing the game: `tests/`, `.gitignore`, `scripts/build_release.php` and `scripts/release/`.
- **What's added:** `INSTALL.txt` at the top, with the version filled in (from `scripts/release/INSTALL.txt`). It covers how to check the download, a new install, upgrading and the license.

The `.sha256` file lets anyone check the download with `sha256sum -c bnt-enhanced-<version>.zip.sha256`.

The script:
- needs PHP's zip extension and `git`;
- refuses a `-dev` version (`--allow-dev` builds a test package) and a version tag that doesn't match its `src/Version.php`;
- keeps each file's Git mode (scripts stay executable) and dates every file with the commit's time;
- sorts the entries, so building the same tag again gives the same zip;
- writes to `dist/`, which Git ignores (`--out=` for another folder);
- never tags, uploads or publishes anything.

GitHub's automatic "Source code (zip)" on the same release page is the whole repository, tests included. It works too, but has no `INSTALL.txt`.

## The update check

Once a day, the scheduler's `update_check` task asks GitHub for the repository's latest release (`GET https://api.github.com/repos/OWNER/REPO/releases/latest`). When that release is newer than `src/Version.php`, Admin -> Dashboard shows "BlackNova Traders X.Y.Z is available", with a link to the release. The dashboard's Game Information box shows the latest release, when it was checked, and a **Check now** button.

- **It never downloads or installs anything.** Upgrading stays your job ([INSTALL.md](INSTALL.md#upgrading)).
- **What it sends:** the request carries a `User-Agent: BlackNova-Traders/<version>` header (GitHub requires one) and nothing else about the server.
- **What it keeps:** from GitHub's answer, only the release's tag (`vMAJOR.MINOR.PATCH`) and its page in the same repository.
- **Which repository:** `update_check.repository` (`"owner/name"`, or the `UPDATE_CHECK_REPOSITORY` environment variable). Left empty, it is the repository `game.source_url` points at, when that is a github.com address. A fork that publishes its own releases only needs `SOURCE_URL` pointed at it.
- **Turning it off:** Admin -> Settings -> Features -> "Daily check for a new release on GitHub", or `UPDATE_CHECK=false`.
- **Timing:** the request gives up after 5 seconds. On a server without cron, the page load that runs it waits for it, once a day.
- **Failures:** a failed check (GitHub unreachable, rate-limited, an unexpected answer) shows on the dashboard. The release found by the last good check is kept.
