# Versions and releases

## Where the version is set

The game's version is set in one place, [`src/Version.php`](../src/Version.php):

```php
public const CURRENT = '3.1.0';   // on dev: the next version with -dev, such as '3.2.0-dev'
```

Everything else reads it from there:
- the footer on every page ("BlackNova Traders 3.1.0", next to its "Source code" link);
- Admin -> Dashboard;
- backups (`game_version` in a backup's header);
- the update check;
- `config['game']['version']`.

Because the file is part of the repository, any copy of the code says which version it is. That includes a clone, a branch, and the zip GitHub makes for a release. The version is only shown and compared: whether a database needs upgrading is decided by its migrations (Admin -> Database), never by this string.

## Version numbers

Versions follow [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html): `MAJOR.MINOR.PATCH`.

### The public API

SemVer counts changes against a declared public API. For BlackNova Traders that is what a server admin, a player's app
or an NPC agent relies on:

- **The JSON API** (`/api/v1/...`): endpoints, request fields and response fields ([API_DOCUMENTATION.md](API_DOCUMENTATION.md));
- **Configuration:** `config/local.php`'s format, environment variables, and the settings on Admin -> Settings;
- **The upgrade path:** copy the new files over the old ones, keep `config/local.php`, apply the migrations (Admin -> Database);
- **Saved data:** the database (through its migrations) and backup files (Admin -> Backups);
- **Command-line tools:** the arguments of `bin/` and `scripts/`, and URLs other systems call (`/webcron.php?key=`, `/cron`).

Game rules and balance (prices, damage, turn costs) are not part of the API. Changing them is a feature (MINOR), or a fix (PATCH) when it corrects a bug.

### Which number goes up

| Part | Goes up when a release has... | Examples |
|------|--------------------------------|----------|
| MAJOR | at least one change that breaks the public API | an API field removed or renamed; a setting or environment variable removed or renamed; an upgrade that needs more than files + migrations; old backups no longer restore; a new PHP or PostgreSQL minimum |
| MINOR | new features, and nothing breaking | a new page, game feature, API endpoint or field, setting, scheduled task, script, or additive migration; a balance change; deprecating something (it keeps working) |
| PATCH | only fixes | a bug fix, a security fix, a documentation correction, a speed-up that changes nothing else |

When MAJOR goes up, MINOR and PATCH go back to 0 (2.4.1 -> 3.0.0); when MINOR goes up, PATCH goes back to 0 (2.1.3 -> 2.2.0).

Each entry in the CHANGELOG's `[Unreleased]` section sits under a heading that says which kind it is:
- **Breaking** or **Removed**, or anything else that breaks the public API: MAJOR;
- **Added**, **Changed** or **Deprecated**: MINOR (unless they break something);
- **Fixed** or **Security**: PATCH.

The highest kind among the entries decides the next release.

### Pre-release versions

Between releases the version carries a `-dev` suffix: `2.3.0-dev`. It is the release the work is heading for, so a copy of `dev` never claims to be a release. A test build for others to try is `-rc.N` (`2.2.0-rc.1`). Precedence, as SemVer defines it: `2.2.0-dev` < `2.2.0-rc.1` < `2.2.0-rc.2` < `2.2.0`.

The `-dev` number follows the changes. It starts at the next MINOR after a release (after 2.1.0: `2.2.0-dev`). It moves up as soon as a change merged into `dev` needs more: to `3.0.0-dev` when something breaking is merged. A release that turns out to have only fixes is released as the next PATCH instead (2.1.1), not 2.2.0.

## Branches

| Branch | What it is |
|--------|------------|
| `main` | Released code only. Each merge into it is a release, tagged `vX.Y.Z`. |
| `dev` | Work toward the next release. Its `src/Version.php` says `X.Y.Z-dev`. |
| `feature/...`, `fix/...`, `docs/...`, `chore/...` | One change each. Branch from `dev`, pull request into `dev`. |
| `release/...` | A patch release made while `dev` holds features (below). |

A fix that can't wait for the next release (a security fix, for example) can branch from `main` as `hotfix/...`. It is released as the next PATCH, then merged into `dev` too.

**A patch release while `dev` holds features.** Each fix branches from the last release tag and its pull request goes
into `dev` as usual. To release them, branch `release/X.Y.Z` from that tag, merge in only the fix commits, set `CURRENT`
to `X.Y.Z`, add its CHANGELOG section, and pull request it into `main`; then tag and publish as below. Afterwards
merge `main` back into `dev`, keeping dev's `-dev` version. Step 7 (deleting and recreating `dev`) is skipped after a
patch release, because it would throw away the features waiting on `dev`.

## Making a release

1. **Pick the number.** The highest kind of change in the CHANGELOG's `[Unreleased]` section decides it (see [which number goes up](#which-number-goes-up)). Move those entries under a new heading, `## [2.1.0] - YYYY-MM-DD`, and leave `[Unreleased]` empty above it.
2. **Set it.** On `dev`, change `CURRENT` in `src/Version.php` from `2.1.0-dev` to `2.1.0`.
3. **Test and merge.** Run the tests. Open a pull request from `dev` into `main`, titled `Release 2.1.0`, wait for its checks (syntax, PHPStan, the test suite and the SonarQube Cloud scan) to pass, and merge it.
4. **Tag it.** Once the SonarQube Cloud scan of `main` shows its quality gate as passed, tag the merge commit `v2.1.0` and push the tag (`git tag v2.1.0 && git push origin v2.1.0`).
5. **Build the package.** Run `php scripts/build_release.php --ref=v2.1.0`. It writes `dist/bnt-enhanced-2.1.0.zip` and `dist/bnt-enhanced-2.1.0.zip.sha256` (see [the release package](#the-release-package)).
6. **Publish it.** On GitHub, open **Releases -> Draft a new release** and choose the tag `v2.1.0`:
   - **Title:** `BlackNova Traders 2.1.0`.
   - **Notes:** that version's CHANGELOG entries.
   - **Attach** the two files from `dist/`.
   - Leave **Set as a pre-release** unticked for a full release; tick it for an `-rc.N` build, so the update check ignores it.
   - Publish.
   - Close the release's milestone. Move any issue still open in it to the next milestone first.
7. **Start the next version.** Delete the `dev` branch, then create it again from `main`. Its first commit sets `CURRENT` to the next MINOR with `-dev` (`2.2.0-dev`).

The update check looks at GitHub's latest **published, non-pre-release** release. A tag on its own, a draft or a pre-release does not count.

## The release package

`bnt-enhanced-<version>.zip` is what server admins download from the release page instead of cloning the repository. It holds one folder, `bnt-enhanced-<version>/`, which is the game folder to put on the server:

- **What's in it:** every file of the tagged commit, exactly as committed. Local changes, `config/local.php`, `storage/` and anything else Git ignores can't get in, because the script reads the files from Git, not from the folder.
- **What's left out:** what is only for developing the game: `tests/`, `.gitignore`, `.github/` (the checks), `phpstan.neon.dist`, `phpstan-baseline.neon`, `sonar-project.properties`, `scripts/build_release.php` and `scripts/release/`.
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
