# Changelog

All notable changes to BlackNova Traders will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Work toward 3.3.0 on the `dev` branch (`src/Version.php`: `3.3.0-dev`).

### Added

- **Achievement badges (#267).** The milestones only ever posted a news line, and a captain kept nothing of them. Now a captain
  keeps badges, shown in a badge case on their profile and in the API. Five badges have tiers, shown as a Bronze, Silver, Gold
  or Platinum ring: **Trader** (credits traded), **Commander** (score), **Colonist** (planets), **Warrior** (ships destroyed)
  and **Veteran** (turns used). They use the milestone levels, so the admin's `milestones.levels` settings change them, and the
  `milestone_news` task saves a tier when it records a level. Five more are earned once, at the moment it happens: **Explorer**
  (100 different sectors visited, read from the explored-sector record), **Bounty Hunter** (the first bounty collected),
  **Raid Survivor** (a Xenobe raider attacked your ship and it was not destroyed), **Lottery Winner** and **Team Founder**. They
  are for show: they pay no credits and no skill points. NPCs never earn badges, a universe reset keeps them, a destroyed ship
  keeps its own, and a captain who starts over after losing their ship begins with none. Your own profile shows every badge,
  the ones you have not earned dimmed with what they ask for; another captain's profile shows only the earned ones, with the
  tier and the date. A badge picture is `public/assets/art/badges/<key>.webp`, and a badge without one shows a plain circle with
  its first letter, in both page styles. `GET /api/v1/game/player/:id` gets a `badges` list. The first use of badges after the
  update (a profile view, an API call or the milestone task) turns the levels players had already reached, and the one-time badges the game's records still show, into badges, with
  their real dates. One new setting, `badges.enabled` (on) in the **Features** group, hides the badge case and the API field
  while badges keep being earned, which brings Admin -> Settings to 172 settings in 21 groups. It needs one database update,
  `add_player_badges` (the table `player_badges`); until it is applied nothing is earned or shown and the game plays on as before.
  The Player Guide has a new Badges section that lists every badge and how to earn it.
- **Alert emails (#317).** The Courier's alerts about attacks, planets and bounties (#276) used to reach only a captain who opened
  the game. A captain can now tick **Email me alerts while I'm away** under Alert emails on the Status page (and use
  `POST /api/v1/game/settings/alert-email`; `GET /api/v1/game/status` has `alert_email`) and get them by email. It is off by default and
  shown only while the server can send mail, meaning the mail driver is not `none` and the admin switch is on. A captain is away after
  15 minutes without a page load, and only alerts that arrive then are emailed; the rest stay in the inbox only, and the inbox
  messages are unchanged. A new scheduler task, `alert_email` (every 2 minutes), sends one plain-text email per captain that lists
  the unread alerts waiting for them, at most one an hour, with a link to the game and a line on where to turn the emails off.
  Each alert is sent once. Captains with no address or a banned account get nothing. Three new settings in **Player alerts**:
  `alerts.email_enabled` (on, and it does nothing while the mail driver is `none`), `alerts.email_away_minutes` (15, from 1 to
  1,440) and `alerts.email_min_gap_minutes` (60, from 5 to 10,080), which brings Admin -> Settings to 165 settings in 20
  groups. It needs one database update, `add_alert_email` (`ships.alert_email`, `ships.alert_emailed_at`,
  `messages.alert_email_due`); until it is applied the option is hidden and nothing is sent.
- **Damage ranking next to score (#319).** The Rankings page had one idea of who is winning, net worth, and a captain who spent the
  round fighting could sit near the bottom of it. Every ship now keeps four totals for the round: ships it destroyed, enemy
  fighters it destroyed in ship fights, planet fighters it destroyed (in planet attacks and bombing runs) and planets it
  captured. The **Damage** tab beside Score adds them into a damage score, 100 for a ship, 1 for a fighter, 1 for a planet
  fighter and 50 for a planet by default, and lists the four totals next to it. A captain's profile shows the same lines under
  Statistics. A ship destroyed counts for whoever's ship, planet or sector defences destroyed it (NPCs included), the ship that
  was attacked is credited with the fighters it shot down, and nothing counts for a ship that destroys itself or for rogue
  defences. A new universe starts the totals over, because they belong to the round, while self-destruct and the Ironman restart
  keep them. Five new settings in a new **Rankings** group on Admin -> Settings: `rankings.damage.weight_ship` (100),
  `rankings.damage.weight_fighter` (1), `rankings.damage.weight_planet_damage` (1), `rankings.damage.weight_planet_taken` (50) and
  `rankings.damage.enabled` (on), which hides the tab, the profile lines and the API field while the totals keep counting. That
  brings Admin -> Settings to 170 settings in 21 groups (a setting key can now have three parts, as in
  `rankings.damage.weight_ship`). The API gets two read-only calls, `GET /api/v1/game/rankings` (with `sort=damage` and a `limit`)
  and `GET /api/v1/game/player/:id`, and a `damage` object (the four totals and the `score`, or `null` while the ranking is
  hidden) on both and on `GET /api/v1/game/status`. It needs one database update, `add_damage_ranking` (four `round_*` columns
  on `ships`); until it is applied nothing is counted, the tab and the profile lines are hidden, and the game plays on as before.
- **Self-destruct: start over (#273).** A captain whose game has gone badly wrong, with debt they cannot pay off, a Wanted status
  or a ship stuck where it is, used to have no clean way back except getting killed or making a new account. **Status ->
  Self-destruct** (and `POST /api/v1/game/self-destruct`, with `GET` to ask first) now scuttles the ship and starts the captain over
  on the same account. The ship becomes a brand-new ship of the same type, just as a signup starts: the starting credits and
  turns, every component at level 0, no cargo, devices or skills, in sector 1. The IGB balance and any loan are cleared,
  and alignment, Wanted status and infamy start again. Every bounty on the ship is cancelled and nobody collects it (a player
  bounty closes the way an expired one does, so whoever placed it gets the usual share back in the bank). Every planet the captain
  owns breaks away, as in planet independence, with no news line or message of its own. Their sector fighters and mines and their
  trade routes are deleted. No respawn shield follows, and the ship counts as having just had its free rebuild, so dying soon
  afterwards ends it as usual. The news prints one line ("Kestrel scuttled their ship and started over."), and team, messages,
  contacts, mission progress and Hall of Fame records stay. The captain has to type the ship's name (the captain's name when the
  ship has none), in any case. It is refused for 24 hours after the ship attacked or was attacked, for 7 days after the last
  time, in Sudden Death / Ironman rounds, for NPCs and for a destroyed ship, and the page says why and for how long. All of it
  runs in one transaction with the ship and its bank account locked. Three new settings in a new **Self-destruct** group on
  Admin -> Settings: `self_destruct.enabled` (on), `self_destruct.combat_lockout_hours` (24, from 0 to 720) and
  `self_destruct.cooldown_days` (7, from 0 to 365), which brings Admin -> Settings to 162 settings in 20 groups. It needs one
  database update, `add_self_destruct` (the column `ships.last_self_destruct_at`); until it is applied the page and the API say
  the update is needed. The Ironman restart now builds its new ship from the same shared list of starting values
  (`Ship::startOverFields`), so a new player's start lives in one place.
- **Planets that sell goods to visitors (#158).** A planet's owner can now open it as a market. The **Market** box on the planet's
  Manage page has an open switch and, for each of ore, organics, goods and energy, a price per unit and a reserve. A blank or 0
  price keeps a good off the shelf, and the reserve is the amount the planet never sells, so owners can hold back what they need.
  The prices start at what a port charges, and an owner can ask up to 1,000 credits a unit (`planet_market.max_price`). The
  owner also chooses whether everyone or only their team may buy, and whether to refuse ships with a bounty on them. Any ship
  in the same sector then sees a **Market** section on the planet's page with the prices and how much is for sale, and can buy
  there. A purchase is capped by the stock above the reserve, the buyer's free cargo holds and their credits, costs no turns
  (like a port trade), and runs in one transaction with the planet and the ship locked, so two buyers cannot sell the same
  units twice. The credits go into the planet, and the owner gets a Courier message for each sale ("Kestrel bought 200 ore at
  your planet Nova for 4,000 credits."), with quick repeats folded into one message like the other alerts. Nobody can buy
  from their own planet. A market closes, and forgets its prices, whenever its planet changes hands (a capture, a colonist
  claim, breaking away, an Ironman wipe, or a new owner in the planet editor), and a market only ever counts as open for the
  owner who set it up. Over the API, `GET /api/v1/game/planet/:id` has a new `market` block, `POST /api/v1/game/planet/:id/buy`
  buys, and `POST /api/v1/game/planet/:id/market` sets the owner's market. Three new settings: `planet_market.enabled` (on) and
  `planet_market.max_price` (1,000, from 1 to 1,000,000) in the **Planets** group, and `alerts.market_sale` (on) in **Player
  alerts**, which brings Admin -> Settings to 159 settings in 19 groups. It needs one database update, `add_planet_markets` (the
  tables `planet_markets` and `planet_market_goods`); until it is applied no planet shows a market and the Manage page says the
  update is needed. Trade routes that end at another player's market are not part of this. An admin can also open, close and
  change a planet's market from **Admin -> Planets -> Edit**, with the same rules as the owner's page: a wrong value refuses the
  whole save, an unowned planet shows a note instead, a new owner in the same save closes the market and ignores the box, and
  the changed fields go in the admin edit log line.
- **Messages about attacks, bounties and scans (#276).** Players used to find out that they had been attacked, robbed of a
  planet or put on a bounty board only by reading the Attack Logs and the bounty page. Now the Galactic Courier tells them,
  in the inbox, with the same kind of system message that already announces raids and meteor swarms. There are five kinds: your
  ship was attacked (also when it got away by emergency warp, and when it was destroyed, which gets a message of its own), a
  planet of yours was attacked or bombed, a planet of yours was captured, a bounty was placed on you, and a planet of yours
  was scanned. Each names who did it, the way the Attack Logs do. An anonymous bounty gives the amount and never the placer.
  A scan counts whenever it ran, even if it found nothing, and a refused scan sends nothing. NPCs are never messaged, and
  nobody is messaged about what they did to themselves. Mines and fighters left in a sector and the Federation's automatic
  bounties send nothing. Repeats are bundled: while the earlier message of that kind is still unread and not older than the
  window, it is rewritten ("Your ship was attacked 3 times in the last hour, by Xavier and Yolanda.") instead of a new one
  being sent, per planet for planet messages. A read message, or one outside the window, is left alone and the next event
  gets a new one. The lookup and the rewrite run under a lock on the player and the subject, so two events at once cannot
  send two messages or lose a count, and a message the player has just read is never rewritten. Nothing is stored for this:
  the count and the names are read back from the message's own text, so there is no database update. Six new settings in a
  new **Player alerts** group on Admin -> Settings: `alerts.ship_attacked`, `alerts.planet_attacked`,
  `alerts.planet_captured`, `alerts.bounty_placed` and `alerts.planet_scanned` (all on) and `alerts.bundle_minutes` (60, from 0
  to 1,440; 0 turns bundling off), which brings Admin -> Settings to 156 settings in 19 groups.
- **Lottery (#137).** A new **Lottery** page, in the menu next to IGB, with two draws that each have a pot of their own: a
  weekly draw every Monday at 00:00 server time and a mega draw at 00:00 on the 1st of each month. A weekly ticket costs 1%
  of the captain's score (never less than 1,000 credits, rounded to whole credits) and a mega ticket costs five times the
  weekly price. A captain can hold up to 10 weekly and 5 mega tickets in a draw. Three quarters of every price goes into
  the pot and the other quarter is simply gone, so the lottery is a credit sink. When a draw falls due there is a chance of no
  winner (the admin sets it per kind of draw, and players are not told it), and then the pot rolls over to the next draw of the same kind; a draw nobody
  bought a ticket for rolls over too. Otherwise one sold ticket is picked at random, every ticket with the same chance, and
  its captain is paid the whole pot at once and the pot starts again from 0. Each win is a system news item ("Lottery
  winner" or "Mega lottery winner", type `lottery`, in the Events filter and on the front page section) and a mega draw
  that rolls over gets a line too. Only players can buy: NPCs never do. The lottery is off in Sudden Death / Ironman
  rounds (no page, no menu link, no draws) and when the admin switches it off. Buying checks the credits, the limit and the
  switches inside one transaction with the ship's row locked, so nobody can spend the same credits twice. The draws run
  from the new `lottery_draw` scheduler task (every 10 minutes), settle each draw once, and make up a missed run with a
  single draw. Tickets bought after a draw's time go into the next draw. A universe reset starts the lottery over. The page
  also lists both pots, this captain's ticket prices and tickets, the time of the next draws and the latest winners, and
  `GET /api/v1/game/lottery` and `POST /api/v1/game/lottery/buy` do the same over the API. Nine new settings in a new
  **Lottery** group on Admin -> Settings: `lottery.enabled` (on), `lottery.price_pct` (1), `lottery.min_price` (1,000),
  `lottery.mega_multiplier` (5), `lottery.weekly_max_tickets` (10), `lottery.mega_max_tickets` (5), `lottery.payout_pct`
  (75), `lottery.weekly_no_winner_pct` (25) and `lottery.mega_no_winner_pct` (50), which brings Admin -> Settings to 150
  settings in 18 groups. It needs one database update, `add_lottery` (the tables `lottery_draws` and `lottery_tickets` and
  the scheduler task row); until it is applied the page says so and no draw runs.
- **NPCs claim planets (#218).** The NPC factions no longer only start with planets: they gain some while the game runs.
  Merchant Guild and Free Captain traders now and then settle an unowned planet they come across, never in Federation
  space, at a starbase or in sector 1, and the Federation police never do. Each settling costs the trader 5 turns and
  then a 12-hour rest, with a 10% chance each time it acts in such a sector. The planet goes to the faction's holder
  ("Guild Holdings", "Free Captains' Holdings"; the holder is made on the spot if there is none), so it stays put when the
  trader is destroyed. It starts with a quarter of a starting planet's colonists, fighters, torpedoes and credits and no
  base, and the news gets a "Planet settled" wire report (type `planet_settled`, in the Events filter and on the
  front page section) naming only the holder and the planet. Xenobe raiders can also attack and capture players' planets
  outside Xenobe Swarm rounds when the admin allows it (off by default): they run the swarm raiders' planet hunt, only
  against planets with fewer fighters than they carry, through the normal planet attack, so the capture is in the attack
  log and the usual "Planet captured" news item and Courier candidates follow, and the planet passes to "Xenobe Brood".
  Swarm rounds behave as before. A faction may hold at most a share of all planets (its holder's plus its NPCs'; 15%
  by default), and both ways stop there. Five new settings on Admin -> Settings -> Planets: `npc.planet_claims_enabled`
  (the master switch, on), `npc.settle_chance_pct` (10), `npc.settle_cooldown_hours` (12), `npc.xenobe_raid_planets`
  (off) and `npc.planet_share_cap_pct` (15, 0-50). AI-driven NPCs get no new tools. No database update is needed.
- **A logo (#309).** The front page, which is also the player login, and the admin login page now open with the game's logo
  instead of a line of text. It ships as `public/assets/art/logo.webp`, trimmed like the other transparent pictures. It is centred, shrinks to fit a phone and looks right in both the classic and the Deep Space
  style. The logo sits inside the page's heading with the game's name as its alt text, so screen readers and search engines
  still find the name, and the page falls back to the plain text heading if the file is ever missing. Admin -> Images has a
  new **Game logo** card (a sixteenth picture, in a group of its own) that takes a wide, short picture from 600 to 2000 pixels
  wide, and **Restore original** brings the shipped logo back. No database update is needed.
- **Game list (#164).** Admin -> Game list lets the admin list the game on the public game list at games.dragonsys.org
  (RealmForge's game list protocol, format 1, engine `bnt`). It is off by default. The page sets the description
  (1-500 characters), whether each of the two player counts is shown (players, and players active in the last 7 days; both are
  on by default, and either, both or neither can be hidden), the list's address (default `https://games.dragonsys.org`, with
  plain http allowed only for a test list on this computer) and the game's public address, which replaces `app_url` for the
  game list so an admin without a shell can set it. A form with a bad value stores nothing. While the game is listed it
  answers `GET /.well-known/game-listing.json` itself, built from the live state and sent before any session starts (no
  cookie, no redirect). The answer holds the name, description, engine and version, the round's game mode, whether sign-up is
  open, the player counts (not the NPCs; each is `null` when hidden), the round and its dates, the icon, when it last changed
  and a few extra facts (modifiers, sectors, turns a day, map layout). While the game is not listed, that address gives a plain
  404. After a save has committed, the game registers itself with the list (or unregisters when turned off) with one small
  request from the server (https only, no redirect, 10 seconds, curl or PHP's own streams). The page shows what the list
  answered, a failed request never blocks a save, and a **Register again** button tries once more. The footer links players to
  the list ("Find other games") while the game is listed. The shipped `.htaccess` files send exactly
  `/.well-known/game-listing.json` to the game, and the nginx lines and the checks are in the Admin Guide. No database update
  is needed: the settings and the last result are two rows of `npc_settings`, which the Settings page's reset leaves alone.
- **Click a column heading to sort a table (#283).** Only the Planets table and Rankings could be sorted, and the long lists
  elsewhere stayed in whatever order the page chose. Now the headings of Known Ports, the bounty board and the bounties you
  placed, the Recent Activity table on the attack logs, and Admin -> NPCs are buttons: one click sorts by that column, another
  reverses it, and an arrow beside the heading shows which column and which way. Numbers, credits, dates and ages ("14m ago")
  sort by their value rather than as text, and empty cells ("-", "Never") always go last. A small shared script,
  `public/assets/js/sortable.js`, does it for any table that has class `sortable`, so a page needs no code of its own; the
  headings are real buttons with `aria-sort` on the active one, it is announced to screen readers, and without JavaScript the
  table is simply left as it was. The choice is remembered for the browser tab, so a reload or the Back button keeps the order.
  Lists that are paged or capped on the server sort on the server instead, so a sort covers every row and not only the page on
  screen: Attacks Made and Attacks Received (by target or attacker, type, result, damage, sector or time), Admin -> Players
  (by ID, name, email, score, credits, turns, team or last login, before the first 100 are taken) and Admin -> Planets (by ID,
  name, sector, owner, colonists or base). Their headings are links that carry `?sort=<column>&dir=asc|desc`, Next and
  Previous keep the sort and the search, and an unknown column or direction falls back to the page's usual order. A new
  `TableSort` helper holds each page's whitelist of columns, so nothing from the address goes into the query. On Admin ->
  Players, people who have never signed in now come last in the default order instead of first. No setting and no database
  update; the new `tests/sortable.test.js` runs with the other JavaScript tests in CI.

### Changed

- **Destroyed ships stay in the rankings (#329).** The player ranking used to drop a ship the moment it was destroyed, so a
  captain who lost their ship vanished from the list. Destroyed ships now stay on the Rankings page with a **Destroyed**
  tag beside the name (in the classic and the Deep Space style), and they keep the score they had when they were destroyed.
  The score is worked out once more at the moment of destruction and then left alone: the Rankings update, the Status page
  and the API skip a destroyed ship, until the captain starts over (escape pod, free rebuild, a new captain from the start-over page or the Ironman restart)
  and the new ship is scored as usual. The player count and the captain's own rank include destroyed ships, a destroyed
  member's frozen score counts toward the team totals on Team Rankings, and `GET /api/v1/game/rankings` lists destroyed ships
  with a new `is_destroyed` field. Destroyed NPCs are still left out, since they are stood down or waiting to respawn. No
  database update is needed.
- **Smoother wording (#306).** I read through the README, the guides in `docs/`, CONTRIBUTING, this changelog and the
  text players and admins see in the game, and rewrote the parts that read like a checklist or repeated themselves. Nothing
  about how the game works changed. A form that has sat open too long now says "That page had expired. Reload it and try
  again." instead of a bare "Invalid request", and a few admin messages now say "saved" the way the ship and planet
  editors already did. The API keeps its messages exactly as before.

### Fixed

- **Failed logins are throttled (#336).** Password reset and change-password were rate limited, but logging in was not: the web
  login, `POST /api/v1/auth/login` and the admin login took as many guesses as anyone cared to send. Now wrong passwords are
  counted, using the same rate limiter as the other limited calls. Players are limited per address and per account (the email,
  lower-cased), and the website and the API share the same counts, so switching between them gains nothing. The admin login has
  its own, tighter count per address, since there is only one password. Only wrong passwords count, a correct sign-in costs
  nothing (and clears that account's own count), and the limit is checked before the password is, so a locked-out guesser can't keep
  trying and even the right password is refused until the wait is over. The web pages say "Too many failed logins. Please try
  again in N minutes." and the API answers `429` with `Retry-After`, like the other limited calls; `auth/start-over`, which takes
  the same credentials, is limited the same way. Four new settings in a new **Sign-in limits** group on Admin -> Settings:
  `security.login_ip_failures` (10), `security.login_account_failures` (5), `security.admin_login_failures` (5) and
  `security.login_window_minutes` (15). A limit is how many wrong passwords get through in a row; after that one more try
  comes back every window divided by the limit, which is every 3 minutes for an account or the admin login by default. A limit of 0
  turns it off. That brings Admin -> Settings to 176 settings in 22 groups. No database update is needed, as the counts live in the
  existing `api_rate_buckets` table. The Admin Guide, API documentation and Player Guide describe it.
- **A ship that is destroyed for good no longer locks the captain out (#328).** A ship destroyed with no escape pod and no free
  rebuild due was "gone": signing in said "Please create a new account", yet registering with the same email answered "Email
  already registered", so the player had no way back. Signing in now leads to a new page, `/start-over`, which says the ship is
  gone, shows the note about when the next free rebuild would be possible, and lets the captain choose a **new name** and a ship
  type and start again as a brand-new player. Until they do, the start-over page, logout, the news, the rankings and the help
  are the only pages that open (also for a captain who was signed in when the ship died), and the page applies an escape pod or
  a due free rebuild first if there is one. Starting over creates a new ship through the registration code, with the account's
  email and password hash: the starting credits and turns, every part at level 0, and nothing carried over (team, messages,
  contacts, missions, explored map, damage totals, bank, alignment). The old ship is not touched except to retire it: its row, name
  and frozen score stay in the rankings with the Destroyed tag, its email becomes a `retired-<id>@retired.invalid` placeholder and
  its password hash is blanked so nobody can sign in to it, its API tokens are deleted, its planets break away, its sector defences
  and trade routes are removed, its bounties are cancelled (with the usual refund) and its bank account is emptied. The free
  rebuild, respawn shield and self-destruct clocks carry over, a banned account cannot start over, and the new name must be free.
  The API gets `POST /api/v1/auth/start-over` (email, password, `character_name` and `ship_type`, answering like login with a token
  for the new ship and a `restart` object of type `new_ship`); login for such a ship still answers `403` `SHIP_DESTROYED`, now with
  `error.details.start_over` pointing at it. Every "create a new account" message for this case is gone. Sudden Death / Ironman
  eliminations still go to the Fallen Commander page. A ban belongs to the account, so the retired ship now points at the ship that
  replaced it (`ships.replaced_by`, the new database update `add_ship_replaced_by`; starting over works without it, just with no link).
  Admin -> Players shows a retired ship as moved to the new captain, with a link; a ban made from a retired ship (or by name or id on the
  Bans page) goes on the live ship and says which captain it landed on; lifting it lifts it for the whole account; and an active ban on
  any earlier ship of the chain, also one placed before the captain started over, still blocks the new ship (and stops its alert emails).
  This works through any number of restarts.
- **The tow no longer cuts off a captain who is shopping at the starbase (#297).** The Federation tow took every oversized ship
  out of sector 1 every two minutes, even one that was docked at the starbase in the middle of buying upgrades or devices. A
  ship is now marked as docked while it has the starbase's port page open, and the tow skips it until it leaves (Exit Port,
  moving, landing or logging out) and takes it on the first run after that. Over the API, a call that uses the starbase
  (trade, refill, upgrade, repair, refit, devices/buy) counts as docking. So that nobody can stay for ever by leaving the page
  open, there is one new setting in **Starbase prices**, `starbase.tow_wait_minutes` (15, from 1 to 1,440), which counts from
  the first dock; once it has run out the tow takes the ship anyway. The notice in the Starbase Sector box on the main page and
  port page, the tow message in the inbox and the Player Guide now say so. That brings Admin -> Settings to 171 settings in 21
  groups. It needs one database update, `add_ship_docked` (`ships.docked_sector`, `ships.docked_at`); until it is applied the
  tow waits for nobody, as before.

## [3.2.0] - 2026-12-20

A feature release: repairs for armour and damaged components, optional chance in combat with replayable fights, goal missions
and Admin -> Missions, contacts and a block list, Contact the admin, admin-forced password resets, a player API token page, a
search box for players, planets, sectors and messages, dump cargo, bank transfer limits, planet scans, free rebuilds,
neglected planets that declare independence, NPC factions that start with planets, an admin planet editor, towing by
score and the clearer port trade table. Admin -> Settings now lists 136 settings in 17 groups (78 in 3.1.0).

Upgrading from 3.1.0 takes the usual file copy, then Admin -> Database, where the ten pending updates are applied in this
order: `add_free_rebuild` (#160), `add_planet_scans` (#159), `add_planet_independence` (#149),
`add_missions` (#268), `add_forced_password_reset` (#269), `add_contacts_blocks` (#274), `add_contact_requests` (#266),
`add_mission_settings` (#292), `add_component_damage` (#140) and `add_combat_replay` (#142). All ten are safe to run
again. Nothing else in this release changes the database, and the new settings all have defaults in `config/config.php`,
so `config/local.php` needs no edit. Until an update is applied, the page or feature it belongs to says the update is
needed (or simply does nothing) and nothing else breaks; the details are under each entry. Chance in combat is off by
default, so fights give the results they always did until an admin turns it on.
Upgrading from 3.0.x means the 3.1.0 updates (`add_explored_sectors` and `add_blind_navigation`) are pending too, and they
come first in the same list. Upgrading from 2.2.0 starts with [Upgrading from 2.2.0 to 3.0.0](INSTALL.md#upgrading-from-220-to-300);
the updates are then listed with the others and apply in one go.

### Added

- **CONTRIBUTING.md (#301).** It explains how to write a bug report or feature request that can be acted on, how to report a
  security problem privately, what happens after an issue is filed, and the short version of the pull request steps.
- **Some chance in combat (#142).** Ship fights can now roll. The feature is off by default (Admin -> Settings -> Chance in
  combat, `combat_chance.enabled`), and with it off every fight gives exactly the results it always did. With it on there are
  four rolls, each with its own switch and numbers. The hit chance is 85% plus 5% for each level of the shooter's beams, minus
  5% for each level of the target's engines, kept between 10% and 95%, and a hit does 90-110% of its damage; the return fire
  rolls too. Component damage gives a hit that did damage a 30% chance to knock 1-2 levels off the target's beams, shields,
  armour, engines, cloak or sensors, until repaired as in #140. The defender's lucky hit makes 5% of the return hits that land
  do double damage. The escape chance replaces the fixed check with a roll of 30% plus 10% for each level of the better of the
  engines and cloak advantages, kept between 5% and 95%, and a ship that gets away has a 20% chance to lose a level of engines,
  shields or armour. Every random number comes from one seedable generator (`src/Services/CombatRng.php`, an integer xorshift,
  the same on every PHP version). The fight report and the API (`data.chance`: seed, log id, rolls, notes, damaged components;
  new outcome `missed`) tell when a roll mattered. Each such fight stores its seed and the inputs a replay needs (the two ships
  at their working levels, the settings and the multipliers, no account data) with its attack log. The new **Admin -> Replays**
  lists them and plays one again roll for roll, showing whether it matches the log; a replay only reads. The attack rating NPCs
  use and the attack previews keep the expected values. There are 20 new settings in a new **Chance in combat** group on
  Admin -> Settings. This needs the database update `add_combat_replay` (Admin -> Database -> Apply; it adds the columns
  `attack_logs.seed` and `attack_logs.replay`, is safe to run again, and is the tenth 3.2.0 update). Until it is applied
  nothing breaks: fights are logged as before and Admin -> Replays says the update is needed. The logic is in
  `src/Models/Combat.php` (`fightWithChance()`), `src/Services/CombatChance.php`, `CombatReplay.php` and `CombatRng.php`; the page
  is in `src/Controllers/CombatReplayController.php`; the migration is `database/migrations/add_combat_replay.sql` (also in
  `database/schema.sql` and `src/Services/Migrator.php`); tests are in `tests/php/CombatChanceTest.php`. The Player Guide, Admin
  Guide, Install guide and API documentation describe it.
- **Repairs (#140).** Armour points and damaged components can now be bought back. At a starbase, the **Repairs** section of
  the Upgrades page (classic and Deep Space styles) sells armour points (`repairs.armor_price`, 5 credits a point, with the
  usual starbase alignment prices, never past what the Armor level holds) and repairs each damaged component, one level or all
  of it, for `repairs.component_pct` (60%) of what that upgrade level costs to buy (Engineering bonus and alignment prices
  count). A ship in a sector with one of its own planets repairs slowly and for free. The new `planet_repair` scheduler task
  (every 2 minutes) gives back `repairs.planet_armor_pct` (0.5% of the armour maximum, at least 1 point) and one level of each
  damaged component per `repairs.planet_component_hours` (6) hours since the damage; NPC ships are left out, and
  `repairs.planet_enabled` switches it off. Damage is kept per ship in the new table `ship_component_damage`. A damaged
  component works at its level minus the damage (never below 0) in combat (beams, shields, armour, cloak, sensors, engines), in
  the escape check and in realspace flight, while hull, power, computer and torpedo launchers can be damaged and repaired but
  their loads stay as before. The Status page ("5 (damaged by 2, works at 3)") and the API (`ship.component_damage` in the main,
  status and scan data) show the damage. The new API calls are `GET /api/v1/game/repair`, `POST /api/v1/game/repair/armour` and
  `POST /api/v1/game/repair/component`, and the player editor has a **Component damage** box with Clear and Clear all (written
  to the admin log). An escape pod, a free rebuild and an NPC respawn clear the damage, and selling levels back trims it. Fights
  damage components only with chance in combat on (#142, off by default). Five new settings sit in a new **Repairs** group on
  Admin -> Settings. This needs the database update `add_component_damage` (Admin -> Database -> Apply; it adds the table
  `ship_component_damage`, is safe to run again, and is the ninth 3.2.0 update). Until it is applied nothing breaks and armour
  can still be bought, but the Repairs section and the player editor say the update is needed (the API answers `UPDATE_NEEDED`).
  The logic is in `src/Services/ComponentDamage.php` and `src/Services/RepairService.php`; the migration is
  `database/migrations/add_component_damage.sql` (also in `database/schema.sql` and `src/Services/Migrator.php`); tests are in
  `tests/php/RepairsTest.php`. The Player Guide, Admin Guide, Install guide, Scheduler notes and API documentation describe it.
- **Admin -> Missions (#292).** A new admin page (`/admin/missions`, in the Universe group of the admin menu, classic and Deep
  Space styles) changes each goal mission. For every mission the admin can switch it off on its own (an off mission is hidden
  from the Missions page and the API and cannot be claimed, with `MISSIONS_OFF`; progress keeps counting), set the goal and the
  reward of each of the three tiers (goals are whole numbers from 1 and rising, rewards from 0; this replaces the fixed 3 and 10
  times pattern), and change the name (40 characters) and the text (300) players see. A blank name or text means the default, and
  **Reset to defaults** puts a mission back. The page also sets the smallest trade that counts for the Trader mission, through
  the new setting `missions.trader_min_value` (default 1,000, as before; from 1; also in Admin -> Settings -> Missions, which now
  has 8 settings). Progress and claims are kept: lowering a goal lets players claim that tier at once, and raising it never
  takes back a tier already claimed. A mission nobody changed plays exactly as before (the built-in goals and texts and the
  Settings rewards), so a game that never opens the page is unchanged. Every saved change, reset and minimum change is written
  to the admin log (`BNT admin edit: mission trader by admin from ...: goal 1: 50 -> 25; reward 1: 20000 -> 30000`). The Missions
  page no longer states the 3 and 10 times pattern; the API's `tier_multipliers` stays as the default pattern and each tier's
  `reward` is the amount to read. This needs the database update `add_mission_settings` (Admin -> Database -> Apply; it adds the
  table `mission_settings`, is safe to run again, and is the eighth 3.2.0 update). Until it is applied nothing breaks and every
  mission plays on its defaults, while Admin -> Missions says the update is needed and does not save missions (the Trader
  minimum can still be saved). The logic is in `src/Services/MissionService.php` (`effective()`, which the page, the API and
  `claim()` all read); the page is in `src/Controllers/MissionAdminController.php` and `src/Views/admin_missions.php`; the
  migration is `database/migrations/add_mission_settings.sql` (also in `database/schema.sql` and `src/Services/Migrator.php`);
  tests are in `tests/php/MissionAdminTest.php`. The Admin Guide, Install guide, Player Guide and API documentation describe it.
- **Admin-forced password reset (#269).** The player editor (Admin -> Players -> Edit) has a **Must change password at next
  login** switch. Saving it on revokes all of the player's API tokens at once (the API answers 401 for the old tokens, and
  `auth/login` refuses a new one with `403 PASSWORD_CHANGE_REQUIRED` until the password is changed). From the player's next page
  on, the web game opens only the new change-password page and sign out, and every other page or action goes to it. The player
  gives the current password and chooses a new one (the usual length limits), which clears the switch and revokes API tokens
  again. Finishing a password reset from an email link or the admin's reset link clears it too. The change and the number of
  tokens revoked are written to the admin log (`must_change_password: false -> true; api_tokens: 3 -> 0`), and the message after
  saving says how many were revoked. The change-password page (`/settings/password`) is open to every player from a **Change
  password** button on the Status page, allows six tries a minute, and works after a round is won. The new database update
  `add_forced_password_reset` adds the column `ships.must_change_password`; until it is applied nothing breaks, the switch is
  not offered and no one is asked to change a password. There is no new setting.
- **Contacts and a block list for messages (#274).** A player saves captains as contacts and blocks others. The new
  **Contacts** page (`/contacts`, linked from the Inbox, Sent and Compose pages) lists contacts, each with a **Message**
  link, and the blocked captains with **Unblock**. A captain's profile has **Add contact** / **Remove contact** and **Block**
  / **Unblock** buttons, and the Compose page offers your contacts in the "To" box (a list to pick from; the profile's
  **Send Message** link now fills the name in too). A message from a blocked captain is not delivered: the sender is told
  nothing and sees it in their Sent folder, but it is in no inbox and not counted as unread, and no event is queued. Admin
  and system messages (the Galactic Courier) are written outside `MessagingService::send()` and are never blocked.
  Blocking removes the captain from your contacts, a blocked captain cannot be added until unblocked, and you cannot add or
  block yourself. The limits are 100 contacts and 200 blocks per player (constants, no new settings). The API has
  `GET/POST /api/v1/game/contacts`, `POST /api/v1/game/contacts/remove`, `GET/POST /api/v1/game/blocks` and
  `POST /api/v1/game/blocks/remove` (new error codes `BLOCKED`, `CONTACT_LIMIT`, `BLOCK_LIMIT`). Both pages and the API stay open
  after the round ends, like messages. The new migration `add_contacts_blocks` (tables `player_contacts` and `player_blocks`,
  also in `schema.sql`) is applied from Admin -> Database when you upgrade. Until then messages work as usual (nobody is
  blocked), the Contacts page says the update is needed, the profile buttons and the Compose picker are hidden, and the contact
  endpoints answer `UPDATE_NEEDED` (409). The Player Guide and API documentation explain both.
- **Contact the admin (#266).** A signed-in player can write to the admin from **Contact the admin** (`/contact-admin`, linked
  from the Status page and the Player Guide page) by choosing a category (Bug, Report a player, Question or Other) and writing
  a subject (up to 100 characters) and a message (up to 2,000). The page lists the player's own requests with whether each is
  waiting or answered, and shows the answer. **Admin -> Contact** (`/admin/contact`) is the inbox: unread requests first, then
  the other open ones, with the player, category and time (the **Done** and **All** buttons show closed ones, and the dashboard
  reminds the admin of unread ones). Opening a request marks it read. The admin replies (sent to the player as an in-game
  message from the Galactic Courier and kept with the request, so the player also reads it on the page) and marks the request
  done or opens it again. A daily limit per player guards against spam: `contact.daily_limit` (5; 0 closes the page;
  Admin -> Settings -> Communication, 0 to 100) counts the player's requests in the last 24 hours, checked inside the insert
  so two sends at once cannot pass it. `contact.email_admin` (off) also emails each new request to `contact.admin_email`
  (`config/local.php`) when mail is set up, and a failed email never fails the request. This needs the database update
  `add_contact_requests` (Admin -> Database -> Apply; it adds the table `contact_requests` and is safe to run again). Until it is
  applied nothing errors and both pages say the update is needed. The logic is in `src/Services/ContactRequestService.php`; the
  pages are in `src/Controllers/ContactRequestController.php`, `src/Controllers/ContactAdminController.php` and
  `src/Views/contact_admin.php`, `admin_contact.php`, `admin_contact_view.php`; the settings are in `config/config.php` and
  `src/Services/GameSettings.php`; the migration is `database/migrations/add_contact_requests.sql` (also in `database/schema.sql`
  and `src/Services/Migrator.php`); tests are in `tests/php/ContactAdminTest.php` and `tests/php/WebSmokeTest.php`.
- **Tow by score from Federation space (#275).** This is a second, optional towing rule. The new setting `starbase.max_score` on
  Admin -> Settings -> Starbase prices, next to the hull-level tow setting (0-2,147,483,647, default 0 = off), tows ships whose
  score is above it out of sector 1 as well as ships whose hull is above `starbase.max_hull_level`, so a rich captain with a
  small hull cannot sit there safely. The `tow_large_ships` task tows to the same kind of destination (a random sector linked
  from sector 1), NPC ships are treated like players, and Citadel Control still overrides both rules. The Courier message names
  the rule that applied (hull, score or both), and the tow log entry records the score. The score is the Rankings score (it
  counts planets, the bank balance and credits), so the Admin Guide says to compare candidate limits with Rankings. The Player
  Guide explains the rule, and the Starbase Sector notice on the main page (sector 1) states the hull level and, when the score
  rule is on, the score limit. No database change.
- **API token page (#270).** A signed-in player can make named API tokens on the web instead of passing their password to the
  login API. **Status -> Manage API tokens** (`/settings/api-tokens`) makes a token with a name, shows it once (only its
  SHA-256 hash is stored), lists each token's name, creation date, last use and expiry, and revokes one token or all of them
  (a revoked token fails against the API at once, and a player cannot revoke another player's token). Forms use the usual CSRF
  token. A player holds at most `api.max_tokens_per_player` unexpired tokens (10; Admin -> Settings -> Communication, 1 to 100),
  and tokens made by the login API count. The `last_used_at` column that already existed is now written at most once a minute
  per token instead of on every call. API rate limits are unchanged. No database update is needed. The API documentation points
  to the page as the recommended way to get a token.
- **Dump cargo (#264).** The Ship Status page has a **Dump cargo** form (and the API `POST /api/v1/game/dump`) that throws ore,
  organics, goods, energy or colonists out of the hold. Amounts must be whole numbers, 0 or more and no more than the ship
  holds, with at least one above 0, and nothing changes unless the whole request is valid. It costs `dump_cargo.turns` turns
  (default 1; a ship without them is refused) and is refused in Federation space. What is dumped becomes debris, added to the
  salvage of the sector (one debris field per sector, named "Jettisoned cargo", no first claim), so any ship there scoops it
  from the Salvage list or `POST /api/v1/salvage/:id/claim` for a turn, taking cargo as far as free holds allow. Debris lasts
  as long as a wreck (the round's wreck lifetime in Ironman and Wreck Fields rounds, else 48 hours). A later dump in the same
  sector joins the field and renews its lifetime, and the scheduler clears it with the wrecks. Colonists are salvageable, so
  dumped colonists can be scooped up again; dumping them costs `dump_cargo.colonist_penalty` alignment (default 10, 0 = none;
  reason `dump_colonists`). There are two new settings in Admin -> Settings -> Travel, and no database update is needed. The
  logic is in `src/Services/DumpCargoService.php` (wired in `src/Core/Services.php`); the shared debris field is
  `SalvageService::addDebris()`, which the random space debris of #151 can reuse; routes are in `public/index.php`; tests are in
  `tests/php/DumpCargoTest.php`.
- **One search box for players, planets, sectors and messages (#263).** The menu has a search box (Deep Space sidebar and
  classic menu), and the search page behind it (`/player/search`, which used to find player names only) now groups its results
  by kind, each linking to its page. It finds captains by name; planets by name, limited to the captain's own, the ones
  teammates share with the team, the ones in the captain's sector and the ones the captain has scanned (the scan record of #159;
  until the admin applies that database update only the first three are searched); sectors by number ("12" or "sector 12") or
  by name, showing only what the galaxy map shows (under Blind Navigation an uncharted sector has no searchable name and is
  found by number only, as "not charted"); and the captain's own messages by subject or the other captain's name (messages they
  deleted and other captains' mail never match). Queries use prepared statements with the LIKE wildcards escaped, need at least
  2 characters (one digit finds a sector) and return at most 10 of each kind. It is web only, since the API has no player
  search, and no database update is needed.
- **Bank transfer limits against mule accounts (#265).** A fresh "mule" account can no longer pour its credits into a main
  account at will. Four settings in Admin -> Settings -> Bank, each 0 = off, set the limits. `ibank.transfer_min_turns` (100)
  is the turns an account must have used before it can send credits. `ibank.transfer_max_pct` (50%) is the most one transfer may
  be, as a share of the sender's net worth, which is the score squared, never less than the credits on the ship, plus the bank
  balance, less any loan. `ibank.transfer_wait_minutes` (5) is the wait between transfers from the same sender, and
  `ibank.transfer_receiver_wait_minutes` (30) is the wait between transfers from the same sender to the same player. They are on
  with these mild defaults, in `config/config.php` like the other bank settings, and no database update is needed (the wait
  reads `igb_transfers`, which already holds every transfer's time; planet credit moves, a row with the ship at both ends, do not
  count). A deposit into the team treasury is a transfer to the team, so it meets the same four limits (the receiver is the team
  for the same-receiver wait, and bank transfers and deposits count together for the waits). Otherwise one member could deposit
  and another withdraw. Withdrawals are not checked, because every credit in a treasury came in through a checked deposit, and
  moving credits between your own planets sends nothing to anyone else. A refusal says why on the Intergalactic Bank page and
  the team page, and over the API as `TRANSFER_MIN_TURNS` (403), `TRANSFER_TOO_LARGE` (422), `TRANSFER_WAIT` and
  `TRANSFER_WAIT_RECEIVER` (429) on `POST /api/v1/game/team/treasury/deposit` (there is no API for player-to-player transfers
  yet). The bank page lists the limits in force. The logic is in `src/Services/TransferLimits.php` (wired in `public/index.php`
  for `IBank::transfer` and inside `TeamTreasuryService::deposit`); tests are in `tests/php/BankTransferLimitsTest.php`,
  `IBankTest.php` and `ApiIntegrationTest.php`. There are four new settings.
- **Goal missions with claimable rewards (#268).** A new **Missions** page (in the menu, Ship group in Deep Space) lists six
  long-term goals, each with three tiers, a progress bar and a **Claim** button that pays credits once. Only the first
  unclaimed tier of a line is open, and the next opens when it is claimed. Progress is a running total, so a player already past
  the next goal can claim it at once. The six lines are Trader (port trades worth at least 1,000 credits: 50 / 250 / 1,000),
  Merchant (credits traded: 1 million / 10 million / 100 million), Explorer (sectors visited, once each: 50 / 200 / 500),
  Builder (bases built: 1 / 3 / 10), Bounty Hunter (bounties collected: 1 / 5 / 20) and Warrior (ships destroyed: 1 / 10 / 50).
  A line's reward setting is what its first tier pays (defaults 20,000, 50,000, 25,000, 250,000, 100,000 and 50,000), and the
  second tier pays 3 times it and the third 10 times it. Seven new settings in Admin -> Settings -> Missions (a new group) are
  `missions.enabled` (on) and `missions.reward_trader`, `reward_merchant`, `reward_explorer`, `reward_builder`,
  `reward_bounty_hunter` and `reward_warrior` (0 to 1,000,000,000). With missions off, the page says so and nothing can be
  claimed, though progress is counted either way. Missions belong to the round, so every universe reset clears the counters and
  the claims (credits paid stay). NPC ships are never counted and cannot claim. A reward is paid once: the claim row's primary
  key (ship, mission, tier) refuses a second claim, and the claim runs in one transaction with the credits and a lock on the
  ship. The totals are kept in one generic table, `player_counters` (ship, counter key, value), written by
  `PlayerCounters::increment()` where the action happens (a port trade in `TradeService`, a newly visited sector in
  `ExploredSectors::recordVisit`, a finished base in `PlanetController::buildBase`, a ship destroyed and a bounty collected in
  `CombatService`), so the starter checklist (#262) and achievement badges (#267) can read the same counters. The API has
  `GET /api/v1/game/missions` and `POST /api/v1/game/missions/:key/claim`. This needs the database update `add_missions`
  (Admin -> Database -> Apply; it adds the tables `player_counters` and `mission_claims` and is safe to run again). Until it is
  applied nothing errors, nothing is counted, the Missions page says the update is needed and the API answers `UPDATE_NEEDED`.
  The logic is in `src/Services/MissionService.php` and `src/Services/PlayerCounters.php`; the page and API are in
  `src/Controllers/MissionController.php`, `src/Controllers/ApiMissionController.php` and `src/Views/missions.php`; the settings
  are in `config/config.php` and `src/Services/GameSettings.php`; the migration is `database/migrations/add_missions.sql` (also
  in `database/schema.sql` and `src/Services/Migrator.php`); tests are in `tests/php/MissionsTest.php` and
  `tests/php/WebSmokeTest.php`.
- **Neglected planets declare independence (#149).** A planet its owner does not tend may break away. Without a base it can
  do so from 14 days untended on, with a base from 30 days on, and those days are the earliest it can happen. From then on the
  planet rolls once a day (never more, however often the task runs), at 20% by default, and breaks away when the roll
  succeeds; the size of the owner's empire does not matter. Tending is anything the owner does with the planet: landing on it
  (web and API), opening its **Manage** page, moving cargo, colonists, fighters or credits (ship to planet, planet to planet
  through the bank, trade-route loading and unloading by the owner), changing its production, building a base or Stellar Gate
  on it, sharing it with the team, claiming or capturing it, or an admin changing its owner. A ship of the owner parked on the
  planet (landed) keeps it tended for as long as it stays. Tending starts the clock and the daily rolls over. The owner gets a
  Galactic Courier message about unrest 5 days before the earliest day (setting: "Unrest is growing on NAME": if it stays
  untended past that date it may declare independence), another 1 day before it ("NAME is restless": from that date it may
  break away on any day), and one when it breaks away. Each is sent once per neglect, nothing is sent every day after the
  earliest day, and each names the planet, its sector and the date. A planet that breaks away has no owner and no team and is
  derelict (landing and colonising are refused until its fighters are beaten, as for an Ironman derelict; attacking it does not
  end newbie protection). It keeps 75-100% of its fighters and torpedoes (a random share for each planet, the same for both) and
  its base, produces nothing, and is never removed, and anyone can claim it by defeating its fighters and colonising or
  capturing it. The planet page says "Independent: it broke away from its owner; defeat its fighters to claim it", the sector
  and Combat pages list its owner as "Independent", and the planet editor shows "Independent since". The news carries "Colony of
  NAME breaks away" (type `planet_independence`, in the Events filter and the Front Page). NPC-owned planets (including the
  starting planets of #217) and the capitals and relays of Asymmetric Factions never break away, and newbie protection does not
  spare a planet. An admin can untick **Unrest** in the planet editor to exempt one planet (no warnings, no rolls, no
  break-away), or tick **Restless now** to move a planet to its earliest day at once (the owner gets the "restless" warning,
  and the daily rolls start at the next run). Five new settings in Admin -> Settings -> Planets are
  `planet_independence.enabled` (on), `days_without_base` (14, 1-365), `days_with_base` (30, 1-365), `warning_days` (5, 1-30; the
  last warning is always 1 day before) and `daily_chance_pct` (20, 1-100). A new hourly scheduler task, `planet_independence`,
  does the work (held when a round is over). This needs the database update `add_planet_independence` (Admin -> Database ->
  Apply; it adds `planets.last_tended_at`, `planets.neglect_warned`, `planets.neglect_rolled_at`, `planets.independent_since` and
  `planets.unrest_enabled` and the task row, and is safe to run again). Existing planets start their clock when it is applied,
  so none can break away at once. Until it is applied nothing errors, nothing is tracked and the task idles. The logic is in
  `src/Services/PlanetIndependenceService.php` (`tend()` is called from the places above; `setRoller()` lets tests force the
  dice; wired in `src/Core/Services.php` and `src/Core/GameSchedule.php`); the settings are in `config/config.php` and
  `src/Services/GameSettings.php`; the migration is `database/migrations/add_planet_independence.sql` (also in
  `database/schema.sql` and `src/Services/Migrator.php`); tests are in `tests/php/PlanetIndependenceTest.php`.
- **NPC factions start with planets (#217).** When a universe is created or reset, a share of its planets goes to the NPC
  factions, so a new game has NPC-held planets to find, raid or capture. The share is the new setting
  `universe.npc_planet_pct` (Admin -> Settings -> Planets, "Share of planets given to NPCs at universe creation, %", 0-50,
  default 10, 0 = off). It is taken from the planets just made, so the planet count stays what you asked for, and planets a
  game mode already gave out, such as hives, Capitals and relays, are left alone. It is split by each faction's `npc.factions`
  `count_per_1000` with largest-remainder rounding, at least one each once there are enough planets (200 planets at 10% give
  about Federation 4, Guild 9, Xenobe 3, Free Captains 4). The Galactic Courier and any faction with a count of 0 get none.
  Each planet moves to a sector that fits its owner and never to sector 1. Federation planets go to FedSpace first, then the
  sectors nearest sector 1. Xenobe planets go to the War Zone first, then the sectors farthest away; in a Xenobe Swarm round
  they go to the hive sectors instead, one planet per hive in turn, with more than one a sector only when there are more planets
  than hives, and the hives and the Hive Mind are untouched (Last Stand and Asymmetric Factions placement stays as described).
  Guild planets go to port sectors warp-linked to another port ("trade lanes"), and Free Captain planets to the Free Trade Zone
  first, then to ports. Starting values per faction (colonists, fighters, torpedoes, base, credits) are the constants in
  `NpcStartingPlanets::PLANETS`: Federation 500,000 / 5,000 / 2,000 / base / 0; Guild 800,000 / 2,000 / 500 / base / 5,000,000;
  Xenobe 200,000 / 8,000 / 4,000 / base / 0; Free Captains 300,000 / 1,500 / 500 / no base / 1,000,000. Each faction that gets
  planets has one holder NPC ("Federation Holdings", "Guild Holdings", "Xenobe Brood", "Free Captains' Holdings"), kept out of
  play like the Xenobe Hive Mind: retired and flagged `planet_holder`, 0 turns, docked on its first planet, never moving,
  respawning or counting towards the faction's population, and reused when a later reset keeps the accounts. Players attack and
  capture the planets by the normal rules, and the planet pictures follow the owner's faction (#188). The universe-created
  message and the result list how many planets each faction got. Two small guards go with it: the Federation police no longer
  hunt a retired pirate (the Xenobe holder), and Ironman does not strip a holder's planets. No retired NPC (a holder, the Hive
  Mind, an Asymmetric Factions command NPC) is ever marked Wanted or carries a Federation bounty, since it is docked and cannot
  be attacked. The daily alignment sweep skips them and clears any left by an older game, players cannot place a bounty on one
  ("That captain can't be reached"), and rumours do not name one as a Wanted sighting, while ordinary Xenobe raiders stay Wanted
  with claimable bounties. The admin planet editor lists the four holders first in its Owner box ("Guild Holdings (Merchant
  Guild)"), so giving a planet to a faction is one pick, and shows every other NPC with its faction ("Name (NPC, Xenobe
  Raiders)"). The logic is in `src/Services/NpcStartingPlanets.php` (called from `UniverseGenerator::build`, wired in
  `src/Core/Services.php`), with the setting in `src/Services/GameSettings.php` and `config/config.php`; tests are in
  `tests/php/NpcStartingPlanetsTest.php`. No database update is needed.
- **Pirate raids on very rich planets (#156).** A new random local event, `pirate_raid` ("Pirate raid"), is fired by the hourly
  `random_events` task (weight 2) or from Admin -> Events. It picks a random planet holding at least `events.pirate_min_credits`
  credits (default 1,000,000,000) and takes 1-20% of them, half as much when the planet has a base. Unlike the other harmful
  events, it does not spare players under newbie protection and does not skip NPC-owned planets. The planet's defences can
  repel the raid: the chance in percent is (fighters + 2 x torpedoes) / `repel_scale` (default 10,000), never more than
  `repel_max` (default 75). A repelled raid steals nothing and costs the planet 1-10% of its fighters (`fighter_loss_pct`). The
  owner gets a Courier message (the amount taken, or "repelled") and the news reports it. The threshold is on Admin -> Settings
  -> Events and combat, while `repel_scale`, `repel_max`, `pct`, `fighter_loss_pct` and `weight` can be changed under
  `events.random.pirate_raid` in `config/local.php`. No database update is needed (`game_events.kind` is plain text). The logic
  is in `src/Services/EventService.php`, the setting in `src/Services/GameSettings.php` and `config/config.php`, and the texts in
  `src/Views/events.php`, `src/Views/admin_events.php` and `docs/PLAYER_GUIDE.md`; tests are in `tests/php/GameEventsTest.php`.
- **Move credits between your planets through the bank (#157).** The IGB page has a new **Planet credits** section, and the API
  has `GET /api/v1/game/planets/credits`, `POST /api/v1/game/planets/credits/move` and `POST /api/v1/game/planets/credits/sweep`.
  **Move** takes credits from one of your planets to another. **Sweep** takes them from all your other planets that have a base
  into one planet, optionally only from planets holding at least a minimum and at most a maximum from each. Both planets of a
  move, and every planet a sweep takes from or fills, need a base, and a sweep skips the others and says how many it skipped and
  why. Only planets are involved (nothing goes to or from the bank account), and only planets you own (a planet shared with your
  team is not yours). The bank keeps a fee out of the credits moved, `ibank.planet_fee` (default 5%), rounded up to a whole
  credit so that rounding never creates credits. The action costs turns: `ibank.planet_move_turns` (1) for a move and
  `ibank.planet_sweep_turns` (1) for every ten planets a sweep takes from, rounded up. `ibank.planet_daily_cap` (default 0 = no
  limit) is the most credits, before the fee, one ship may move per real day; a move that would pass it is refused, and a sweep
  takes only what is left of it (richest planets first). The daily total is counted in the existing `igb_transfers` table (a
  move is a row with the ship as both sender and recipient, which the player transfers and newbie protection's transfer cap
  never produce or count), so there is no database update to apply. Each move and sweep is also written to `logs` (type 101).
  One transaction locks the planets in `planet_id` order and then the ship, so concurrent moves cannot overdraw a planet or the
  cap. The four settings are on Admin -> Settings -> Bank. The new API errors are `NO_BASE` (409), `DAILY_CAP` (429),
  `SAME_PLANET` and `NOTHING_TO_SWEEP`. The logic is in `src/Services/PlanetCreditTransfer.php`, wired in `src/Core/Services.php`,
  with the pages and API in `src/Controllers/IBankController.php`, `src/Controllers/ApiActionController.php` and
  `src/Views/ibank.php`; tests are in `tests/php/PlanetCreditTransferTest.php`, `WebSmokeTest` and `ApiIntegrationTest`.
- **Delete many messages at once (#249).** The Inbox and Sent pages have a checkbox on every message, a "select all" checkbox in
  the table header and a **Delete selected** button. With JavaScript, the button first asks "Delete 12 messages?" (and does
  nothing when nothing is ticked). Without JavaScript the form still works, minus the prompt, and "select all" is not
  available. It deletes exactly like the single **Delete** button: each side hides the message from its own list only
  (`messages.deleted_by_sender` / `deleted_by_recipient`), and the row goes once both sides have. Only messages in the page's
  own folder count (the Inbox deletes messages sent to you, Sent those you sent), and ids that are not yours, or already
  deleted, are ignored. The notice says how many were deleted ("3 messages deleted", or "No messages selected" when nothing was
  ticked). At most 500 ids are accepted per request. There is no database update to apply. The API has
  `POST /api/v1/game/messages/delete` with `{"ids": [12, 13]}`; it deletes each message from the side you are on, answers
  `{"deleted": 2}`, and refuses an empty, over-long (more than 500) or non-integer list with `INVALID_REQUEST` (400). The new
  route is `POST /messages/delete-selected` in `public/index.php`. The bulk logic is in `src/Models/Message.php` (`cleanIds()`
  and `deleteMany()`, which runs one `UPDATE` per request with the ownership check in its `WHERE`),
  `src/Controllers/MessageController.php` (`deleteSelected()`), `src/Controllers/ApiActionController.php` (`messagesDelete()`),
  `src/Views/messages_inbox.php`, `src/Views/messages_sent.php` and `public/assets/js/messages.js`; tests are in
  `tests/php/MessageDeleteTest.php`, `WebSmokeTest` and `ApiIntegrationTest`.
- **Free rebuild for small ships (#160).** A ship destroyed without an escape pod is no longer always gone. If the average of its
  ten component levels (hull, engines, power, computer, sensors, beams, torpedo launchers, shields, armour, cloak) is at or
  below `rebuild.max_average_level` (default 8), the captain's next sign-in, on the web or over the API, rebuilds the same ship.
  Every component keeps its level, the hull damage is repaired, and armour points (100), fighters (100), energy (1,000) and
  torpedoes (0) are reset to the same basic load an escape pod gives. Cargo and all devices are lost, and the ship starts again
  in sector 1, while credits, bank account and planets are kept. There is no respawn shield. The same ship gets one free rebuild
  per `rebuild.cooldown_days` (default 7). If it is destroyed again sooner, without a pod, it is gone as before, and the sign-in
  message ("It was small enough for a free rebuild, but you had one lately: the next is in 6 days 3 hours.") says when the next
  one is possible. An escape pod always comes first and works exactly as before (every level back to 0, respawn shield). Sudden
  Death / Ironman rounds keep their own rules (no free rebuild), and NPCs respawn through their own cooldown, unchanged. The
  message on a rebuild is "Your ship was small enough for a free rebuild. Starting over in sector 1 (the next free rebuild is 7
  days away)."; over the API the login answer then has `restart` (`{"type": "pod" | "rebuild", "message": ...}`, also for an
  escape pod) beside `token` and `ship`. This needs the database update `add_free_rebuild` (Admin -> Database -> Apply; it adds
  the ships column `last_free_rebuild_at` and is safe to run again). Until it is applied nothing errors and there is simply no
  free rebuild. The three settings are in their own **Free rebuild** group on Admin -> Settings: `rebuild.enabled` (on),
  `rebuild.max_average_level` and `rebuild.cooldown_days`. The rules for what a restart resets now live in one place,
  `Ship::restartFields()` and `Ship::restartAfterDestruction()` in `src/Models/Ship.php`, used by `src/Controllers/AuthController.php`
  and `src/Controllers/ApiAuthController.php` (the pod path behaves as before), and `Ship::COMPONENTS` is the shared list of the
  ten components. The settings are in `config/config.php` and `src/Services/GameSettings.php`, the migration is
  `database/migrations/add_free_rebuild.sql` (also in `database/schema.sql` and `src/Services/Migrator.php`), the player text is
  in the Devices list (escape pod) and `docs/PLAYER_GUIDE.md`, and tests are in `tests/php/FreeRebuildTest.php`.
- **Planet scans that can fail (#159).** Another player's planet now shows only its name, owner and base until you scan it.
  Colonists, credits, fighters, torpedoes, ore, organics, goods, energy and the production percentages show as ???. The new
  **Scan planet (1 turn)** button on the planet's page (`POST /planet/:id/scan`) costs `planet_scan.turns` turns (default 1,
  0-10; Admin -> Settings -> Planets) and rolls every value on its own, with the classic odds: (10 + your sensors - the owner's
  cloak / 2) x 5 percent, never below 5 or above 95, with ship-type bonuses counted (a Seeker's sensors, a Phantom's cloak). The
  production percentages are rolled as one value. What a scan finds is saved with its time, one result per scanner and planet
  (a rescan replaces it), and the planet page shows it with its age ("Last scan: 12m ago"). A missed value stays ???, and a
  result can be out of date because the planet keeps changing. Your own planets, planets of your team and unowned planets are
  shown in full and need no scan. The **Combat** page takes a planet's fighters from the saved scan (??? until one found them)
  and shows a Scan link, and the base stays visible. The sector scan page keeps its rough defence band but shows colonists as
  ??? for another player's planet. In the API, `GET /api/v1/game/planet/:id` (and the planets in `GET /api/v1/game/main` and
  `GET /api/v1/game/scan`) return null for unscanned values of another player's planet, plus a `scan` object (`scanned_at`,
  `chance`) or null. The new `POST /api/v1/game/planet/:id/scan` makes the scan, with the errors `NOT_FOUND` 404, `WRONG_SECTOR`,
  `SCAN_NOT_NEEDED` (for your own, a teammate's or an unowned planet) and `INSUFFICIENT_TURNS`, all 400, and `UNAVAILABLE` 503.
  LLM NPCs have a new `scan_planet` tool for it (15 tools now), while scripted NPCs and the Xenobe are unchanged. This needs the
  database update `add_planet_scans` (Admin -> Database -> Apply; it adds the table `planet_scans` and is safe to run again).
  Until it is applied nothing errors, planets just show ???, and a scan is refused with "Planet scans need the database update
  add_planet_scans". The setting is `planet_scan.turns`. The logic is in `src/Services/PlanetScanService.php` (wired in
  `src/Core/Services.php`) and `Database::hasTable()` in `src/Core/Database.php`; the pages are in
  `src/Controllers/GameController.php`, `src/Controllers/CombatController.php`, `src/Views/planet.php`, `src/Views/combat.php` and
  `src/Views/scan.php`; the API is in `src/Controllers/ApiGameController.php`; the NPC tool is in `src/NpcAgent/Tools.php`; the
  migration is `database/migrations/add_planet_scans.sql` (also in `database/schema.sql` and `src/Services/Migrator.php`); tests
  are in `tests/php/PlanetScanTest.php`.
- **Admin: a planet editor (#216).** A new page, **Admin -> Planets** (`/admin/planets`, in the Universe group of the admin
  menu), lists every planet 50 to a page, with a search box that matches the planet's name, its owner's name or a sector number,
  and an **Edit** link per planet (the sector editor has the same link). The editor (`/admin/planets/:id/edit`) changes the name
  (1-100 characters), the owner (a player, an NPC or nobody; destroyed ships are not offered), the sector (it must exist and
  cannot be sector 1), colonists, fighters, torpedoes, the base and defeated boxes, the five stores (ore, organics, goods,
  energy, credits) and the six production shares. The shares are numbers from 0 to 100 with up to two decimals and must add up to
  exactly 100, also as the database stores them. The database keeps them as single-precision numbers, and some decimals that add
  up on paper do not add up there, so those are refused with a reason, never a database error. Giving a planet to a different
  owner works like a capture: the team share ends and the planet is no longer derelict or defeated (unless the same save also
  changes the Defeated box). The team share, derelict, Xenobe hive, wonder tier, faction and creation date are shown but not
  editable. Like the player editor, nothing is saved unless every value is valid, a refused save says why at the top of the page
  and keeps what was typed, a save that changes nothing says "Planet unchanged", and every saved change is written to the PHP
  error log (`BNT admin edit: planet ...`) with the old and new values. There is no setting and no database update. The logic is
  in `src/Services/PlanetEditor.php`; the pages are in `src/Controllers/AdminController.php`, `src/Views/admin_planets.php`,
  `src/Views/admin_planet_edit.php` and `src/Views/admin_sector_edit.php`; the menu is in `src/Services/PageStyle.php`, the routes
  in `public/index.php` and the styles in `public/assets/css/space.css`; tests are in `tests/php/PlanetEditorTest.php` and
  `tests/php/WebSmokeTest.php`.

### Fixed

- **The port trade table reads from the player's side (#279).** On an energy port the Ore row used to show "Buy Price N/A", "Sell
  Price 15 cr" and a Sell form. That read as "the port sells ore for 15 cr" when it meant the port buys it from you, and with
  nothing aboard the form could not be sent (amount 0, minimum 1). The table now has the columns Commodity, Port Status, Price,
  Port stock, In your holds and Trade. Port Status says Selling (you can buy; price "costs N cr each") or Buying (you can sell;
  price "pays N cr each"), and a line above the table names the port type and what it sells and buys ("Energy port: selling
  energy; buying ore, organics and goods."). A Buying row shows the Sell form only when you carry some of it, and otherwise a
  short note ("You have no ore to sell"). The Trade Formula hints and the Black Market line ("you buy at", "you sell at") use the
  same wording. Prices, trade rules, form fields and the API are unchanged. The page is `src/Views/port.php`; tests are in
  `tests/php/WebSmokeTest.php`.

- **The port page names the port type once (#281).** The older "Port Type: Energy" notice above the page said the same thing as
  the new line above the trade table. It is gone, and the line above the table is the only place, on ordinary ports,
  Super-Ports, special ports, black-market sectors and starbases. A starbase with no trade port now reads "No trade port: nothing
  is bought or sold here." instead of "None port". The starbase safe-zone words stay in the Starbase Services notice. The page is
  `src/Views/port.php`, with a test in `tests/php/WebSmokeTest.php`.

- **Known Ports uses the Selling and Buying wording (#282).** The Known Ports page described each commodity in the port's own
  words ("sells 15", "buys 12", with tooltips "The port sells: you pay"), which did not match the port page. Each commodity now
  says Selling ("costs N cr each", with the port's stock under it) or Buying ("pays N cr each"), with tooltips "The port is
  selling: you can buy it here" and "The port is buying: you can sell it here", and a line under the introduction explains both
  words. Price ages ("14m ago", "never docked"), the live row, the greyed-out old prices and the route ranking are unchanged,
  and so are the API and the NPC observation text. The page is `src/Views/known_ports.php`, with a test in
  `tests/php/WebSmokeTest.php`, and the Player Guide is updated.

- **Dead-End Tycoon clusters are joined only one way (#252).** Two one-way exits between the same two sectors could point at each
  other, which made an extra two-way passage between clusters on a rare new map (only the one or two wormholes should be
  two-way). Each exit now avoids the reverse of one already made. Maps made before keep their links.

- **Starting over works before the `add_blind_navigation` update (#246).** After copying 3.1.0 over an older install, a player
  whose escape pod saved them (web or API sign-in), or who started over in a Sudden Death / Ironman round, got a database error
  until the admin applied `add_blind_navigation`, because the reset also cleared the new ships column `dev_surveyprobe`. The
  reset now leaves that column out while it does not exist, and so does the admin ship editor. Buying or launching a survey
  probe is refused with a clear note instead of a database error. Devices and the port's device list show the probe as
  unavailable ("Survey probes need the database update `add_blind_navigation`"), and the API answers `UPDATE_NEEDED` (409) from
  `POST /api/v1/game/devices/buy` and `POST /api/v1/game/devices/survey`. Once the update is applied everything works as before.
  The logic is in `src/Core/Database.php` (`hasColumn`), `src/Services/DeviceService.php` (`updateNeeded`),
  `src/Services/IronmanService.php`, `src/Controllers/AuthController.php` and `src/Controllers/ApiAuthController.php`.

## [3.1.0] - 2026-12-16

A feature release: Blind Navigation and survey probes, the hazard summary and explored-sector record, exploration
skill points, the daily newspaper and Courier interviews with NPCs, the Deep Space page style, full-width pages, Admin ->
Images and safer database updates.

Upgrading from 3.0.2 (or 3.0.1 or 3.0.0) takes the usual file copy, then Admin -> Database, where the two pending updates
are applied in this order: `add_explored_sectors` (#92: the table `ship_explored_sectors` and the ships column
`hide_hazard_summary`) and `add_blind_navigation` (#79: the ships column `dev_surveyprobe`). Both are safe to run again.
Nothing else in this release changes the database; the new settings under `database`, `news`, `ui`, `art`, `starbase`,
`devices` and `modifiers` in `config/config.php` all have defaults, so `config/local.php` needs no edit. Until the two
updates are applied the hazard summary stays empty and exploration points are not awarded, and buying a survey probe or
starting over after a ship is destroyed fails (it needs `add_blind_navigation`), so apply both right after the update.
Upgrading from 2.2.0 starts with [Upgrading from 2.2.0 to 3.0.0](INSTALL.md#upgrading-from-220-to-300); the 3.1.0 updates
are then listed with the others and apply in one go.

### Added

- **Blind Navigation and survey probes (#79).** This is a new universe modifier for rounds where you chart the galaxy yourself,
  built on the explored-sector record of #92. It is off by default and is switched on like the other modifiers (the **Blind
  Navigation** tick box on Admin -> Universe, or `--blind-navigation` on the command line). While it is on, it affects player
  ships only (NPCs and their decisions are not affected). The galaxy map shows only what you have charted. Your own sector,
  sectors you visited and sectors a survey probe revealed show normally, a sector seen only by a long-range scan shows that it
  exists and how many links leave it, and every other sector is a dim, unnamed dot with no port, starbase or links (a search for
  it says it is uncharted). Links are drawn only out of sectors you have charted. The long-range scan reaches one jump less
  (never below 1; `modifiers.blind_navigation.scan_range_penalty`) and shows no port, starbase or Federation details for
  sectors you have not charted (and does not add them to Known Ports), though it still records what it saw. The course plotter
  and autopilot (`/navigation`, `GET /api/v1/game/navigation/plot/:sector`, `.../go/:sector`) use only the warp links you know,
  so a course never reveals the way through sectors you have not seen. If you know no route they say so (`NO_KNOWN_ROUTE`) and
  suggest exploring or a survey probe. A direct warp link out of your sector, and realspace jumps by sector number, always
  work. The round rule is listed on the Round page and noticed on Main, the galaxy map, the Navigation Computer, the long-range
  scan and Devices, and `GET /api/v1/game/navigation/plot/:sector` and `POST /api/v1/game/scan/long-range` carry `blind: true`.
  Survey probes are sold at starbases in every round (25,000 credits, up to 10 carried; `starbase.survey_probe_price` and
  `devices.max_survey_probes`, also on Admin -> Settings). Launched from Devices (`POST /devices/survey`, or
  `POST /api/v1/game/devices/survey {sector}`), a probe charts every sector within 3 jumps (`devices.survey_probe_range`) of a
  sector you know (in a Blind Navigation round: your own, or one you visited, scanned or surveyed; otherwise any). Each is saved
  as a full snapshot (defences, whose they are, where the links go), recorded as seen from a distance and never as a visit, so
  it counts for no visit credit and a visited sector is never downgraded; the ports found become known ports. This needs the
  update `add_blind_navigation` (Admin -> Database -> Apply; it adds the ships column `dev_surveyprobe`), and the survey record
  needs `add_explored_sectors` from #92 below. The logic is in `src/Services/BlindNavigation.php`,
  `src/Services/ExploredSectors.php` (`recordSurvey`) and `src/Services/DeviceService.php` (`launchSurvey`).
- **Exploration skill points (#207).** You earn 1 skill point for every 100 different sectors your ship has visited, and the
  **Skills** page lists it again under "How to Earn Skill Points" (the number comes from the same setting the game uses). A
  sector counts once however often you return, and a sector you only saw on a long-range scan or a survey probe counts when you
  first go there. Ships start from the visited sectors already in their explored-sector record. Because it uses that record, it
  needs the update `add_explored_sectors` (see #92 below), and until that is applied no points are awarded. The logic is in
  `src/Services/ExploredSectors.php`.
- **Hazard summary before a jump (#92).** Before you commit to a move, a short "Known hazards" banner tells you what you already
  know about the sector ahead: mines and sector fighters that are not yours or your team's (how many, and whose), a dead end or
  a one-way exit (a sector you can enter but not leave the way you came), Federation space, and the round's contested sector. It
  shows on Main (for the sectors linked from yours, only those with something to warn about) and on the Navigation Computer
  (every sector on the plotted course, and the destination's Federation note; also for a realspace jump), and the API course
  preview `GET /api/v1/game/navigation/plot/:sector` (and the realspace quote) gains a `hazards` field. It only uses what your
  ship has seen itself, never live data. Each note says "As of 3h ago", a sector you have never seen says nothing, and a
  long-range scan shows only that defences are there, not what or whose. A sector's exits are known only once you have been
  there or a survey probe has charted it (#79). **Status** has a "Hazard summary" switch to hide it
  (`POST /api/v1/game/settings/hazard-summary`; `GET /api/v1/game/status` has `hazard_summary`). Behind it sits the
  explored-sector record, which adds the table `ship_explored_sectors`. It holds one row per ship and sector it has visited (a
  jump or a scan of its own sector) or seen from afar (a long-range scan or a survey probe), with when it first and last saw the
  sector and a snapshot of the defences (mines, fighters, owners) and exits it saw. It is the base that Blind Navigation (#79)
  and the exploration skill points (#207) build on, and NPCs keep no such memory. This needs the update `add_explored_sectors`
  (Admin -> Database -> Apply; it also adds the column behind the Hide switch). Until it is applied nothing breaks, and the
  summary just stays empty. The logic is in `src/Services/ExploredSectors.php` and `src/Services/HazardSummary.php`.
- **The Courier interviews NPCs too (#227).** The Galactic Courier now asks the NPCs in a big event the same questions it asks
  players (the same pools in `config/courier_questions.json`). An NPC answers at once, so its quote runs in the same story
  without the reply window and no message is sent. Every NPC has a written answer: `config/courier_npc_answers.json` holds a
  pool per kind of NPC (Xenobe Raiders sneer in the hive's voice, Federation Police sound official, Merchant Guild traders talk
  business, Free Captains are cheerful) and per side of the story (it won, it lost, it was named Wanted), with a default pool.
  An NPC that is run by the LLM worker writes its own short answer to the actual question instead. It uses the NPC's own model
  (else the default model), the OpenRouter key, LLM control and the budgets from Admin -> NPCs -> Global, is held to
  `news.quote_max_words` like a player quote, is filtered the same way, and is logged under the NPC in `npc_action_log`. When LLM
  control is off, the key or a model is missing, the budget is spent, the call fails or the answer is not fit to print, the
  written answer is used. Players are asked first and take the places of `news.interview_max_participants` before any NPC, and
  an NPC's quote follows the players' quotes. An NPC's quote is marked in the story with "(NPC)" after its name, and the news
  page draws it as a small tag in both page styles (`.news-npc` in `space.css` and `deep-space.css`). The Courier's own ship is
  never interviewed. The new settings live in `config/local.php` under `news` (no environment variable): `interview_npcs`
  (default `true`; `false` asks players only, as before), `npc_ai_answers` (default `true`) and `npc_ai_timeout` (seconds to wait
  for the model, default 15). There is no migration. The code is in `NewsService::startInterviews()`,
  `src/NpcAgent/NpcInterviewAnswerer.php` and `config/npc_prompts/interview.md`.
- **Plot course button on the Planets page (#222).** In the Planets table (`/planets`), each planet's sector has a **Plot
  course** button next to it that opens the course plotter (`/navigation?to=<sector>`) for that sector. A planet in your
  current sector shows "(here)" instead. The button uses the normal button style in both page styles.
- **Universe Time (#226).** The game has its own made-up calendar, the Galactic Standard Date (GSD). The page header shows
  "Universe Time · GSD D.FF" next to "BlackNova Traders" in both page styles (the real server date and time is the tooltip,
  "Galactic Standard Date · <date and time> server time"; on a phone only "GSD D.FF" shows). "GSD 37.73" is day 37 since the
  universe began, and .73 is hundredths of that day (each hundredth is 14.4 minutes). D counts from 1 (the first 24 hours are
  day 1), and FF is the hundredths of the current day (17:33 into a day is .73; cut, never rounded, so never .100). The start is
  the newest round's `started_at`, so a universe reset restarts the count. A universe built before rounds existed uses its
  oldest planet or ship, and with nothing at all the page still shows day 1. Something dated before the start shows as 1.00.
  There is no migration. The logic is in `src/Services/UniverseClock.php`, looked up once per request.
- **Deep Space page style (#167).** This is a second look for every page, switched on for the whole game in Admin -> Settings ->
  Look (`ui.deep_space`, off by default). It has a dark see-through panel over a blue nebula, a sidebar menu in groups with the
  current page marked and the unread-messages badge, the captain's sector, turns and credits in the top bar, and quieter cards,
  tables, buttons and forms. On phones the sidebar folds behind a Menu button. The classic style is unchanged.
- **Full-width pages (#165).** Every page now fills the browser window instead of a 1200-pixel column, in both styles. News
  stories and messages keep a comfortable line length, the galaxy map is taller with a wider side panel on big screens, and the
  sector art stays a sensible size. Admins who prefer a narrower page set a cap in pixels in Admin -> Settings -> Look
  (`ui.max_width`, 0 = full width; 1200 is the old look). The stylesheet links now carry the file's version, so a cache such as
  Cloudflare serves a changed stylesheet straight away instead of the old copy.
- **Deep Space background (#175).** The Deep Space style has its own page background, `public/assets/art/background.webp` (the
  nebula shows until that file exists). Its link carries the file's version, so a replaced background shows at once.
- **New artwork (#175).** The game has newly generated pictures for the six ship classes, the orbital station, the planet and the sector
  nebula, plus the new Deep Space background. `docs/ARTWORK.md` lists the files and sizes.
- **Starbase picture (#176).** A sector with a starbase, and its port, show their own newly generated picture,
  `station-base.webp`, while other trading ports and the contested sector keep the station.
- **Pirate, Federation, NPC and player planets (#188).** A planet held by a pirate (Xenobe), by the Federation police, by an NPC
  of the guild or the free captains, or by a player (outlaws too) now has its own newly generated picture, `planet-pirate.webp`,
  `planet-federation.webp`, `planet-npc.webp` and `planet-player.webp`. It shows on the planet page, on the management page of a
  player colony and in the sector scene. Unclaimed planets keep the terran planet. A sector scene with mixed owners shows the
  most notable one: pirate, then Federation, then NPC, then player. If a picture file is missing the terran picture shows, and a
  file added later is used straight away, with its version in the link.
- **Admin -> Images (#166).** This admin page replaces the game's pictures with your own, without a shell or a file manager.
  There are fifteen slots: the six ship classes, the orbital station, the starbase, the five planet pictures (terran, pirate,
  Federation, NPC, player), the sector nebula and the Deep Space background. Each slot shows its current picture, its name, the
  size to aim for, whether it is the original or your upload, an Upload form and a **Restore original** button. The shipped
  files in `public/assets/art/` are never overwritten. An upload is accepted as PNG, JPEG or WebP by its content (not its name or
  the browser's claim), up to 8 MB and 4096 pixels or 12 megapixels, and must have the slot's shape (nearly square for ships,
  stations and planets; wide for the nebula and the background). The server re-encodes it to WebP with GD (Imagick when GD
  cannot write WebP), keeping transparency and scaling it down to the slot's largest size, so nothing else can ride along in the
  file. A server that can do neither says so on the page and switches uploads off. Uploads live in `storage/art/` (`art.dir`, or
  `ART_DIR`), which updates leave alone like `config/local.php`, and are served by the game as `/art/<slot>.webp?v=<time>` with
  cache headers. A missing or damaged upload falls back to the shipped picture. Uploads and restores are written to the server
  log like other admin edits. The docs are `docs/ADMIN_GUIDE.md` and `docs/ARTWORK.md`.

### Changed

- **Courier interview questions vary (#225).** The Galactic Courier no longer asks the same question every time. Each kind of
  event and role (a ship destroyed, a planet captured, a bounty claimed, a Wanted notice, and the fallback) has a pool of seven
  questions in the voice of a lively reporter, from motive and regrets to what comes next and a message for the other side. One
  is picked at random per interview request, and each names the captain and, where it fits, the other party and the sector. The
  pools live in `config/courier_questions.json`. Replies are quoted exactly as before.
- **Galactic News dates and lead (#226).** Each story's date line shows its Galactic Standard Date ("GSD 37.73", with the real
  server date and time on hover) instead of "date (server time)", and the times in the section lists are GSDs too. The lead
  story no longer starts with an icon, though the section lists keep theirs. The newspaper masthead no longer shows the calendar
  date; under "Galactic Courier" it only says how many happenings the day had ("11 happenings"). The drop cap is only used when
  the lead text starts with a letter, so "[Xenobe] ..." no longer shows a huge "[X".
- **Galactic News as a daily newspaper (#184).** `/news`, signed in or not, is now one day's paper, laid out like a daily
  newspaper. The masthead is the big serif *Galactic Courier* with a small-caps count line ("31 happenings", no calendar date,
  see #226 above) and an edition label (today's, yesterday's or a back edition). Under it, a strip between two thin rules shows
  the round and its day on the left ("Round 3, Standard · Day 5") and a tally of the day by kind on the right ("2 ships
  destroyed · 1 planet captured · 3 milestones", numbers highlighted, only the kinds that happened). The lead story is centred
  under the strip, with its standfirst in the quote colour, the byline and a drop cap. It is the newest Courier story, unless a
  captured planet, a destroyed ship or a galaxy event is newer, and then that event. Below, the sections run in three columns
  separated by thin rules (one column on a phone), each with a serif heading and a small note. The Front Page holds Courier
  stories, retractions, captured planets, galaxy events, round reports and announcements. Obituaries lists every destroyed ship,
  and a long section goes on in the next column as "Obituaries (cont'd)". The Honours Board has trade, player and team
  milestones, and the Federation Bulletin has wanted notices, mismatch rulings and the end of newbie protection. Each item in
  the sections starts with an icon (an x for a death, a star for a big story, a caret for a milestone, an exclamation mark for a
  Federation notice), names are highlighted and Courier text is in the quote colour. A ship destroyed several times in the day is
  one line ("Rook was destroyed 3 times this day, by Ana, Vex and Zed.") with the single stories under "the gory details", and a
  captain who took several planets is one line too. "Previous news" and "Newer news" at the bottom walk the days
  (`/news?day=N`, where 0 or no value is today, a bad value is today and a huge one is capped at 3,650). They skip days with no
  news, and a day without news still shows the masthead and the links. The filters (From the Courier, Wire reports, Combat,
  Milestones, Events, Federation) sit under the paper and keep the day. Bylines and byline-free retractions are kept, and story
  dates are GSDs with the server time on hover (see #226). The paper sits on the panel and colours of the Deep Space style. The
  front page (`/`) gets a small "From the Courier" box with the latest three Courier headlines. The page's inline styles moved
  into `space.css` and `deep-space.css`.
- **Player editor width (#185).** On Admin -> Players -> Edit Player, every section (the player form, Ship, Password reset and
  Ban) now fills the page's column, following the page width or the cap set in Admin -> Settings -> Look, in both styles,
  instead of sitting in an 800-pixel strip. The player form flows into up to three columns (the details table moved in beside
  Player Information and Resources), and the ship fields into as many as fit. Inputs, the reset link and the buttons keep a
  sensible width, and on a phone everything stacks in one column.
- **Announcement lengths (#187).** Admin -> Announcements now offers 2 hours and 12 hours in the "Show for" list, so it runs
  "Until I end it", 1 hour, 2 hours, 6 hours, 12 hours, then 1, 3 and 7 days. One day stays the default.
- **Deep Space footer (#190).** In the Deep Space style the page footer is now centred and its Admin link is red, as in the
  classic style, instead of left-aligned and grey. The classic style is unchanged.
- **Universe page: Danger zone heading (#186).** The "Danger zone: reset the universe" heading on Admin -> Universe is now
  page-heading sized (26px, 21px on phones) with a warning mark, in both styles, and keeps its red.

### Fixed

- **"New map, keep the players" forgets the old explored sectors (#241).** The Admin -> Universe reset that keeps the players now
  also clears every ship's explored-sector record (`ship_explored_sectors`, from #92). Before, ships kept their record of the old
  map's sector numbers, so the hazard summary warned about the old map, a Blind Navigation round treated those sectors as
  charted, and old visits counted toward exploration skill points. The logic is in `src/Services/UniverseGenerator.php`.
- **Admin player editor says when an edit is not saved (#215).** On Admin -> Players -> Edit, some edits failed without a word.
  The browser's own checks (`required`, `min`, `max`, `step`, email format) stopped the form with a hint that was easy to miss,
  and the server then clamped what got through: a blank or non-numeric Credits, Turns or Score was saved as 0, a negative number
  became 0, and a number over the limit was cut to the limit. A save that changed nothing said "Player updated successfully". An
  edit sent after the admin session had ended, or with an expired form, went to the sign-in page or the player list with no
  explanation ("Invalid request" at best). Editing a player that had been deleted said it worked, a database error showed a
  blank error page, and any unknown field in the post was dropped silently. Both forms now skip the browser's checks
  (`novalidate`) so the server is the one source of truth, and every refusal puts a red message at the top of the edit page
  naming what was not saved and why (for example "Player not saved. Credits: must be between 0 and 9,223,372,036,854,775,807.
  Nothing was changed, and what you typed is still in the form."). What you typed stays in the form. A save with nothing
  different says "Player unchanged" or "Ship unchanged", an ended session says so on the sign-in page, and the Ship form no
  longer jumps down to `#ship`, which hid the message at the top.
- **Migrations no longer hang on a locked table (#232).** Applying a migration on Admin -> Database could run until PHP's
  30-second limit killed the request ("Maximum execution time of 30 seconds exceeded" in `Migrator.php`). That happened when
  another database connection held a lock on a table the migration changes (for example an `ALTER TABLE ships` behind a
  transaction left open), and while it waited it also held up every other query on that table. Each migration now gives up
  after `database.migration_lock_timeout` seconds (default 10) and is rolled back with nothing changed, and it is stopped after
  `database.migration_statement_timeout` seconds (default 120) at most. Both can be set under `database` in `config/local.php`.
  The error names the connections that were in the way, and Admin -> Database has a new "Open transactions" section (shown only
  when a connection has had a transaction open for over 5 seconds) with an **End connection** button for each, so no shell is
  needed. Applying migrations now also allows up to 300 seconds for the request.
- **Galactic News columns (#228).** On a busy day the news page could fill only two of its three columns and leave the third
  empty while one column ran long (a long Front Page followed by the obituaries, honours and Federation notices). The sections
  are now laid out by finding the shortest column height that fits the whole paper in three columns. A section stays in one
  piece when it fits, a long one carries on in the next column ("cont'd"), and no column is left empty or much taller than the
  others. A quiet day still stays in one column.
- **Moving fighters between ship and planet (#223).** The Transfer button for fighters on the planet management page printed a
  PHP warning ("Undefined array key fighters") and "headers already sent", and moved nothing. The page and the API read a ship
  column that does not exist, so both now use the ship's fighter count, and the page uses the same transfer rules as the API (an
  amount of 0 is now refused with "Amount must be positive"). A ship also takes only as many fighters off a planet as its
  computer holds, the same limit as buying them at a starbase (`NO_FIGHTER_ROOM` in the API).
- **Backups page buttons (#189).** On Admin -> Backups the Download and Delete buttons are now the same size in both page styles
  and on phones. A link button and a form button used to differ in font, line height and minimum height. Every link button next
  to a form button now lines up, and the form around Delete no longer adds a box of its own.
- **Skills page colours (#182).** The Character Skills page set its colours in inline styles, so the Deep Space style showed
  flat grey cards with bright green titles, borders and numbers and a grey disabled button. The colours now live in classes.
  Deep Space uses its own see-through panels, lines, accent and text colours (green stays on the current bonus), and the
  disabled "Not Enough Points" button and the progress bar match the theme's other disabled buttons and bars. The classic style
  looks the same, and the header row now wraps on narrow phones.
- **Skills page: how to earn points (#204).** The How to Earn Skill Points list now says what the game gives: 3 points for each
  ship you destroy (it said 2-5), 3 for capturing a planet, 1 for every 50,000 credits a single trade is worth, and 1 each time
  a component reaches a level that is a multiple of 5. The Exploration line was taken off while nothing awarded points for
  exploring; it is back with #207 (Added above), now backed by the game. The numbers are read from the same constants the game
  awards with, so the page cannot drift from the rules.
- **One admin menu (#171).** Every admin page now shows the same menu, with the page you are on marked. Before, the Dashboard,
  Players, Teams, Universe, Logs and Statistics pages and the player and sector editors had their own shorter copies (Universe
  had no NPCs, News, Rumours, Protection or Events link), and the shared menu always marked NPCs. In the Deep Space style the
  admin menu is a sidebar, grouped like the game menu.
- **Sector scene pictures trimmed (#192, #194).** On top of the 3.0.2 fix, the ship, station, starbase and planet pictures are
  trimmed to the artwork, so each sits 4 pixels from the scene's edge, the same for every picture. Their links now carry the
  file version too, so a replaced picture shows at once behind a cache such as Cloudflare.

## [3.0.2] - 2026-12-14

A patch release of page fixes, with no database changes. Upgrading from 3.0.1 or 3.0.0 takes only the usual file copy, and
there is nothing to apply in Admin -> Database. Upgrading from 2.2.0 starts with [Upgrading from 2.2.0 to 3.0.0](INSTALL.md#upgrading-from-220-to-300).

### Fixed

- **PHP 8.5 notice on My Planets (#181).** The planet list no longer shows "Using null as an array offset is deprecated" when no
  filter is chosen.
- **Ports in the sector scene (#193).** A sector with a port now shows the station; before, it showed a planet or nothing.
- **Sector scene art cut off (#192, #194).** The ship was cut off at the bottom of the scene at the top of the sector page, and
  the station or planet at the top. They now sit inside the scene, 6 pixels from its edge, at every screen width.
- **Port and planet banners cut off the picture (#179).** The station or planet in the banner at the top of the port and planet
  pages now shows whole, at every screen width.
- **Upgrades page buttons (#178).** The Downgrade button no longer sticks out of its card. When a card is too narrow for both,
  the Upgrade and Downgrade orders each take their own line.
- **Skills page hint list (#183).** The How to Earn Skill Points bullets no longer touch the box's edge, and the list has the
  same left space as the port's Trade Formula list.
- **Port and planet banner tint (#198).** The banner on the port and planet pages now has its sector's tint, the same as the
  sector scene, instead of always amber (port) or teal (planet). Each sector keeps its own tint.
- **NPC rules on contraband.** The rules the LLM NPCs read no longer say that carrying Void Relics into FedSpace makes you
  Wanted. Federation scans find it by chance, and then it is confiscated and you are fined; only fleeing customs makes you
  Wanted.
- **Docs.** The settings count (73 in 12 groups), the NPC Controls page name, the PostgreSQL version in a test example, where
  the station and planet pictures appear, and the CI triggers are corrected. INSTALL and VERSIONING explain patch releases:
  they have no database updates, and a patch release is made while `dev` holds features.

## [3.0.1] - 2026-12-11

A documentation-only release with no code or database changes. Upgrading from 3.0.0 takes only the usual file copy, and there
is nothing to apply in Admin -> Database. Upgrading from 2.2.0 starts with [Upgrading from 2.2.0 to 3.0.0](INSTALL.md#upgrading-from-220-to-300).

### Changed

- **Credits (#135).** The README's License section has a Credits part naming the original BlackNova Traders authors (Ron
  Harwood, L. Patrick Smallwood and the BNT development team, 2000-2005) and David Rowlands (upperdarkness), whose modernized
  edition this project was forked from. The feature comparison doc says the same.

## [3.0.0] - 2026-12-11

Upgrading from 2.2.0 starts with [Upgrading from 2.2.0 to 3.0.0](INSTALL.md#upgrading-from-220-to-300). The upgrade needs PHP
8.4 and PostgreSQL 16 and applies seven database updates (Admin -> Database), and it sells back ship levels above the new class
limits.

### Breaking

- **PHP 8.4 and PostgreSQL 16 are now the minimums** (they were PHP 8.1 and PostgreSQL 12). The game refuses to start on an
  older PHP, setup and Admin -> Database refuse to install or migrate on an older PostgreSQL and say why, and Admin -> Database
  shows both versions. Upgrade PHP and the database server before installing this version, and follow
  [Upgrading from 2.2.0 to 3.0.0](INSTALL.md#upgrading-from-220-to-300) (#124). The automatic checks and the full test suite now
  run on PHP 8.4, 8.5 and 8.6, with the tests against PostgreSQL 16. (#108)

### Added

- **Best routes from the prices you saw.** The Trade Routes page ranks two-port loops by credits per turn: what one round trip
  with your holds earns at the prices your ship saved when it docked or traded at each port, divided by the warp turns out and
  back, with the age of the prices and a **Create route** button. Ports you have only seen from a distance are left out, and so
  are prices older than `known_ports.stale_hours`. The admin switch is `trade_routes.ranking` (on by default), and the ranking
  is always off in Sudden Death / Ironman rounds, with a rule notice. The API call is `GET /api/v1/game/traderoutes/ranking`.
  (#89)
- **Saved upgrade target.** Each component card on the Upgrades page has a **Save for level** box. Pick the level you are saving
  for, and the Upgrades and main pages show what it costs from where you are (with your Engineering discount and the starbase's
  alignment prices), your credits and the credits still needed, or that you can buy it now. A ship has one target, which clears
  itself once the component reaches it, and **Clear target** removes it. The API has `GET` and `POST /api/v1/game/upgrade-target`,
  and `upgrade_target` in `GET /api/v1/game/status`. The migration is `add_upgrade_target`. (#94)
- **A warning before your turns are full.** New turns stop at the most a ship can bank, so a captain who was away lost them
  without a word. The main and Status pages now show a notice once stored turns reach 90% of the cap ("Turns are nearly full:
  2,300 of 2,500, full in about 3 h") and a red one at the cap ("new turns are being lost"), and the Turns box says how long
  until full. A **Turns-full reminder** on the Status page (off by default) sends one inbox message each time the bank fills. The
  share is `game.turn_warning_pct` (Admin -> Settings -> Turns). The API gains a `turns` block in `GET /api/v1/game/status` and
  `POST /api/v1/game/settings/turn-reminder`. The migration is `add_turn_reminder`. (#91)
- **Known ports, with how old the prices are.** Each ship now remembers the prices and stock it saw at a port when it last
  docked there or traded, and when. **Ports** in the menu lists every port your ship has seen with those prices and their age
  ("14m ago"), and ports seen only from a distance show "never docked". The long-range scan, the galaxy map and the trade routes
  page show how old your prices are for each port, and the port in your own sector is marked live. Prices older than
  `known_ports.stale_hours` (24 by default, in config/local.php) are greyed out. The API has `GET /api/v1/game/known-ports`, and
  the long-range scan gives `prices_seen_at` per sector. NPC captains see the same ages. The migration is `add_port_snapshots`.
  (#88)
- **Ship class limits and two new classes.** Each ship class now has its own highest level per component instead of 50 for
  everyone: 50 where the class is strong, and 35-45 on its weak spots (a Scout's hull and armour stop at 35, a Warship's cloak at
  35, a Balanced ship at 45 on everything). The Upgrades page shows each limit ("12 of 35"), buying past it is refused
  (`MAX_LEVEL`, with the class's limit), and the admin can change any number under `ship_types.caps` in config/local.php. Levels
  already above a limit are sold back at the usual half refund by the scheduler, and the captain gets a message saying what was
  sold. A refit into a class with lower limits sells the extra levels back as part of the refit (the refit section shows what
  and for how much). There are two new classes. The Phantom is built for stealth: its cloak counts 5 levels higher against
  sensors, for long-range scans, escaping attacks and contraband scans, and it has 80% holds, is weak in a fight and is a little
  faster. The Seeker is built for detection: its sensors count 5 levels higher against cloaks. The migration `add_ship_classes`
  allows the two new types. (#84) Both have their own ship pictures on the main and status pages. (#117)
- **Wreck Fields modifier.** This is salvage in any round, set as a new universe modifier on Admin -> Universe. Every destroyed
  ship (NPCs too) leaves a wreck where it died, holding a share of its cargo plus that share of what its upgrades and devices
  cost, as credits (35% by default). Its captain keeps their credits, as in any normal round. The ship that destroyed it has the
  first claim (30 minutes by default), and then anyone in the sector may scoop it for a turn from the Salvage list on the main
  page or with `POST /api/v1/salvage/{id}/claim`. Wrecks last 48 hours by default, and the three numbers are set per round. With
  Sudden Death / Ironman also on, Ironman's own salvage settings apply. Combat shows the rule. On the command line the options
  are `--wreck-fields`, `--wreck-percent=N`, `--wreck-claim-minutes=N` and `--wreck-hours=N`. (#77)
- **Fuel-Starved modifier.** This new universe modifier on Admin -> Universe makes every warp jump burn energy from the hold (10
  by default), and a realspace jump burns that much for every turn it costs, so captains carry fuel and refuel at ports that sell
  energy. A ship without enough energy is never stranded: it drifts, and the jump costs three times the turns (the admin sets
  both numbers). Fuel scoops gather nothing and are not sold that round. Trade routes and NPC traders keep a fuel reserve of 20
  jumps, topping it up at energy ports and never selling it. Main, Port and Devices show the rule, and moves report `fuel_burned`
  and `drifting` in the API. On the command line the options are `--fuel-starved`, `--energy-per-jump=N` and
  `--drift-multiplier=N`. (#83)
- **The round's rules where they matter.** A page affected by the round's mode or modifiers shows the rule at the top. Examples
  are the Cold War ceasefire or Xenobe Swarm's no-fighting rule on Combat and Defenses, Sudden Death / Ironman's rules on Combat
  and Devices, higher upgrade prices on Upgrades, Pirate Havens' Infamy rules on Port and Combat, the Smuggling scan odds on
  Devices and Scarcity on Port. Main warns a captain standing in Citadel Control's contested sector, and tells a smuggler which
  linked sectors are scanned and at what odds. The Round page, linked from the front page, lists every rule this round and where
  it is shown, and `GET /api/v1/game/round` returns them as `rules`. (#95)
- **Planet triage table.** The Planets page has a **Planet Triage** table showing every planet you own with its sector,
  colonists, production per tick, stock of each commodity, credits, fighters, torpedoes, base, how full its fullest store is and
  when it was last attacked. Click a heading to sort. The checks along the top show only the planets with idle production (part
  of the mix goes to a full store), storage nearly full (95% or more, credits against the credit limit), starving colonists, no
  fighters or torpedoes, no base, or an attack in the last 24 hours, with a count for each. Planets your teammates share with
  the team are listed separately. The API call is `GET /api/v1/game/planets` with `filter`, `sort` and `dir`. (#93)
- **Scarcity modifier.** This new universe modifier on Admin -> Universe makes ports restock more slowly (50% of the normal rate
  by default) and lets each port trade only so many units this round, bought and sold together. Each port draws its limit at
  random between two numbers the admin sets (200,000-800,000 units by default), weighted by its zone: Federation space half, the
  Free Trade Zone three quarters, the War Zone one and a half. A trade larger than what is left is refused (`PORT_QUOTA`), and
  the port page shows what is left. Sell all and refill, trade routes and NPC traders stay within the limits, and NPC traders
  skip ports that have reached theirs. The migration `add_scarcity` adds `universe.trade_quota` and `trade_used`, and on the
  command line the option is `--scarcity`. (#76)
- **Sell all and refill at ports.** The port page has a **Sell All and Refill** box: one order that sells everything the port
  buys and fills the empty holds with what it sells, at the normal prices and rules (Trading skill, alignment prices, port
  stock). It shows each sale, the purchase and the profit before you confirm, and runs all or nothing. If prices, stock or your
  cargo change before you confirm, it is refused so you can check the new numbers. "What to keep" sets an amount of each
  commodity to leave in the holds (all your energy by default), and at a Super-Port you pick what to refill with. The API has
  `GET` and `POST /api/v1/game/port/refill`. (#90)
- **Ship refit at starbases.** The Upgrades page has a **Refit: Change Ship Type** section. At a starbase the shipyard rebuilds
  your ship as another ship type (Scout, Merchant, Warship, Balanced, Phantom or Seeker) for 100,000 credits plus 10,000 per
  total ship level, at the starbase's alignment prices. Component levels, cargo and devices stay, your cargo must fit the new
  holds, and a ship can be refitted once every 24 hours. Each option shows its holds, turn cost, damage and defence, and why it
  cannot be bought yet. Admin -> Settings -> Starbase prices sets the price, the price per level and the wait (0 = none). The
  API has `GET` and `POST /api/v1/game/refit`. (#75)
- **Approve rumour lines in bulk.** Admin -> Rumours has a checkbox on every flavour line (and one in the header to tick them
  all) with **Approve selected** and **Retire selected**, plus **Approve all pending (N)**. That button approves only the
  pending lines the page showed, so a line the Courier submits while you read is not approved unseen. Retired lines cannot be
  approved back, and retiring asks first.
- **Buy and sell several upgrade levels at once.** Each component on the Upgrades page has a level box next to **Upgrade** and
  **Downgrade**, like the amount box for commodities (up to 100 levels per order). Each level costs what it would on its own,
  the order is all or nothing ("you can afford N" when it is too much), every fifth level reached still earns a skill point, and
  the card shows how many levels you can afford. The API takes the same as `POST /api/v1/game/upgrade/:component` with
  `{"levels": N}`.
- **Edit a player's ship.** Admin -> Players -> Edit has a **Ship** section for the ship's name, type, sector, component levels,
  cargo, fighters, torpedoes, armour points and devices. Every value is checked before anything is saved, including that the
  cargo and weapons fit the ship at its new levels. Fighters and energy moved there from the player form, which let them go past
  what the ship holds.
- **Unread messages stand out.** While a player has unread messages, the menu's **Messages** link glows red with the number
  unread (a steady glow for players who ask for reduced motion), so Courier notices such as a tow are not missed.
- **Upgrade test from 2.2.0.** The test suite builds a 2.2.0 database with a player on it, applies every update since and checks
  that the result matches a fresh install, column for column. (#123)

### Changed

- **NPC agents trade from what they saw.** `find_trade` (`GET /api/v1/agent/trades`) now ranks only ports the NPC docked at,
  from the prices it saved there, like the players' route ranking, instead of live prices for every port it had seen. It
  follows `trade_routes.ranking` and is off in Sudden Death / Ironman rounds. An agent's observation of a port sector saves its
  prices, as the port page does for a player. (#89)
- **Ship limits.** No component goes past level 50 (each class's own limit, 35-50, is under Added). The Upgrades page shows the
  limit, and the API answers `MAX_LEVEL` with the limit in `error.details.max_level`. Emergency warp drives and mine deflectors,
  which had no limit, stop at 2,147,483,647, the most the database holds, and so do fighters, torpedoes and armour points on a
  ship whose capacity is higher.

### Fixed

- **Planets in Sector 1.** Sector 1 never holds a planet now, in any game mode. Creating a universe could put random planets
  there, the admin sector editor could add one, and a genesis torpedo worked there in Citadel Control rounds. All three are
  refused, and the database itself rejects a planet in sector 1 (`chk_planet_not_sector_1`). The `fix_no_planets_in_sector_1`
  migration (Admin -> Database) moves any planet already there to a random sector outside Federation space and starbases,
  together with any ship landed on it. In Citadel Control, sector 1 is now held by the captain with the most sector fighters
  there. (#71)
- **Fighters and torpedoes past the ship's capacity.** A starbase sold any number of them. It now sells only what the computer
  and torpedo launchers hold, shows "Your Stock: N of M", and greys out the button when the ship is full.
- **Buying into full holds.** The port's commodity **Buy** and **Load Colonists** buttons are greyed out when the cargo holds
  are full (the server already refused the order).
- **Towed out of Sector 1 without a word.** A ship whose hull is above `starbase.max_hull_level` is towed to a neighbouring
  sector every few minutes. The player now gets an inbox message saying where it went and why, instead of finding their ship
  somewhere else.
- **Upgrade prices on the Upgrades page.** The page showed list prices, while buying took off the Engineering discount and
  applied the starbase's alignment prices. It now shows what you will actually pay. Two clicks at once can no longer both spend
  the same credits on an upgrade or sell the same level twice.

### Security

Fixes from the security review of everything changed since 2.2.0 (#125). It found no SQL injection, cross-site scripting,
missing CSRF check or access to another player's data; these are the gameplay and robustness holes it did find.

- **One kill, one payout.** Two attacks landing on the same ship at the same moment could both destroy it, paying the kill
  credits and bounty twice and, with Wreck Fields on, dropping two wrecks. A ship is now destroyed once, and the second attack is
  told someone else got there first.
- **Selling levels out from under the cargo.** Selling hull, power, computer, torpedo launcher or armour levels, and refitting to
  a class with lower limits, are refused while the ship carries more cargo, energy, fighters, torpedoes or armour points than the
  lower levels hold. The class-limit trim, which cannot ask first, removes what the lower levels cannot hold and says so in its
  message.
- **Settings that could break the economy.** `alignment.starbase_paragon_discount_pct` is capped at 15%, so buying levels and
  selling them back can never make money, and `trade_routes.ranking_max_ports` is capped at 500.
- **Admin edits.** The player editor checks the name (1-50 characters), email address and that neither is taken, and keeps
  credits, turns and score within their columns. Every saved change to a player or ship is written to the PHP error log with
  the old and new values (email addresses are not logged).
- **Bad form fields.** The Upgrades forms answer an unexpected field (a list instead of text) with an error instead of a server
  error, and send a signed-out ship back to the start page.

## [2.2.0] - 2026-12-08

### Added

- **Branches for releases.** Work happens on `dev` (`feature/...` branches merge into it), and `main` only gets releases.
  `docs/VERSIONING.md` now spells out the Semantic Versioning rules: what counts as the public API, and which number goes up for
  which change.
- **Release packages.** `php scripts/build_release.php --ref=v2.1.0` builds `bnt-enhanced-<version>.zip` (and its `.sha256`) to
  attach to a release, so server admins download the game instead of cloning the repository. The zip holds the tagged commit's
  files in one `bnt-enhanced-<version>/` folder, without the developer-only files (`tests/`), with an `INSTALL.txt` on top.
  Building the same tag again gives the same zip. Release 2.1.0 has one attached. `docs/VERSIONING.md` and `docs/INSTALL.md`
  explain it.
- **Automatic checks.** Every push to `main` and `dev` and every pull request on GitHub runs `php -l` (PHP 8.1 and 8.4), JSON and
  JavaScript checks, PHPStan, the whole test suite against PostgreSQL, and a SonarQube Cloud scan (`.github/workflows/check.yml`,
  `docs/DEVELOPMENT.md`). Test coverage is not measured, so the scan leaves it out of its quality gate. None of it is in the
  release zip.

### Changed

- **No shell or environment variables needed.** `config/local.php` can now set any setting in `config/config.php` (environment
  variables still win when set), and the LLM worker runs from webcron. Admin -> NPCs -> Global takes the OpenRouter API key and
  the game's API address. The `llm_worker` task (cron runs only, never page loads) wakes the NPCs and lets the Courier write, and
  it issues and renews the NPC and Courier API tokens by itself, kept in `storage/npc_tokens.json`. Admin -> NPCs has a Spawn
  form, including LLM-controlled NPCs. `bin/npc-agent.php` and `scripts/npc_spawn.php` still work and read the same settings.
- **Change the admin password on the web.** Admin -> Settings -> Admin password asks for the current password and saves the new
  one in `config/local.php`, so `scripts/set_admin_password.php` is no longer the only way after the installer has deleted
  itself.
- **Main returns you to your port or planet.** After you enter a port, **Main** brings you back to it until you press **Exit
  Port** or move away, and while you are landed on a planet, **Main** brings you back to the planet until you press **Leave
  Planet**. Main used to launch your ship from the planet, which also gave up a landed ship's cover from attack. A landed player
  on an unclaimed planet now gets a **Leave Planet** button too.
- **The Galactic News is public.** Like the rankings, `/news` can now be read without signing in; it used to send visitors back
  to the front page. It shows the same published stories (nothing waiting for review), with its filters. The front page links to
  it next to "View Rankings", and signed-in players still get the game menu on it.

### Security

- **Mail over TLS 1.2 or newer only.** Encrypted SMTP (`mail.encryption` `tls` or `ssl`) now refuses TLS 1.0 and 1.1 and always
  checks the mail server's certificate. A mail server that only speaks the old versions can no longer send the game's emails.
  Found by SonarQube Cloud.
- **`public/router.php` does nothing outside PHP's built-in server.** On Apache or nginx it was reachable as `/router.php` and
  picked the script to run from the request path (limited to `index.php` files in `public/`). It now answers 404 there, and
  under the built-in server only runs the installer's own script from a fixed list. Found by SonarQube Cloud.
- **No redirect to other sites after retrieving defences.** The Retrieve button sent you to `/` plus a form value, so a crafted
  value such as `/evil.example` could send a player to another site. It now only returns to the combat or defences page. Found
  by SonarQube Cloud.
- **Column names checked before they reach the SQL.** The shared insert and update helpers refuse any column name that is not a
  plain identifier. Every caller already passed fixed names, and this keeps it that way.

### Fixed

- **Form fields have labels screen readers can read.** Every field on every page is tied to its label, or has a name of its own
  where it has no visible label ("Ore amount", "Credits to deposit"). Detail tables mark their label column as row headers, the
  galaxy map is announced as an interactive map, and pages no longer jump the cursor into a field on load (`autofocus`), which
  confused screen readers. Found by SonarQube Cloud.
- **Inline code in the in-game guide on PHP 8.1.** On PHP 8.1 the Help page showed `` `code` `` spans as blank gaps (PHP before
  8.2 refuses a regular expression with a NUL byte in it). Found by the new automatic checks, which run the tests on PHP 8.1.
- **Messages pages.** `/messages` and every other mail page failed with `column m.sender_id does not exist`, because the model
  used column names the `messages` table never had. It now reads the real columns, and sending from the web goes through the
  same code as the API, with the same rules (5,000 characters, the profanity filter, no destroyed ships,
  `api.player_message_limit_per_hour` messages an hour). The sender and the recipient each delete a message from their own list,
  and it is removed once both have. The migration is `add_message_deletes.sql` (Admin -> Database). Deleting a message from the
  inbox no longer goes to a missing `/messages/inbox` page.
- **The daily update check now runs on every server.** The `update_check` task was only registered for `bin/scheduler.php`, so a
  server run by webcron or page loads (such as Synology) never checked for a new release; only the dashboard's "Check now" did.
- **`bin/npc-agent.php` renews the NPC tokens.** While the long-running worker held its lock, the webcron task that renews the
  tokens stepped aside, and the worker itself never renewed them, so after 30 days every LLM NPC was refused. The worker now
  issues missing tokens and renews expiring ones when it starts and every hour, and no longer refuses to start without a token
  file.
- **The IGB loan limit uses your net worth.** It used the score, which is the square root of net worth, so almost everyone could
  only borrow 2,500 credits. The limit is now 25% of net worth (the score squared, as in BlackNova Traders), still counted as at
  least 10,000.
- **Colonists at a starbase with no trade port.** Such a starbase (sector 1) never got colonists back, so loading colonists there
  failed once its first few were taken. Its colonists now grow back like a port's.
- **Upgrades only at a starbase.** The Upgrades page bought and sold levels anywhere, while the API and the guides said
  starbases only. The page now shows the prices everywhere and trades only at a starbase, with its alignment prices.
- **`GET /api/v1/auth/me` checks bans.** It skipped the account-ban check and the rate limit that every other authenticated call
  has.
- **Documentation brought up to date.** The install, scheduler, admin, API, NPC and player guides now match the game:
  `config/local.php` for every setting, environment variables optional, the webcron LLM worker, the API's missing endpoints and
  error codes, and the rules for where you can fight. The optional systemd worker files could not work as shipped (a read-only
  `storage/`, a required environment file, a different token file) and are fixed.
- **LLM NPCs were refused by the API.** NPC tokens were only accepted from loopback or the server's own address, so when the
  worker's call reached the game through Cloudflare (or the host's loopback did not answer) every wake failed with "Invalid or
  expired API token". The worker now sends a worker key (`X-NPC-Worker-Key`, made once and kept in `npc_settings`), which the API
  accepts from any address, and a refused NPC call now says why.
- **The Courier can be given its token.** `php scripts/npc_spawn.php --rotate-tokens` only re-issued tokens for LLM-controlled
  NPCs, so the Courier (a scripted NPC) never got the token the content worker needs, and no stories were written. It now covers
  the Courier too, creating it first if the game has none. While the Journalist is on, Admin -> News lists anything that stops
  the stories being written: LLM control off, the worker not checking in, or no valid Courier token.
- **Indented bullet lists.** The Trade Formula box on the port page, and the list of failed runs on Admin -> Performance, had
  their bullets right against the edge of the box. They are indented like the game's other lists.
- **One source link in the footer.** The footer's "BlackNova Traders 2.2.0-dev" was a second link to the source code, next to
  "Source code". It is plain text now, and "Source code" still links to the repository.
- **Buying at a starbase with no trade port.** At a starbase in a sector without a trade port, such as Sector 1, buying
  fighters, torpedoes or special devices, or loading and unloading colonists, sent you back to the sector screen with "No port
  in this sector" and nothing changed hands. Those forms now check for a port the same way the port page does (a trade port or a
  starbase), so the purchases go through.
- **Readable links.** Links in page text (such as "Events" in the event notice and "Round details" on the main page) used the
  browser's default dark blue, purple once visited, which was hard to read on the dark panels. They are now the light blue the
  Player Guide already used (`#5dade2`, paler on hover), before and after a visit. Menus, buttons and links with their own
  colour are unchanged.

## [2.1.0] - 2026-12-08

The first release since 2.0.0: everything below, published as the GitHub release `v2.1.0`.

### Added

- **The version in the footer, and an update check.** The version is now set in one place, `src/Version.php`, and every page's
  footer shows it ("BlackNova Traders 2.1.0", linked to the source code), as do Admin -> Dashboard and backups; the footer used
  to say "v2.0", typed into the layout. Once a day the scheduler asks the GitHub repository for its latest release, and Admin ->
  Dashboard says when a newer one is out (with "Check now"); nothing is downloaded. It is off in Admin -> Settings or with
  `UPDATE_CHECK=false`. How to make a release is in `docs/VERSIONING.md`.
- **Each task's latest result in Admin -> Performance.** The Scheduled tasks table has a "Last result" column showing what each
  task's latest run reported ("Added 6 turns to 106 active players", "Wanted 15, assigned 0, ..."), in red when it failed. Cron's
  output usually goes to `/dev/null`, so this is where to follow the tasks.
- **Cron with curl: `/webcron.php?key=...`** (also `/cron`). This is for hosts where cron can't easily run PHP: on Synology,
  DSM's own `php` has no PostgreSQL driver, `config/local.php` is readable only by the web server, and a database in a container
  isn't reachable from the NAS's command line. Cron can call `/cron` with curl instead, and the tasks run in the web server's own
  PHP and count as a cron run. It stays off until a secret key of 16+ characters is set (`scheduler.cron_key` in
  `config/local.php`, or `CRON_KEY`), given as `?key=` or in an `X-Cron-Key` header, and `?list` shows the tasks. See
  `docs/SCHEDULER.md`.
- **Scheduler settings in `config/local.php`.** `'scheduler' => ['run_on_page_load' => false]` (and `cron_fallback_minutes`) can
  now go in `config/local.php`, which deploys never overwrite. Before, the only deploy-safe way was the
  `SCHEDULER_ON_PAGE_LOAD` environment variable, which still wins. When `config/local.php` exists but can't be read (a cron job
  running as a user other than the web server's), the error now says so and how to fix it, instead of PHP's "Failed opening
  required". The Synology steps in `docs/SCHEDULER.md` now run the task as root with the Web Station PHP binary, and cover a
  database in a container.
- **Favicon.** The game now has an icon for browser tabs and bookmarks: a ringed blue planet on the game's dark navy, in
  `public/favicon.ico` (16 to 256 px), plus `public/apple-touch-icon.png` for phone home screens. `php scripts/make_favicon.php`
  generates both, so the design can be changed and rebuilt.
- **In-game Player Guide at `/help`.** The front page's "Help" link (and a new Help link in the game menu) gave a 404. `/help`
  now shows `docs/PLAYER_GUIDE.md` in the game's style, for visitors and players alike, with working section links. The other
  documents in `docs/` open on the site too, at `/help/<name>` (`/help/rounds-and-modes` is `docs/ROUNDS_AND_MODES.md`), so links
  between them stay in the game's style, and only links to files outside `docs/` go to the source repository. A small, escaping
  Markdown renderer (`src/Services/MarkdownRenderer.php`, with code blocks, tables, nested lists and GitHub-style heading
  anchors) turns them into HTML.

### Changed

- **Footer wording.** "Modern PHP Edition" is now "A Modernized & Enhanced Edition" (also in the README).
- **NPCs are no longer listed under Admin -> Players.** The Players page, its search, and the dashboard's player counts and
  recent activity show human players only. NPC ships are managed under Admin -> NPCs.
- **Rankings are public.** "View Rankings" on the front page used to send visitors back to the sign-in screen. The player, team
  and faction rankings can now be viewed without signing in. Signed-in players still see their own row highlighted, their rank
  card, player search and links to profiles, and captain profiles still need a sign-in.

### Removed

- **`faq.html` and `newplayer.html`.** The original guides from 2000 described the old game and had lost their styling. The
  Player Guide at `/help` replaces them.

### Fixed

- **Synology Web Station.** Its PHP only sees the portal's document root, so with `public/` as the root every page failed
  ("Failed opening required .../src/autoload.php"). A new `.htaccess` in the project folder serves every request from `public/`,
  so the project folder can be the document root without exposing `.git`, `config/` or `src/`. `docs/INSTALL.md` has the
  Synology steps, and other servers are unchanged.

### Changed

- **Web installer.** The installer now has its own folder, `public/setup/` (it was a `/setup` route in `index.php`). It asks for
  the database connection (unless `DB_*` environment variables give it) and an admin password, tests the connection, installs the
  schema, and saves the settings in the new, git-ignored `config/local.php`. It then signs the admin in and deletes its own
  folder, and if it can't, it tells the admin to. If `config/` isn't writable, it shows the file to create by hand. It still
  refuses a database that has tables.
  - `config/config.php` reads `config/local.php`. Environment variables still take precedence, and the command-line scripts and
    cron read the same file.
  - The new `scripts/set_admin_password.php` sets or changes the admin password from a terminal.
  - `BNT_SETUP_KEEP=1` keeps the folder in development checkouts, and `BNT_LOCAL_CONFIG` points at another settings file.
- **No built-in admin password.** The default `secret` is gone. Until a password is set, admin sign-in is off and the sign-in
  page says how to set one.
  - A server that still used `secret` sets a new password at `/setup/` by entering `secret` once, or with
    `scripts/set_admin_password.php`. Servers with `ADMIN_PASSWORD_HASH` are not affected.

### Added

- **Documentation split out of the README.** The README is now an overview: what is new over the original game, a quick start and
  an index. Installing moved to `docs/INSTALL.md` (web installer first, then the command line; how settings reach PHP, since
  `.env` is not read by the game; web server, cron, email, upgrades, troubleshooting). The new `docs/PLAYER_GUIDE.md` is the old
  Feature Guide, checked against the code and corrected (ship-type effects, skill points, port trading, colonising, bases,
  messages, rankings). `docs/ROUNDS_AND_MODES.md` covers every mode, variant, map layout and modifier, and `docs/ADMIN_GUIDE.md`
  and `docs/DEVELOPMENT.md` are new too. `public/.htaccess` only sets PHP flags under mod_php, so Apache with PHP-FPM no longer
  fails on them.
- **License.** The project is now explicitly licensed under the GNU AGPL v3 or later (`LICENSE`, README "License"), matching the
  original BlackNova Traders (Affero GPL) and bnt2 (AGPL-3.0). Every page footer links to the source code (config
  `game.source_url`, env `SOURCE_URL`, default https://github.com/Dragonsys/bnt-enhanced), as the AGPL asks of network servers.
- **Admin -> Performance.** This page shows server metrics. Every request is timed into hourly totals per route
  (`request_metrics`, migration `add_request_metrics.sql`), giving requests, average and slowest times, errors, slow requests
  (`metrics.slow_ms`) and peak memory for the last hour, day and week, an hour-by-hour chart, and the slowest and busiest routes.
  It also shows each scheduled task's runs, failures and times, when cron last ran, PostgreSQL's size, connections, cache hits,
  transactions and largest tables, and PHP, OPcache, load and disk space. The data is kept for `metrics.keep_days` (14) by the
  new `metrics_prune` task, which also prunes `scheduler_log` (it was never pruned).
- **Admin -> Backups and `scripts/backup.php`.** A backup is the whole game database as one gzipped file, made by PHP in one
  snapshot. The page can make one (with a note), download, upload, delete and restore. A restore asks for a typed confirmation,
  makes a "before-restore" backup first and runs in one transaction, so a damaged or unsuitable backup changes nothing; the
  maintenance switch is kept and the scheduled tasks do not catch up on the time since the backup. The scheduler's `backup` task
  makes one every `backup.auto_hours` (24) and keeps the newest `backup.keep` (7). The folder is `backup.dir` (`BACKUP_DIR`,
  default `storage/backups`).
- **Game-mode variants.** Xenobe Swarm, Cold War and Pirate Havens each have a Variant list on Admin -> Universe, shown when the
  mode is picked (`--variant=KEY` on `scripts/create_universe.php`). A variant is an entry of its own in `config/game_modes.php`
  (`variant_of`), so it has its own settings, rules and win condition, and rounds, the Round page and the Hall of Fame show the
  mode with its variant.
- **Cold War: Ascension.** This is the second Cold War variant (30-day round, a ceasefire between captains for the first half,
  upgrades at twice the price, no Stellar Gates). A team's upgrade levels are every component level of every member's ship (NPCs
  and destroyed ships never count). The first team to reach `ascension_target` (750) wins, and at the end the team with the most
  levels does. A team passing 25, 50, 75 or 90% of the target is announced in the news. Your ship's and team's levels show on the
  main page and every team's on the Round page (migration `add_ascension.sql`).
- **Pirate Havens: Bounty Target.** This is the second Pirate Havens variant (14-day round, ports in 10% of sectors, production
  x3). Infamy is earned as in Infamy, but the Havens' automatic bounty follows it (`bounty_per_infamy`, 1,000 credits a point)
  instead of the score, and a destroyed captain loses their Infamy and price to the killer. The first team whose open bounties
  (not counting bounties its own members placed) reach `bounty_target` (5,000,000) wins, and at the end the most wanted team
  does. Your price and team progress show on the main page, and team bounties and the Most Wanted board on the Round page.
- **Xenobe Swarm: Last Stand.** This is the co-op defence variant (7-day round, Living Galaxy always on, no PvP). There are no
  hives. Instead, ever larger, better-armed raider waves come in from the rim every `wave_minutes`, starting at `wave_size`
  raiders, and half march on the core (the five sectors nearest sector 1 outside FedSpace) while half hunt the captains'
  planets. The Xenobe win when `core_raiders` raiders hold the core at once or the captains lose every planet, and the captains
  win if they still hold a planet when time runs out. The wave, raiders and core status show on the main and Round pages
  (migration `add_last_stand.sql`).
- **Game mode: Asymmetric Factions.** Empire against Rebels is now selectable (30-day round), so every game mode can be picked.
  When the round starts, two teams are made, The Empire and The Rebellion, each led by a command NPC that owns its side's planets
  and never plays: a Capital (`capital_fighters`, 50,000) and `relays` (3) relay planets (`relay_fighters`, 10,000), the Empire's
  nearest sector 1 and the Rebellion's far out on the rim. Every captain is dealt to the side with fewer players (at the reset
  and when signing up). Empire ships get +2 hull, beams, armour and shields and start in sector 1, while Rebel ships get +2
  engines, cloak and sensors and start at the Rebel Capital. Teams are locked for the round (no creating, joining, leaving,
  kicking, inviting or disbanding). A Capital cannot be attacked while its side holds any of its relays (`CAPITAL_SHIELDED`).
  The side that takes the enemy Capital wins, else the side with the higher score when time runs out. Side status shows on the
  main page and both sides' Capitals and relays on the Round page (migration `add_asymmetric_factions.sql`:
  `rounds.empire_team`, `rebel_team`, `planets.faction_side`, `faction_role`).
- **Game mode: Pirate Havens.** Infamy is now selectable (14-day round, production x3). Ports exist in only `port_percent` (10%)
  of sectors. Infamy (`ships.infamy`) comes only from destroying ships (100 plus a tenth of the captain's score; 25 for an NPC),
  capturing planets (75 from a captain, 25 otherwise), knocking out bases (10) and claiming bounties (1 per 1,000 credits).
  Every captain carries an automatic bounty that grows with their score (`bounty_per_score`), which any killer collects, Outlaws
  included (Federation and player bounties still go only to law-abiding captains). The first team to reach `infamy_target`
  (2,500) wins, and at the end the most infamous team does. The main page has an Infamy bar, and the Round page shows team
  Infamy and a Most Wanted board (migration `add_pirate_havens.sql`).
- **Game mode: Cold War.** The wonder project is now selectable (30-day round). There is a ceasefire between captains for the
  first half of the round (`ceasefire_percent`) and ship upgrades cost twice as much (`upgrade_cost_percent`). Captains build a
  Stellar Gate on a planet they are landed on, one tier at a time up to 10. Each tier is paid from the planet's stock (growing
  with the tier, `gate_cost_percent`), takes `gate_tier_hours` (12) and is announced in the news with the sector, and the gate
  stays with the planet if it is captured. The first team to own a tier-10 gate wins, else the highest team score at the end.
  There is a gate panel on Manage Planet and `POST /api/v1/game/planet/{id}/gate`, and ceasefire and gate standings show on the
  main and Round pages (migration `add_cold_war.sql`: `planets.wonder_tier`, `wonder_ready_at`).
- **Game mode: Xenobe Swarm.** Co-op extermination is now selectable (14-day round; `hives`, `hive_fighters` and `wave_minutes`
  editable). The round starts with Xenobe hive planets owned by a hive mind, outside sector 1 and FedSpace, and Living Galaxy is
  always on with three times the Xenobe Raiders. There is no player-versus-player combat: captains cannot attack each other or
  each other's planets, and their sector defences ignore each other (`PVP_OFF`). Each standing hive launches a swarm raider
  every wave (at most three per hive), which hunts the captains' planets and is not respawned. If every hive is captured, all
  captains win together. If time runs out, or the captains lose every planet after the first day, the Xenobe win. Hive status
  shows on the main and Round pages, with the reasons in the Hall of Fame (migration `add_xenobe_swarm.sql`: `planets.is_hive`
  and the round's swarm state).
- **Game mode: Citadel Control.** King of the hill on sector 1 is now selectable (14-day round, 24 hours of control to win, both
  editable). For the round, sector 1 is no longer Federation space and its starbase is no safe zone: combat, sector defences,
  genesis torpedoes and other devices work there, while the port and device shop stay open, and large ships are no longer towed
  out. The `round_check` task credits the holder (the owner of the strongest planet in sector 1, else the captain with the most
  sector fighters there; NPCs block but never gain) with the time since the last check, at most five minutes (`citadel_control`
  table, migration `add_citadel.sql`). Progress at 25, 50, 75 and 90% is announced, and reaching the target wins. A control bar
  shows on the main page, and team times on the Round page and in the Hall of Fame. A mode's `rules` in `config/game_modes.php`
  set config values for its rounds.
- **Game modes: winning a round (part B).** Teams win, and a team's score is the sum of its members' (NPCs never count). A new
  scheduler task, `round_check` (every minute), refreshes scores and ends the round. A Standard round ends when time runs out
  (highest team score). A Blitz round ends when a team holds the target score through the countdown (started, broken and won in
  the news, with a banner on every page), or at the end of time. Admin -> Universe can **End the round now**. The winner and final
  top 10 go to the new **Hall of Fame** (`/hall-of-fame`, `GET /api/v1/game/hall-of-fame`, table `hall_of_fame`, migration
  `add_hall_of_fame.sql`), kept by every reset. A finished round locks the game: actions are refused (`409 ROUND_OVER` on the
  API) except signing in, password resets and messages, and the scheduler's other tasks are held. The Round page shows live
  standings and, afterwards, the results. The Blitz target is now 100,000 points (a score is the square root of net worth, so
  this is a net worth of 10 billion; 10 billion points could never be reached).
- **Game modes: rounds (part A).** Creating or resetting the universe now starts a round (`rounds` table, migration
  `add_rounds.sql`) with a game mode from `config/game_modes.php`. Admin -> Universe has a **Game mode** choice whose settings can
  be changed per round (round length, starting turns and credits, most turns, turns per tick, production multiplier, target
  score, countdown), and `scripts/create_universe.php` takes `--mode=`, `--round-hours=` and `--set=KEY=VALUE`. `GameRules`
  overlays the round's settings on the config. Standard and Blitz / Weekend War can be chosen, and the other modes are listed as
  coming later. Starting turns and credits are set for a Balanced ship and scale for the other ship types (also on Ironman
  restarts). Players see the round on the main page and the new public **Round** page (`/round`, `GET /api/v1/game/round`).
  Winning, the round lock and the Hall of Fame follow in part B.
- **Smuggling: last seen and the customs drop-off (part 4 of 4).** The bounty board (web and API) shows where and when a Wanted
  or Pirate captain was last seen, within `alignment.last_seen_hours` (48), and Federation scanners now log Wanted ships entering
  FedSpace or a starbase sector. Contraband taken from kills and wrecks is held as seized evidence (`ships.seized_contraband`,
  migration `add_customs_dropoff.sql`): customs scans ignore it and black-market sales spend it first. The new **Customs
  drop-off** on starbase ports (`POST /api/v1/customs/dropoff`) pays 500 credits and +5 alignment a unit, for Lawful captains
  only while Alignment & Bounties is on.
- **Smuggling: customs choice (part 3 of 4).** A player whose contraband is found is stopped at customs and cannot move or deal
  in contraband until they choose, on the main page or with `POST /api/v1/customs/{submit|bribe|flee}`. Submitting means
  confiscation and the fine (FedSpace now has `contraband.federation_fine` instead of an automatic Wanted). A bribe costs 25% of
  credits, at least 5,000, and alignment -250. Fleeing costs 40% + 3% per engine level; if it works the player is Wanted with a
  Federation bounty and alignment -500, and if not there is confiscation and a double fine. Leaving it unanswered for 15 minutes
  counts as submitting, and NPCs submit at once. FedSpace scans no longer need Alignment & Bounties, and multi-jump travel stops
  at customs. The API scan shows `customs_stop`. The settings are under `contraband.customs`, and the migration is
  `add_customs_stops.sql`.
- **Smuggling: detection (part 2 of 4).** Scans find contraband by chance instead of always: starbase inspectors 90%, FedSpace
  scanners 60% and a Federation Police ship in the sector you arrive in 50% (`contraband.detection`), less 3% per cloak level,
  never below 10%. A missed scan says so and takes nothing. Police that find it confiscate the exposed units and fine
  `contraband.police_fine` (25,000). The new starbase device **Shielded Cargo Holds** (`dev_shieldedholds`, up to 5 at 250,000,
  sold only in Smuggling rounds) hides 10 units per level from every scan, and only exposed units are taken or counted. The
  migration is `add_smuggling_detection.sql`, and Ironman restarts clear the device.
- **Universe modifiers: Smuggling (part 1 of 4).** Contraband trading becomes a per-round switch on Admin -> Universe (and
  `--smuggling` / `--no-smuggling` on `scripts/create_universe.php`, which follows `contraband.enabled` otherwise). Creating or
  resetting the universe stores the round's switch (`smuggling.round_enabled` in npc_settings), which
  `ContrabandService::enabled()` reads, while universes built earlier follow `contraband.enabled`. Without Smuggling the black
  markets are closed and contraband already held stays in the hold. The sector editor says when contraband is off this round.
  Detection, the customs choice, last-seen and the customs drop-off follow in parts 2-4.
- **Universe modifiers: Living Galaxy.** The NPC factions become a per-round switch on Admin -> Universe (and
  `--no-living-galaxy` / `--npc-population=N` / `--npc-llm` on `scripts/create_universe.php`), with an NPC population of 25-400%
  (scales every faction's `count_per_1000`) and LLM control on or off. Creating or resetting the universe sets `npc.enabled` and
  `npc.llm_enabled` for the round. Without Living Galaxy, the faction NPCs kept from the last round stand down until a later
  round brings them back (the Galactic Courier stays). Admin -> NPCs keeps its emergency switches. The defaults are
  `modifiers.living_galaxy.*`.
- **Sudden Death / Ironman: salvage (part 3).** Every ship destroyed under Ironman, NPCs included, drops a share
  (`salvage_percent`, 35% by default) of its cargo and credits, plus that share of its upgrade and device value as credits, in
  the sector where it died. The ship that destroyed it, or the owner of the defences or planet that did, has the first claim for
  `salvage_claim_minutes` (30), and then anyone there may scoop it for 1 turn from the new Salvage list on the main page or with
  `POST /api/v1/salvage/{id}/claim` (cargo up to free holds, credits always; the rest stays). The API scan lists salvage. The
  fighter degradation task clears salvage after `salvage_hours` (48). It is set per round on Admin -> Universe or with
  `--salvage-percent`, `--salvage-claim-minutes` and `--salvage-hours`. There is a new `SalvageService` and the migration
  `add_salvage.sql`. Kill credits, bounties and contraband looting are unchanged.
- **Sudden Death / Ironman: rogue sector defences (part 2).** A knocked-out player's deployed fighters and mines go rogue
  (`sector_defence.rogue_since`). They attack everyone, former team-mates and the player's restarted ship included, block
  genesis torpedoes and protected captures like any hostile defence, credit no owner for kills, and show as Rogue on Scan,
  Combat and the NPC observation. The player can no longer recall or reinforce them. The fighter degradation task clears them
  after `rogue_defence_hours` (24 by default, 0 = until destroyed), set per round on Admin -> Universe or with `--rogue-hours=N`.
  NPC defences stay theirs. The migration is `add_rogue_defences.sql`.
- **Universe modifiers: Sudden Death / Ironman (part 1).** A Modifiers section on Admin -> Universe (create and reset) and
  `--ironman[=cooldown_reset|permadeath_spectator]` / `--cooldown-hours=N` on `scripts/create_universe.php` are stored with the
  universe until the next reset. Under Ironman, escape pods and emergency warp drives are not sold or kept (`DEVICE_UNAVAILABLE`).
  A destroyed player is knocked out to a **Fallen Commander** page (news and rankings still open) and either starts over with a
  fresh ship after the cooldown or sits out the round (permadeath). Their planets turn derelict (no owner or production,
  defences kept), cannot be landed on or colonised while they have fighters, and can be attacked without alignment cost or
  losing newbie protection. There are new `UniverseModifiers` and `IronmanService` classes, the migration `add_ironman.sql`
  (`ships.eliminated_at`, `ships.respawn_at`, `planets.derelict`) and the defaults `modifiers.ironman.*`. Rogue sector defences
  and salvage follow in later parts.
- **Map layouts: Dead-End Tycoon.** This is a fourth layout (Admin -> Universe or `--layout=dead_end_tycoon`): isolated clusters
  of 10-15 sectors, each a two-way web inside, joined only by one or two one-way exits per cluster and one or two two-way
  wormholes across the map. The first exit of each cluster forms a loop through every cluster, so every sector can still reach
  sector 1. Sector 1's whole cluster is Federation space, and the faction zones span clusters. The settings are
  `topology.dead_end.*`.
- **Map layouts: The Gauntlet.** This is a third layout (Admin -> Universe or `--layout=the_gauntlet`): one long corridor from
  sector 1 to the last sector, not closed into a loop, where 10-15% of the sectors get a short bypass (2-3 sectors ahead or
  back) or become a dead-end spur. It has about 2.1 links a sector. Warp editors are not sold on this map and cannot be used
  (error `DEVICE_UNAVAILABLE`), unless `topology.gauntlet.warp_editors` is turned on, and the port and Devices pages say why. The
  settings are `topology.gauntlet.*`.
- **Map layouts: Concentric Rings.** The universe can now be built in a second layout, chosen on Admin -> Universe (create or
  reset) or with `--layout=concentric_rings` on `scripts/create_universe.php`; the standard map is now called Random Web.
  Concentric Rings puts a Super-Port at sector 1 (a new port type, `super`, that sells all four commodities, is refilled to full
  every cycle and buys nothing) inside an inner ring, a mid ring and an outer rim. Each ring is a loop with a few spokes inward.
  Links and ports thin out towards the rim (about 5.8, 3.6 and 2.2 links and 70%, 57% and 35% ports), and core ports restock
  1.5x as fast and rim ports 0.5x. The settings are `topology.rings.*`, with a new column `universe.ring_tier` and the `super`
  port type (`database/migrations/add_ring_tier.sql`, also in `schema.sql`). The port page and port production now use
  `TradeService`'s port rules instead of their own copies.
- **Game settings editor.** `/admin/settings` (Admin -> Settings) now edits about 70 gameplay settings in 12 groups: feature
  switches, new-player start values, turns, starbase prices, bank rates, planet economy, law and bounties, newbie protection,
  travel, trade routes, events and combat, and communication. Values are checked against a range (percentages are entered as
  percent), saved per group, stored in `npc_settings` and applied over `config/config.php` on the next page load
  (`GameSettings::apply`, which now also covers the existing feature switches). A value set back to its default, or **reset**,
  removes the change, and the cron runner uses the changed values too. The page used to be read-only.
- **Cron runner for the scheduler.** `bin/scheduler.php` runs the game's timed tasks (turns, ports, planets, interest, NPCs,
  events, news...) from cron, so the galaxy keeps moving when nobody visits. `--list` shows every task and when cron last ran,
  `--task=NAME` runs one now, and `--quiet` prints errors only. The task list moved from `public/index.php` to
  `src/Core/GameSchedule.php`, shared by both. The new settings are `scheduler.run_on_page_load` (env `SCHEDULER_ON_PAGE_LOAD`,
  default on) and `scheduler.cron_fallback_minutes` (10): with page loads off, they take over again whenever cron has been
  silent that long. Set-up for crontab and Synology Task Scheduler is in `SCHEDULER.md`.
- **Realspace navigation.** Every sector now has a position in space (`universe.x/y/z`, light-years, sector 1 at the centre;
  `database/migrations/add_realspace.sql`, also in `schema.sql`). New universes are laid out along their warp links, an existing
  galaxy gets positions the first time they are needed, and a sector added later is placed beside a linked neighbour. A
  **realspace jump** flies straight to any sector, linked or not, for `ceil(distance / speed)` turns, where speed is
  `realspace.base_speed` x `realspace.engine_factor` ^ engines, times the ship type's turn cost and `realspace.cost_multiplier`.
  All turns are paid up front, and arrival works exactly like a warp jump (mines, sector fighters, inspections, protection). The
  navigation computer shows the realspace price next to the warp route, and the galaxy map draws sectors where they are in space
  and offers the jump for the selected sector. Trade routes can travel by realspace, the fuel scoop gathers energy by distance
  flown (`realspace.scoop_energy_per_ly`), and scripted NPCs jump when it is cheaper than the warp route. The API has
  `GET`/`POST /api/v1/game/navigation/realspace/:sector`, and trade routes gain `move_type`. Switch it off with
  `realspace.enabled` (env `REALSPACE_ENABLED`).
- **Database setup from the browser.** `/setup` installs `database/schema.sql` into an empty database after the admin password
  is entered (one transaction, refused once any table exists). Every page redirects there while the game's tables are missing,
  and the API answers `503 NOT_INSTALLED`. **Admin -> Database** lists the migrations in `database/migrations/` as applied or
  pending and applies them, all or one at a time, each in its own transaction, stopping at the first failure and showing the
  result, and the dashboard reminds the admin when any are pending. Applied migrations are recorded in the new
  `schema_migrations` table (`database/migrations/add_schema_migrations.sql`, also in `schema.sql`), and `scripts/init_db.sh`
  records them all on a fresh install. The migration order lives in `Migrator::ORDER`, used by the tests and
  `scripts/npc_simulate.php`.
- **Alignment system.** Each ship has an alignment (-10,000..+10,000) with Paragon / Lawful / Neutral / Outlaw / Pirate tiers.
  Every change is recorded in `alignment_log`, alignment drifts toward zero daily, and trading gains are capped per day. The tier
  shows on profiles, rankings (with a new alignment sort), sector ship lists and combat logs, and the exact value is visible only
  to the owner and admins. The configuration is under `alignment.*`.
- **Federation enforcement.** FedSpace (`zones.is_federation`) now protects only Neutral-or-better ships. Wanted status and
  Federation and player bounties share one payout path, and starbases add a surcharge, give a discount or refuse service by
  tier. There are also Federation fines, police dispatch (`police_dispatch`) and the `alignment_drift` scheduler task.
- **NPC framework.** NPC accounts (`scripts/npc_spawn.php`), four factions, a respawn cooldown, scripted behaviours for traders,
  raiders, police and free captains, a faction leaderboard, and the `npc_population` and `npc_scripted_tick` tasks.
- **LLM agent interface.** The `bin/npc-agent.php` worker (OpenRouter, tool calling), the `agent/*` API, prompt templates in
  `config/npc_prompts/`, an audit log with wake replay, budgets, a kill switch, and a fallback to scripted control.
- **API.** Endpoints for trading, attack, defences, planet transfer, upgrade, messaging, alignment, bounty and fines, with
  per-token rate limiting that answers `429` with `Retry-After`.
- **Admin.** An NPC list, per-NPC pages, global controls and alerts, and a per-player alignment log with adjust and clear-Wanted.
- **Tests.** `php tests/run.php` covers unit, database and API integration tests, the worker with a mock OpenRouter server, and
  injection fixtures. There is also the `scripts/npc_simulate.php` simulation harness and a live injection suite.
- **Docs.** `docs/ALIGNMENT_AND_NPCS.md`, and a systemd unit and env example in `docs/systemd/`.
- **Contraband (Void Relics).** A rare illegal trade good at black-market sectors, with a large alignment cost per deal, Wanted
  status in FedSpace, starbase confiscation, salvage on kill and Raider smuggling. It is off by default (`contraband.enabled`).
  The migration is `add_contraband.sql`, and there is `scripts/mark_blackmarkets.php`.

### Fixed (gameplay rules)

- **Ship kills after the damage multiplier.** When Combat skill or ship type scaled an attack's damage, the kill check compared
  it with the target's armour *level*, so nearly any hit past the shields destroyed the ship. It now uses the same rule as
  unscaled combat (`Combat::destroysShip`): the damage must use up the remaining armour points or break through what the armour
  level can stop.
- **Planet bases.** An attack that left the planet "damaged but defenses hold" removed its base (and counted as a raid for
  Infamy). Only a defeated planet loses its base now.
- **Ship-type turn costs for warp jumps.** Scout 50%, Merchant 120% and Warship 150% now apply to warp jumps, autopilot and trade
  routes. Turns stay whole numbers, and the part of a turn paid for but not used is kept on the ship (`ships.turn_credit`,
  hundredths of a turn) for the next jump, so a Scout pays 1 turn per 2 jumps, a Merchant 6 per 5 and a Warship 3 per 2. Before,
  every type paid 1 turn a jump. The navigation plot's `turns_per_hop` is now the type's average (0.5, 1.2, 1.5), and
  `turns_first_hop` is new. The migration is `add_turn_credit.sql`.
- **Leadership skill.** It was shown but did nothing. A teammate's Leadership (0.25% a level, the best one in your sector, not
  your own) now adds to your Trading bonus at ports, on the web, API, NPC and trade routes alike, and the two together are
  capped at 50%.
- **Web planet transfers.** The planet page worked out cargo space without the ship type (a Merchant could load only half its
  holds, a Scout too much) and ignored contraband. It now uses the same holds as port trading and the API.
- **Skill points for a kill.** The formula read a `rating` column that does not exist, so it always gave 3. It is now simply 3
  (`CombatService::KILL_SKILL_POINTS`), as the player guide says.
- **Damage multiplier against planets.** `CombatService` scaled a `planet_damage` value that `Combat::shipVsPlanet` never
  returned, so Combat skill and ship type did nothing against planets and planet attacks logged 0 damage. The multiplier now goes
  into `shipVsPlanet` and counts before the planet's defence is checked (a Warship can break a base a Balanced ship cannot), and
  the attack log and API `damage` show the scaled damage.

### Changed

- A ship's score raised 2 to the power of its upgrade levels added together, so a ship past about 52 levels in all overflowed
  the `score` column and the round check failed. Each component now counts on its own (2^level x 1,000 credits, as in
  BlackNova), and the score is capped at the column's limit.
- **Blitz.** The game mode is now called just "Blitz" (it was "Blitz / Weekend War"). Hall of Fame entries for rounds that
  already ended keep the name they were played under.
- The `ranking_update` scheduler task now recalculates every ship's score, so the rankings board is current for players who have
  not logged in. It used to fill a `rankings` table that never existed and failed on every run.
- Three more scheduler tasks that failed on every run now work. Bank interest (`igb_interest`) and fighter decay
  (`fighter_degradation`, 1% per cycle) passed their rates where PostgreSQL wanted whole numbers, and `cleanup` deleted from a
  `sessions` table that does not exist (PHP clears its own sessions) and used the wrong column for old logs.
- Ship/planet combat, defence deployment, movement and port trading now live in shared services (`CombatService`,
  `MovementService`, `TradeService`) used by the web UI, the API and NPCs.
- Sector mines no longer hit their own owner or the owner's team, and they follow the FedSpace rules.
- The player profile page is repaired against the current schema (it previously failed on removed columns).
- `.env` is no longer tracked (it was already in `.gitignore`).
- **Intergalactic Bank settings.** There is a new config block `ibank` (`interest` 0.03%, `loan_interest` 0.1% per tick,
  `transfer_fee` 5%, `loan_fee` 10%, `loan_limit` 25% of net worth, `min_net_worth` 10,000). The bank page, its transfers and
  loans, and the `igb_interest` task all read it, where the page used to show blank rates and loans and transfers got no limit or
  fee. The interest task now pays the configured deposit rate (it was hard-coded at 0.1%), charges loan interest on outstanding
  loans (added to the loan; this was never charged), and compounds missed ticks.
- The loan limit now covers everything owed. A new loan may not take the total past `loan_limit` x net worth, where before only
  each loan on its own was checked, so repeated loans had no ceiling.
- The bank page redirected every logged-in player away (it read a session key that login never sets and called a missing
  `Ship::getShipById()`). That is fixed.

### Migration

- Apply `database/migrations/add_alignment_npcs.sql` (idempotent). The legacy `bounty` table is copied into `bounties`.

### Added (earlier unreleased work)

- **Starbase system.** A configurable share of ports (default 5%) are starbases, which are safe zones where combat is
  prohibited. Starbases offer ship upgrades, fighters and torpedoes, and the Emergency Warp Drive and Mine Deflector devices.
  Navigation links show starbase indicators, and large ships (hull > 5) are towed out of Sector 1 automatically.
- **Emergency Warp Drive device.** It activates by itself when another player attacks you and warps you to a random sector. It
  is single-use, consumed once it activates, and a log entry is created when it does. It is sold at starbases (default: 50,000
  credits).
- **Mine Deflector device.** It activates by itself when you hit mines and prevents all mine damage. It is single-use, consumed
  once it activates, and works only for ships with hull size 8+. It is sold at starbases (default: 25,000 credits).
- **Port colonists system.** Ports have colonists that can be loaded onto ships, transported to colonize planets or transferred
  between ports. They regenerate at ports over time, and each colonist takes 1 cargo space.
- **Port economy system.** Prices follow supply and demand. Ports specialize (Ore ports sell ore and buy organics and goods, and
  so on), export commodities regenerate and import commodities are consumed, using an asymptotic growth model for regeneration.
- **Scheduler improvements.** The scheduler supports missed cycles for periods of inactivity, so turn generation accounts for
  downtime, with a safety cap of 24 hours worth of turns. Task execution is cycle-aware.
- **Utility scripts.** `scripts/mark_starbases.php` randomly marks ports as starbases, and `scripts/run_migration.php` runs
  migrations via PHP.
- **Admin panel enhancements.** The admin can manage universe sectors with pagination and search, view and edit individual
  sectors (name, zone, port type, beacon, starbase status), edit port inventory (ore, organics, goods, energy, colonists), add
  and remove navigation links between sectors, and view, create and delete unowned planets. Starbase status can be toggled for
  any sector, and player-owned planets are protected from deletion.

### Changed

- Navigation links now display starbase indicators.
- The port view shows starbase services when at a starbase.
- The combat screen displays both deployed fighters and mines.
- Mine deployment shows the deployed count.

### Fixed

- Port access for starbases with no trading port (port_type = 'none').
- `add_api_tokens.sql` and `add_attack_logs.sql` can be run again (`CREATE INDEX IF NOT EXISTS`); they failed on databases that
  already had their indexes.
- An undefined config variable in PortController.
- Missing mine display on the combat screen, and players' own deployed mines are now visible there.
- The port type selector always showing 'none' in the admin sector editor.
- The Update sector button not working (nested forms issue).
- Boolean handling for PostgreSQL (is_starbase checkbox updates).
- A planet owner foreign key constraint violation (the column is now nullable).
- NULL value handling in database queries (proper PDO parameter binding).
- Missing createPlanet and deletePlanet methods in AdminController.

## [2.0.0] - 2025-11-27

### Added

- Complete rewrite using modern PHP 8.1+ and PostgreSQL
- MVC architecture with clean separation of concerns
- Secure authentication system with password hashing
- CSRF protection on all forms
- XSS protection with proper output escaping
- Scheduler system for automated game tasks
- Ship upgrade system
- Skill system (trading, combat, engineering)
- Team system
- Planet colonization and management
- Combat system (ship vs ship, ship vs planet)
- Sector defenses (fighters and mines)
- Trading system with dynamic pricing
- Navigation and movement system
- Admin panel for game management
- Attack logging system
- Ranking system
- Message system
- IGB (Intergalactic Bank) system

### Security

- All database queries use prepared statements
- Password hashing with bcrypt
- Session security with regeneration
- Security headers (X-Frame-Options, X-Content-Type-Options)
- CSRF token validation on all forms

### Technical

- PSR-4 autoloading with namespaces
- Type declarations throughout codebase
- PostgreSQL with proper types and constraints
- Foreign key constraints for data integrity
- Indexes for performance optimization
- Modern SQL features (RETURNING, ON CONFLICT)

---

## Version History

### Recent Updates (December 2025)

**December 4, 2025**
- Added comprehensive admin sector management system
- Admin can view and edit all sectors in the universe
- Admin can add/remove navigation links between sectors
- Admin can toggle starbase status for any sector
- Admin can create and delete planets (unowned only)
- Added planet management interface showing owner, base status, and colonists
- Fixed port type selector always showing 'none' in admin sector editor
- Hide port inventory fields when sector has no port
- Fixed update sector button not working (resolved nested forms issue)
- Added port_colonists column to universe table for port colonist management
- Fixed boolean handling for PostgreSQL in database queries (is_starbase checkbox)
- Fixed planet owner foreign key constraint (made owner nullable, use NULL for unowned planets)
- Fixed NULL value handling in database queries (proper PDO::PARAM_NULL binding)

**December 3, 2025**
- Fixed missing mine display on combat screen
- Added starbase indicators to navigation links (main and scan views)

**December 2, 2025**
- Implemented Mine Deflector device functionality
- Added utility scripts for starbase management
- Fixed port access for starbases with no trading port
- Fixed undefined config variable in PortController
- Added Emergency Warp Drive device with automatic activation
- Added automatic towing of large ships from Sector 1
- Added configurable starbase system with upgrades and equipment purchases

**December 1, 2025**
- Added scheduler missed cycles support
- Fixed various admin panel issues

**November 30, 2025**
- Implemented port economy system with regeneration, consumption, and supply/demand pricing

**November 29, 2025**
- Fixed colonist pickup/dropoff functionality
- Updated scheduler documentation
- Added starbase sector protection
- Fixed planet view rendering

**November 28, 2025**
- Added fighter recall feature
- Fixed port cargo display
- Fixed navigation links and database access issues

---

## Notes

- All dates are in YYYY-MM-DD format
- Features marked as "Unreleased" are in development or recently added
- Breaking changes will be clearly marked
- Security fixes are prioritized and documented

- **Newbie protection.** New and respawned ships are shielded until a score threshold, 14 active days, aggression or opt-out.
  The feature also has a grace period, planet cover, defence-wall and muling limits, an alignment mismatch penalty, shield badges
  and status progress. The config is `protection.*`.
- **Galactic Courier.** An NPC journalist (Talia Venn) writes validated news stories and interview pieces from game-scored
  candidates, with review mode, retraction, a daily digest and an admin queue. It is off by default (`news.journalist_enabled`).
- **Generated rumours.** Six rumour types follow a 60/25/15 truth model, with tavern and informant tiers, a per-port daily limit,
  a rumour log and a validated LLM flavour-line pool. They are off by default (`rumours.enabled`), and there is a new LLM tool,
  `buy_rumour`.
- The migration `database/migrations/add_protection_news_rumours.sql` and the scheduler tasks `protection_tick`,
  `news_candidates` and `rumour_seeds` go with these three features.
- **Complete schema.** `database/schema.sql` now contains everything the migrations add (API tokens, ship types, skills,
  starbases, port colonists), so new installs need no migrations. `SchemaTest` fails if a migration adds anything the schema
  lacks, and all database tests now build from the schema alone.
- **LLM observation.** It adds a `KNOWN PORTS` line (up to 8 discovered ports, neighbours first) listing what each sells and
  buys, so captains stop trying trades a port refuses.
- **No port bought energy.** Ore, organics and goods ports now buy energy (every port buys everything except its own product, as
  the code comments always said). `PortRulesTest` pins the rule.
- **NPC balance.** Raiders are fewer (3 per 1,000 sectors), strike at most every 3 hours and only at ships rated under half their
  own (`npc.raider_target_ratio`). Dead NPCs respawn after 2 hours, and Guild and Free Captain loadouts are tougher.
- **Port economy.** Port stock is capped at 100,000 per commodity (200,000 energy) instead of 100 million, so a cargo hold moves
  prices. A port's own product refills at the same rate (0.5% per run) that imported commodities are consumed, independent of
  what it imports. Selling to a full port is still paid but stock stays at the cap, and price demand is clamped at zero.
  `create_universe.php` starts imports at 25-60% of the cap, and existing oversized stock is clamped on the next production run.
- **Players always showed Offline.** Login wrote `last_login` with PHP's clock (UTC) while "online" compares it with the
  database's NOW() (a different zone on some servers), and nothing refreshed it afterwards. Login now uses the database clock,
  and every authenticated page or API call refreshes it (at most once a minute).
- **Forgotten-password reset.** The login page has a "Forgot your password?" link, and the API has
  `POST /api/v1/auth/forgot-password` and `reset-password`. Tokens are one-time, hashed and good for 60 minutes. There is no
  account enumeration (the answer is the same and the email is sent after the response), and per-account and per-address rate
  limits apply. Resetting signs the account out of the app. A new dependency-free `Mailer` (SMTP with STARTTLS/TLS and AUTH, PHP
  `mail()`, or a log driver) is configured with `MAIL_*` and `APP_URL`, and admins can also create a reset link from the player
  edit page when email is not set up. The migration is `database/migrations/add_password_resets.sql`.
- **Trade routes.** A player can save up to 10 port-to-port routes (`/traderoutes`, "Routes" in the menu) and run them up to 10
  times per click. Each run trades at the end you are at (sells what you brought, buys this port's product if the other end pays
  more), flies the shortest warp path to the other end and sells there, and running again flies back. Trades and moves go through
  `TradeService` and `MovementService`, so prices, alignment, protection, mines and fighters apply as usual. Runs stop early for
  defences, hostile ships, missing turns or an unprofitable load, and only the route's two goods are traded. The API has
  `GET/POST /api/v1/game/traderoutes` and `POST /api/v1/game/traderoutes/:id/run` and `/delete`. The config is `trade_routes.*`,
  and the migration is `database/migrations/add_trade_routes.sql`.
- **Special devices.** The starbase port sells every device: escape pod, fuel scoop and long-range ship detector (one each),
  warp editors and space beacons (up to 10 each), plus emergency warp and mine deflectors as before. A new Devices page
  (`/devices`, in the menu) uses beacons (sets the sector's beacon message, profanity-filtered, 100 characters) and warp editors
  (create or destroy a link, one or both ways; not in Federation space or at a starbase, respecting `game.max_links` and never
  leaving a sector without a way out; path finding is refreshed). The fuel scoop adds energy to free holds on each jump (not on
  trade-route runs), and the LSSD shows the last other ship to enter the current and linked sectors on Scan, Devices and the scan
  API. Purchases are one guarded UPDATE, so double submits cannot overspend, and an escape-pod respawn now also clears the other
  devices. There is a new `DeviceService`, and the API has `GET /api/v1/game/devices` and `POST /api/v1/game/devices/buy`,
  `/beacon` and `/warp-edit`. The config is `starbase.*_price` and `devices.*`, and the migration is
  `database/migrations/add_special_devices.sql` (movement log index).
- **Genesis torpedoes.** They are sold at starbases (1,000,000 cr, up to 10) and launched from the Devices page. One torpedo
  creates a new, empty planet owned by the launcher in the current sector, then opens it. It is refused in Federation space, at
  a starbase, where another player's (non-team) sector defences sit, or once the sector has `devices.max_planets_per_sector` (5)
  planets, and names are up to 40 characters and profanity-filtered. The API call is `POST /api/v1/game/devices/genesis`. The
  config is `starbase.genesis_price`, `devices.max_genesis`, `devices.max_planets_per_sector` and
  `devices.planet_name_max_length`.
- **Trade routes with planet ends.** One end of a route can be one of your own planets. Leaving the planet, a run loads the
  planet's ore, organics, goods and energy that the port buys (all but its own product, best price first, up to free holds) and
  sells them at the port. Leaving the port, it flies back empty or, with "supply the planet", buys the port's product and unloads
  it at the planet. A route stops (`planet_lost`) if the planet changes hands, and is deleted with the planet. The API takes
  `source_planet`, `destination_planet` and `supply` when creating, and ends are listed as `{type: port|planet, ...}`. The
  migration is `database/migrations/add_traderoute_planets.sql`.
- **SOFA bombing.** A "Bomb" action on the Combat page launches fighters at another player's planet for 1 turn. Planet beams
  (100, or 500 with a base, one energy each) shoot some down, the rest destroy planet fighters one for one, and survivors return.
  There is no capture and no base or ship damage. The refusals are the same as for planet attacks, it is logged as a planet
  attack, and NPC owners are told. The API call is `POST /api/v1/game/bomb/planet/:id`. The config is `combat.sofa_enabled`,
  `sofa_turn_cost`, `sofa_planet_beams` and `sofa_base_beams`.
- **Bounty board, anonymous bounties and expiry.** A new Bounties page (`/bounties`, in the menu and linked from player profiles)
  lists every captain with an open bounty, largest first, with Federation and player shares, named placers and the next expiry,
  plus the bounties on you and the ones you placed. Bounties can be placed anonymously for a 10% fee and never show the placer's
  name. Player bounties expire after 30 days, when the daily `alignment_drift` task pays 50% back to the placer's IGB account,
  and expired bounties are never paid out. Federation bounties do not expire. The API has `GET /api/v1/game/bounties` and
  `anonymous` on `POST /api/v1/game/bounty`. The config is `alignment.player_bounty_days`, `player_bounty_expiry_refund_pct` and
  `anonymous_bounty_fee_pct`, and the migration is `database/migrations/add_bounty_extras.sql`.
- **Random and server-wide events.** A new hourly `random_events` task (25% chance) hits one place with space plague
  (colonists), plasma storm (planet energy), meteor swarm (sector defences), colonist boom, or port windfall. Harmful events skip
  players under newbie protection, and owners get a message. With a 4% chance an hour (one at a time), a server-wide event runs
  for 12-48 hours: trade boom (ports pay 20% more), turn surge (1.5x turns), harvest season (1.5x planet production) or
  Federation amnesty (half-price fines). Every event is logged in `game_events` and reported in the news, a banner shows the
  active one on game pages, and the new Events page (`/events`) lists them. Admin -> Events has an on/off switch, start/end for
  server-wide events and a button to fire a random one. There is a new `EventService`, and the API call is
  `GET /api/v1/game/events`. The config is `events.*` (odds, lengths, per-kind weights and effects), and the migration is
  `database/migrations/add_game_events.sql`.
- **Milestone news.** A new `milestone_news` task (every 30 minutes) reports trade milestones (1 million to 1 billion credits of
  lifetime trade, counted in the new `ships.trade_volume`), player milestones (score, planets owned, ships destroyed, turns
  used) and team achievements (members, combined score, planets, trade and kills). Each level is recorded once in the new
  `milestones` table and only the highest new one is announced, and the first scan on a server records what was already reached
  without announcing it. NPCs are left out unless `milestones.include_npcs` is on. Player profiles list the captain's milestones
  and their team's. The news page and `GET /api/v1/game/news` can be filtered by `type` (`combat`, `milestones`, `events`,
  `federation`). There is a new `MilestoneService`, and the config is `milestones.*` (levels per kind, empty to switch one off).
  The migration is `database/migrations/add_milestones.sql`.
- **Team treasury.** Each team has a shared credit balance. Any member can deposit from the credits on their ship, and the
  founder can withdraw any amount and sets a daily withdrawal limit for the other members (0 = founder only). Every deposit,
  withdrawal and limit change is logged in `team_treasury_log` and shown on the team page with per-member contributions, and
  only members see the treasury. Disbanding a team (or an admin deleting it) pays the balance to the founder. There is a new
  `TeamTreasuryService`, and the API has `GET /api/v1/game/team` and `POST /api/v1/game/team/treasury/deposit`, `/withdraw` and
  `/limit`. The config is `teams.treasury_enabled` and `teams.treasury_minimum`, and the migration is
  `database/migrations/add_team_treasury.sql`. The team pages are repaired too: the `team_invitations` and `team_messages` tables
  they used were never created (the teams list failed with a database error), the views read columns the team query did not
  return and had no session for their forms, and founder notes now have their own `notes` column instead of overwriting the
  public description.
- **Navigation computer and long-range scan.** The new Navigation page (`/navigation`, also from a "Plot a course" form on the
  main page and a link on the galaxy map) plots the shortest warp route to any sector up to 20 jumps away, lists every stop with
  its port and Federation status, and prices it in turns for your ship. "Engage autopilot" flies it, dropping out early on
  sector defences, a hostile ship on the way or when turns run out. The long-range scan (`/scan/long-range`) costs 1 turn and
  lists every sector within 2 jumps (one more per 10 sensor levels, up to 4) with its port, planet and ship counts and whether
  defences are deployed. Ships cloaked beyond your sensors stay hidden, and ports it sees are remembered like a normal scan.
  There is a new `NavigationService`, and the API has `GET /api/v1/game/navigation/plot/:sector`,
  `POST /api/v1/game/navigation/go/:sector` and `POST /api/v1/game/scan/long-range`. The config is `navigation.*`. The sector
  scan page is now titled "Sector Scan" (it only ever covered the current sector).
- **Team planets as trade route ends.** A planet owner can share a planet with their team from its management page
  (`POST /planet/share/:id`, API `POST /api/v1/game/planet/:id/share`), and teammates can then pick it as a trade route end,
  loading its goods for sale or supplying it. Sharing uses the existing `planets.corp` column and lasts only while the owner and
  the route's ship are in that team. Capturing or recolonizing a planet clears it, and a route whose planet is no longer usable
  stops with `PLANET_LOST`. `GET /api/v1/game/traderoutes` now lists the usable `planets`. The config is
  `trade_routes.team_planets` (on by default).
- **Admin bans, announcements and maintenance mode.** These are three new admin pages. Bans cover a player, an IP address or CIDR
  range, or both, for 1-30 days or permanently, with a reason shown to the player. A banned player is signed out, refused at web
  and API login, and their API tokens answer `BANNED` (403). Bans can be lifted early and are kept as history, the player list
  marks banned players, and the player edit page links to the ban form. Announcements show as a banner on every game page until
  they expire or are ended, optionally also as a news item, and are listed at `GET /api/v1/announcements`. Maintenance mode
  answers every game page with a 503 message and every API call with `MAINTENANCE`, pauses the scheduler, and still lets a
  signed-in admin play. All three are enforced before routing by the new `AccessGate`, and admin pages are never blocked. The new
  classes are `BanService`, `AnnouncementService`, `MaintenanceMode` and `AdminToolsController`, with the config `admin_tools.*`
  and the migration `database/migrations/add_admin_tools.sql` (tables `bans`, `announcements`; maintenance settings live in
  `npc_settings`).
- **Universe creation and reset from the browser.** This is for servers without terminal access. Admin -> Universe now creates
  the universe on a fresh install (sectors and planets; the dashboard warns while there is none) and replaces the broken
  "Regenerate Universe" button (it called a method that did not exist) with a reset. The reset either keeps the players (all
  ships moved to sector 1; planets, sector defences, trade routes and known ports cleared) or wipes every account for a new game,
  and IP bans, announcements and admin settings survive both. A reset needs the admin password re-entered and `RESET` typed, and
  runs in one transaction. The generator moved from `scripts/create_universe.php` into the new `UniverseGenerator` service (bulk
  inserts: 5,000 sectors take about a second), and the script keeps its arguments, refuses to add to an existing universe, and
  gains `--reset=keep_players|wipe_all`. The config is `universe.*`.
