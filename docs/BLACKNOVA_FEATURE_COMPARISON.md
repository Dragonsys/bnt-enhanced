# BlackNova vs BNT Feature Comparison

This document compares the features of the original [BlackNova Traders](https://github.com/photogabble/blacknova) with the current BNT (BlackNova Traders) implementation at [Dragonsys/bnt-enhanced](https://github.com/Dragonsys/bnt-enhanced).

**Credits:** the original BlackNova Traders is by Ron Harwood, L. Patrick Smallwood and the BNT development team (2000-2005). Dragonsys/bnt-enhanced started as a fork of David Rowlands' ([upperdarkness](https://github.com/upperdarkness)) modernized edition, [upperdarkness/bnt](https://github.com/upperdarkness/bnt). See the [README](../README.md#credits).

**Last updated:** 2026-12-20, for the **3.2.0** release. The first version of this document (2025-12-02) was written against `5a25ffa`, and the statuses below have been re-checked against the code since then. Each release pull request brings every doc up to date and sets the version. Here is what each update covered, newest first:

- **2026-12-20, release 3.2.0.** It adds repairs and component damage (issue #140), some chance in combat with replayable fights (issue #142), the Admin -> Missions page (issue #292), goal missions (issue #268), contacts and a block list (issue #274), Contact the admin (issue #266), admin-forced password resets (issue #269), a player API token page (issue #270), one search box (issue #263), dump cargo (issue #264), bank transfer limits (issue #265), tow by score (issue #275), planet scans (issue #159), free rebuilds (issue #160), a planet editor (issue #216), delete many messages (issue #249), pirate raids (issue #156), moving credits between planets (issue #157) and the clearer port trade table (issues #279, #281 and #282).
- **2026-12-18.** Issue #259 reviews ten other BlackNova projects and lists the ideas taken from them (see [Ideas From Other BlackNova Projects](#ideas-from-other-blacknova-projects)). Issue #149 lets neglected planets declare independence.
- **2026-12-17.** Issue #217 gives the NPC factions a share of the planets a new universe starts with.
- **2026-12-16, release 3.1.0.** PR #238 adds the Blind Navigation modifier and survey probes (issue #79). PR #236 adds the hazard summary before a jump and the explored-sector record behind it (issue #92). PR #237 awards a skill point for every 100 sectors explored (issue #207). PR #235 has the Galactic Courier interview NPCs as well as players (issue #227). PR #234 adds a Plot course button to the Planets page (issue #222). PR #239 makes the admin player editor say when an edit is not saved (issue #215). PR #233 stops a migration hanging on a locked table (issue #232). Earlier in the cycle came the Galactic News daily paper (issue #184) with Universe Time dates (issue #226), newly generated artwork with Admin -> Images to replace it (issues #175, #166, #176 and #188), and varied Courier interview questions (issue #225).
- **2026-12-14, during the work toward 3.1.0 on `dev`, with release 3.0.2 merged in.** Release 3.0.2 fixes page layout: the sector scene shows the station at ports and keeps its art inside the scene, the port and planet banners show the whole picture in their sector's tint, the Upgrades buttons stay in their cards, the Skills hint list has room for its bullets, and My Planets no longer shows a PHP 8.5 notice. Release 3.0.1 adds the credits to the README. Issue #165 makes every page fill the browser window, with an admin width cap, and PR #169 adds the Deep Space page style, switched on for the whole game in Admin -> Settings -> Look.
- **2026-12-11, release 3.0.0.** These changes went in, newest first:
  - PR #131 fixes the findings of a security review of everything changed since 2.2.0: a ship is destroyed and paid for once, selling levels or a refit cannot leave more aboard than the lower levels hold, the Paragon discount and the route ranking are capped, and admin edits are checked and logged.
  - PR #130 tests the straight upgrade from a 2.2.0 database, and PR #129 adds the 2.2.0 to 3.0.0 upgrade notes.
  - PR #127 ranks trade routes from saved prices, PR #122 adds a saved upgrade target and PR #120 warns before stored turns are full.
  - PR #118 adds ship pictures for the Phantom and Seeker classes, and PR #111 adds per-class upgrade caps and the Phantom and Seeker classes themselves.
  - PR #115 adds known ports with saved prices and their age, and PR #113 raises the minimums to PHP 8.4 and PostgreSQL 16.
  - PR #109 adds the Wreck Fields modifier, PR #106 the Fuel-Starved modifier and PR #100 the Scarcity modifier.
  - PR #104 shows the round's rules where they matter, and PR #102 adds the planet triage table.
  - PR #98 adds one-click sell all and refill at ports, and PR #96 adds ship refits at starbases.
  - PR #86 keeps every planet out of sector 1.
  - PR #69 caps ship levels and loads, tells towed players and highlights unread messages.
  - PR #67 lets admins edit a player's ship, and PR #65 lets players buy and sell several upgrade levels in one order and shows the real upgrade price.
  - PR #63 lets admins approve or retire rumour lines in bulk. PR numbers are GitHub's from here on.
  - Release 2.2.0 came out on 2026-12-08, with the version set in PR #125, the last two admin tables given row headers in PR #127, and a clean SonarQube scan of `main`.
  - PR #123 fixes the rest of the SonarQube Cloud findings: every form field has a label screen readers can read, detail tables have row headers, there is no autofocus, retrieving defences can no longer redirect to another site, and column names are checked before they reach the SQL.
  - PR #121 fixes the two most serious SonarQube Cloud findings: `public/router.php` does nothing outside PHP's built-in server, and encrypted SMTP uses TLS 1.2 or newer with the certificate checked.
  - PR #119 leaves test coverage, which is not measured, out of the SonarQube Cloud quality gate.
  - PR #117 fixes the web Messages pages, which failed on every page: the model now reads the real `messages` columns, web sends follow the API's limits and filters, and sender and recipient each delete from their own list (migration `add_message_deletes.sql`).
  - PR #115 adds automatic checks on GitHub (lint on PHP 8.1 and 8.4, PHPStan, the test suite against PostgreSQL, and SonarQube Cloud) and fixes what they found: inline code in the guide on PHP 8.1, and tests that needed a passwordless database.
  - PR #113 fixes six bugs found by a docs audit: the daily update check now runs from webcron and page loads, `bin/npc-agent.php` renews the NPC tokens, the IGB loan limit uses net worth, a starbase with no trade port regrows colonists, the Upgrades page trades only at a starbase, and `/api/v1/auth/me` checks bans. It also brings every doc up to date.
  - PR #111 lets LLM NPCs through the API when their calls arrive through a proxy such as Cloudflare: the worker sends a worker key, and a refused NPC call says why.
  - PR #109 removes every need for a shell or environment variables: `config/local.php` can set any setting, the LLM worker runs from webcron with its key, tokens and API address on Admin -> NPCs -> Global, NPCs can be spawned on Admin -> NPCs, and the admin password can be changed on Admin -> Settings.
  - PR #107 makes `npc_spawn.php --rotate-tokens` issue the Courier's API token and has Admin -> News list what stops the Journalist's stories being written.
  - PR #105 indents the bullet lists in the port page Trade Formula box and Admin -> Performance.
  - PR #103 leaves the footer's version as plain text, with "Source code" as its one source link.
  - PR #101 makes Main return you to the port you are docked at or the planet you are landed on.
  - PR #99 fixes buying equipment, devices and colonists at a starbase with no trade port, such as Sector 1.
  - PR #97 opens the Galactic News to visitors, like the rankings.
  - PR #95 makes links in page text a readable light blue.
  - PR #93 builds release zips with `scripts/build_release.php`, attached to release 2.1.0. Release **2.1.0** is PR #92.
  - PR #91 set the version in one place, `src/Version.php`, shown in the footer, and added a daily check for new GitHub releases.
  - PR #89 leaves NPC ships out of Admin -> Players.
  - PR #87 shows each scheduled task's latest result in Admin -> Performance.
  - PR #85 added cron with curl at `/webcron.php?key=...`, and PR #83 added scheduler settings in `config/local.php` and cron with curl.
  - PR #81 shows every document in `docs/` on the site.
  - PR #80 added a favicon.
  - PR #78 added the Player Guide at `/help` and public rankings.
  - PR #76 added Synology Web Station support.
  - PR #74 moved the web installer into its own self-deleting folder with no built-in admin password.

## Status Legend
- ✅ **Fully Implemented** - Feature is complete and functional
- 🚧 **Partially Implemented** - Feature exists but incomplete
- ❌ **Not Implemented** - Feature missing or only has database schema
- 📋 **Planned** - Feature documented in schema/TODOs
- ➖ **Not applicable / left out on purpose** - see the notes
- 🆕 **New since the first comparison** - landed after 2025-12-02

## What Changed Since the First Comparison

| Area | Then | Now |
|------|------|-----|
| Trade routes | 📋 table only | ✅ save port-to-port or port-to-planet routes, including planets a teammate shares with the team, and run them up to 10 times per click, on the web and over the API (PRs #20, #23, #30) |
| Emergency warp | 📋 column only | ✅ bought at starbases, fires automatically when attacked |
| Mine deflector | 📋 column only | ✅ bought at starbases, absorbs a minefield hit (hull 8+) |
| Escape pod | 📋 column only | ✅ bought at starbases; a destroyed ship respawns in sector 1 at the next login (PR #21) |
| Warp editor, space beacon, fuel scoop, LSSD | 📋 columns only | ✅ bought at starbases and usable from the Devices page or passively, on the web and over the API (PR #21) |
| Genesis torpedoes | 📋 column only | ✅ bought at starbases, create an empty owned planet in the current sector (PR #22) |
| SOFA planet bombing | ❌ | ✅ launch fighters at a planet to wear down its fighters before an attack, on the web and over the API (PR #24) |
| Xenobe / NPC enemies | ❌ | ✅ replaced by an NPC framework: four factions (traders, raiders, police, free captains), scripted behaviour, optional LLM control |
| Bounty system | 📋 table only | ✅ player and Federation bounties, payout on kill, public bounty board, anonymous bounties and expiry (PR #25) |
| Random / server-wide events | ❌ | ✅ hourly random local events and timed galaxy-wide events, with an Events page, banner, news and admin controls (PR #26) |
| Enhanced news | ❌ | ✅ NPC journalist, planet captures, bounties, Wanted status, rank changes, admin review, trade, player and team milestones, and filters by type (PR #27) |
| Team treasury | 📋 stubs only | ✅ shared team balance with member deposits, founder withdrawals, a founder-set daily limit for members and a transaction log; the team pages were repaired at the same time (PR #28) |
| Pathfinding | ❌ | ✅ navigation computer: players plot the shortest course with its turn cost and fly it on autopilot; also used by trade routes and NPCs (PR #29) |
| Long-range scan | ❌ | ✅ a turn buys a look at every sector within 2-4 jumps: ports, planets, ships and defences (PR #29) |
| Realspace navigation | ❌ | ✅ jump straight to any sector by distance and engine level, galaxy map drawn at real positions, realspace trade routes (PR #35) |
| Scheduler without visitors | page loads only | ✅ `bin/scheduler.php` runs the timed tasks from cron so a quiet galaxy keeps moving; page loads can step aside and take over if cron stops (PR #36) |
| Bank settings | missing (blank rates, no loan ceiling) | ✅ `ibank` config block; loans capped at 25% of net worth in total, loan interest charged, the bank page opens again (PR #37) |
| Game settings editor | read-only page | ✅ `/admin/settings` edits 176 settings in 22 groups, checked against a range, with defaults and reset (PR #38) |
| Admin panel | basic | ✅ sector/link/planet editor, NPC controls, news and rumour review, feature toggles, account and IP bans, announcements and maintenance mode (PR #31), universe creation and reset from the browser (PR #32), database install and migrations from the browser (PR #34), a game settings editor (PR #38), server performance metrics and backup/restore (PR #62); the player list and the dashboard's player counts leave NPC ships out, which have their own page (PR #89); the dashboard says when a newer release is published on GitHub (daily check, PR #91); releases come as a downloadable zip of the game with an `INSTALL.txt` (`scripts/build_release.php`, PR #93) |

New systems with no counterpart in the first comparison: alignment and FedSpace law, starbases, contraband, newbie protection, rumours, port colonists, port and planet economies, the galaxy map, the REST API and mobile layout. See [New BNT Systems](#new-bnt-systems-not-in-the-original-comparison).

---

## Core Game Systems

### Authentication & User Management
| Feature | Status | Notes |
|---------|--------|-------|
| User registration with password hashing | ✅ | Using bcrypt |
| Login/logout functionality | ✅ | With CSRF protection |
| Session management | ✅ | Secure sessions |
| Character creation | ✅ | Ship naming and customization |
| API token login | ✅ 🆕 | `/api/v1/auth/*`, per-token rate limiting |
| API token page | ✅ 🆕 | Issue #270: **Status -> Manage API tokens** (`/settings/api-tokens`) makes named tokens (shown once, only the SHA-256 hash is stored), lists their last use and expiry and revokes one or all; at most `api.max_tokens_per_player` (10) unexpired tokens |
| Admin-forced password reset | ✅ 🆕 | Issue #269: a **Must change password at next login** switch in the player editor revokes the player's API tokens and sends the web game to a change-password page (`/settings/password`, open to every player from Status) until the password is changed; the API refuses a new token with `PASSWORD_CHANGE_REQUIRED`. Needs the update `add_forced_password_reset` |
| Throttled failed logins | ✅ 🆕 | Issue #336: wrong passwords are counted on the web login, `POST /api/v1/auth/login` and the admin login (players per address and per account, shared by the website and the API; the admin login per address, tighter). A correct sign-in costs nothing; a used-up limit is refused before the password is checked, with a message on the web and `429` + `Retry-After` on the API. Four settings in the **Sign-in limits** group, no database update |

### Ship Types & Progression
| Feature | Status | Notes |
|---------|--------|-------|
| Scout ship class | ✅ | 70% cargo, 50% turn costs (warp and realspace; fixed in PR #70, they applied to realspace only), best escape |
| Merchant ship class | ✅ | 200% cargo, 120% turn costs (PR #70) |
| Warship ship class | ✅ | 150% combat, 140% defense |
| Balanced ship class | ✅ | 100% all stats |
| Phantom ship class | ✅ 🆕 | PR #111 (issue #84): stealth; its cloak counts 5 levels higher against sensors (long-range scans, escaping attacks, contraband scans); 80% cargo, 70% combat, 120% speed |
| Seeker ship class | ✅ 🆕 | PR #111 (issue #84): detection; its sensors count 5 levels higher against cloaks; 100% cargo, 80% combat |
| Per-class upgrade caps | ✅ 🆕 | PR #111 (issue #84): each class has its own highest level per component (strengths 50, weak spots 35-45), changeable under `ship_types.caps` in local.php; levels above a cap are sold back at the half refund (by the scheduler, with a Courier message, or as part of a refit) |
| Ship type bonuses | ✅ | Cargo, combat, defense, speed multipliers |
| Ship refit (change ship type) | ✅ | At a starbase, on the Upgrades page or `/api/v1/game/refit`: 100,000 credits + 10,000 per total ship level, once per 24 hours; upgrades, cargo and devices stay, cargo must fit the new holds; price and wait on Admin -> Settings (PR #96, issue #75) |

### Character Skill System
| Feature | Status | Notes |
|---------|--------|-------|
| Trading skill (0-100) | ✅ | 0.5% price improvement per level |
| Combat skill (0-100) | ✅ | 1% damage increase per level |
| Engineering skill (0-100) | ✅ | 0.4% upgrade cost reduction per level |
| Leadership skill (0-100) | ✅ | 0.25% per level added to teammates' Trading bonus in the same sector, capped at 50% with Trading (PR #70: it did nothing before) |
| Skill point allocation | ✅ | Exponential cost scaling |
| Skill points from gameplay | ✅ | Trading, combat, upgrades award points |
| Exploration skill points | ✅ 🆕 | PR #237 (issue #207): 1 skill point for every 100 different sectors the ship has visited (a jump or a scan of its own sector), counted from the explored-sector record; a sector counts once however often you return, and one only seen on a long-range scan or a survey probe counts when you first go there. The Skills page lists it under "How to Earn Skill Points" (`ExploredSectors`) |

---

## Navigation & Exploration

### Sector Navigation
| Feature | Status | Notes |
|---------|--------|-------|
| Move between linked sectors | ✅ | Turn-based movement (`MovementService`) |
| Turn costs based on ship type | ✅ | Warp, autopilot and trade routes: Scout 1 turn per 2 jumps, Merchant 6 per 5, Warship 3 per 2; the unused part of a turn is kept (`ships.turn_credit`, PR #70) |
| Sector information display | ✅ | Shows ports, planets, ships |
| Safe zones | ✅ | FedSpace (`zones.is_federation`) protects Neutral-or-better ships; starbases prohibit combat |
| Large-ship towing from Sector 1 | ✅ 🆕 | Hull > 5 (`starbase.max_hull_level`) is towed out; the player gets an inbox notice saying where and why (PR #69). Optionally a score above `starbase.max_score` (0 = off) is towed too, with a Rankings-based limit the admin picks (issue #275); the main page's Starbase notice and the Player Guide state both rules. A ship docked at the starbase is not towed until it leaves or `starbase.tow_wait_minutes` (15) have passed (issue #297) |
| Galaxy map | ✅ 🆕 | `/galaxy`: pan/zoom map of every sector and warp link. In a Blind Navigation round it shows only what you have charted (PR #238, below) |
| Explored-sector record | ✅ 🆕 | PR #236 (issue #92): each player ship keeps one row per sector it has visited (a jump, or a scan of its own sector) or scanned from afar (long-range scan, survey probe), with when it first and last saw it and a snapshot of the defences (mines, fighters, owners) and exits it saw. The base for the hazard summary, exploration skill points and Blind Navigation; NPCs keep none. Table `ship_explored_sectors`, update `add_explored_sectors`, `ExploredSectors` |
| Movement logging | ✅ | Track player movements |

### Advanced Navigation
| Feature | Status | Notes |
|---------|--------|-------|
| Navigation computer | ✅ 🆕 | `/navigation` (from the main page and the galaxy map): shortest warp course up to `navigation.max_hops` (20) jumps, every stop with its port and Federation status, and its turn cost for your ship. "Engage autopilot" flies it with `MovementService::goTo`, dropping out early on mines, sector fighters, a hostile ship or when turns run out. API `GET /api/v1/game/navigation/plot/:sector`, `POST /api/v1/game/navigation/go/:sector` (PR #29). Every sector on the course carries its known hazards (PR #236, below), and the Planets page has a **Plot course** button that opens it for a planet's sector, `/navigation?to=<sector>` (PR #234, issue #222) |
| Long-range scan | ✅ 🆕 | `/scan/long-range`, 1 turn: every sector within 2 jumps (+1 per 10 sensor levels, up to 4) with port, planets, ships, defences, links and beacon; ships cloaked beyond your sensors stay hidden. API `POST /api/v1/game/scan/long-range` (PR #29). `/scan` is now "Sector Scan". It also records what it saw in the explored-sector record (PR #236); in a Blind Navigation round it reaches one jump less and shows no port details for sectors you have not charted (PR #238) |
| Realspace navigation | ✅ 🆕 | Every sector has x/y/z coordinates in light-years (new galaxies get them at creation; existing ones are laid out on first use). A jump goes straight to any sector: speed is `base_speed` × `engine_factor`^engines, turns are distance / speed (at least 1, scaled by hull type). From the navigation computer (with a cheaper/dearer-than-warp comparison) and the galaxy map, which now draws sectors at their real positions. NPCs jump when it beats the warp route. Settings under `realspace` in `config/config.php`. API `GET/POST /api/v1/game/navigation/realspace/:sector` (PR #35) |

### Sector Hazards & Defenses
| Feature | Status | Notes |
|---------|--------|-------|
| Mine deployment | ✅ | Players can deploy mines |
| Mine detection on entry | ✅ | Automatic damage; mines no longer hit their owner or the owner's team |
| Fighter deployment | ✅ | Sector defense fighters |
| Fighter attacks on entry | ✅ | Automatic combat |
| Defense degradation | ✅ | 1% per cycle (the task failed on every run until PR #36) |
| Retrieve defenses | ✅ | When in same sector |
| Defense vs defense combat | ✅ | Automatic resolution |
| Hazard summary before a jump | ✅ 🆕 | PR #236 (issue #92): a "Known hazards" banner before you commit to a move, from what your own ship has seen and nothing live: mines and sector fighters that are not yours or your team's (how many, whose), a dead end or one-way exit, Federation space and the round's contested sector, each note dated ("As of 3h ago"). On Main (the sectors linked from yours with something to warn about), on the Navigation Computer (every sector on the course, also for a realspace jump) and as `hazards` in `GET /api/v1/game/navigation/plot/:sector` and the realspace quote. A **Hazard summary** switch on Status hides it (`POST /api/v1/game/settings/hazard-summary`, `hazard_summary` in `GET /api/v1/game/status`). Needs the update `add_explored_sectors`; `HazardSummary` |

---

## Economy & Trading

### Port Trading System
| Feature | Status | Notes |
|---------|--------|-------|
| Five port types | ✅ | Ore, organics, goods, energy, special |
| Port specialization | ✅ 🆕 | Each port sells its own good and buys the others |
| Dynamic supply & demand pricing | ✅ | Price adjustments based on stock |
| Port regeneration and consumption | ✅ 🆕 | Exports refill, imports are consumed; realistic stock caps (PR #16) |
| Trading skill bonus | ✅ | Reduces buy prices, increases sell |
| Four commodities | ✅ | Ore, organics, goods, energy |
| Port colonists | ✅ 🆕 | Load/unload colonists at ports for colonizing; they regenerate over time |
| Contraband (Void Relics) | ✅ 🆕 | Illegal good at black-market sectors; alignment cost, chance-based scans (starbase, FedSpace, police), shielded cargo holds, a customs choice when caught (submit, bribe, flee), salvage held as seized evidence and a customs drop-off for it. Switched per round by the Smuggling modifier |
| Cargo management | ✅ | Based on ship type |
| Dump cargo | ✅ 🆕 | Issue #264: **Dump cargo** on the Status page or `POST /api/v1/game/dump` throws ore, organics, goods, energy or colonists out of the hold for `dump_cargo.turns` (1) turn, not in Federation space. It becomes debris in the sector ("Jettisoned cargo", one field per sector, lasting as long as a wreck) that any ship can scoop up from the Salvage list; dumping colonists costs `dump_cargo.colonist_penalty` (10) alignment. No database update; `DumpCargoService` |
| Sell all and refill | ✅ 🆕 | One all-or-nothing order on the port page or `/api/v1/game/port/refill`: sells everything the port buys (keeping what you set aside, all energy by default) and fills the holds with its product, after a preview; refused if anything changed since the preview (PR #98, issue #90) |
| Known ports with price ages | ✅ 🆕 | PR #115 (issue #88): each ship saves the prices and stock it saw when it last docked at a port or traded there; **Ports** in the menu lists them with their age ("14m ago"), greys out prices older than `known_ports.stale_hours` (24) and shows live prices for the port in your own sector; the long-range scan, galaxy map and trade routes show the same ages; `GET /api/v1/game/known-ports`; NPCs see the ages too |

### Trade Routes (Done)
| Feature | Status | Notes |
|---------|--------|-------|
| Create trade routes (start/end) | ✅ 🆕 | `/traderoutes` ("Routes" in the menu): two trading ports with different products, or a port and one of your planets, up to 20 jumps apart; up to 10 routes per player, optional names |
| Route execution | ✅ 🆕 | Run 1-10 times per click. Each run sells what was brought from the other end, buys this port's product, flies the shortest warp path and sells there |
| Circuit/loop routes | ✅ 🆕 | Runs alternate direction, so two runs make a round trip |
| Turn consumption | ✅ 🆕 | Normal movement turns; a run checks it has enough turns for the whole trip before buying |
| Safety stops | ✅ 🆕 | Stops for mines, sector fighters, hostile ships or an unprofitable load; only the route's two goods are traded |
| Profit tracking and reporting | ✅ 🆕 | Per-run trade log; runs completed and total profit per route |
| API | ✅ 🆕 | `GET/POST /api/v1/game/traderoutes`, `POST .../:id/run`, `POST .../:id/delete` |
| Planet endpoints | ✅ 🆕 | One end can be one of your own planets (PR #23). Leaving the planet, a run loads its ore, organics, goods and energy that the port buys (best price first) and sells them there; leaving the port it flies back empty, or buys the port's product to stock the planet when the route supplies it. Stops with `planet_lost` if the planet changes hands |
| Team planets as ends | ✅ 🆕 | Owners share a planet with their team from its management page; teammates can then use it as a route end until it is unshared, either leaves the team or the planet changes hands (PR #30) |
| Move type selection (realspace) | ✅ 🆕 | Each route travels by warp or by realspace; the list shows hops or light-years and the turn cost per leg (PR #35) |
| Route ranking by credits per turn | ✅ 🆕 | PR #127 (issue #89): the Trade Routes page ranks two-port loops by credits per turn for one round trip, from the prices the ship saved when it docked or traded (with their age), with a **Create route** button; scanned-only ports and stale prices are left out. Admin switch `trade_routes.ranking`, always off in Sudden Death / Ironman. NPC `find_trade` uses the same saved prices. `GET /api/v1/game/traderoutes/ranking` |
| Background (scheduled) runs | ❌ | Not planned: runs are started by the player, as in the original |

Built in `TradeRouteService` on top of `TradeService` and `MovementService`, so prices, alignment, protection and defences apply as in manual play. Config `trade_routes.*`; tests in `tests/php/TradeRouteTest.php`.

### Intergalactic Bank (IGB)
| Feature | Status | Notes |
|---------|--------|-------|
| Deposit/withdraw credits | ✅ | Full banking system (the page redirected every logged-in player until PR #37) |
| Player-to-player transfers | ✅ | `ibank.transfer_fee` (5%), paid by the sender (PR #37). Issue #265: limits against mule accounts, each 0 = off: the sender must have used `ibank.transfer_min_turns` (100) turns, one transfer is at most `ibank.transfer_max_pct` (50%) of the sender's net worth, and the sender waits `ibank.transfer_wait_minutes` (5) between transfers and `ibank.transfer_receiver_wait_minutes` (30) between transfers to the same player; team treasury deposits meet the same limits (withdrawals are not limited, since every credit got in through a checked deposit); a refusal says why, on the web and over the API (`TRANSFER_MIN_TURNS`, `TRANSFER_TOO_LARGE`, `TRANSFER_WAIT`, `TRANSFER_WAIT_RECEIVER`). No database update |
| Loan system | ✅ | `ibank.loan_fee` (10%) kept back from a new loan; everything owed is capped at `ibank.loan_limit` (25%) of net worth, the score squared as in BlackNova (at least `min_net_worth`; it used the score itself until PR #113); `ibank.loan_interest` (0.1%) added to the loan each tick (never charged before PR #37) |
| Move credits between your planets | ✅ 🆕 | Issue #157: **Planet credits** on the IGB page and `GET /api/v1/game/planets/credits`, `POST .../move` and `.../sweep`. Move credits from one planet to another, or sweep all your planets with a base into one (optionally only planets holding a minimum, and at most a maximum from each); both planets of a move need a base, nothing goes to or from the bank account. `ibank.planet_fee` (5%, rounded up so rounding never creates credits) comes out of the credits moved; a move costs `ibank.planet_move_turns` (1), a sweep `ibank.planet_sweep_turns` (1) per ten planets, rounded up; `ibank.planet_daily_cap` (0 = none) limits the credits a ship moves per real day, counted in `igb_transfers` (a move is a row with the ship as sender and recipient), a move over it is refused and a sweep takes only what is left. One transaction locks the planets in `planet_id` order, then the ship |
| Interest on balances | ✅ | `ibank.interest`, 0.03% per tick, missed ticks compound (PR #37; the task failed on every run until PR #36) |
| Net worth calculation | ✅ | Total assets |
| Galaxy lottery | ✅ 🆕 | Issue #137: a **Lottery** page and `GET /api/v1/game/lottery`, `POST .../buy`. A weekly draw every Monday and a mega draw on the 1st of each month, each with its own pot. A weekly ticket costs 1% of the captain's score (at least 1,000 credits) and a mega ticket five times that; a captain holds up to 10 weekly and 5 mega tickets per draw. 75% of every price goes into the pot and the rest is a credit sink. A draw has a 25% (weekly) or 50% (mega) chance of no winner, and then the pot rolls over; otherwise one sold ticket takes the whole pot and the news reports the win. Players only, never in Ironman rounds, and nine settings in the new Lottery group (`lottery.*`) switch and tune it. Needs the database update `add_lottery`; the `lottery_draw` scheduler task runs the draws |

---

## Combat System

### Ship-to-Ship Combat
| Feature | Status | Notes |
|---------|--------|-------|
| Attack other ships | ✅ | Shared `CombatService` used by web UI, API and NPCs |
| Beam weapons | ✅ | Damage calculation |
| Torpedo weapons | ✅ | Consumption tracking |
| Combat skill multipliers | ✅ | 1% per level; applies to ship and planet attacks (planet attacks since PR #72) |
| Ship type multipliers | ✅ | Warship gets 150% damage; applies to ship and planet attacks (planet attacks since PR #72) |
| Escape mechanics | ✅ | Based on ship stats; with chance in combat on, getting away is a roll (see Special Devices, "Chance in combat") |
| Hit chance and damage spread | ✅ 🆕 | Optional, off by default (issue #142): a shot can miss, and a hit does 90-110% of its damage; replayable from its seed |
| Fighter vs fighter combat | ✅ | Automatic resolution |
| Alignment consequences | ✅ 🆕 | Attacks shift alignment; FedSpace violations make you Wanted |
| Newbie protection | ✅ 🆕 | New players are shielded until thresholds are met; can opt out |
| Combat logging | ✅ | All outcomes tracked |

### Planet Attacks
| Feature | Status | Notes |
|---------|--------|-------|
| Attack unowned planets | ✅ | Capture mechanics |
| Attack enemy planets | ✅ | 5 turns required |
| Planetary base destruction | ✅ | Bases can be destroyed |
| Planet defense (fighters/torps) | ✅ | Defensive capabilities; the attacker's damage, scaled by Combat skill and ship type, is compared with the planet's defence and logged (PR #72) |
| Planet capture | ✅ | Transfer ownership; now generates news |

### Planet Bombing (Done)
| Feature | Status | Notes |
|---------|--------|-------|
| SOFA (fighter bombing) | ✅ 🆕 | "Bomb" on the Combat page or `POST /api/v1/game/bomb/planet/:id` launches some or all fighters for 1 turn (PR #24) |
| Planet beams | ✅ 🆕 | Shoot down up to 100 fighters (500 with a base), one planet energy each |
| Fighter damage | ✅ 🆕 | Surviving fighters destroy planet fighters one for one; any left over return to the ship |
| Limits | ✅ 🆕 | No capture, no base, torpedo or ship damage; same refusals as planet attacks; ends own newbie protection |
| Logging | ✅ 🆕 | Logged as a planet attack; NPC owners are told. Config `combat.sofa_*` |

---

## Planet System

### Planet Ownership & Management
| Feature | Status | Notes |
|---------|--------|-------|
| View planets in sector | ✅ | Complete planet display |
| Colonize unowned planets | ✅ | With 100+ colonists (now carried from ports) |
| Claim ownership | ✅ | Transfer resources |
| Planet transfers | ✅ 🆕 | `PlanetTransferService`, also over the API |
| Planet information display | ✅ | Detailed stats for your own, your team's and unowned planets; another player's planet shows only its name, owner and base until it is scanned (below) |
| Planet scan | ✅ 🆕 | Issue #159. Classic BlackNova scans of a planet could fail on sensors against cloak; here a planet scan (`POST /planet/:id/scan`, `POST /api/v1/game/planet/:id/scan`, `planet_scan.turns`, 1 turn by default) rolls each value (colonists, credits, fighters, torpedoes, ore, organics, goods, energy, production) at (10 + sensors - cloak / 2) x 5 percent, kept between 5 and 95. The result is saved with its time per scanner and planet (`planet_scans`, migration `add_planet_scans`) and shown with its age; a missed value stays ???. The Combat page takes a planet's fighters from it. Own, team and unowned planets need no scan; the sector scan keeps its rough defence band. LLM NPCs have a `scan_planet` tool |
| Neglected planets declare independence | ✅ 🆕 | Issue #149. A planet its owner does not tend (landing, its Manage page, moving cargo or credits, production, building, sharing, a parked ship) may break away from 14 days on, 30 with a base, with a daily roll (20% by default), after Courier warnings about unrest 5 days and 1 day before the earliest day; it becomes an ownerless derelict that keeps 75-100% of its defences and its base, with a news item. NPC planets and faction capitals never do. Hourly `planet_independence` task, five `planet_independence.*` settings, needs `add_planet_independence` |
| Planets that sell goods to visitors | ✅ 🆕 | Issue #158. An owner can open a planet as a market (the Market box on its Manage page, or `POST /api/v1/game/planet/:id/market`): a price per unit and a reserve (units never sold) for ore, organics, goods and energy, who may buy (everyone or the owner's team) and an option to refuse ships with a bounty on them. Ships in the sector buy from the planet's page (`POST /planet/:id/buy`, `POST /api/v1/game/planet/:id/buy`), capped by the stock above the reserve, their free holds and their credits, at no turn cost, in one transaction with the planet and ship locked. The credits go into the planet and the owner gets a message for each sale (`alerts.market_sale`). The market closes whenever the planet changes hands. `GET /api/v1/game/planet/:id` carries a `market` block. `planet_market.enabled` and `planet_market.max_price`; needs the database update `add_planet_markets` |
| Landing and docking | ✅ 🆕 | While landed on a planet or docked at a port, Main brings you back there until you press Leave Planet or Exit Port; Main no longer launches a landed ship, which kept its cover from attack (PR #101) |
| NPC-held starting planets | ✅ 🆕 | Issue #217: when a universe is created or reset, `universe.npc_planet_pct` (Admin -> Settings -> Planets, 0-50, default 10, 0 = off) of its planets go to the NPC factions, split by each faction's `count_per_1000` (Federation, Merchant Guild, Xenobe, Free Captains; the Courier gets none). They are taken from the planets just made, so the planet count is unchanged, and moved to fitting sectors (Federation in and near FedSpace, Xenobe in the War Zone and far out, the Guild at linked ports, Free Captains in the Free Trade Zone), never sector 1. One holder NPC per faction owns them, kept out of play like the Xenobe Hive Mind; players attack and capture them by the normal rules. Logic in `src/Services/NpcStartingPlanets.php` |
| NPCs claim planets during play | ✅ 🆕 | Issue #218: Merchant Guild and Free Captain traders occasionally settle an unowned planet they come across (never FedSpace, a starbase sector or sector 1; the Federation police never), 5 turns each and a cooldown per NPC. The planet goes to the faction's holder with a quarter of a starting planet's values and no base, and the news gets a "Planet settled" wire report. With `npc.xenobe_raid_planets` (off by default) Xenobe raiders also hunt and capture players' planets outside Xenobe Swarm rounds, by the normal planet attack and so with the usual "Planet captured" news; the Xenobe holder keeps what they take. `npc.planet_share_cap_pct` (default 15, 0-50) caps the share of all planets one faction may hold, and `npc.planet_claims_enabled` is the master switch. All five settings are on Admin -> Settings -> Planets. Logic in `src/Services/NpcPlanetClaims.php` |
| Planet triage table | ✅ 🆕 | PR #102 (issue #93). The Planets page lists every owned planet in one sortable table (colonists, production, stock, credits, defences, base, fullest store, last attack), with checks that filter to idle production, storage nearly full, starving, undefended, no base or attacked in the last 24 hours. Planets teammates share with the team are listed separately; `GET /api/v1/game/planets` returns the same. Each planet's sector has a **Plot course** button that opens the course plotter for it (PR #234, issue #222; "(here)" for the current sector) |

### Planetary Production
| Feature | Status | Notes |
|---------|--------|-------|
| Six production types | ✅ | Ore, organics, goods, energy, fighters, torpedoes |
| Adjustable production allocation | ✅ | Must total 100% |
| Production cycles | ✅ | Every 2 minutes |
| Colonist-based production | ✅ | More colonists = more production |
| Planetary economy | ✅ 🆕 | `PlanetEconomy` (PR #6) |
| Resource accumulation | ✅ | Stored on planet |

### Planetary Bases
| Feature | Status | Notes |
|---------|--------|-------|
| Build bases on planets | ✅ | Resource costs |
| Enhanced defense with bases | ✅ | Better protection |
| Base destruction | ✅ | On successful attack |
| Sector ownership tracking | ✅ | Based on bases |

### Genesis Torpedoes & Terraforming (Done)
| Feature | Status | Notes |
|---------|--------|-------|
| Genesis torpedo device | ✅ 🆕 | Bought at starbases (1,000,000 cr, up to 10); launched from the Devices page or `POST /api/v1/game/devices/genesis` (PR #22). Never in sector 1, which holds no planet in any mode (PR #86) |
| Create new planets | ✅ 🆕 | One torpedo creates an empty planet (no colonists, goods or defences) owned by the launcher in the current sector, named by the player (40 characters, profanity-filtered) |
| Placement rules | ✅ 🆕 | Not in FedSpace or at starbases, not where another player's (non-team) sector defences sit, and at most `devices.max_planets_per_sector` (5) planets per sector |
| Terraforming mechanics | ➖ | Not applicable: planets here have no types to change |
| Starting genesis torps | ➖ | Left out on purpose: it would hand every new account a 1,000,000-credit item. Could be a config option if wanted |

---

## Ship Upgrades & Equipment

### Ship Component Upgrades
| Feature | Status | Notes |
|---------|--------|-------|
| Hull upgrades | ✅ | Increases armor |
| Engine upgrades | ✅ | Speed and turn efficiency |
| Power upgrades | ✅ | Overall performance |
| Computer upgrades | ✅ | Targeting |
| Sensor upgrades | ✅ | Detection |
| Beam upgrades | ✅ | Weapon damage |
| Torpedo launcher upgrades | ✅ | Capacity/damage |
| Shield upgrades | ✅ | Defense |
| Armor upgrades | ✅ | Hull protection |
| Cloak upgrades | ✅ | Stealth |
| Exponential cost scaling | ✅ | Gets expensive |
| Engineering skill discount | ✅ | Up to 40% |
| Upgrade/downgrade | ✅ | Refunds on downgrade; a component stops at level 50 (PR #69), or at its ship class's lower cap (PR #111) |
| Several levels per order | ✅ 🆕 | A level box next to Upgrade and Downgrade, like a commodity amount (1-100 levels, all or nothing, each level at its own price); the API takes `levels` (PR #65) |
| Saved upgrade target | ✅ 🆕 | PR #122 (issue #94): a **Save for level** box on each Upgrades card; the Upgrades and Main pages show the price from the current level (Engineering discount, alignment prices), the credits on hand and still needed; one per ship, clears itself once reached; `GET`/`POST /api/v1/game/upgrade-target` |
| Upgrades at starbases | ✅ 🆕 | Upgrades and fighters/torpedoes sold at starbases, including a starbase with no trade port, such as Sector 1 (fixed in PR #99), whose colonists now grow back (PR #113). The web Upgrades page trades only at a starbase, like the API (PR #113) |

### Special Devices (Done)
| Feature | Status | Notes |
|---------|--------|-------|
| Emergency warp | ✅ 🆕 | Bought at starbases (default 50,000 cr); auto-fires when attacked, warps to a random sector, single use |
| Mine deflector | ✅ 🆕 | Bought at starbases (default 25,000 cr); absorbs a minefield hit, single use, hull 8+ only |
| Escape pod | ✅ 🆕 | Bought at starbases (100,000 cr, one per ship); a destroyed ship respawns stripped in sector 1 at the next login, losing its other devices; the pod is used up |
| Free rebuild for small ships | ✅ 🆕 | Issue #160: a ship destroyed without an escape pod whose average component level (hull ... cloak) is at or below `rebuild.max_average_level` (8) is rebuilt at the next login as the same ship: levels kept, repaired, 100 fighters, 100 armour points, 1,000 energy, no cargo, torpedoes or devices, back in sector 1; credits, bank and planets kept, no respawn shield. Once per `rebuild.cooldown_days` (7) per ship (`ships.last_free_rebuild_at`); an escape pod still comes first; none in Sudden Death / Ironman rounds; NPCs unaffected. A ship that is gone for good (too big, or rebuilt lately) leads to a start-over page (`/start-over`, `POST /api/v1/auth/start-over`, issue #328) where the captain picks a new name and ship and plays on as a brand-new player on the same login (a new ship row with the account's email and password; the old ship stays in the rankings, retired). Needs the update `add_free_rebuild`; `Ship::restartAfterDestruction`, shared by web and API sign-in |
| Self-destruct (start over) | ✅ 🆕 | Issue #273: Status -> Self-destruct, and `GET`/`POST /api/v1/game/self-destruct`, scuttle the ship and start over from a new captain's start (the starting credits, turns and equipment, components at 0, sector 1) on the same account. The captain types the ship's name; it is refused within `self_destruct.combat_lockout_hours` (24) of a fight, for `self_destruct.cooldown_days` (7) after the last one, in Sudden Death / Ironman rounds, for NPCs and for a destroyed ship. The IGB balance and loan are cleared, Wanted, alignment and infamy start again, bounties on the ship are cancelled (a player bounty refunds its placer the expired-bounty share), the planets break away as in planet independence, defences and trade routes are removed, no respawn shield and no free rebuild follow, and the news prints a line. Team, messages, contacts, missions and Hall of Fame stay. Three settings in the new Self-destruct group; needs the update `add_self_destruct` (`ships.last_self_destruct_at`) |
| Chance in combat | ✅ 🆕 | Issue #142, off by default (`combat_chance.enabled`; with it off every fight is the fixed one): a hit roll (85% + 5% per beams level - 5% per engines level, 10-95%, damage 90-110%), component damage on a hit (30%, 1-2 levels, repaired as in #140), the defender's lucky hit (5%, double damage) and an escape roll (30% + 10% per level of the better engines or cloak advantage, 5-95%; 20% to lose a level of engines, shields or armour on getting away), each with its own switch. One seedable generator (`CombatRng`); each such fight stores its seed and inputs (`attack_logs.seed`, `replay`) and Admin -> Replays plays it again without changing anything. Needs the update `add_combat_replay` |
| Repairs and component damage | ✅ 🆕 | Issue #140: armour points bought at a starbase (`repairs.armor_price`, 5 a point, up to what the Armor level holds); damaged components (table `ship_component_damage`, they work at level minus damage in combat, the escape check and realspace speed) repaired at a starbase for `repairs.component_pct` (60%) of the upgrade price or slowly and free at the captain's own planets (`planet_repair` task: 0.5% armour per 2 minutes, a level per 6 hours); shown on the Status page and in the API; the admin can clear damage in the player editor; a pod or free rebuild clears it. Nothing causes damage until the chance-in-combat rolls are on. Needs the update `add_component_damage` |
| Warp editor | ✅ 🆕 | Bought at starbases (100,000 cr, up to 10); creates or destroys a link from the current sector, one or both ways. Not in FedSpace or at starbases, respects `game.max_links`, never strands a sector |
| Space beacon | ✅ 🆕 | Bought at starbases (100 cr, up to 10); sets the current sector's beacon text (100 characters, profanity-filtered). Not in FedSpace or at starbases |
| Fuel scoop | ✅ 🆕 | Bought at starbases (100,000 cr); passive, gathers 100 energy per jump into free holds on warp jumps, and 1 energy per light-year on realspace jumps (not on trade-route runs); gathers nothing and is not sold in a Fuel-Starved round (PR #106) |
| LSSD device | ✅ 🆕 | Bought at starbases (10,000,000 cr); passive, Scan, the Devices page and the scan API show the last other ship to enter the current and each linked sector |
| Survey probe | ✅ 🆕 | PR #238 (issue #79): bought at starbases in every round (25,000 cr, up to 10); launched from Devices (`POST /devices/survey` or `POST /api/v1/game/devices/survey`) at your own sector or one you know (any sector outside a Blind Navigation round), it charts every sector within 3 jumps (`devices.survey_probe_range`): each is saved as a full snapshot seen from a distance, never as a visit (no visit credit; a visited sector is never downgraded), and the ports found become known ports. Needs the update `add_blind_navigation` (adds `ships.dev_surveyprobe`); `DeviceService::launchSurvey` |
| Device API | ✅ 🆕 | `GET /api/v1/game/devices`, `POST .../devices/buy`, `/beacon`, `/warp-edit`, `/genesis`, `/survey` |

All devices go through `DeviceService`, so the web shop, the Devices page and the API share the same rules.

---

## Social Features

### Teams/Alliances
| Feature | Status | Notes |
|---------|--------|-------|
| Create and join teams | ✅ | Full team system |
| Team invitations | ✅ | Accept/decline (the invitation and team chat tables were missing until PR #28) |
| Team membership management | ✅ | Kick members |
| Leave team | ✅ | Voluntary departure |
| Team descriptions | ✅ | Public description plus members-only notes (PR #28) |
| Prevent same-team combat | ✅ | Safety check |
| Team dissolution | ✅ | Founder can delete; the treasury is paid to the founder |

### Team Communication
| Feature | Status | Notes |
|---------|--------|-------|
| Team chat/messaging | ✅ | Post messages |
| View message history | ✅ | 20 recent messages |
| Timestamps | ✅ | All messages |
| Member-only posting | ✅ | Security |

### Team Treasury (Done)
| Feature | Status | Notes |
|---------|--------|-------|
| Team credit storage | ✅ 🆕 | `teams.team_credits`, moved only by `TeamTreasuryService` (PR #28) |
| Deposit to team bank | ✅ 🆕 | Any member, from the credits on their ship (PR #28); meets the bank's transfer limits against mule accounts (issue #265) |
| Withdraw from team bank | ✅ 🆕 | Founder: any amount. Other members: up to a founder-set daily limit, 0 = founder only (PR #28) |
| Team financial tracking | ✅ 🆕 | `team_treasury_log`: recent activity and per-member contributions on the team page; treasury in the team statistics (members only). Disbanding pays the balance to the founder (PR #28) |
| API | ✅ 🆕 | `GET /api/v1/game/team`, `POST /api/v1/game/team/treasury/deposit`, `/withdraw`, `/limit` (PR #28) |

### Player Messaging
| Feature | Status | Notes |
|---------|--------|-------|
| Send private messages | ✅ | Player to player, on the web and via the API, with the same rules: profanity filter, no destroyed ships, `api.player_message_limit_per_hour` (30) per hour (PR #117 fixed the web pages, which all failed before) |
| Inbox/sent folders | ✅ | Message organization; the menu's Messages link glows red with the unread count (PR #69) |
| Read/unread tracking | ✅ | Status tracking |
| Reply to messages | ✅ | Full functionality |
| Delete messages | ✅ | Each side deletes from its own list; the message is removed once both have (PR #117). Tick several messages (or all) on the Inbox or Sent page and delete them together, with a count prompt, or through `POST /api/v1/game/messages/delete` (issue #249) |
| Contacts and blocking | ✅ | A saved contact list to pick from when writing (up to 100), and a block list (up to 200) whose messages are dropped without telling the sender; the Courier and admin messages always arrive. On the web (`/contacts`, the profile page) and through the API (issue #274) |
| Contact the admin | ✅ 🆕 | Issue #266: **Contact the admin** (`/contact-admin`) sends a categorised request (Bug, Report a player, Question or Other; subject up to 100 characters, message up to 2,000) and shows its answer; **Admin -> Contact** is the inbox (unread first, replies arrive as Courier messages, mark done or reopen). `contact.daily_limit` (5 a day, 0 closes the page), optional email to the admin (`contact.email_admin`). Needs the update `add_contact_requests` |
| Message length limits | ✅ | 5000 chars max |
| Alert emails | ✅ 🆕 | Issue #317: a captain can ask on the Status page (or `POST /api/v1/game/settings/alert-email`) for the alerts below to be emailed while they are away (no page load for `alerts.email_away_minutes`, 15). One plain-text email per captain at most every `alerts.email_min_gap_minutes` (60), by the `alert_email` scheduler task; off by default, hidden while the mail driver is `none` or `alerts.email_enabled` is off; database update `add_alert_email` |
| Messages about attacks, bounties and scans | ✅ 🆕 | Issue #276: the Courier messages a player when their ship is attacked (or destroyed), when a planet of theirs is attacked, bombed, captured or scanned, and when a bounty is placed on them, naming who did it (an anonymous bounty gives only the amount). Repeats of one kind (per planet for planets) are added to the earlier message while it is unread and inside `alerts.bundle_minutes` (60; 0 = never bundle), so "Your ship was attacked 3 times in the last hour, by X and Y." is one message. Six switches (`alerts.ship_attacked`, `alerts.planet_attacked`, `alerts.planet_captured`, `alerts.bounty_placed`, `alerts.planet_scanned`, `alerts.market_sale`) on Admin -> Settings -> Player alerts; NPCs are never messaged; no database update |
| Pagination | ✅ | 25 per page |

### Player Profiles & Search
| Feature | Status | Notes |
|---------|--------|-------|
| View player profiles | ✅ | Repaired against the current schema |
| Search players by name | ✅ | Search function |
| One search box | ✅ 🆕 | Issue #263: the menu's search box finds captains by name, planets (your own, your team's shared ones, the ones in your sector and the ones you have scanned), sectors by number or name (only what the galaxy map shows) and your own messages, grouped by kind and at most 10 of each; web only |
| View team affiliation | ✅ | Team display |
| Alignment tier | ✅ 🆕 | Tier shown to everyone; exact value only to the owner and admins |
| Combat statistics | ✅ | Win/loss tracking |
| Online status | ✅ | Activity indicator (fixed in PR #17) |

---

## Rankings & Statistics

### Player Rankings
| Feature | Status | Notes |
|---------|--------|-------|
| Score rankings | ✅ | Top 100 leaderboard. A destroyed ship stays on it, tagged Destroyed, with the score it had when it was destroyed (issue #329) |
| Multiple sort options | ✅ | Now includes an alignment sort |
| Turn count ranking | ✅ | Activity tracking |
| Efficiency rating | ✅ | Performance metric |
| Rank position display | ✅ | Current rank |
| Public rankings | ✅ 🆕 | Player, team and faction rankings open to visitors without signing in, as in the original; signed-in players also get their row highlighted, a rank card and profile links (PR #78) |
| Damage ranking | ✅ 🆕 | Issue #319: a Damage tab beside Score. Every ship counts, for the round, the ships it destroyed, the enemy fighters it destroyed in ship fights, the planet fighters it destroyed in attacks and bombing runs, and the planets it captured; the damage score is a weighted sum (defaults 100, 1, 1 and 50, set with `rankings.damage.weight_*`) and the tab lists the four totals beside it. The damage score and the four totals show on a captain's profile and come back as a `damage` object from the new read-only `GET /api/v1/game/rankings` and `GET /api/v1/game/player/:id` (and from `GET /api/v1/game/status`). A new universe clears the totals; self-destruct and the Ironman restart keep them. Five settings in the new Rankings group (`rankings.damage.enabled` hides the whole ranking); needs the update `add_damage_ranking` (four columns on `ships`) |

### Team & Faction Rankings
| Feature | Status | Notes |
|---------|--------|-------|
| Team rankings | ✅ | Top 20 teams |
| Aggregate statistics | ✅ | Team totals |
| Member count | ✅ | Team size |
| NPC faction leaderboard | ✅ 🆕 | `ranking_factions` view |

### Combat Statistics & Logging
| Feature | Status | Notes |
|---------|--------|-------|
| Attack logs (all types) | ✅ | Ship, planet, defense |
| Combat outcomes | ✅ | Success, failure, escaped, and missed with chance in combat on |
| Damage tracking | ✅ | Full statistics |
| Attack history | ✅ | Paginated display |

---

## News & Events

### News System
| Feature | Status | Notes |
|---------|--------|-------|
| Basic news generation | ✅ | Combat events |
| News from combat | ✅ | Automated |
| News display | ✅ | Recent events |

### Enhanced News System (Done)
| Feature | Status | Notes |
|---------|--------|-------|
| Planet capture news | ✅ 🆕 | Scored and written up by the journalist |
| Bounty and Wanted news | ✅ 🆕 | `bounty_claimed`, `wanted_set` |
| Rank change news | ✅ 🆕 | From the rankings |
| NPC journalist (Galactic Courier) | ✅ 🆕 | Newsworthiness scoring, interviews, digests; the LLM only writes prose around game-supplied facts. Off by default. The worker issues the Courier's token itself (PR #109; `npc_spawn.php --rotate-tokens` too, PR #107), and Admin -> News says what is missing while stories cannot be written (PR #107). Without an LLM the Courier still sends notices and template news is still published |
| Admin review / retractions | ✅ 🆕 | `/admin/news`, review mode toggle |
| NPC attack news | ✅ 🆕 | Combat news covers NPC raiders and police (the Xenobe role) |
| Trade milestone news | ✅ 🆕 | `milestone_news` task (every 30 min): lifetime trade of 1M / 10M / 100M / 1B credits, counted in `ships.trade_volume` (PR #27) |
| Team achievement news | ✅ 🆕 | Team members, combined score, planets, trade and kills (PR #27) |
| Player milestone news | ✅ 🆕 | Score, planets owned, ships destroyed and turns used, alongside rank changes; listed on player profiles. Each level is reported once, only the highest of a jump, and a server's first scan is silent (PR #27). Each level reached also saves a tier of a profile badge (issue #267) |
| News filters | ✅ 🆕 | Combat, Milestones, Events and Federation filters on the news page and `GET /api/v1/game/news?type=` (PR #27) |
| Public news | ✅ 🆕 | `/news` can be read without signing in, like the rankings, and the front page links to it; published stories only, with the same filters (PR #97). The front page also has a small "From the Courier" box with the latest three Courier headlines (issue #184) |
| Daily newspaper | ✅ 🆕 | Issue #184: `/news` is one day's paper in both page styles: the *Galactic Courier* masthead with the day's happenings count, the round and its day and a tally of the day by kind, a lead story, then the sections in three columns (Front Page, Obituaries and the rest; a long section carries on in the next column, issue #228), with links to the previous and next day that has news and the filters under the paper. Dates are Galactic Standard Dates, the game's own calendar, also shown as "Universe Time" in the page header (issue #226; `UniverseClock`, `NewsFront`) |
| Courier interviews NPCs | ✅ 🆕 | PR #235 (issue #227): the Courier asks the NPCs in a big event the same questions it asks players, from varied pools of seven questions per kind of event (issue #225, `config/courier_questions.json`). An NPC answers at once from a written pool per kind of NPC and side of the story (`config/courier_npc_answers.json`), or, for an LLM-run NPC, in its own words within the usual budgets and filters; players take the places first. An NPC's quote is marked "(NPC)" in the story and drawn as a small tag. `news.interview_npcs`, `news.npc_ai_answers`, `news.npc_ai_timeout` in `config/local.php`; `NpcInterviewAnswerer` |

---

## Background Systems

### Scheduler System
| Feature | Status | Notes |
|---------|--------|-------|
| Turn generation | ✅ | Every 2 minutes |
| Turns-full warning | ✅ 🆕 | PR #120 (issue #91): the Main and Status pages warn at 90% of the turn cap (`game.turn_warning_pct`) with the time until full, and in red once new turns are being lost; an opt-in inbox reminder when the bank fills; a `turns` block in `GET /api/v1/game/status` |
| Missed cycle support | ✅ | Server downtime handling, 24-hour cap |
| Port production | ✅ | Every 2 minutes |
| Planet production | ✅ | Every 2 minutes |
| IGB interest | ✅ | Every 2 minutes: deposit interest and loan interest from `ibank` settings (PR #37; fixed in PR #36: it failed on every run) |
| Rankings update | ✅ | Every 30 minutes: recalculates every ship's score so the board is current without logins (PR #36; it used to write to a table that never existed) |
| News generation | ✅ | Every 15 minutes |
| Fighter degradation | ✅ | Every 6 minutes (1% decay; fixed in PR #36: it failed on every run) |
| Alignment drift / Wanted expiry | ✅ 🆕 | Daily |
| NPC population and scripted ticks | ✅ 🆕 | `npc_population`, `npc_scripted_tick` |
| Police dispatch | ✅ 🆕 | `police_dispatch` |
| Rumour seeds | ✅ 🆕 | Hourly |
| Cleanup tasks | ✅ | Every 60 minutes (fixed in PR #36: it failed on every run) |
| No external cron needed | ✅ | Runs on page load. The LLM worker needs a cron or webcron call (or a long-running `bin/npc-agent.php`), never page loads (PR #109) |
| Cron runner | ✅ 🆕 | `bin/scheduler.php` every minute (`--list`, `--task=NAME`, `--quiet`); `SCHEDULER_ON_PAGE_LOAD=false` stops page loads doing the work, and they take over again if cron is silent for `cron_fallback_minutes` (10). Set-up for crontab and Synology in `docs/SCHEDULER.md` (PR #36). Where cron can't easily run PHP (Synology), it can call the public URL with curl and a secret key (`curl -fsS -o /dev/null "https://.../webcron.php?key=..."`, also `/cron` with an `X-Cron-Key` header), and the tasks run in the web server's own PHP (PRs #83 and #85); the key and `run_on_page_load` can go in `config/local.php`, which deploys never overwrite (PR #83). Cron runs (webcron and `bin/scheduler.php`) also run the `llm_worker` task (PR #109) |

### NPCs & Scheduled Events
| Feature | Status | Notes |
|---------|--------|-------|
| NPC enemy ships (Xenobe) | ✅ 🆕 | Replaced by NPC factions: traders, raiders, police, free captains, with respawn cooldowns. Optional LLM-driven NPCs with budgets and a kill switch, run by webcron's `llm_worker` task or `bin/npc-agent.php`; the OpenRouter key and API address are set on Admin -> NPC Controls, the worker issues and renews the NPC tokens itself (`bin/npc-agent.php` too since PR #113), and Admin -> NPCs can spawn NPCs, LLM ones included (PR #109). NPC tokens are accepted only with the worker's key or from `npc.worker_ips`, so the worker also works behind Cloudflare or on a shared host (PR #111). See `docs/ALIGNMENT_AND_NPCS.md` |
| Federation police | ✅ 🆕 | Police NPCs hunt Wanted ships |
| Rumours | ✅ 🆕 | Buy tips at ports; true, stale or false by design. Off by default |
| Random events | ✅ 🆕 | Hourly `random_events` task (25% chance): space plague, plasma storm, meteor swarm, colonist boom, port windfall, pirate raid. Harmful ones spare newbie-protected players, except pirate raids (#156): they hit any planet holding at least `events.pirate_min_credits` (1,000,000,000) credits, NPCs and protected players included, take 1-20% of its credits (half with a base) unless its fighters and torpedoes repel them (up to 75%, 1% per 10,000 of fighters plus twice the torpedoes), and a repelled raid costs 1-10% of the fighters; owners get a Courier message (PR #26) |
| Server-wide events | ✅ 🆕 | 4% chance an hour, one at a time, 12-48 hours: trade boom (ports pay 20% more), turn surge (1.5x turns), harvest season (1.5x production), Federation amnesty (half-price fines). Banner on game pages, `/events`, news at start and end, `GET /api/v1/game/events`; Admin -> Events can switch them off, start/end one or fire a random event. All tunable under `events.*` |
| Timed tournaments | ❌ | Not built yet |

---

## Bounty System (Done)

| Feature | Status | Notes |
|---------|--------|-------|
| Place bounties on players | ✅ 🆕 | `/bounties` (or from a player's profile) and `POST /api/v1/game/bounty`, paid from the IGB |
| Bounty collection | ✅ 🆕 | Paid on kill to Neutral-or-better ships; Paragons get 125% |
| Federation bounties | ✅ 🆕 | Set automatically on Wanted ships |
| Bounty display | ✅ 🆕 | Public bounty board on `/bounties` and `GET /api/v1/game/bounties`: captains with open bounties, largest first, Federation and player shares, named placers, next expiry; plus the bounties on you and the ones you placed (PR #25) |
| Anonymous bounties | ✅ 🆕 | 10% fee on top; the placer's name is never shown to players, the target included (admins still see it) |
| Bounty expiration | ✅ 🆕 | Player bounties expire after 30 days and stop paying out at once; the daily task refunds 50% to the placer's IGB. Federation bounties last while the target is Wanted. All configurable under `alignment.*` |

---

## Admin Functionality

### Admin Panel
| Feature | Status | Notes |
|---------|--------|-------|
| Admin login | ✅ | Password authentication |
| Player management | ✅ | View, edit, delete; alignment log/adjust, clear Wanted |
| Ship editor | ✅ 🆕 | Admin -> Players -> Edit -> Ship: name, type, sector, component levels (0 up to the class's limit), cargo, fighters, torpedoes, armour and devices, all checked against what the ship holds at its new levels before saving (PR #67); every saved edit is written to the PHP error log (PR #131). The player and ship forms leave the checking to the server, which says at the top of the page what was not saved and why, or "Player unchanged" / "Ship unchanged", and keeps what you typed (PR #239, issue #215); the sections fill the page width in both page styles (issue #185) |
| Mission editor | ✅ 🆕 | Admin -> Missions (issue #292): switch each goal mission off, set the goal and reward of its three tiers, change its name and text, reset it to the defaults, and set the smallest trade that counts for the Trader mission (`missions.trader_min_value`); every change goes to the admin log. A mission nobody changed plays as before. Needs the update `add_mission_settings` |
| Game list | ✅ 🆕 | Admin -> Game list (issue #164): opt in (off by default) to the public game list at games.dragonsys.org (RealmForge's game list protocol, format 1, engine `bnt`). The game answers `/.well-known/game-listing.json` itself (404 while not listed; no cookie, no session) with its description, game mode, round dates, sign-up state and, unless the admin hides them, the player counts, registers with the list after each save and unregisters when turned off, shows the last result with a Register again button, and links players to the list from the footer. Needs no database update (two rows of `npc_settings`) |
| Contact inbox | ✅ 🆕 | Admin -> Contact (issue #266): the players' requests, unread first, with a reply that reaches the player as a Courier message and Done / reopen buttons; the dashboard reminds the admin of unread ones. See Contact the admin under Player Messaging |
| Combat replays | ✅ 🆕 | Admin -> Replays (issue #142): lists the fights that stored a seed and plays one again roll for roll, showing whether it matches the log; read-only. Needs the update `add_combat_replay` |
| Planet editor | ✅ 🆕 | Admin -> Planets (issue #216): every planet listed 50 to a page, searchable by name, owner or sector number; the editor changes the name, owner (player, NPC or nobody), sector (not sector 1), colonists, fighters, torpedoes, base and defeated flags, the five stores and the six production shares, which must add up to exactly 100 as the database stores them. Nothing is saved unless every value is valid; a new owner takes the planet like a capture (team share, derelict and defeated reset); every saved edit is written to the PHP error log, and the sector editor links to it |
| Team management | ✅ | View, delete |
| View game statistics | ✅ | Dashboard |
| System logs | ✅ | Event tracking |
| Universe creation and reset | ✅ 🆕 | Create the universe on a fresh install and reset it from Admin -> Universe, no terminal needed: keep the players (new map, everyone to sector 1) or start a new game; the reset asks for the admin password and a typed `RESET` (PR #32). The old Regenerate button was broken. `scripts/create_universe.php` shares the code and gained `--reset` |
| Database install and migrations | ✅ 🆕 | No terminal needed: the web installer (`public/setup/`, PR #74) asks for the database connection and an admin password, loads `schema.sql` into an empty database, saves the settings in the git-ignored `config/local.php` (environment variables still win), signs the admin in and deletes its own folder (refused once any table exists; until then every page redirects there and the API answers `503 NOT_INSTALLED`). There is no built-in admin password; Admin -> Settings changes it (PR #109), as `scripts/set_admin_password.php` does from a terminal. `config/local.php` can set any setting in `config/config.php`, so no setting needs an environment variable (PR #109). It also runs on Synology Web Station, whose PHP only sees the document root: a `.htaccess` in the project folder serves `public/` from it, keeping `.git`, `config/` and `src/` unreachable (PR #76). Admin -> Database lists the migrations as applied or pending and applies them, all or one at a time, each in its own transaction, stopping at the first failure; the dashboard reminds the admin when any are pending. Applied migrations are recorded in `schema_migrations` (PR #34). A migration gives up after `database.migration_lock_timeout` seconds (10) when another connection holds a lock on its table, and is stopped after `database.migration_statement_timeout` (120), rolled back with nothing changed; the page lists connections with a transaction open for over 5 seconds, each with an **End connection** button (PR #233, issue #232) |
| Sector editor | ✅ 🆕 | Name, zone, port type and stock, beacon, starbase, black market, links, unowned planets |
| NPC management | ✅ 🆕 | NPC list, per-NPC pages, wake replay, global controls and alerts |
| Content moderation | ✅ 🆕 | News review, rumour line approval (one by one or in bulk, PR #63), protection overrides |
| Feature toggles | ✅ 🆕 | Protection, journalist, review mode, rumours (`/admin/content/toggle`) |

### Advanced Admin Panel
| Feature | Status | Notes |
|---------|--------|-------|
| Game settings editor | ✅ 🆕 | `/admin/settings` edits 176 settings in 22 groups (features, look, new players, turns, starbase prices, bank, lottery, planets, missions, law and bounties, protection, free rebuild, rankings, self-destruct, repairs, chance in combat, travel, trade routes, events and combat, player alerts, communication, sign-in limits). Values are range-checked, take effect on the next page load and are stored in the database over `config/config.php`; each shows its default and can be reset. NPC settings stay on NPC Controls, start-up settings (database, mail, universe size) in the config file (PR #38) |
| Ban management | ✅ 🆕 | Account, IP and CIDR-range bans for 1-30 days or permanently, with a reason shown to the player; enforced on every page, at web and API login and on API tokens; lift early, history kept (PR #31). The old unused `ip_bans` table is superseded by `bans` |
| Announcement system | ✅ 🆕 | Banner on every game page for a set time or until ended, notice or "Important", optionally in the news; show-for choices from 1 hour (2, 6 and 12 hours, 1, 3 and 7 days, or until ended; issue #187); `GET /api/v1/announcements` (PR #31) |
| Maintenance mode | ✅ 🆕 | Game pages answer 503 with the admin's message and expected return, the API answers `MAINTENANCE`, the scheduler pauses; a signed-in admin can still play (PR #31) |
| Server performance metrics | ✅ 🆕 | Admin -> Performance: every request is timed into hourly totals per route (requests, average and slowest times, errors, slow requests, peak memory) for the last hour, day and week, with a 24-hour chart and the slowest and busiest routes; each scheduled task's runs, failures and times, what its latest run reported (PR #87) and when cron last ran; PostgreSQL size, connections, cache hits, transactions and largest tables; PHP, OPcache, load and disk space. Kept 14 days; the pruning task also trims the scheduler log, which was never trimmed before (PR #62) |
| Backup/restore tools | ✅ 🆕 | Admin -> Backups and `scripts/backup.php`: the whole database in one gzipped file, made by PHP in one snapshot while the game runs (no `pg_dump` needed). Make with a note, download, upload, delete and restore; a restore needs a typed `RESTORE`, saves the game as it is first and runs in one transaction, so a damaged or unsuitable backup changes nothing. The maintenance switch is kept, and the timed tasks do not catch up on the time since the backup. Automatic backup every 24 hours, keeping the newest 7 (PR #62) |
| Replace the game's pictures | ✅ 🆕 | Admin -> Images (issue #166): 16 slots (the game logo, the six ship classes, the orbital station, the starbase, five planet pictures, the sector nebula and the Deep Space background), each showing its current picture, the size to aim for and an Upload form and **Restore original** button. An upload is checked by its content (PNG, JPEG or WebP, up to 8 MB and 4096 pixels), must have the slot's shape and is re-encoded to WebP by the server; uploads live in `storage/art/`, which updates leave alone, and the shipped files are never overwritten (`ArtImages`) |

Nothing is left to do here.

---

## Tournament Modes (Missing - LOW PRIORITY)

| Feature | Status | Notes |
|---------|--------|-------|
| Tournament mode | ❌ | Not built yet |
| Ladder/season system | ❌ | Not built yet |
| Tournament brackets | ❌ | Not built yet |
| Prize/reward system | ❌ | Not built yet |

Building it would take these steps:
1. Design tournament structure
2. Create tournament registration system
3. Implement tournament brackets
4. Create separate tournament universe
5. Implement prize distribution
6. Add tournament history/archives

Special rule sets now have their own section: [Special Game Modes, Map Topologies & Modifiers](#special-game-modes-map-topologies--modifiers-done).

---

## Special Game Modes, Map Topologies & Modifiers (Done)

A whole universe can be run differently in three ways. A game mode sets the rules and how a game is won, a topology decides how the universe generates, and modifiers are switches ticked when the universe is set up. The design is in `docs/GAME_MODES.md` (PR #63). All three topologies are built and chosen in Admin -> Universe, beside a Game mode choice and a Modifiers section (Living Galaxy, Smuggling, Ironman, Scarcity, Fuel-Starved, Wreck Fields and Blind Navigation).

Since PR #50, every creation or reset starts a **round** (`rounds` table) with its mode, layout, modifiers and per-round settings (length, starting turns and credits, most turns, turns per tick, production multiplier, target score, countdown). `GameRules` applies these over the config, and players see them on the main page and the public Round page (`/round`, `GET /api/v1/game/round`). Standard and Blitz can be chosen and won (PR #51): teams win on the sum of their members' scores, a `round_check` scheduler task ends the round, the winner and final top 10 go to a Hall of Fame that every reset keeps, and a finished round locks the game (`ROUND_OVER`) until the next one starts. Citadel Control followed (PR #52), then Xenobe Swarm (PR #53), Cold War (PR #54), Pirate Havens (PR #55) and Asymmetric Factions (PR #57), so every mode can now be chosen. Since PR #58, a mode with variants (Xenobe Swarm, Cold War, Pirate Havens) has a Variant list on Admin -> Universe, picked after the mode. Each variant is its own preset with its own settings and win condition, and rounds and the Hall of Fame show "Mode: Variant". The notes on the modes say what is already in place to build on.

Since PR #104 (issue #95) the rules a mode or modifier changes are shown where they matter: a notice at the top of the page they apply to (Combat, Defenses, Devices, Upgrades, Port, Main, Trade Routes, and since PR #238 the Galaxy map, Navigation and Long-range scan), the full list on the Round page (linked from the front page) and `rules` in `GET /api/v1/game/round` (`RuleNotices`).

### Special Game Modes
| Mode | Variants | Status | Notes |
|------|----------|--------|-------|
| Blitz | | ✅ 🆕 | PRs #50-#51: selectable with its preset (48 hours, 250 turns, 50,000 credits, 4 turns a tick, 5x production, a target of 100,000 points, which is a net worth of 10 billion, and a 60-minute countdown). The countdown is announced in the news and on every page, breaks if the team falls below the target, and wins if it holds; otherwise the highest team score wins when time runs out |
| Asymmetric Factions | | ✅ 🆕 | PR #57 ("Capital Siege"): two locked teams, The Empire and The Rebellion, each led by a command NPC owning a Capital and relay planets (the Empire's nearest sector 1, the Rebellion's on the rim). Captains are dealt to the smaller side at the reset and at signup; Empire ships get +2 hull, beams, armour and shields and start in sector 1, Rebel ships +2 engines, cloak and sensors and start at the Rebel Capital. Teams cannot be created, joined or left for the round. A Capital cannot be attacked while its side holds a relay; taking the enemy Capital wins, else the higher-scoring side at the end. Side status on the main page, both sides' Capitals and relays on the Round page |
| Xenobe Swarm | "Extermination / Last Stand" | ✅ 🆕 | PR #53 ("Extermination"): Xenobe hive planets owned by a hive mind, outside sector 1 and FedSpace; Living Galaxy forced on with 3x Xenobe Raiders; no PvP (ships, planets and sector defences). Each standing hive launches a swarm raider per wave (max three per hive) that hunts captains' planets and is not respawned. Every hive captured: all captains win; time out or every planet lost after the first day: the Xenobe win. Hive status on the main and Round pages.<br><br>PR #58 ("Last Stand"): no hives; the captains defend the core (the 5 sectors nearest sector 1 outside FedSpace). A wave comes in from the rim every hour, each with one more raider than the last (from 3) and better armed; half march on the core, half hunt the captains' planets. The Xenobe win when 10 raiders hold the core at once or the captains lose every planet; the captains win if they still hold a planet at the end. Wave and core status on the main and Round pages |
| Citadel Control | | ✅ 🆕 | PR #52: sector 1 loses its FedSpace and starbase protection for the round (combat, sector defences and devices allowed, but never a planet; port and shop open; no towing). The captain with the most sector fighters there holds it (PR #86); the time goes to their team, with news at 25/50/75/90%. The first team to 24 hours in total (editable) wins. Control bar on the main page, team times on the Round page and in the Hall of Fame |
| Pirate Havens | "Infamy / Bounty Target" | ✅ 🆕 | PR #55 ("Infamy"): ports in 10% of sectors, production x3. Infamy wins and trading earns none: kills (100 plus a tenth of the victim's score, 25 for an NPC), planet captures (75 from a captain, 25 otherwise), knocked-out bases (10) and bounties claimed (1 per 1,000 credits). Every captain carries an automatic bounty that grows with their score; Outlaws can claim it (but not Federation or player bounties). The first team to 2,500 Infamy wins, else the most infamous at the end. Infamy bar on the main page, team Infamy and a Most Wanted board on the Round page.<br><br>PR #59 ("Bounty Target"): the same setup as Infamy, but the price on a captain's head grows with their Infamy (1,000 credits a point) instead of their score. A destroyed captain loses their Infamy and price. A team's bounty is every open bounty on its members (bounties placed by the team on itself do not count); the first team to 5,000,000 credits wins, else the most wanted team at the end. Price bar on the main page, team bounties and a Most Wanted board on the Round page; target and credits per point set by the admin |
| Cold War | "Ascension / Wonder Project" | ✅ 🆕 | PR #54 ("Wonder Project"): a ceasefire between captains for the first half of the round, upgrades at twice the price. A Stellar Gate is built on a planet one tier at a time (planet stock and credits growing with the tier, 12 hours each, announced with the sector; it stays with the planet if captured). The first team owning a tier-10 gate wins, else the highest score. Gate panel on Manage Planet and an API endpoint; ceasefire and gates on the main and Round pages.<br><br>PR #60 ("Ascension"): the same ceasefire and doubled upgrade prices, but no Stellar Gates. A team's upgrade levels are every component level of every member's ship (NPCs and destroyed ships never count); the first team to 750 wins, else the team with the most levels at the end. Teams passing 25, 50, 75 and 90% of the target are announced in the news. Levels on the main page, the teams' totals on the Round page; the target is set by the admin. The same PR fixed ship scores, which overflowed past about 52 upgrade levels in all |

### Map Topologies (How the Universe Generates)
| Topology | Status | Notes |
|----------|--------|-------|
| The Gauntlet (Linear Corridor) | ✅ 🆕 | PR #40. One corridor from sector 1 to the last sector, not a loop; 10-15% of sectors get a short bypass or become a dead-end spur (about 2.1 links a sector). Warp editors are not sold or usable on this map (`topology.gauntlet.warp_editors`). Settings `topology.gauntlet.*` |
| Dead-End Tycoon (Isolated Pockets) | ✅ 🆕 | PR #41. Clusters of 10-15 sectors joined only by one-way exits (the first of each forms a loop through every cluster, so none is a trap) and 1-2 two-way wormholes; sector 1's cluster is Federation space. Settings `topology.dead_end.*` |
| Concentric Rings (Tightly webbed core fading into sparse outer rings) | ✅ 🆕 | PR #39. Inner ring, mid ring and outer rim (10/30/60% of sectors), links and ports thinning out towards the rim; sector 1 is a Super-Port selling every commodity, always full; core ports restock faster, rim ports slower. Settings `topology.rings.*`. No higher planet limit at the Super-Port |

### Universe Modifiers (Toggleable Checkboxes)
| Modifier | Status | Notes |
|----------|--------|-------|
| Living Galaxy (NPC Factions) | ✅ 🆕 | PR #45. A checkbox on Admin -> Universe with an NPC population of 25-400% and LLM control on or off; it sets `npc.enabled` and `npc.llm_enabled` for the round. In a round without it the faction NPCs stand down until a later round brings them back. The NPC factions keep their faction leaderboard; faction dominance stays ordinary play, not a win condition (a design decision) |
| Sudden Death / Ironman | ✅ 🆕 | PRs #42, #43 and #44: switch on Admin -> Universe; no escape pods or emergency warp; a destroyed player is knocked out to a Fallen Commander page and starts over after a cooldown or sits out the round (permadeath); their planets turn derelict (no owner or production, defences kept, fought for); their sector fighters and mines go rogue and attack everyone until destroyed or cleared after a set time (24 hours by default); every destroyed ship, NPCs too, leaves salvage (35% of cargo, credits and upgrade/device value), first claim to the killer for 30 minutes, then anyone, gone after 48 hours (web and `POST /api/v1/salvage/{id}/claim`). All settings per round. NPCs do not scoop salvage on their own yet |
| Smuggling | ✅ 🆕 | PRs #46-#49. PR #46 (part 1): a checkbox on Admin -> Universe switches contraband trading for the round (universes built before it follow `contraband.enabled`); without it black markets are closed. PR #47 (part 2): scans find contraband by chance (starbase 90%, FedSpace 60%, Federation Police ships 50%, less cloak), police seize and fine, and Shielded Cargo Holds hide 10 units each. PR #48 (part 3): a player who is caught is stopped at customs and chooses submit (confiscation and fine), bribe (25% of credits, alignment down) or flee (chance on engines; Wanted and a Federation bounty if it works). PR #49 (part 4): the bounty board shows where and when a Wanted captain was last seen (48 hours), and contraband taken from kills and wrecks is seized evidence that customs ignores and Lawful captains hand in at a starbase's customs drop-off for credits and alignment |
| Scarcity | ✅ 🆕 | PR #100 (issue #76). A checkbox on Admin -> Universe: ports restock at a set share of the normal rate (50% by default), and each trading port draws a per-round trade limit at creation, at random between two numbers (200,000-800,000 units by default) times its zone (Federation 0.5, Free Trade 0.75, Neutral 1, War Zone 1.5). Units bought and sold both count; a port at its limit trades nothing more that round. Sell all and refill, trade routes and NPC traders stay within the limits |
| Fuel-Starved | ✅ 🆕 | PR #106 (issue #83). A checkbox on Admin -> Universe: every warp jump burns energy from the hold (10 by default), a realspace jump that much per turn it costs; a ship without enough energy drifts at 3x the turns (both admin settings), so nobody is stranded. Fuel scoops gather nothing. Trade routes and NPC traders keep a 20-jump fuel reserve and refuel at energy ports. Rule shown on Main, Port and Devices; API moves report `fuel_burned` and `drifting` |
| Wreck Fields | ✅ 🆕 | PR #109 (issue #77; the Scrapyards idea). A checkbox on Admin -> Universe: every destroyed ship (NPCs too) leaves a wreck holding a share of its cargo and of its upgrade and device value as credits (35% by default); its captain keeps their credits. The killer has the first claim (30 minutes), then anyone in the sector scoops it for a turn; wrecks last 48 hours (all three set per round). With Ironman on, Ironman salvage applies |
| Blind Navigation | ✅ 🆕 | PR #238 (issue #79). A checkbox on Admin -> Universe (or `--blind-navigation` on the command line), off by default, for rounds where you chart the galaxy yourself; player ships only, NPCs are unaffected. The galaxy map shows only your own sector, sectors you visited and ones a survey probe revealed; a sector seen only by a long-range scan shows that it exists and how many links leave it, every other sector is a dim, unnamed dot. The long-range scan reaches one jump less (`modifiers.blind_navigation.scan_range_penalty`, never below 1) and shows no port details for uncharted sectors. The course plotter and autopilot use only the warp links you know and answer `NO_KNOWN_ROUTE` when there is none; direct warp links and realspace jumps always work. Survey probes (Special Devices) are the way to chart ahead. Rule shown on Main, Galaxy map, Navigation, Long-range scan and Devices; the course and scan API answers carry `blind: true`. Needs the updates `add_explored_sectors` and `add_blind_navigation`; `BlindNavigation` |

Every game mode (PRs #50-#57), map topology and modifier is done, with the variant picker and every variant: Xenobe Swarm's Last Stand (PR #58), Pirate Havens' Bounty Target (PR #59) and Cold War's Ascension (PR #60). Nothing in this section is left.

---

## New BNT Systems (Not in the Original Comparison)

These go beyond the original BlackNova feature set.

| System | Notes |
|--------|-------|
| Alignment | -10,000..+10,000 per ship, five tiers (Paragon to Pirate), full audit log, daily drift |
| Federation law | FedSpace protection by tier, Wanted status, fines, starbase pricing by tier |
| Starbases | Configurable share of ports; safe zones that sell upgrades, equipment and devices |
| Contraband | Void Relics at black-market sectors |
| Newbie protection | Shields new players; admin overrides and opt-out |
| Rumours | Paid tips with designed truthfulness |
| Achievement badges | Issue #267: a badge case on the player profile and a `badges` list from `GET /api/v1/game/player/:id`. Five tiered badges (Trader, Commander, Colonist, Warrior, Veteran) follow the milestone levels as Bronze to Platinum rings, and five are earned once (Explorer at 100 sectors visited, Bounty Hunter, Raid Survivor, Lottery Winner, Team Founder). For show only: no credits, no skill points. NPCs earn none, a retired ship keeps its own and a new captain starts empty; the first use of badges after the update backfills what players had already done. Needs the update `add_player_badges`; `badges.enabled` hides them |
| Goal missions | Issue #268: a **Missions** page with six long-term goals (Trader, Merchant, Explorer, Builder, Bounty Hunter, Warrior), three tiers each, a progress bar and a **Claim** button that pays credits once (a tier pays 1, 3 and 10 times its line's reward setting unless the admin changes it on Admin -> Missions); `missions.*` settings, `GET /api/v1/game/missions` and `POST .../missions/:key/claim`. Totals are kept in `player_counters`, claims in `mission_claims`; needs the update `add_missions`. Reset with the universe; NPCs never count |
| NPC framework + LLM agents | Scripted factions, optional LLM control with prompt-injection defences and spend budgets |
| REST API | `/api/v1/*` for game state, trading, combat, planets, messaging, bounties; built for an iPhone app |
| Galaxy map and artwork | Interactive map, ship/planet/station art; every ship class has its own picture (Phantom and Seeker since PR #118); the sector scene shows the station at ports, and the port and planet banners take their sector's tint (3.0.2). Since 3.1.0 newly generated pictures for the six ship classes, the orbital station, the planet and the sector nebula (issue #175), a starbase picture (issue #176) and pirate, Federation, NPC and player planet pictures (issue #188), all replaceable on Admin -> Images (issue #166); `docs/ARTWORK.md` lists them |
| Mobile layout | Responsive design; on wide screens the pages fill the window, or a width the admin sets (Admin -> Settings -> Look, `ui.max_width`, issue #165) |
| Deep Space page style | A second look for every page, chosen by the admin for the whole game (Admin -> Settings -> Look, `ui.deep_space`): a dark see-through panel over a blue nebula, a grouped sidebar menu with the current page marked, the captain's sector, turns and credits in the top bar, and a Menu button on phones (PR #169); its own page background (issue #175) and the same sidebar menu on every admin page (issue #171) |
| Universe Time | The page header shows "Universe Time · GSD D.FF", the game's own calendar, the Galactic Standard Date: day D since the round began (a universe reset restarts it) and FF hundredths of that day, each 14.4 minutes; the real server date and time is the tooltip. The Galactic News uses it for its dates (issue #226; `UniverseClock`) |
| Screen-reader friendly forms | Every form field is tied to its label or has a name of its own, detail tables mark their label column as row headers (PR #127 adds the NPC worker and admin password tables), the galaxy map is announced as an interactive map, and pages do not jump the cursor into a field (PR #123) |
| Readable links | Links in page text are a light blue that reads well on the dark panels, the same before and after a visit (PR #95) |
| In-game Player Guide | `/help` shows `docs/PLAYER_GUIDE.md` in the game style, for visitors and players, replacing the 2000-era `faq.html` and `newplayer.html` (PR #78); the other documents open at `/help/<name>`, so links between them stay on the site (PR #81) |
| Sortable tables | Issue #283: click a column heading to sort, again to reverse, with an arrow and `aria-sort`; numbers, credits, dates and ages ("14m ago") sort by value. One shared script (`public/assets/js/sortable.js`, switched on with `class="sortable"`) covers Known Ports, the bounty board, Recent Activity and Admin -> NPCs; the paged or capped lists (Attacks Made and Received, Admin -> Players and Planets) sort on the server with `?sort=<column>&dir=asc|desc` (`TableSort`), so a sort covers every row. Headings are buttons or links, and a table reads the same without JavaScript |
| Favicon | A ringed-planet icon for tabs, bookmarks and phone home screens, generated by `scripts/make_favicon.php` (PR #80) |
| Test suite | `php tests/run.php` (unit, database, API, worker, injection, and a straight upgrade of a 2.2.0 database checked against a fresh install, PR #130) plus `scripts/npc_simulate.php` |
| Automatic checks | Every push to `main` and `dev` and every pull request on GitHub runs `php -l` (PHP 8.4, 8.5 and 8.6), JSON and JavaScript checks, PHPStan, the whole test suite on PHP 8.4, 8.5 and 8.6 against PostgreSQL 16 (PR #113) and a SonarQube Cloud scan with a quality gate (PR #115); test coverage is not measured, so it is left out of the gate (PR #119) |

---

## Security & Infrastructure

### Security Features (Implemented)
| Feature | Status | Notes |
|---------|--------|-------|
| Password hashing (bcrypt) | ✅ | Secure passwords |
| SQL injection prevention | ✅ | PDO prepared statements |
| Mail encryption | ✅ 🆕 | SMTP over STARTTLS or `ssl://` with TLS 1.2 or 1.3 only and the server's certificate checked (PR #121) |
| No open redirects | ✅ 🆕 | Retrieving defences only returns to the combat or defences page, never to an address from the form (PR #123) |
| Development router locked down | ✅ 🆕 | `public/router.php` answers 404 outside PHP's built-in server and runs only the installer's script from a fixed list (PR #121) |
| XSS protection | ✅ | Output escaping |
| CSRF protection | ✅ | Token validation |
| Session management | ✅ | Secure sessions |
| Admin authentication | ✅ | Separate system |
| API rate limiting | ✅ 🆕 | Per token, `429` + `Retry-After` |
| LLM prompt-injection defences | ✅ 🆕 | Untrusted text wrapping, content validation, injection test suite |
| One kill, one payout | ✅ 🆕 | Two attacks landing at once destroy a ship, pay for it and drop its wreck only once (PR #131) |
| Loads fit the levels | ✅ 🆕 | Selling levels, a refit or the class-limit trim cannot leave more cargo, energy, fighters, torpedoes or armour aboard than the lower levels hold (PR #131) |
| Settings that cannot break the economy | ✅ 🆕 | The Paragon starbase discount stops at 15%, so levels cannot be bought and sold back for a profit; the route ranking compares at most 500 ports (PR #131) |
| Admin edits checked and logged | ✅ 🆕 | The player editor checks names, email addresses and number ranges; every saved player or ship edit goes to the PHP error log (PR #131) |

---

## Ideas From Other BlackNova Projects

In December 2026, issue #259 reviewed ten other BlackNova Traders projects on GitHub for features we lack. We take over
only ideas, never code, because their licences and code style differ from ours and anything we build is written fresh. Most
of them had little we lack. Every idea worth doing now has its own issue, or was added to an open one:

| Idea | Seen in | Status |
|------|---------|--------|
| Starter flight: a first-session checklist with small rewards | xplosivoctopus/BlackNovaTraders | 📋 #262 |
| One search box for players, planets, sectors and messages | xplosivoctopus/BlackNovaTraders | ✅ #263 |
| Dump cargo: jettison commodities or colonists | Xenobe Rage | ✅ #264 |
| Bank transfer limits against mule accounts | Xenobe Rage | ✅ #265 |
| Contact the admin: a player form and an admin inbox | Xenobe Rage | ✅ #266 (`/contact-admin`, Admin -> Contact) |
| Achievement badges on the player profile | xplosivoctopus/BlackNovaTraders | ✅ #267 |
| Goal missions with claimable rewards | xplosivoctopus/BlackNovaTraders | ✅ #268 (and the Admin -> Missions page, #292) |
| Admin-forced password reset | xplosivoctopus/BlackNovaTraders | ✅ #269 |
| Player API token page | xplosivoctopus/BlackNovaTraders | ✅ #270 |
| Optional Docker Compose setup | RPTST/docker-BlackNovaTraders, rikbon/blacknovatraders | 📋 #271 |
| Sector log device (who arrived or left; names only, never where they went) | upperdarkness/blacknova-gemini | 📋 #272 |
| Self-destruct to start over, with guards and a cooldown | Xenobe Rage | 📋 #273 |
| Contacts and a block list for messages | xplosivoctopus/BlackNovaTraders | ✅ #274 (`/contacts`, `/api/v1/game/contacts` and `/blocks`) |
| Tow by score from Federation space, as well as by hull level | Xenobe Rage | ✅ #275 (`starbase.max_score`, off by default) |
| Messages about attacks, bounties and planet scans (instead of a notification page) | upperdarkness/blacknova, xplosivoctopus/BlackNovaTraders | ✅ #276 (`alerts.*` settings, repeats bundled while unread) |
| Fair-play report for the admin (flags only, no automatic punishment) | Xenobe Rage (data-sanity task), widened | 📋 #277 |
| Combat hit chance from lasers against engines; replayable fights | upperdarkness/blacknova-gemini, upperdarkness/blacknova | ✅ #142 (off by default) |
| Wormhole stability and sector anomalies | upperdarkness/blacknova | 📋 note on #172 |
| Spreading computer players out; goals as a personality | Howlinmoon/BlackNovaBot | 📋 note on #72 |

Left out on purpose: a player-to-player order book (our economy is built around NPC ports), a timed research tree
(overlaps skill points and #80), an add-on system (a security burden), a Redis cache, language packs, Facebook login
and random player IDs (player profiles are public and private pages already check ownership). Planet facilities
(#155), senators (#148), several ships per account (#138), a game list (#164, #163), themes (#168) and zone ownership by
bases (#161) were already open issues.

---

## Summary: Priority Work Items

Completed since the first comparison: trade routes, all special devices (emergency warp, mine deflector, escape pod, warp editor, space beacon, fuel scoop, LSSD), genesis torpedoes, SOFA planet bombing, NPC enemies (as NPC factions), the full bounty system (board, anonymous bounties, expiry), random and server-wide events, the enhanced news (milestones and filters), the team treasury, the navigation computer, the long-range scan, team planets as trade route ends, admin bans, announcements and maintenance mode, universe creation and reset from the browser, database install and migrations from the browser, realspace navigation, a cron runner for the scheduler, working bank settings (rates, loan limit, loan interest), and the game settings editor.

### 🔴 HIGH PRIORITY (Core Gameplay)
None left: every core gameplay item from the original game is now in.

### 🟡 MEDIUM PRIORITY (Enhanced Gameplay)
None left.

### 🟢 LOW PRIORITY (Nice to Have)
1. **Tournament Modes** - Ladders, brackets and prizes

---

## Estimated Development Effort

Remaining work only. Estimates are rough and assume the existing service layer (`CombatService`, `MovementService`, `TradeService`) is reused so the web UI, API and NPCs stay consistent.

| Feature | Complexity | Estimated Hours | Files to Create/Modify |
|---------|-----------|-----------------|------------------------|
| Tournament System | Very High | 40-60h | Complete new system |

**Total Estimated Remaining Effort:** 40-60 hours (down from 184-258 hours in the first comparison, 135-200 before trade routes, 121-180 before special devices, 96-145 before genesis torpedoes, 88-133 before planet route ends, 84-127 before SOFA bombing, 78-119 before the bounty extras, 75-114 before galactic events, 67-102 before milestone news, 63-96 before the team treasury, 59-90 before the navigation computer and long-range scan, 52-79 before team planets as route ends, 50-75 before bans, announcements and maintenance mode, 54-81 before realspace navigation, and 44-66 before the settings editor)

---

## References

This comparison was compiled from:

### BlackNova Traders (Original)
- [BlackNova Traders on SourceForge](https://sourceforge.net/projects/blacknova/)
- [BlackNova Git Repository](https://github.com/photogabble/blacknova)
- [BlackNova Traders FAQ](https://bnt.wikidot.com/faq)
- [NewRPG BlackNova Overview](https://newrpg.com/browser-games/blacknova-traders/)

### Other BlackNova Projects (reviewed in #259)
- [upperdarkness/blacknova](https://github.com/upperdarkness/blacknova) ("Blacknova Traders Reborn") and [upperdarkness/blacknova-gemini](https://github.com/upperdarkness/blacknova-gemini)
- [brandonlamb/xenoberage](https://github.com/brandonlamb/xenoberage) (Xenobe Rage), with its copies [ArkansasIo/xenoberage](https://github.com/ArkansasIo/xenoberage) and [ArkansasIo/1xenoberage](https://github.com/ArkansasIo/1xenoberage)
- [Kambyses/BlackNova-Traders](https://github.com/Kambyses/BlackNova-Traders), [xplosivoctopus/BlackNovaTraders](https://github.com/xplosivoctopus/BlackNovaTraders) and [rikbon/blacknovatraders](https://github.com/rikbon/blacknovatraders)
- [RPTST/docker-BlackNovaTraders](https://github.com/RPTST/docker-BlackNovaTraders) (a Docker setup) and [Howlinmoon/BlackNovaBot](https://github.com/Howlinmoon/BlackNovaBot) (an unfinished player bot)

### BNT (Current Implementation)
- [BNT GitHub Repository](https://github.com/Dragonsys/bnt-enhanced)
- BNT README.md, docs/PLAYER_GUIDE.md, docs/ROUNDS_AND_MODES.md, docs/ADMIN_GUIDE.md, docs/CHANGELOG.md, docs/SCHEDULER.md, docs/ALIGNMENT_AND_NPCS.md
- Database schema analysis (`/database/schema.sql`)
- Codebase review of controllers, services and routes (`public/index.php`)

---

*First generated: 2025-12-02. Updated: 2026-12-20, for the **3.2.0** release; before that 2026-12-18, with the review of other BlackNova projects (#259), and 2026-12-16, for the **3.1.0** release.*
