# Versions and releases

## Where the version is set

The game's version is set in one place, [`src/Version.php`](../src/Version.php):

```php
public const CURRENT = '3.2.0';   // on dev: the next version with -dev, such as '3.3.0-dev'
```

Everything else reads it from there: the footer on every page ("BlackNova Traders 3.2.0", next to its "Source code"
link), Admin -> Dashboard, backups (`game_version` in a backup's header), the update check and
`config['game']['version']`.

Because the file is part of the repository, any copy of the code says which version it is, whether it is a clone, a
branch or the zip GitHub makes for a release. The version is only shown and compared. Whether a database needs
upgrading is decided by its migrations (Admin -> Database), never by this string.

## Version numbers

Versions follow [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html): `MAJOR.MINOR.PATCH`.

### The public API

SemVer counts changes against a declared public API. For BlackNova Traders that is whatever a server admin, a player's
app or an NPC agent relies on:

- the JSON API (`/api/v1/...`), meaning its endpoints, request fields and response fields
  ([API_DOCUMENTATION.md](API_DOCUMENTATION.md));
- configuration, meaning the format of `config/local.php`, the environment variables, and the settings on
  Admin -> Settings;
- the upgrade path: copy the new files over the old ones, keep `config/local.php`, and apply the migrations
  (Admin -> Database);
- saved data, meaning the database (through its migrations) and backup files (Admin -> Backups);
- command-line tools and the URLs other systems call: the arguments of `bin/` and `scripts/`, `/webcron.php?key=` and
  `/cron`.

Game rules and balance (prices, damage, turn costs) are not part of the API. Changing them is a feature (MINOR), or a
fix (PATCH) when it corrects a bug.

### Which number goes up

| Part | Goes up when a release has... | Examples |
|------|--------------------------------|----------|
| MAJOR | at least one change that breaks the public API | an API field removed or renamed; a setting or environment variable removed or renamed; an upgrade that needs more than files + migrations; old backups no longer restore; a new PHP or PostgreSQL minimum |
| MINOR | new features, and nothing breaking | a new page, game feature, API endpoint or field, setting, scheduled task, script, or additive migration; a balance change; deprecating something (it keeps working) |
| PATCH | only fixes | a bug fix, a security fix, a documentation correction, a speed-up that changes nothing else |

When MAJOR goes up, MINOR and PATCH go back to 0 (2.4.1 -> 3.0.0); when MINOR goes up, PATCH goes back to 0 (2.1.3 -> 2.2.0).

Each entry in the CHANGELOG's `[Unreleased]` section sits under a heading that says which kind it is. Anything under
**Breaking** or **Removed**, or anything else that breaks the public API, means MAJOR. **Added**, **Changed** and
**Deprecated** mean MINOR, unless they break something. **Fixed** and **Security** mean PATCH. The highest kind among
the entries decides the next release.

### Pre-release versions

Between releases the version carries a `-dev` suffix, as in `2.3.0-dev`. It names the release the work is heading for,
so a copy of `dev` never claims to be a release. A test build for others to try is `-rc.N` (`2.2.0-rc.1`). SemVer
orders these as `2.2.0-dev` < `2.2.0-rc.1` < `2.2.0-rc.2` < `2.2.0`.

The `-dev` number follows the changes. It starts at the next MINOR after a release (after 2.1.0, that is `2.2.0-dev`),
and it moves up as soon as a change merged into `dev` needs more, for example to `3.0.0-dev` when something breaking is
merged. A release that turns out to have only fixes goes out as the next PATCH (2.1.1) instead of 2.2.0.

## Branches

| Branch | What it is |
|--------|------------|
| `main` | Released code only. Each merge into it is a release, tagged `vX.Y.Z`. |
| `dev` | Work toward the next release. Its `src/Version.php` says `X.Y.Z-dev`. |
| `feature/...`, `fix/...`, `docs/...`, `chore/...` | One change each. Branch from `dev`, pull request into `dev`. |
| `release/...` | A patch release made while `dev` holds features (below). |

A fix that can't wait for the next release, a security fix for example, can branch from `main` as `hotfix/...`. It goes
out as the next PATCH and is then merged into `dev` too.

**A patch release while `dev` holds features.** Each fix branches from the last release tag, and its pull request goes
into `dev` as usual. To release the fixes, branch `release/X.Y.Z` from that tag, merge in only the fix commits, set
`CURRENT` to `X.Y.Z`, add its CHANGELOG section, and open a pull request into `main`. Then tag and publish as below, and
merge `main` back into `dev`, keeping dev's `-dev` version. Step 7 (deleting and recreating `dev`) is skipped after a
patch release, because it would throw away the features waiting on `dev`.

## Making a release

1. Pick the number. The highest kind of change in the CHANGELOG's `[Unreleased]` section decides it (see
   [which number goes up](#which-number-goes-up)). Move those entries under a new heading,
   `## [2.1.0] - YYYY-MM-DD`, and leave `[Unreleased]` empty above it.
2. Set it. On `dev`, change `CURRENT` in `src/Version.php` from `2.1.0-dev` to `2.1.0`.
3. Test and merge. Run the tests, then open a pull request from `dev` into `main` titled `Release 2.1.0`. Wait for its
   checks (syntax, PHPStan, the test suite and the SonarQube Cloud scan) to pass, and merge it.
4. Tag it. Once the SonarQube Cloud scan of `main` shows its quality gate as passed, tag the merge commit `v2.1.0` and
   push the tag (`git tag v2.1.0 && git push origin v2.1.0`).
5. Build the package. Run `php scripts/build_release.php --ref=v2.1.0`, which writes `dist/bnt-enhanced-2.1.0.zip` and
   `dist/bnt-enhanced-2.1.0.zip.sha256` (see [the release package](#the-release-package)).
6. Publish it. On GitHub, open **Releases -> Draft a new release** and choose the tag `v2.1.0`. Title it
   `BlackNova Traders 2.1.0`, paste in that version's CHANGELOG entries as the notes, and attach the two files from
   `dist/`. Leave **Set as a pre-release** unticked for a full release, and tick it for an `-rc.N` build so the update
   check ignores it. Then publish, and close the release's milestone, moving any issue still open in it to the next
   milestone first.
7. Start the next version. Delete the `dev` branch, then create it again from `main`. Its first commit sets `CURRENT`
   to the next MINOR with `-dev` (`2.2.0-dev`).

The update check looks at GitHub's latest published, non-pre-release release. A tag on its own, a draft or a
pre-release does not count.

## The release package

`bnt-enhanced-<version>.zip` is what server admins download from the release page instead of cloning the repository. It
holds one folder, `bnt-enhanced-<version>/`, which is the game folder to put on the server.

The package contains every file of the tagged commit, exactly as committed. Local changes, `config/local.php`,
`storage/` and anything else Git ignores can't get in, because the script reads the files from Git, not from the
folder. What is only for developing the game is left out: `tests/`, `.gitignore`, `.github/` (the checks),
`phpstan.neon.dist`, `phpstan-baseline.neon`, `sonar-project.properties`, `scripts/build_release.php` and
`scripts/release/`. One file is added, `INSTALL.txt` at the top, with the version filled in (from
`scripts/release/INSTALL.txt`); it covers how to check the download, a new install, upgrading and the license.

The `.sha256` file lets anyone check the download with `sha256sum -c bnt-enhanced-<version>.zip.sha256`.

The build script needs PHP's zip extension and `git`. It refuses a `-dev` version (`--allow-dev` builds a test package)
and a version tag that doesn't match its `src/Version.php`. It keeps each file's Git mode, so scripts stay executable,
dates every file with the commit's time, and sorts the entries, so building the same tag again gives the same zip. It
writes to `dist/`, which Git ignores (`--out=` picks another folder), and it never tags, uploads or publishes anything.

GitHub's automatic "Source code (zip)" on the same release page is the whole repository, tests included. It works too,
but has no `INSTALL.txt`.

## The update check

Once a day, the scheduler's `update_check` task asks GitHub for the repository's latest release (`GET https://api.github.com/repos/OWNER/REPO/releases/latest`). When that release is newer than `src/Version.php`, Admin -> Dashboard shows "BlackNova Traders X.Y.Z is available", with a link to the release. The dashboard's Game Information box shows the latest release, when it was checked, and a **Check now** button.

The check never downloads or installs anything, so upgrading stays your job ([INSTALL.md](INSTALL.md#upgrading)). The
request carries a `User-Agent: BlackNova-Traders/<version>` header (GitHub requires one) and nothing else about the
server. From GitHub's answer it keeps only the release's tag (`vMAJOR.MINOR.PATCH`) and its page in the same
repository.

The repository it asks is `update_check.repository` (`"owner/name"`, or the `UPDATE_CHECK_REPOSITORY` environment
variable). Left empty, it is the repository `game.source_url` points at, when that is a github.com address, so a fork
that publishes its own releases only needs `SOURCE_URL` pointed at it. To turn the check off, use "Daily check for a
new release on GitHub" under Admin -> Settings -> Features, or set `UPDATE_CHECK=false`.

The request gives up after 5 seconds. On a server without cron, the page load that runs it waits for it, once a day. A
failed check (GitHub unreachable, rate-limited, an unexpected answer) shows on the dashboard, and the release found by
the last good check is kept.
