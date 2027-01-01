# BlackNova Traders - A Modernized & Enhanced Edition

A ground-up rewrite of the classic browser game [BlackNova Traders](https://sourceforge.net/projects/blacknova/): a
multiplayer space trading and combat game where captains trade between ports, settle planets, build fleets and
alliances, and fight for control of the galaxy. It runs on PHP 8.4+ and PostgreSQL 16+ with no third-party dependencies,
and keeps the original's gameplay while adding a great deal of its own.

## What's new over the original

Rounds now end, and someone wins them. There are seven [game modes](docs/ROUNDS_AND_MODES.md#game-modes), and three of
them come in a second variant: Standard, Blitz, Citadel Control (king of the hill), Xenobe Swarm (co-op against hive
planets, or a last stand against waves), Cold War (a Stellar Gate or an upgrade race under a ceasefire), Pirate Havens
(Infamy or the biggest bounty) and Asymmetric Factions (Empire against Rebels). Teams can win, and the winners and the
top 10 go into a Hall of Fame. Each universe also gets one of four map layouts (Random Web, Concentric Rings, The
Gauntlet or Dead-End Tycoon) and any of seven modifiers: Living Galaxy, Smuggling, Sudden Death / Ironman (knock-outs,
derelict planets, rogue defences and salvage), Scarcity (ports with trade limits), Fuel-Starved (jumps burn energy),
Wreck Fields (salvage in any round) and Blind Navigation, where you chart the galaxy yourself with the help of survey
probes. The [details](docs/ROUNDS_AND_MODES.md) are in their own guide.

Your ship and your captain are more than a set of numbers. You pick a class (Scout, Merchant, Warship, Balanced, Phantom
for stealth or Seeker for detection), each with its own cargo, combat, escape, starting resources and upgrade limits,
and you earn Trading, Combat, Engineering and Leadership skills through play (see the
[Player Guide](docs/PLAYER_GUIDE.md#your-ship)). Every captain also sits somewhere between Paragon and Pirate. That
alignment decides Federation-space protection, starbase prices, Wanted status and fines, and whether the Federation
Police come hunting. Around it sit starbases, newbie protection, contraband and customs, and a public bounty board with
anonymous bounties ([Alignment and NPCs](docs/ALIGNMENT_AND_NPCS.md)).

Fights leave marks. You can buy armour points and repair damaged components at a starbase, or repair slowly and for free
at one of your own planets, and a small ship destroyed without an escape pod is rebuilt for free (once a week by
default). Optional chance in combat, off by default, adds hit rolls, component damage, lucky hits and escape rolls, and
any such fight can be replayed from its seed in Admin -> Replays. The [Player Guide](docs/PLAYER_GUIDE.md) covers it.
Planets can slip away too: another player's planet stays ??? until a scan (which can fail) reads it, and a planet its
owner neglects can declare independence. An owner can also open a planet as a market, where ships in the sector buy its
ore, organics, goods and energy at the owner's prices, for the owner's team only if they like.

The galaxy keeps moving without you. NPC factions (Merchant Guild traders, Federation Police, Xenobe Raiders and Free
Captains) play by the same rules as players, and any of them can optionally be driven by an LLM, with prompt-injection
defences and spend budgets. A new universe starts with a share of its planets (10% by default) held by the factions. An
NPC journalist, the Galactic Courier, writes the news, and ports sell rumours that may be true, stale or false.
Galactic events add plagues, storms, meteor swarms, pirate raids on very rich planets and booms, galaxy-wide trade booms
and turn surges, and the news covers every big trade, kill and team achievement, with filters. There are also six
long-term goal missions (trades, credits traded, sectors explored, bases built, bounties collected and ships
destroyed), each in three tiers, with a credit reward you claim on the Missions page. The admin switches each mission
on or off and sets its goals, rewards, name and text on Admin -> Missions. A galaxy lottery adds a weekly and a monthly draw: captains buy tickets priced by their score, a quarter of every price leaves the economy, and one ticket takes the whole pot, unless nobody wins and it rolls over. A captain whose game has gone badly wrong can scuttle their ship and start over on the same account, within limits. The Rankings page has a Damage tab beside Score for the captains who fight: it adds up the ships and fighters you destroy and the planets you shoot at and capture this round, with weights the admin can change.

Players can reach each other and the admin. Messages come with a contact list, a block list and delete-many, a **Contact
the admin** form feeds an admin inbox, a captain who is away can have the alerts about attacks, bounties and scans emailed to them, and one search box finds captains, planets, sectors and your own messages. Bank
transfer limits guard against throw-away accounts. A galaxy map places sectors at real positions in space, and a
navigation computer offers autopilot. A REST API (`/api/v1`) covers most game actions, with token login (tokens can be
made and revoked on a web page) and rate limits, and was built for a mobile app; see the
[API documentation](docs/API_DOCUMENTATION.md).

An admin can opt in to a public game list (Admin -> Game list, off by default) and appear on the shared list at
games.dragonsys.org, so players can find the server. The game publishes a small description of itself (game mode, round
dates, and player counts the admin may hide), registers itself with the list and tells it when it leaves. The
[Admin Guide](docs/ADMIN_GUIDE.md#game-list) has the details.

Running a server needs no terminal. The admin panel has a web installer, database migrations, universe creation and
reset, 176 game settings (the page style among them), a planet editor, mission and contact-request pages, forced
password resets, bans, announcements, maintenance mode, performance metrics and backup/restore; see the
[Admin Guide](docs/ADMIN_GUIDE.md). Underneath, it is PHP 8.4 with strict types and PostgreSQL with foreign keys and
transactions, with bcrypt passwords, prepared statements everywhere, CSRF and XSS protection, a responsive layout and a
test suite.

[docs/BLACKNOVA_FEATURE_COMPARISON.md](docs/BLACKNOVA_FEATURE_COMPARISON.md) compares this version with the original,
feature by feature. The game modes started from the design in [docs/GAME_MODES.md](docs/GAME_MODES.md).

## Quick start

You need PHP 8.4+ with `pdo_pgsql` and `mbstring`, PostgreSQL 16+, and a web server pointed at `public/`.

1. Create an empty PostgreSQL database.
2. Open the game in a browser: it sends you to the installer at **`/setup/`**. It asks for the database details and an
   admin password, installs the database, and then deletes itself.
3. In **Admin -> Universe**, create the universe and pick the game mode.
4. Run the timed tasks every minute, either by having cron or a task scheduler call `/webcron.php?key=...` with curl, or
   by running `bin/scheduler.php` if you have a shell (see [docs/SCHEDULER.md](docs/SCHEDULER.md)). Without either,
   page loads run them, but the optional LLM NPCs need one of the two. Then sign up on the front page.

[docs/INSTALL.md](docs/INSTALL.md) has the full instructions, including the command-line way, web server examples,
email, upgrades and troubleshooting.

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

If you want to report a bug or suggest a feature, [CONTRIBUTING.md](CONTRIBUTING.md) explains how. Anyone sending code
should read [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) first.

## Credits

The original BlackNova Traders was created by the BlackNova development team. This version was rewritten from scratch
with modern PHP and PostgreSQL by its contributors.

## License

BlackNova Traders - A Modernized & Enhanced Edition is free software: you can redistribute it and/or modify it under the terms of
the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License,
or (at your option) any later version (`AGPL-3.0-or-later`). The full text is in [LICENSE](LICENSE).

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU Affero General Public License for more
details.

### Credits

BlackNova Traders is copyright 2000-2005 Ron Harwood and L. Patrick Smallwood, and the BNT development team. The
original game is on [SourceForge](https://sourceforge.net/projects/blacknova/), released under the Affero GNU Public
License, and their later version, [bnt2](https://github.com/harwoodr/bnt2), is AGPL-3.0.

The modernized edition is by David Rowlands ([upperdarkness](https://github.com/upperdarkness)). This project started
as a fork of his [upperdarkness/bnt](https://github.com/upperdarkness/bnt), which rewrote the game for modern PHP and
PostgreSQL, and much of today's code still comes from that work. This edition is by Dragonsys, from that fork onward.
Copyright remains with each of these authors for their own work.

If you run a public server, remember that the AGPL requires players who use a modified version over the network to be
able to get its source code. Every page footer links to it, so set `game.source_url` in `config/local.php` (or the
`SOURCE_URL` environment variable) to the public repository of the code you actually run, including your changes. It
defaults to https://github.com/Dragonsys/bnt-enhanced.
