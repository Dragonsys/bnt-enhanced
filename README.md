# BlackNova Traders - A Modernized & Enhanced Edition

A ground-up rewrite of the classic browser game [BlackNova Traders](https://sourceforge.net/projects/blacknova/): a
multiplayer space trading and combat game where captains trade between ports, settle planets, build fleets and
alliances, and fight for control of the galaxy. It runs on PHP 8.4+ and PostgreSQL 16+ with no third-party dependencies,
and keeps the original's gameplay while adding a great deal of its own.

## What's new over the original

- **Rounds you can win.** Seven [game modes](docs/ROUNDS_AND_MODES.md#game-modes), three with a second variant:
  Standard, Blitz, Citadel Control (king of the hill), Xenobe Swarm (co-op against hive planets, or a last stand
  against waves), Cold War (a Stellar Gate or an upgrade race under a ceasefire), Pirate Havens (Infamy or the biggest
  bounty) and Asymmetric Factions (Empire against Rebels). Teams win, rounds end, and the winners and top 10 go to a
  Hall of Fame.
- **Four map layouts and seven universe modifiers.** Random Web, Concentric Rings, The Gauntlet and Dead-End Tycoon;
  Living Galaxy, Smuggling, Sudden Death / Ironman (knock-outs, derelict planets, rogue defences and salvage),
  Scarcity (ports with trade limits), Fuel-Starved (jumps burn energy), Wreck Fields (salvage in any round) and Blind Navigation (you chart the galaxy
  yourself, with survey probes to help).
  [Details](docs/ROUNDS_AND_MODES.md).
- **Ship classes and character skills.** Scout, Merchant, Warship, Balanced, Phantom (stealth) or Seeker (detection),
  with their own cargo, combat, escape, starting resources and upgrade limits; Trading, Combat, Engineering and Leadership skills earned through play.
  [Player Guide](docs/PLAYER_GUIDE.md#your-ship).
- **Alignment and Federation law.** Every captain sits between Paragon and Pirate: it decides Federation-space
  protection, starbase prices, Wanted status, fines and whether the Federation Police come hunting. Starbases, newbie
  protection, contraband and customs, and a public bounty board with anonymous bounties.
  [Alignment and NPCs](docs/ALIGNMENT_AND_NPCS.md).
- **Damage, repairs and a little luck.** Buy armour points and repair damaged components at a starbase, or slowly and for
  free at one of your own planets; a small ship destroyed without an escape pod is rebuilt for free (once a week by default). Optional chance in
  combat (off by default) adds hit rolls, component damage, lucky hits and escape rolls, and every such fight can be
  replayed from its seed in Admin -> Replays. [Player Guide](docs/PLAYER_GUIDE.md).
- **Planets that can slip away.** Another player's planet stays ??? until a scan (which can fail) reads it, and a planet
  its owner neglects can declare independence.
- **A living galaxy.** NPC factions (Merchant Guild traders, Federation Police, Xenobe Raiders and Free Captains) play by
  the same rules as players; any of them can optionally be driven by an LLM, with prompt-injection defences and spend
  budgets. A new universe starts with a share of its planets (10% by default) held by the factions. An NPC journalist, the Galactic Courier, writes the news, and ports sell rumours that may be true, stale or
  false.
- **Goal missions.** Six long-term goals (trades, credits traded, sectors explored, bases built, bounties collected, ships destroyed) in three tiers each, with a credit reward claimed on the Missions page; the admin switches each mission on or off and sets its goals, rewards, name and text on Admin -> Missions.
- **Galactic events and milestone news.** Plagues, storms, meteor swarms, pirate raids on very rich planets and booms, galaxy-wide trade booms and turn
  surges, and news of every big trade, kill and team achievement, with filters.
- **Talking to each other and to the admin.** Messages with a contact list, a block list and delete-many; a **Contact the
  admin** form with an admin inbox; one search box for captains, planets, sectors and your own messages; and bank transfer
  limits against throw-away accounts.
- **A galaxy map**, with sectors at real positions in space, and a navigation computer with autopilot.
- **A REST API** (`/api/v1`) for every game action, with token login (tokens can be made and revoked on a web page) and
  rate limits, built for a mobile app. [API documentation](docs/API_DOCUMENTATION.md).
- **A public game list.** An admin can opt in (Admin -> Game list, off by default) to list the game on the shared
  game list at games.dragonsys.org, so players can find it. The game publishes a small description of itself (game
  mode, round dates, player counts the admin may hide), registers itself with the list and tells it when it leaves.
  [Admin Guide](docs/ADMIN_GUIDE.md#game-list).
- **No terminal needed to run a server.** A web installer, database migrations, universe creation and reset, 136
  game settings (the page style among them), a planet editor, mission and contact-request pages, forced password
  resets, bans, announcements, maintenance mode, performance metrics and backup/restore, all from the admin
  panel. [Admin Guide](docs/ADMIN_GUIDE.md).
- **Modern and secure.** PHP 8.4 with strict types, PostgreSQL with foreign keys and transactions, bcrypt passwords,
  prepared statements everywhere, CSRF and XSS protection, a responsive layout, and a test suite.

[docs/BLACKNOVA_FEATURE_COMPARISON.md](docs/BLACKNOVA_FEATURE_COMPARISON.md) compares this version with the original,
feature by feature. The game modes started from the design in [docs/GAME_MODES.md](docs/GAME_MODES.md).

## Quick start

You need PHP 8.4+ with `pdo_pgsql` and `mbstring`, PostgreSQL 16+, and a web server pointed at `public/`.

1. Create an empty PostgreSQL database.
2. Open the game in a browser: it sends you to the installer at **`/setup/`**. It asks for the database details and an
   admin password, installs the database, and then deletes itself.
3. In **Admin -> Universe**, create the universe and pick the game mode.
4. Run the timed tasks every minute: have cron or a task scheduler call `/webcron.php?key=...` with curl, or run
   `bin/scheduler.php` if you have a shell (see [docs/SCHEDULER.md](docs/SCHEDULER.md)). Without either, page loads
   run them, but the optional LLM NPCs need one of the two. Then sign up on the front page.

The full instructions, including the command-line way, web server examples, email, upgrades and troubleshooting,
are in **[docs/INSTALL.md](docs/INSTALL.md)**.

To try it locally once the database exists:

```bash
php -S localhost:8000 -t public public/router.php
```

## Documentation

| Document | For |
|----------|-----|
| [INSTALL.md](docs/INSTALL.md) | Installing, configuring and upgrading a server |
| [PLAYER_GUIDE.md](docs/PLAYER_GUIDE.md) | How the game plays: ships, skills, travel, trade, planets, combat, the law, teams |
| [ROUNDS_AND_MODES.md](docs/ROUNDS_AND_MODES.md) | Rounds, every game mode and variant, map layouts and universe modifiers |
| [ADMIN_GUIDE.md](docs/ADMIN_GUIDE.md) | Running a server: the admin panel, settings, moderation, performance, backups, replacing the game's pictures |
| [ALIGNMENT_AND_NPCS.md](docs/ALIGNMENT_AND_NPCS.md) | Alignment, the law, NPC factions, the LLM worker, contraband, newbie protection, the Courier, rumours |
| [SCHEDULER.md](docs/SCHEDULER.md) | The timed tasks, running them from cron, the planet economy |
| [API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md) | The REST API |
| [DEVELOPMENT.md](docs/DEVELOPMENT.md) | Code layout, adding features, migrations, tests, contributing |
| [CHANGELOG.md](docs/CHANGELOG.md) | What changed in each version |
| [VERSIONING.md](docs/VERSIONING.md) | Version numbers, branches, making a release, the release package and the update check |
| [MIGRATION.md](docs/MIGRATION.md) | Coming from the original PHP/MySQL BlackNova |
| [BLACKNOVA_FEATURE_COMPARISON.md](docs/BLACKNOVA_FEATURE_COMPARISON.md) | This version against the original, feature by feature |
| [GAME_MODES.md](docs/GAME_MODES.md) | The original design for game modes, map layouts and modifiers |
| [ARTWORK.md](docs/ARTWORK.md) | The game's artwork |

## Development

```bash
php tests/run.php            # the whole test suite (database tests need the PostgreSQL client tools)
php tests/run.php Combat     # only the tests whose name contains "Combat"
```

To report a bug or suggest a feature, see [CONTRIBUTING.md](CONTRIBUTING.md). See [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) before
contributing code.

## Credits

- **Original BlackNova Traders**: created by the BlackNova development team.
- **This version**: rewritten from scratch with modern PHP and PostgreSQL by its contributors.

## License

BlackNova Traders - A Modernized & Enhanced Edition is free software: you can redistribute it and/or modify it under the terms of
the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License,
or (at your option) any later version (`AGPL-3.0-or-later`). The full text is in [LICENSE](LICENSE).

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU Affero General Public License for more
details.

### Credits

- **BlackNova Traders**: Copyright 2000-2005 Ron Harwood and L. Patrick Smallwood, and the BNT development team.
  The original game is on [SourceForge](https://sourceforge.net/projects/blacknova/), released under the Affero GNU
  Public License; their later version, [bnt2](https://github.com/harwoodr/bnt2), is AGPL-3.0.
- **Modernized edition**: David Rowlands ([upperdarkness](https://github.com/upperdarkness)). This project started
  as a fork of his [upperdarkness/bnt](https://github.com/upperdarkness/bnt), which rewrote the game for modern PHP
  and PostgreSQL. Much of today's code still comes from that work.
- **This edition**: Dragonsys, from that fork onward.

Copyright remains with each of these authors for their own work.

**Running a public server:** the AGPL requires that players who use a modified version over the network can get its
source code. Every page footer links to it: set `game.source_url` in `config/local.php` (or the `SOURCE_URL`
environment variable) to the public repository of the code you actually run, including your changes. It defaults to https://github.com/Dragonsys/bnt-enhanced.
