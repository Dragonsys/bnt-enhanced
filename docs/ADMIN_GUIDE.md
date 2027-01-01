# Admin Guide

This guide covers running a live server: the admin panel, rounds, settings, moderation, performance and backups.
Setting a server up is in [INSTALL.md](INSTALL.md), and the timed tasks are in [SCHEDULER.md](SCHEDULER.md).

- [The admin panel](#the-admin-panel)
- [Universe and rounds](#universe-and-rounds)
- [Settings and configuration](#settings-and-configuration)
- [Players and teams](#players-and-teams)
- [Bans, announcements and maintenance mode](#bans-announcements-and-maintenance-mode)
- [NPCs, news and rumours](#npcs-news-and-rumours)
- [Server performance](#server-performance)
- [Backups](#backups)
- [Images](#images)
- [Game list](#game-list)
- [Database upgrades](#database-upgrades)

## The admin panel

Sign in at **`/admin/login`** with the admin password you chose in the web installer. To change it, use **Admin ->
Settings -> Admin password**, which asks for the current password and saves the new one in `config/local.php`. With a
shell, `php scripts/set_admin_password.php` does the same, and a server that sets `ADMIN_PASSWORD_HASH` (see
[INSTALL.md](INSTALL.md#3-set-the-configuration)) changes it there instead. Bans, maintenance mode and a finished round
never block the admin pages, and a signed-in admin can still play to check the game.

**Wrong passwords are limited.** The admin login, the players' web login and `POST /api/v1/auth/login` all count wrong
passwords, and only wrong ones: a correct sign-in never uses any of the allowance. Once an address (or, for players, an
account) has used up its tries, the login is refused without looking at the password, even the right one, with "Too many
failed logins. Please try again in N minutes." (the API answers `429` with a `Retry-After` header). Players are counted per
address and per account (the email, whatever address it comes from), and the website and the app share the same counts. The
admin login is counted per address, with a tighter limit, because there is only one password. The four numbers are under
Admin -> Settings -> **Sign-in limits**: `security.login_ip_failures` (10), `security.login_account_failures` (5),
`security.admin_login_failures` (5) and `security.login_window_minutes` (15). Each of the first three is how many wrong
passwords get through in a row; after that one more try comes back every window divided by that number (with the defaults,
one every 3 minutes for an account or for the admin login), and a quiet address or account is back to its full allowance
after the window. Setting a limit to 0 turns it off. A correct sign-in clears the account's own count (and the admin
address's), but never an address's player count, so one good account cannot wash away another's guesses. The address is the
one the web server reports (`REMOTE_ADDR`), as for the password-reset limits: behind a proxy that does not pass the visitor's
address on, everyone shares the proxy's, so the address limits are then worth raising or switching off. Someone who keeps
guessing at an account can keep its owner out for the few minutes that count covers; a reset link or the admin's player
editor still works, since neither uses the login.

| Page | What it is for |
|------|----------------|
| **Dashboard** (`/admin`) | Game statistics and reminders (no universe yet, migrations pending, a newer release on GitHub) |
| **Players**, **Teams** | Browse, edit and delete accounts and teams |
| **Universe** | Create or reset the universe, the round, end the round, edit sectors |
| **Planets** | List and search every planet; edit a planet's owner, sector, colonists, defences, stores and production ([Planets](#planets)) |
| **NPCs**, **NPC Controls** | The NPC list, with a form to spawn NPCs; the global switches, budgets, alerts and the LLM worker's settings (OpenRouter key, API address, tokens) |
| **News**, **Rumours**, **Protection** | Review the Courier's news and rumour lines; newbie-protection overrides |
| **Events** | Galactic events: on/off, start or end one |
| **Missions** | Switch each goal mission on or off and set its goals, rewards, name and text ([Missions](#missions)) |
| **Bans**, **Announcements**, **Maintenance** | Running a live server (below) |
| **Contact** | The requests players send from the Contact the admin page: read, answer, mark done ([Contact requests](#contact-requests)) |
| **Database** | Migrations |
| **Performance**, **Backups** | Server health and backups (below) |
| **Images** | Replace the game's pictures with your own, or restore the shipped ones (below) |
| **Game list** | List the game on the public game list, with its description, player counts and addresses ([Game list](#game-list)) |
| **Settings** | 176 game settings in 22 groups, including the page style and width |
| **Logs**, **Statistics** | Admin and game logs; game statistics |
| **Replays** | Fights that used chance in combat, each played again roll for roll ([Chance in combat](#chance-in-combat)) |

## Universe and rounds

**Admin -> Universe** shows the universe status (layout, sectors, links, planets, players, NPCs, teams and modifiers)
and the current round.

- **Create the universe** (on a new server) by choosing the game mode and its settings, the map layout, the modifiers,
  and the number of sectors and planets. The modifiers are Living Galaxy, Smuggling, Sudden Death / Ironman, Scarcity
  (each port's trade limit and the restock rate), Fuel-Starved (energy per jump, drift cost), Wreck Fields (share left in
  a wreck, first-claim time, how long wrecks last) and Blind Navigation. Blind Navigation is only a tick box: unexplored
  sectors are hidden on the galaxy map, the long-range scan reaches one jump less and shows no ports in sectors the
  player has not charted, and the course plotter uses only links the player knows. NPCs are not affected. The numbers
  for each modifier are set per round on this form ([ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md)). Creating or resetting
  also gives a share of the planets to the NPC factions (see "NPC starting planets" below), and the result message says
  how many each faction got.
- **End the round now** (needs the admin password). The team with the highest score wins, the Hall of Fame entry is
  written and the game is locked until the next round.
- **Reset the universe** (needs the admin password and `RESET` typed to confirm) builds a new universe and starts a new
  round. There are two ways to do it:
  - **New map, keep the players** keeps accounts, ships, credits, IGB balances, teams, bounties and the news, and moves
    every ship to sector 1. Planets (owned ones too), sector defences, trade routes and known ports are deleted, and every
    ship's damage ranking totals start over.
  - **Start a new game** also deletes every player and NPC account along with their teams, messages, logs, bounties and
    news. Admin settings, IP bans, announcements and the Hall of Fame stay.

  A reset cannot be undone, so make a backup first.
- **Sector editor**: open a sector to change its name, zone, port type and stock, beacon, starbase and black-market
  flags, warp links and unowned planets. Sector 1 never holds a planet, so its page has no Create Planet form.

You can do the same from a terminal with `scripts/create_universe.php`
([INSTALL.md](INSTALL.md#from-the-command-line-1)). [ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md) explains modes, layouts and
modifiers. The universe size limits are the config keys `universe.*` and `game.sector_max` (5,000).

## Settings and configuration

Settings come from these places, each overriding the one before:

1. `config/config.php`: every default (never edit it: upgrades replace it);
2. `config/local.php`: this server's settings, any key of `config/config.php`, written by the installer and kept by
   upgrades ([INSTALL.md](INSTALL.md#3-set-the-configuration));
3. environment variables, optional, which win over `config/local.php` when set;
4. `config/game_modes.php`: each game mode's preset;
5. **Admin -> Settings** (`/admin/settings`): 176 settings in 22 groups (features, look, new players, turns,
   starbase prices, bank, lottery, planets, missions, law and bounties, newbie protection, free rebuild, rankings, self-destruct, repairs, chance in combat, travel, trade routes, events and combat, player alerts,
   communication), each checked against a range and taking effect on the next page load;
6. the current **round's** settings (mode, length, starting turns and credits, production and so on), fixed when the
   round starts.

A change on Admin -> Settings is stored in the database (`npc_settings`, key `section.name`) and applied over
`config/config.php`. Setting a value back to its default, or pressing **reset**, removes it. The list lives in
`src/Services/GameSettings.php`. NPC settings are on Admin -> NPC Controls. Database, mail, universe size and other
start-up settings go in `config/local.php` (or environment variables), and the NPCs' LLM prompts are in
`config/npc_prompts/`.

Version 3.0.0 added three groups of settings to Admin -> Settings. Under **Features** there is route ranking on the
Trade Routes page (`trade_routes.ranking`). Under **Turns** you can set when the "turns nearly full" warning shows
(`game.turn_warning_pct`, 90%). Under **Starbase prices** are the refit price, the price per ship level and the wait
between refits (`starbase.refit_price`, `starbase.refit_price_per_level`, `starbase.refit_cooldown_hours`).

Version 3.1.0 added **Look** -> **Deep Space page style** (`ui.deep_space`, off). When it is on, every page uses the
Deep Space style: a dark see-through panel over a blue nebula, with a sidebar menu grouped by Ship, Trade, Fight,
Planets, Talk, Round and More, and the captain's sector, turns and credits in the top bar. On phones the sidebar folds
behind a Menu button. The admin pages get a sidebar too, with the same menu on every admin page (Overview, Players,
Universe, NPCs, Server and Leave) and the current page marked. The setting applies to the whole game, and players do not
choose it. When it is off, the pages keep the classic style.

The same release added **Look** -> **Page width cap** (`ui.max_width`, 0). At 0 every page fills the browser window in
both styles, news stories and messages keep a comfortable line length, and the galaxy map grows on big screens. A number
of pixels caps the page width instead (1200 matches the look before 3.1.0, and anything below 800 counts as 800).
Players do not choose this either.

Version 3.2.0 brought several more settings groups.

**Free rebuild for small ships** (#160). The **Free rebuild** group has `rebuild.enabled` (on),
`rebuild.max_average_level` (8) and `rebuild.cooldown_days` (7). A destroyed ship without an escape pod is rebuilt at the
captain's next sign-in as the same ship if its average component level is at or below the limit. The average is taken over
the ten levels: hull, engines, power, computer, sensors, beams, torpedo launchers, shields, armour and cloak. The ship
keeps its levels, comes back repaired with 100 fighters, 100 armour points and 1,000 energy, and sits in sector 1 with no
respawn shield. It has no torpedoes, and its cargo and devices are lost. Credits, bank and planets are kept. A ship gets
one free rebuild per cooldown. After that a destroyed ship without a pod is gone, but the captain keeps the account: the
sign-in leads to a start-over page (`/start-over`, or `POST /api/v1/auth/start-over` over the API, issue #328) where they choose
a new name and ship type. That creates a brand-new ship, through the same code as registration, with the account's email and
password hash; nothing else carries over (no team, messages, contacts, missions, map, bank or alignment). The old ship row is
kept as it was, so its name, frozen score and Destroyed tag stay in the rankings, but it is retired: its email becomes
`retired-<id>@retired.invalid` (`ships.email` is NOT NULL UNIQUE), its password hash no longer matches anything, its API tokens
are deleted, its planets break away, its sector defences and trade routes are removed, its bounties are cancelled and its bank
account is emptied. The new ship copies `last_free_rebuild_at`, `last_respawn_shield_at` and `last_self_destruct_at` from the old
one, records the signup IP like any registration, and joins an Asymmetric Factions side as a new player does. A banned account cannot
start over, and the new name must be free. The old row points at its replacement (`ships.replaced_by`, from the update
`add_ship_replaced_by`; without it there is no link). Bans belong to the account, so they follow that link: a retired row in
Admin -> Players says that the captain moved to the new ship and links to it, a ban made from a retired row goes on the live ship
(the confirmation names the captain it landed on), lifting it lifts the ban for the whole account, and an active ban on any
earlier row of the chain still blocks the live ship. The page says when the next free rebuild would be possible. An escape pod always comes
first and works as before. There is no free
rebuild in Sudden Death / Ironman rounds, and NPCs respawn by their own rules. It needs the database update
`add_free_rebuild` (see below).

**Chance in combat** (#142) is described under [Chance in combat](#chance-in-combat) below, and its 20 settings are in
the **Chance in combat** group.

**Repairs** (#140). The **Repairs** group has these settings:

- `repairs.armor_price` (5): credits per armour point at a starbase, from 0 to 1,000,000,000. At 0 armour is free.
- `repairs.component_pct` (60): a damaged component level is repaired at this percentage of what that upgrade level costs
  to buy, from 0 to 1,000.
- `repairs.planet_enabled` (on): ships repair for free in a sector with one of their own planets.
- `repairs.planet_armor_pct` (0.5%): the share of the armour maximum, at least 1 point, that a ship gets back every 2
  minutes there.
- `repairs.planet_component_hours` (6): one level of each damaged component comes back for every this many hours since it
  was damaged or last repaired. At 0, component repairs there are off.

Players buy armour and repairs in the **Repairs** section of the Upgrades page (and over the API) at a starbase, at the
usual starbase alignment prices. The planet repair is the `planet_repair` scheduler task (every 2 minutes), which skips
NPC ships. Damaged components work at their level minus the damage in combat, the escape check and realspace flight.
Hull, power, computer and torpedo launchers can be damaged and repaired, but their loads stay as the upgrade level
allows. Damage is cleared by an escape pod, a free rebuild and an NPC respawn, and trimmed by selling levels back. It
needs the database update `add_component_damage` (see below). Until that is applied nothing breaks, armour can still be
bought, and the Repairs section says the update is needed.

**Score limit for towing** (#275). Under **Starbase prices**, `starbase.max_score` (0 = off, the default) sits next to the
hull-level limit `starbase.max_hull_level` (5). When the score limit is above 0, the `tow_large_ships` task (every 2
minutes) tows a ship out of sector 1 if its hull is above the hull limit **or** its score is above the score limit. The
captain gets the same Courier message, naming the rule that applied, and the destination is chosen the same way (a random
sector linked from sector 1). NPC ships are treated like players, and Citadel Control still overrides both rules, so
nobody is towed there.

The score is the Rankings score, the square root of the ship's net worth. It counts the ship, cargo, credits, planets
(their goods, colonists, fighters and credits) and the bank balance, so choose the value with care: a rich captain with a
small hull passes a low limit, and a captain's score also rises when their planets grow. To pick a value, open
**Rankings**, look at the scores of the players who should still be able to use sector 1, and set the limit above them.
The tow uses the stored score, the same number Rankings shows. The `ranking_update` task refreshes it every 30 minutes,
and a captain's own status page refreshes it too. Players see the limit in the Starbase Sector notice on the main page
and in the Player Guide.

**Docked ships wait for the tow** (#297). A captain who is docked at the sector 1 starbase is not towed in the middle of a
purchase. A ship counts as docked from the moment it opens the starbase's port page (or, over the API, uses a starbase
call such as trade, upgrade, repair, refit or buying a device) until it leaves: pressing **Exit Port**, moving, landing on a
planet or logging out ends it. The tow skips a docked ship and takes it on the first run after it has left. So that nobody
stays in sector 1 for ever by leaving the port page open, the wait has a limit: **Minutes the tow waits for a docked ship**
(**Starbase prices**, `starbase.tow_wait_minutes`, 15, from 1 to 1,440) counts from the first dock, and once it has run out the
next tow run takes the ship whether it is docked or not. The wait needs the database update `add_ship_docked`; until it is
applied the tow waits for nobody, as before.

**API tokens a player can hold at once** (**Communication**, `api.max_tokens_per_player`, 10, from 1 to 100) is the most
unexpired API tokens one player can have. The player's API Tokens page (`/settings/api-tokens`) refuses to make another
past it. Tokens made by signing in through the API count too, and they expire after 90 days. Lowering the limit does not
remove tokens already made.

**Goal missions** (#268). The **Missions** group has `missions.enabled` (on), `missions.trader_min_value` (1,000, from 1:
the credits a trade must move to count for the Trader mission) and one reward per mission line: `missions.reward_trader`
(20,000), `reward_merchant` (50,000), `reward_explorer` (25,000), `reward_builder` (250,000), `reward_bounty_hunter`
(100,000) and `reward_warrior` (50,000), each from 0 to 1,000,000,000. A reward setting is what the **first tier** of that
line pays. The second tier pays 3 times that and the third 10 times, and the goals are as follows:

- Trader: 50, 250 and 1,000 trades of at least 1,000 credits
- Merchant: 1 million, 10 million and 100 million credits traded
- Explorer: 50, 200 and 500 sectors visited
- Builder: 1, 3 and 10 bases built
- Bounty Hunter: 1, 5 and 20 bounties collected
- Warrior: 1, 10 and 50 ships destroyed

Those are the defaults. [Admin -> Missions](#missions) can switch a single mission off and set its goals, rewards, name and
text instead, and a reward set there replaces the setting for that mission. A player claims the open tier of a line on the
Missions page (or through the API). A tier is paid once, and the next one opens when it is claimed. Progress is counted
while missions are switched off too, so switching them on finds it, but while they are off the page says so and nothing can
be claimed. NPC ships are never counted and cannot claim. Missions belong to the round, so every universe reset (keeping
the players or wiping them) clears the counters and the claims, though credits already paid stay. The reward settings
change what later claims pay, not claims already made. The totals live in the generic table `player_counters` (one row per
ship and counter key), which is meant to be shared with later features such as a starter checklist. It needs the database
update `add_missions` (see below).

**The galaxy lottery** (#137). The **Lottery** group has nine settings. `lottery.enabled` (on) switches the whole lottery
on or off: off, the Lottery page and its menu link disappear, tickets cannot be bought and no draw runs. A Sudden Death /
Ironman round has no lottery either, whatever this says. Tickets cost `lottery.price_pct` percent of the buyer's score
(1, from 0 to 100; the stored score, the one Rankings shows) but never less than `lottery.min_price` (1,000 credits), and a
mega ticket costs `lottery.mega_multiplier` times that (5). A captain may hold `lottery.weekly_max_tickets` (10) weekly and
`lottery.mega_max_tickets` (5) mega tickets in one draw. `lottery.payout_pct` (75) is the share of every ticket price that
goes into the pot, and the rest is gone from the game, which makes the lottery a credit sink. `lottery.weekly_no_winner_pct`
(25) and `lottery.mega_no_winner_pct` (50) are the chances that a draw finds no winner and passes its whole pot to the next
draw of the same kind. Changing a price, limit or percentage affects only later purchases and draws, and the pot is never
recalculated.

The weekly draw falls due every Monday at 00:00 and the mega draw on the 1st of each month at 00:00, in the server's time
zone (PHP's, `date.timezone`). The `lottery_draw` scheduler task checks every 10 minutes, so a draw happens within about 10
minutes of its time, or at the next page load or cron run after a gap. A draw is settled once: if the scheduler was down for
weeks, the first run afterwards settles one draw of each kind and the next one is the coming Monday or 1st. Tickets bought
after the draw time but before it has run go into the following draw. Each draw is one row in `lottery_draws`, with the
tickets in `lottery_tickets`; a win is paid straight to the winner's ship credits and gets a "Lottery winner" or "Mega lottery
winner" news item (type `lottery`, in the Events filter and on the front page section). A mega draw that finds no winner gets a
news line too, a weekly rollover does not. A universe reset (keeping the players or wiping them) starts the lottery over, and
the credits already paid out stay. Computer players (NPCs) never buy tickets. The lottery needs the database update
`add_lottery` (see below).

Some settings are only in `config/local.php`:
- `ship_types.caps`: the [ship class limits](#ship-class-limits);
- `known_ports.stale_hours` (24): how old a saved port price may be before the route ranking leaves it out;
- `trade_routes.ranking_max_ports` (60, at most 500): how many recently priced ports the route ranking compares;
- `alignment.starbase_paragon_discount_pct` (5, at most 15): above 15 buying levels and selling them back would pay;
- `modifiers.scarcity`, `modifiers.fuel_starved`, `modifiers.wreck_fields`: the defaults the Universe form starts from;
- `modifiers.blind_navigation.scan_range_penalty` (1): jumps a Blind Navigation round takes off the long-range scan (never below range 1);
- survey probes, sold at starbases in every round: `starbase.survey_probe_price` (25,000), `devices.max_survey_probes` (10)
  and `devices.survey_probe_range` (3, at most 10); all three are also on **Admin -> Settings**;
- the Courier interviewing NPCs: `news.interview_npcs` (true), `news.npc_ai_answers` (true; an LLM-run NPC writes its own
  answer) and `news.npc_ai_timeout` (15 seconds); see [ALIGNMENT_AND_NPCS.md](ALIGNMENT_AND_NPCS.md#the-courier-talia-venn);
- `database.migration_lock_timeout` (10) and `database.migration_statement_timeout` (120): seconds a migration may wait for
  a table lock and run at most ([Database upgrades](#database-upgrades)).

## Players and teams

**Players** lists every player account, with banned ones marked. NPC ships are left out and are managed under
**NPCs**, and the dashboard's player counts and recent activity leave them out too. Click a column heading to sort the list by it and again to reverse it (ID, name, email, score, credits, turns, team or last login); the sort applies before the first 100 players are taken, so it finds the richest or the longest-idle player, not just the best of 100 already chosen, and it is kept while you search. A player's **Edit** page changes their
ship and account and links to the ban form (**Ban this player...**). **Create reset link** makes a password-reset link you
can send by hand when the server has no email. The **Alignment** button beside each player opens their alignment page,
where you adjust their alignment or clear Wanted (a reason is required and goes into the alignment log). **Teams** lists
and deletes teams.

The **Ship** section of the Edit page changes the ship itself: its name, type and sector, the ten component levels (0 up to
the ship class's limit, see [Ship class limits](#ship-class-limits)), cargo, fighters, torpedoes, armour points and
devices. Nothing is saved unless every value is a valid whole number and the loads fit the ship at its new levels. Holds
come from hull and type, energy from power, fighters from the computer, torpedoes from the launchers and armour points
from armour, and none may go above 2,147,483,647. Device counts stay within their limits under `devices` in the config,
and emergency warp drives and mine deflectors stay within 2,147,483,647. Only the values that changed are written, and
moving a ship to another sector takes it off any planet it is on.

The player part of the Edit page checks the captain's name (1-50 characters) and the email address, makes sure neither is
used by another player, and keeps credits, turns and score within what the database holds. Every saved change to a player
or a ship is written to the PHP error log (`BNT admin edit: ...`, with the old and new values and the admin's IP address;
email addresses are not written), so an edit can be traced later.

**Must change password at next login (#269).** The **Player Information** part of the Edit page has a switch that makes a
player choose a new password, for example after a leaked or shared password. Saving it on does three things at once.
First, all of the player's API tokens are revoked, so an app or script signed in with the old password stops working
straight away (the API answers 401 for the old tokens). Second, from the player's next page on, the game shows only the
change-password page (`/settings/password`, also linked from the Status page) and sign out, whether they were signed in at
the time or sign in later, and any other page or game action sends them to it. Third, the API's `auth/login` refuses to
give them a new token (`403 PASSWORD_CHANGE_REQUIRED`) until the password is changed.

The player gives the current password and picks a new one, within the usual length limits (`security.password_min_length`
and `security.password_max_length`). That clears the switch and revokes any API token again, so apps sign in again with the
new password. Finishing a password reset from an email link or the **Create reset link** button clears the switch too,
which is the way out for a player who has forgotten the current password. Saving the switch off clears it without a
password change, and revoked tokens stay revoked. Leaving the switch as it is, in a form saved for other changes, changes
nothing about it. Both changes go into the admin log line (`must_change_password: false -> true; api_tokens: 3 -> 0`), and
the message after saving says how many tokens were revoked. NPC ships have no password and cannot be switched. The switch
needs the database update `add_forced_password_reset` (the column `ships.must_change_password`). Until it is applied the
Edit page says so and the switch is not offered, and nothing else breaks.

**Component damage (#140).** Below the Ship section the Edit page has a **Component damage** box. It lists each damaged
component of the ship (its level, the damage and the working level), with a **Clear** button per row and **Clear all
damage** for the whole ship. Clearing is written to the admin log (`BNT admin edit: ... damage beams: 2 -> 0`) and needs
no other change on the form. Components are only damaged by the chance-in-combat rolls (a damaging hit, or an escape that
costs a level; both off by default, see [Chance in combat](#chance-in-combat)), so the box is where you undo that damage,
or damage from a test. It needs the database update `add_component_damage`, and until it is applied the box says so.

**Damage ranking (#319).** The Rankings page has a **Damage** tab beside Score, and a captain's profile and the API show the
same figures. Every ship keeps four totals for the round, in columns of the `ships` table: `round_ships_destroyed`,
`round_fighters_destroyed` (enemy fighters destroyed in ship fights, by both sides of a fight), `round_planet_damage` (planet
fighters destroyed, in planet attacks and bombing runs) and `round_planets_taken`. A ship destroyed counts for whoever's ship,
planet or sector defences destroyed it, NPCs included; a ship that destroys itself (self-destruct) and rogue defences count
for nobody. The damage score is those four totals times four weights. All five settings are in the **Rankings** group on
Admin -> Settings: `rankings.damage.weight_ship` (100), `rankings.damage.weight_fighter` (1),
`rankings.damage.weight_planet_damage` (1) and `rankings.damage.weight_planet_taken` (50), each from 0 to 1,000,000, and
`rankings.damage.enabled` (on), which hides the tab, the profile lines and the API field (`damage` becomes `null`) while the
totals keep counting. A change to a weight reorders the ranking at once, because the score is worked out when the page is
shown. A new universe, with either the keep-players or the wipe-everything reset, starts the totals over, since they belong
to the round. Self-destruct and the Ironman restart leave them alone. The columns come with the database update
`add_damage_ranking`; until it is applied nothing is counted, the tab and the profile lines are hidden and the API
`damage` field is `null`, and the game plays on as before.

**Self-destruct (#273).** A captain can scuttle their own ship and start over (Status -> Self-destruct on the web, `POST
/api/v1/game/self-destruct` over the API; the player's side is in the Player Guide). Three settings in their own **Self-destruct**
group on Admin -> Settings control it: `self_destruct.enabled` (on) switches it off for everyone,
`self_destruct.combat_lockout_hours` (24, from 0 to 720; 0 = no lockout) refuses it for that long after the ship attacked or was
attacked (read from the attack logs, so it also covers fights a captain did not start), and `self_destruct.cooldown_days` (7,
from 0 to 365; 0 = none) is how long the same account waits before doing it again. The captain types the ship's name to confirm.
It is never available in a Sudden Death / Ironman round, to NPCs, or to a destroyed ship. In one transaction, with the ship and
the bank account locked, the ship is reset to a brand-new ship of the same type (the same starting values as a new signup; the
Ironman restart shares the list), the IGB balance and loan are cleared, Wanted status, alignment and infamy go back to a new
captain's, every bounty on the ship is cancelled (a player bounty closes as an expired one does, so its placer gets the usual
`alignment.player_bounty_expiry_refund_pct` back in the IGB, and Federation and Pirate Havens bounties are deleted), the planets
break away as in planet independence (derelict, with 75-100 percent of their defences, markets closed, no news item for each
planet and no message), the captain's sector fighters and mines and trade routes are deleted, and a system news line (type
`self_destruct`) says so. The ship drops no salvage, gets no respawn shield, and `ships.last_free_rebuild_at` is set so that a
death soon afterwards gets no free rebuild. Team, messages, contacts, mission progress and Hall of Fame records stay. The
time of the last one is kept in `ships.last_self_destruct_at`, which needs the database update `add_self_destruct`; until it is
applied the Self-destruct page and the API say that the update is needed, and nothing else changes.

An edit that is not saved always says so. A red message at the top of the Edit page names what was not saved and why: a
value that is not a whole number or is outside its range, a name or email address that is not valid or is taken, a load
that does not fit the ship, a field the form does not know, an expired form, a player that no longer exists, or a database
error. Nothing is changed, and the form keeps what you typed so you can correct it. The pages use no browser pop-up
checks, so every message comes from the server. A save that would change nothing says "Player unchanged" or "Ship
unchanged". If the admin session ended while the form was open, the sign-in page says the edit was not saved.

### Ship class limits

Each ship class stops at its own highest level per component, somewhere between 35 and 50. A Scout's hull and armour stop
at 35, a Warship's cloak at 35, and a Balanced ship goes to 45 on everything, and the Upgrades page shows this as "12 of
35". To change a limit (up to 50), set it under `ship_types.caps` in `config/local.php`, for example
`'ship_types' => ['caps' => ['scout' => ['hull' => 40]]]`. When a limit is lowered, the scheduler's `fighter_degradation`
task sells the levels above it back at the usual half refund within about 6 minutes. It also removes the energy,
fighters, torpedoes and armour points the lower levels cannot hold, and sends the captain an inbox message. NPC ships are
left alone. The scheduler is held between rounds, so the change waits for the next round.

## Planets

**Planets** (`/admin/planets`, in the Universe group of the menu) lists every planet, 50 to a page, with its name, sector,
owner ("nobody" when it has none, "NPC" marked), colonists and whether it has a base. The search box matches the planet's
name, its owner's name or a sector number. Its headings sort the whole list, across every page: click one to sort by ID, name, sector, owner, colonists or base, and again to reverse it. Next and Previous keep the sort and the search. **Edit**, which also sits beside each planet on a sector's page under
**Universe**, opens the planet editor. Planets are still created and deleted on the sector's page.

The editor lets you change:

- the **name** (1-100 characters);
- the **owner**: any player or NPC that is not destroyed, or Nobody. To give a planet to a faction, pick its holder, which is
  listed first under "Faction holders" ("Guild Holdings (Merchant Guild)", "Federation Holdings", "Xenobe Brood" and "Free
  Captains' Holdings"). The holders exist once a universe has given planets to the factions (see NPC starting planets
  below). Other NPCs are shown with their faction, for example "Name (NPC, Xenobe Raiders)". A new owner takes the planet
  the way a capture does: the planet stops being shared with the old owner's team and is no longer derelict or defeated. If
  you also change the Defeated box in the same save, your choice for that box stands;
- the **sector**, which must exist and cannot be sector 1, since no planet may be there;
- **colonists**, **fighters** and **torpedoes**, and the **Has a base** and **Defeated** boxes;
- the **Unrest** box, "can declare independence when neglected" (ticked by default, and shown once the database update
  `add_planet_independence` is applied). Untick it and that planet never gets unrest warnings or break-away rolls, however
  long its owner stays away (see Neglected planets below). Unticking it also clears the planet's warnings and roll. Ticking
  it again counts as tending the planet, so its clock starts over and it gets no warning or roll until it has been
  neglected for the full time again;
- the **Restless now: skip to the 14-day mark** box (30 days for a planet with a base; the days come from the settings),
  beside the Unrest box. Tick it and save to make the planet restless at once. Its clock jumps to exactly that mark, the
  owner gets the "restless" Courier warning immediately (the earlier warnings are not sent late), and the planet rolls its
  daily chance from the next hourly run of the `planet_independence` task, so it may break away then. The box shows ticked
  while the planet is at or past the mark, and unticking it and saving calms the planet with a fresh clock, as if the owner
  had just tended it. It only works for a planet a player owns that can have unrest. For an NPC's planet, an unowned or
  independent one, a faction capital or relay, a planet whose Unrest box is unticked (also in the same save), or when the
  game-wide setting is off, the save is refused with the reason and nothing is saved, and the box is shown disabled with
  the reason. A ship of the owner landed on the planet tends it again at the next run, which undoes the jump. The box
  counts as a changed field (and goes in the audit log) only when its state changes;
- the stores: **ore**, **organics**, **goods**, **energy** and **credits**;
- the planet's **Market** (issue #158), for a planet that has an owner. The box shows what the owner sees on their Manage page: whether
  the market is open, a price per unit and a reserve for ore, organics, goods and energy (a blank or 0 price keeps a good
  off the shelf), who may buy (everyone, or only the owner's team) and whether ships with a bounty are refused. It follows the
  same rules as the owner's own save, including the price cap (`planet_market.max_price`), and a wrong value refuses the
  whole save, planet fields included. Saving it does not count as the owner tending the planet, so it never resets the
  neglect clock. A planet with nobody on it shows a short note instead, because a planet needs an owner to run a market. If
  you pick a different owner in the same save, the market closes and starts empty for the new owner, as it does on any change of
  hands, and whatever the box held is ignored. Until the database update `add_planet_markets` is applied, or while
  `planet_market.enabled` is off, the box only says so, and the rest of the planet still saves. Each market field that changes
  is listed in the `BNT admin edit` log line (`market_open`, `market_access`, `market_refuse_bounty`, `market_price_<good>`,
  `market_reserve_<good>`) and counts toward the "fields changed" message;
- the six **production** shares (ore, organics, goods, energy, fighters, torpedoes), which are numbers from 0 to 100 with
  up to two decimals and must add up to exactly 100. The page shows the running total. The database keeps the shares as
  single-precision numbers, so a few decimal splits that add up to 100 on paper (for example 6.30, 0.01, 0.01, 0.01, 0.01
  and 93.66) do not add up there. The editor checks this with the database's own arithmetic and says so instead of
  failing. Whole numbers always work.

The planet's team share, derelict flag, Xenobe hive flag, wonder tier, faction side and role, and creation date are shown
under **Not editable here**. The ones that come from a later database update appear once it is applied.

The editor checks input the way the player editor does. Counts are whole numbers from 0 up to what their database column
holds (2,147,483,647 for fighters and torpedoes), and nothing is saved unless every value is valid. A refused save says
what was not saved and why at the top of the page and keeps what you typed. A save that would change nothing says "Planet
unchanged", a planet deleted while the form was open says so, and an ended admin session is reported on the sign-in page.
Every saved change is written to the PHP error log (`BNT admin edit: planet ...`, with the old and new values and the
admin's IP address).

## Chance in combat

By default ship fights are fixed, so the same two ships always give the same numbers. **Admin -> Settings -> Chance in
combat** (`combat_chance.enabled`, **off by default**) turns on four rolls. With the master switch off, every fight gives
exactly the results it always did, whatever the other settings say. Each roll has its own switch, which counts only while
the master switch is on, and every number is a setting:

- **Hit chance and damage spread** (`hit_enabled`): the shooter hits with a chance of `hit_base_pct` (85) plus `hit_per_beam_pct` (5)
  for each level of its beams minus `hit_per_engine_pct` (5) for each level of the target's engines, kept between `hit_min_pct`
  (10) and `hit_max_pct` (95). A hit does its damage varied by up to `spread_pct` (10) either way; a miss does none. The
  attacker rolls, and so does the ship fired at for its return fire (half its beams, as before). Fighters and torpedoes are used
  up whether the shot hits or not.
- **Component damage** (`damage_enabled`): a hit that did damage (after the shields) and did not destroy the ship has a
  `damage_chance_pct` (30) chance to knock 1 to `damage_max_levels` (2) levels off one component of the ship it hit, chosen at random
  among its beams, shields, armour, engines, cloak and sensors that have a level (never more than the level it has). The damage stays
  until repaired: at a starbase or slowly on the captain's own planet, see [Repairs](#settings-and-configuration), and the admin
  can clear it in the player editor. Without the database update `add_component_damage` this roll does nothing.
- **Lucky hit** (`lucky_enabled`): a return hit that lands has a `lucky_chance_pct` (5) chance to do `lucky_multiplier` (2) times its
  damage. It is the defender's chance only.
- **Escape chance** (`escape_enabled`): getting away is a roll instead of the fixed check. The chance is `escape_base_pct` (30)
  plus `escape_per_level_pct` (10) for each level of the defender's better advantage, its engines (with the ship type's speed
  bonus) over the attacker's engines or its cloak over the attacker's sensors (the same factors the fixed check uses), kept between
  `escape_min_pct` (5) and `escape_max_pct` (95). A ship that gets away has a `escape_damage_pct` (20) chance to lose a level of
  its engines, shields or armour (one of them, at random).

Attack previews and NPC targeting still use the expected values (the attack rating and the fixed escape check), and only a
real fight rolls. Every random number comes from one seedable generator (`src/Services/CombatRng.php`, a small xorshift on
plain integers, so a seed gives the same rolls on every PHP version). A fight that used chance stores its seed and what a
replay needs with its attack log. That is the two ships at their working levels, the settings it used, and the skill and
ship type multipliers, with no account data.

**Admin -> Replays** lists these fights. **Replay this fight** plays one again from its seed, showing each roll in order,
the notes the players saw, the damaged components and whether the result matches the log. A replay only reads, so nothing
in the game changes. This needs the database update `add_combat_replay`. Until it is applied fights still roll and report
their seed, but nothing is stored and Admin -> Replays says so. The fight report tells the captains when a roll mattered (a
miss, a lucky hit, damaged components, the escape roll), and the API returns the same in `data.chance` (see the API
documentation).

## Bans, announcements and maintenance mode

Existing servers apply `add_admin_tools.sql` first (Admin -> Database).

**Bans.** You can ban a player (by name or ship id), an IP address or range (`203.0.113.0/24`), or both, for 1, 3, 7 or 30
days or permanently, with a reason the player is shown. A banned player is signed out on their next page, cannot log in on
the web or over the API, and their API tokens stop working. An IP ban shuts that network out of every game page, sign-up
included. Bans can be lifted early, and past bans stay listed. NPCs are not banned, so use the NPC pages for them.

**Announcements.** An announcement is a message at the top of every game page (the newest three are shown,
`admin_tools.banner_limit`). It runs for a set time (1, 2, 6 or 12 hours, or 1, 3 or 7 days) or until you end it, and it
appears as a notice or, in red, as "Important". It can also be posted to the news, and it is served at
`GET /api/v1/announcements` too.

**Maintenance mode.** While it is on, every game page answers 503 with your message and an optional "expected back" time,
and every API call fails with `MAINTENANCE`. Admin pages keep working, and scheduled tasks pause until you switch it off.

## Missions

Version 3.2.0 added this page (#292). **Admin -> Missions** (`/admin/missions`) changes the goal missions that players claim
rewards from (see [Settings and configuration](#settings-and-configuration) for the first-tier reward settings). Each of
the six missions (Trader, Merchant, Explorer, Builder, Bounty Hunter, Warrior) has its own box with these fields:

- **Switched on**: untick it to switch that one mission off. A mission that is off is hidden from the Missions page and the
  API (`GET /api/v1/game/missions` leaves it out) and cannot be claimed (`MISSIONS_OFF`). Players' progress keeps
  counting, so switching the mission on again finds it. The game-wide switch `missions.enabled` in Admin -> Settings
  still turns all of them off.
- **Name** and **Text**: what players see (40 and 300 characters). Blank means the default.
- **Goal** and **Reward** for each of the three tiers: the amount of the counter the player needs (for example 50 trades)
  and the credits the tier pays. Goals are whole numbers from 1 and must rise from tier to tier. A reward is a whole
  number from 0, and a reward of 0 still completes the tier. The unit (trades, credits traded, sectors explored, bases
  built, bounties collected, ships destroyed) cannot be changed. Without this page a tier pays the Settings reward times
  1, 3 and 10, and saving here sets all three rewards as typed.

The box shows the defaults under its heading, marks a mission you changed, and has **Reset to defaults** for it. A mission
you never save keeps the built-in goals, texts and the Settings rewards, so a game that never opens the page plays as
before. Saving a mission with exactly the defaults removes its saved row.

**Smallest trade that counts** is at the top of the page and is also `missions.trader_min_value` in Admin -> Settings ->
Missions (default 1,000, from 1 to 1,000,000,000,000). A port trade adds to the Trader mission only when it moves at least
this many credits. The default Trader text names the number, and trades already counted stay counted.

**Changing missions while a round runs.** Progress is a running total and claims are kept. Lowering a goal lets every
player who is already past it claim that tier at once, meaning the next open tier, since tiers still open one after
another. Raising a goal never takes back a tier already claimed, but players who have not claimed it yet must reach the
new goal. Changed rewards pay from the next claim on and never change claims already made. A universe reset clears
counters and claims as before, but keeps your changes.

Every saved change (and every reset or Trader minimum change) is written to the server's PHP error log as a `BNT admin edit:
mission <key> by admin from <address>: ...` line with the old and new values. The text itself is only noted as changed.
Missions need the database update `add_mission_settings` (Admin -> Database). Until it is applied every mission plays on its
defaults, the page says so, and the missions cannot be saved (the Trader minimum can).

## Badges

Version 3.3.0 added achievement badges (#267). They sit on a captain's profile and in the API, they are for show, and they
pay nothing: no credits, no skill points. There is no admin page for them. The switch `badges.enabled` (on by default) is in
**Admin -> Settings -> Features**, and it only hides the badge case and the API's `badges` field: badges keep being earned
while it is off, so switching it on again shows them all.

Five badges (Trader, Commander, Colonist, Warrior and Veteran) are tiered and follow the milestone levels
(`milestones.levels.<kind>` in `config/local.php`: `trade_volume`, `score`, `planets`, `kills` and `turns_used`). The tier
a captain gets is how many of those levels they have reached, shown as a Bronze, Silver, Gold and Platinum ring, so a kind
with three levels stops at Gold, and a kind whose levels you set to an empty list has no badge. They are saved by the same
`milestone_news` task (every 30 minutes) that posts the milestone news, so they need `milestones.enabled` to be on; a tier can
take up to half an hour to show. The first use of badges after the database update (a profile or API view, or the next run of that task) also turns the levels already recorded into badges,
and looks through the game's records for the one-time badges (100 explored sectors, a collected bounty, a lottery win, a
founded team and a Xenobe attack survived), with the original dates where the records have them.

Five badges are earned once, and are saved at the moment it happens: **Explorer** (the 100th different sector visited,
counted in the explored-sector record, so a sector only scanned or surveyed does not count), **Bounty Hunter** (the first bounty
a captain collects), **Raid Survivor** (a Xenobe raider attacked the captain's ship and the ship was not destroyed when the fight
ended; the police, other captains, mines and planets do not count), **Lottery Winner** and **Team Founder** (the captain who
creates a team, not those who join it). NPCs never earn a badge. Badges belong to the ship: a universe reset keeps them, a
destroyed ship keeps its own, and a captain who starts over after losing a ship gets a new ship with none. They come with the
database update `add_player_badges`.

The pictures are `public/assets/art/badges/<key>.webp` (square, transparent), one per badge key. A badge without its picture
shows as a plain circle with its first letter, so a server works without them. They are shipped files, not
**Admin -> Images** slots; to use your own, replace the file with one of the same name (see [ARTWORK.md](ARTWORK.md)).

## Contact requests

Version 3.2.0 added this feature (#266). Signed-in players can write to you from **Contact the admin** (`/contact-admin`,
linked from the Status page and the Player Guide page). They pick a category (Bug, Report a player, Question or Other) and
write a subject (100 characters) and a message (2,000). It needs the database update `add_contact_requests` (Admin ->
Database), and until it is applied the player page and **Admin -> Contact** say so. NPC ships cannot send requests.

**The inbox** (**Admin -> Contact**, `/admin/contact`) lists the open requests with the player, category, subject and time.
Unread ones come first and in bold, followed by the other open ones, and the **Done** and **All** buttons show the closed
ones. The dashboard shows a reminder with the number of unread requests. Opening a request marks it read and shows the
whole message, with a link to the player's edit page and the ban form.

**Answering.** Type a reply on the request's page and press **Send reply**. The reply goes to the player as an in-game
message from the Galactic Courier ("Re: <subject>") and is kept with the request, so the player also reads it on the
Contact the admin page. A request can be answered more than once, and later replies are added below the earlier ones. The
tick box **Mark the request done after sending** is on by default. **Mark done without a reply** and **Open again**
change only the status. The game never deletes requests, except together with the player's account.

**Settings** are under Admin -> Settings -> **Communication**. `contact.daily_limit` (default 5, from 0 to 100) is the most
requests one player can send in any 24 hours, counted from their own requests, and the page shows the player how many they
have used. At 0 the page is closed. `contact.email_admin` (off by default) also emails each new request to the address in
`contact.admin_email`. That address and outgoing mail are set in `config/local.php` (for example
`'contact' => ['admin_email' => 'admin@example.com']`, with the `mail` section described in [INSTALL.md](INSTALL.md)).
With mail off or no address, nothing is emailed and requests only wait in the inbox. A failed email never stops a request
from being saved.

## Player alerts

Version 3.3.0 added this feature (#276). The Galactic Courier now messages a player when something is done to them:
their ship is attacked (or destroyed), a planet of theirs is attacked, bombed, captured or scanned, a bounty is placed on
them, or a ship buys goods at the market of one of their planets (#158). Each message names who did it, as the Attack Logs do, except for an anonymous bounty, which gives the amount and never
the placer. NPCs are never messaged, and nobody is messaged about something they did to themselves. The messages come
from the Courier like the other system notices, so a player cannot block them, and they need no database update.

Repeats are bundled so an attack run does not flood an inbox. If the same kind of thing happens again while the earlier
message is still unread and not older than the window, that message is rewritten ("Your ship was attacked 3 times in the
last hour, by Xavier and Yolanda.") instead of a new one being sent. Planet messages are counted per planet, and a ship that
was destroyed always gets a message of its own. A message that has been read, or is older than the window, is left as it
is and the next event gets a new one. The earlier message keeps the time of its first event.

**Settings** are under Admin -> Settings -> **Player alerts**. `alerts.ship_attacked`, `alerts.planet_attacked`,
`alerts.planet_captured`, `alerts.bounty_placed`, `alerts.planet_scanned` and `alerts.market_sale` (a ship bought goods
at one of their planet markets) are switches, all on by default, and turning one off stops that kind of message for everybody. `alerts.bundle_minutes` (default 60, from 0 to 1440) is how long a message
stays open to repeats, and 0 turns bundling off so every event gets its own message. A scan counts whenever it ran, even if
it found nothing, and a scan that was refused (wrong sector, no turns) sends nothing. Sector defences (mines and fighters
left in a sector) do not send a message, and neither do the Federation's automatic bounties.

**Alerts by email (#317).** A captain can tick **Email me alerts while I'm away** under Alert emails on their Status page (off by
default, and shown only while the server can send mail). A captain counts as away when they have not loaded a page for
`alerts.email_away_minutes` (default 15, from 1 to 1440). Alerts that come in while they are away are marked, and the scheduler task
`alert_email` (every 2 minutes) sends each such captain one plain-text email that lists the unread marked alerts, at most one
email per captain every `alerts.email_min_gap_minutes` (default 60, from 5 to 10080). Alerts that came in while the captain was
active stay in the inbox only, a captain who reads an alert in the game before the email goes out is not mailed about it,
and each alert is sent once. A repeat that is folded into an unread message after its email went out marks that message
again, so the next email carries the new count. The inbox messages are the same as before. The email has a greeting with the
ship's name, the alert lines, a link to the game, and a line saying where to turn the emails off. The link is left out
when `app_url` is not set in `config/local.php`, because the address of a request that happens to run the scheduler cannot be
trusted for a link in an email. Nobody is mailed without an address, with a banned account, or while the mail driver is
`none` (the game does not check email addresses, so there is no verified state to wait for). The switch `alerts.email_enabled`
(on by default) turns the feature off for everybody; with the mail driver set to `none` it does nothing anyway. It needs the
database update `add_alert_email`; until it is applied the option is hidden and nothing is sent.

## NPCs, news and rumours

The NPC factions, the optional LLM worker, the Galactic Courier, rumours and newbie protection have their own guide,
[ALIGNMENT_AND_NPCS.md](ALIGNMENT_AND_NPCS.md). In short, **NPCs** lists every NPC with its actions and the LLM's decisions,
and it has a **Spawn NPCs** form. The NPC table sorts in the browser when you click a column heading (a second click reverses it). **NPC Controls** holds the global switches, budgets and alerts, along with the LLM
worker's OpenRouter key, API address and token status (with **Issue tokens now**). **News** and **Rumours** are where the
Courier's articles and rumour lines wait for review when review mode is on. Rumour lines can be ticked and approved or
retired together, or approved all at once with **Approve all pending**. **Protection** overrides newbie protection for a
player, and **Events** controls galactic events (config `events.*`; the pirate raid threshold `events.pirate_min_credits`
is also on Admin -> Settings -> Events and combat).

## Server performance

**Admin -> Performance.** Every page and API request is timed and added to an hourly total for its route, using the
router's pattern (for example `/admin/players/:id/edit`, or `(none)` for a URL no route matched). The page shows:

- requests, average and slowest times, errors (HTTP 500+), slow requests (over `metrics.slow_ms`, 1,000 ms) and peak
  memory for the last hour, day and week, and requests hour by hour for the last day;
- the slowest and busiest routes;
- each scheduled task's runs, failures and times over the last day, what its latest run reported (for example
  `police_dispatch`'s "Wanted 15, assigned 0, ..."; cron's own output is usually thrown away), and when cron last ran;
- PostgreSQL's size, connections, cache hits, transactions, deadlocks and largest tables;
- PHP's version, memory and OPcache, plus the machine's load and free disk space.

Totals and the scheduler's log are kept for `metrics.keep_days` (14; the `metrics_prune` task). To stop the timing, set
`'metrics' => ['enabled' => false]` in `config/local.php` (or `METRICS_ENABLED=false`). Existing servers apply
`add_request_metrics.sql` first.

## Backups

**Admin -> Backups**, or `scripts/backup.php`, saves the whole game database in one gzipped file. PHP writes it without
needing `pg_dump`, inside one snapshot, so the game keeps running.

- You can make a backup with an optional note, and also download, upload, delete and restore them.
- To restore, type `RESTORE` to confirm. A backup of the game as it is now is made first, and then the restore runs in one
  transaction (foreign keys dropped, every table emptied and reloaded, sequences set and the keys put back, which checks
  the data), so a damaged or unsuitable backup changes nothing.
- A backup made before later migrations restores into the newer database. One made after migrations this server lacks is
  refused until they are applied.
- The maintenance switch stays as it is, and the timed tasks start again from the restore rather than catching up on the
  time since the backup.
- The scheduler's `backup` task makes automatic backups every `backup.auto_hours` (`BACKUP_AUTO_HOURS`, 24; 0 = off) and
  keeps the newest `backup.keep` (7) of them. Other backups are only deleted by hand.
- Backups live in `backup.dir` (`BACKUP_DIR`, default `storage/backups`, outside the web root, and the web server must be
  able to write there). Copy them somewhere else too, because a backup on the same disk does not survive the disk.

```bash
php scripts/backup.php --note="before the reset"   # make a backup
php scripts/backup.php --list                      # list them
php scripts/backup.php --verify=NAME               # check one is whole and fits this database
php scripts/backup.php --restore=NAME --yes        # replace the game with it (NAME may be a path to a file elsewhere)
php scripts/backup.php --restore=NAME --yes --no-safety-backup   # ...without the backup made first
php scripts/backup.php --help
```

The script's exit status is 0 when it finished, 1 when it failed and 2 when it was used wrongly.

## Images

**Admin -> Images** (`/admin/images`) replaces the pictures the game shows with your own, without a shell or a file
manager. There is one card for each of the 16 pictures: the game logo, the six ship classes, the orbital station, the starbase, the
terran, pirate, Federation, NPC and player planets, the sector nebula and the Deep Space background. A card shows the
picture now on every page, its name, whether it is the **Original** or a **Custom upload**, the size to aim for, and an
upload form. Once you have uploaded a picture, the card also has a **Restore original** button.

**What to upload.** Use a PNG, JPEG or WebP of up to 8 MB (less if PHP's `upload_max_filesize` or `post_max_size` is
smaller, and the page shows the limit). The file's content is checked, so a renamed file does not fool it and a text or
PHP file is refused. Ships, stations and planets want a nearly square picture (no more than 1.4 times wider than tall, or
the other way round) with a transparent background, so a PNG or WebP. They are scaled down to 1280 pixels on the long side
and need at least 256 on the short side. The nebula and the background want a wide landscape (1.3 to 2.4 times wider than
tall) that is 1024 to 2560 pixels wide, and the shipped ones are 1536 x 1024 and 1672 x 941. The game logo, which shows
at the top of the front page and above the admin sign-in form, wants a wide, short picture (2 to 5 times wider than tall,
about 3 to 1 works best) that is 600 to 2000 pixels wide; the shipped one is 1200 x 403. It is made for dark pages, so
give yours a transparent background (PNG or WebP) and light lettering, and it scales down to fit a phone. Nothing larger than 4096
pixels on a side or 12 megapixels is read.

**What happens to it.** The server re-encodes the picture to WebP (transparency kept) and stores that, so nothing else in
the file is kept. It shows at once on every page, because each link carries the file's version. Uploading again replaces
it, and **Restore original** deletes the upload so the shipped picture shows again. The shipped files in
`public/assets/art/` are never changed.

**Where it is kept.** Uploads go in `storage/art/`, one `<slot>.webp` file per picture (`art.dir` in `config/local.php`, or
`ART_DIR`). The web server must be able to write there, and the folder is created on first use. Updates leave `storage/`
alone, as they do `config/local.php`, so uploads survive them, but copy the folder when you move the game to another
server. The game serves these files itself as `/art/<slot>.webp`, with cache headers. A missing or damaged file falls back
to the shipped picture.

**WebP support.** Re-encoding needs PHP's GD extension built with WebP (the `php-gd` package has it), or else Imagick. A
server with neither shows that on the page and switches uploads off, while the shipped pictures keep showing.

**Log.** Each upload and restore is written to the server's PHP error log, like other admin edits (`BNT admin image:
uploaded ship-scout ...`).

## Game list

Version 3.3.0 added this page (#164). **Admin -> Game list** (`/admin/game-list`) puts the game on the **game list**, a public
directory of running games at <https://games.dragonsys.org> where players find a game to join. The protocol is RealmForge's
[GAME_LIST.md](https://github.com/Dragonsys/realmforge/blob/dev/docs/GAME_LIST.md), format 1, and bnt-enhanced is the engine
`bnt`. It is **off by default**: the game is never listed unless you turn it on, and turning it off takes it off
the list.

The page has the settings below and saves them as one form. If any value is bad, nothing is stored and the form comes back
with what you typed.

| Setting | Default | Rule |
|---------|---------|------|
| **List this game** | off | While off, the listing file answers 404. |
| **Description** | empty | 1 to 500 characters of plain text (line breaks are kept; no other control characters or text-direction marks). Needed while the game is listed. |
| **Show the number of players** | on | Off hides the total number of players (`players` is `null` in the listing). |
| **Show the number of active players (last 7 days)** | on | Off hides the number who played in the last 7 days (`active_players` is `null`). Each count is its own choice: either, both or neither can be shown. |
| **The list's address** | `https://games.dragonsys.org` | An `https://` address (a port is fine) with no path, query, fragment or sign-in details. Plain `http://` is only for a test list on this computer (`localhost`, `*.localhost`, `*.test`, `127.x.x.x`). A closing slash is dropped. Empty means the default. |
| **The game's public address** | the `app_url` setting of `config/local.php` | The address players use: `https://`, the host in lower case, no port and no trailing slash, at most 255 characters, such as `https://bnt.example.com` (a game served from a sub-folder adds a path of letters, digits and `. _ ~ -` only, such as `https://example.org/game`). Set here, it replaces `app_url` for the game list (so an admin without shell access can set it); `app_url` itself still decides the links in password-reset emails. |

**What becomes public.** The listing contains the description you write, the game's name (`game.name`, "BlackNova Traders"
unless you change it in `config/local.php`) and address, the game mode and round dates, and, unless you hide them, the two
player counts. It never names a player or an admin. The page says so, shows the game address it will use and, once the game
is listed, shows the listing as it is published (pretty-printed). The **By hand** links are
`<list>/join?url=<game address>` and `<list>/leave?url=<game address>`, for a server that cannot make the request below.

**Registering.** After a save has committed, the game sends the list one small request with its own address (the form field
`url` and nothing else, so no cookie, token or key), and the list then reads the game's listing file itself:

| What you do | What the game sends |
|-------------|---------------------|
| Turn the listing on | `POST <list>/register` |
| Save while it is on | The same, so the list refreshes its entry |
| Turn it off | `POST <list>/unregister` to the list it was on (the file now answers 404) |
| Save with it off and it was off | Nothing |
| **Register again** (a button while the game is listed) | `POST <list>/register`; refused with a note when the game is not listed |

The request is sent from the server with `User-Agent: bnt-enhanced/<version> (+<game address>)`. It goes over `https` only
(plain `http` only to a list on this computer), follows no redirect, gives up after 10 seconds and reads at most 16 KB of
the answer. It uses curl when PHP has it and PHP's own http streams otherwise, which need `openssl` for `https`. The address
sent is the game's public address from the table above. Without a good one (see the rule there) nothing is sent and the
page says why, because a guess from the admin's request could register the wrong address.

**The result** of the last request is kept and shown on the page. It reads "Listed on games.dragonsys.org (added 2026-12-18
05:10 UTC)" with a link to the game on the list (`<list>/bnt/<game mode key>`), or "Removed from ...", "... still
lists the game, because its listing still answers", "The game was not on ...", "The list refused it: <reason>" or "Could not
reach the list: <reason>". The list's own words are escaped and cut to one line and 300 characters. A failed request never
blocks a save. The settings are saved first, the page says what the list said, and you can try again with **Register
again**. Changing the list's address while the listing is on registers with the new list and leaves the old one as it was,
and it keeps the game while the file answers. To leave the old list, turn the listing off first, with the old address still
saved, and then change the address.

**Where it is kept.** The settings and the last result are two rows in the `npc_settings` table (`game_list.settings` and
`game_list.result`), so no database update is needed. They are not on Admin -> Settings, so resetting a setting there never
changes them. Every saved change is written to the PHP error log as a `BNT admin edit: game list ...` line.

**The listing file** is `GET /.well-known/game-listing.json` (and `HEAD`). It is built from the game's live state on every
request and answered before any session starts, with no cookie, no redirect and no page layout. While the game is listed it
answers `200` with `Content-Type: application/json; charset=utf-8`, `Access-Control-Allow-Origin: *` and
`Cache-Control: public, max-age=300`. Otherwise, and for any other method, it answers a plain `404` "Not found", or `503`
while the database cannot be read, which the list counts as a failed read and not as you leaving. It holds:

| Field | Where it comes from |
|-------|---------------------|
| `format`, `url` | `1`; the game's public address (when none is set, the address this request came in on, if that is an `https` address on a plain host name; `404` rather than a guess when the address is not one the list reads) |
| `name`, `description`, `language` | `game.name` (at most 80 characters), your description, `en` |
| `engine` | `bnt`, `BlackNova Traders`, and the version without `-dev` or `-rc` |
| `game` | The current round's game mode: its key (`standard`, `blitz`, `citadel-control`, `xenobe-last-stand`, ...) and name; left out when there is no round |
| `signup_open` | `true` while the round is not over and the game is not in maintenance mode |
| `players`, `active_players` | Player ships without NPCs, and those who played in the last 7 days. Both keys are always there, each a whole number or `null` on its own (a count you hide is `null`); when both are numbers, the active count is never more than the total |
| `round` | `name` ("Round 3"), `starts_at` and `ends_at` in UTC |
| `icon` | The game's `apple-touch-icon.png` (else `favicon.ico`) on its own host, with a version in the query; left out unless the address is plain `https` |
| `updated_at` | The later of your last save and the round start |
| `extra` | Facts only this game has: Modifiers, Sectors, Turns a day, Map layout |

Before it answers, the game checks the listing against every limit of format 1: text without control characters or
text-direction marks and not blank, `language` 2 to 35 characters, `engine.version` three numbers without `-dev`, at most 8
`extra` facts with names of 1 to 32 and values of 1 to 100 characters, times in UTC with a `Z`, and at most 16 KB. A listing
that would break one is not published. The file answers 404 and this page says which limit was hit. The icon is a real file
that the web server answers with `200` directly, never through a redirect.

Players see a "Find other games" link in the page footer (to `<list>/bnt`) while the game is listed.

**Web server.** The shipped `.htaccess` files (the project's and `public/.htaccess`) send exactly this one address to the
game, ahead of any rule that refuses paths starting with a dot, and leave the rest of `/.well-known/` alone, since hosts use
`/.well-known/acme-challenge/` to renew HTTPS certificates. Do not put a real `game-listing.json` file there, because it
would be served even while the game is not listed. With nginx, the `try_files` line of
[INSTALL.md](INSTALL.md#4-point-the-web-server-at-public) sends it to the game. If your configuration refuses dot-paths
(`location ~ /\.`), add an exception ahead of it:

```nginx
location = /.well-known/game-listing.json {
    rewrite ^ /index.php last;
}
```

To check it, run `curl -i https://<game>/.well-known/game-listing.json` with the listing off. It should give `404` from the
game, not the host's error page and not `403`. Turn the listing on and it should give `200` and the JSON, and then check
that `/.well-known/acme-challenge/` still works. PHP's built-in server (`php -S`) runs one request at a time, so the list
reads the listing while the admin's own request waits, and registering from it times out. A real web server (Apache, or
nginx with PHP-FPM) handles both.

## Database upgrades

After installing a new version, open **Admin -> Database** and **Apply** the pending migrations (the dashboard reminds you
when any are pending); see [INSTALL.md](INSTALL.md#upgrading). Coming from 2.2.0, follow
[Upgrading from 2.2.0 to 3.0.0](INSTALL.md#upgrading-from-220-to-300), which covers the new PHP and PostgreSQL minimums,
seven updates, and ship levels above the new class limits being sold back.

Coming from 3.0.x, version 3.1.0 has two updates. `add_explored_sectors` adds the record of sectors each ship has seen,
which sits behind the hazard summary, exploration skill points and Blind Navigation, and `add_blind_navigation` adds the
survey-probe column on ships. Until the first is applied the hazard summary just stays empty. Until the second is applied
survey probes are shown as unavailable: they cannot be bought or launched, and the API answers `UPDATE_NEEDED`. Starting
over after a destroyed ship or in an Ironman round works as usual either way.

Coming from 3.1.x, version 3.2.0 has ten updates, which one **Apply** runs together (from an older version the earlier
updates are pending too). They delete nothing and can be run again safely. In order, they are:

- `add_free_rebuild` adds the column `ships.last_free_rebuild_at` (when each ship last had a free rebuild). Until it is
  applied nothing breaks, but there is no free rebuild for small ships.
- `add_planet_scans` adds the table `planet_scans` (the results of players' planet scans). Until it is applied nothing
  breaks either: another player's planet shows ??? for everything but its name, owner and base, and a scan is refused with
  a message that names the update.
- `add_planet_independence` adds the planet columns `last_tended_at`, `neglect_warned`, `neglect_rolled_at`,
  `independent_since` and `unrest_enabled`, and the scheduler task `planet_independence`. Until it is applied nothing
  breaks: no planet is tracked, nothing breaks away, and the task reports that the update is not applied.
- `add_missions` adds the tables `player_counters` (what each player has done this round) and `mission_claims` (the
  mission tiers claimed). Until it is applied nothing breaks and nothing is counted, and the Missions page says that the
  update is needed (the API answers `UPDATE_NEEDED`).
- `add_forced_password_reset` adds the column `ships.must_change_password` behind the player editor's "must change
  password" switch. Until it is applied nothing breaks, the switch is not offered and no player is asked to change a
  password.
- `add_contacts_blocks` adds the tables `player_contacts` and `player_blocks` (players' saved contacts and block lists).
  Until it is applied messages work as before and nobody is blocked, the Contacts page says that the update is needed, and
  the contact and block buttons are hidden.
- `add_contact_requests` adds the table `contact_requests` (the requests players send from Contact the admin). Until it
  is applied nothing breaks, and the player page and Admin -> Contact say that the update is needed.
- `add_mission_settings` adds the table `mission_settings` (what you change on Admin -> Missions). Until it is applied
  nothing breaks and every mission plays on its defaults, and Admin -> Missions says that the update is needed and does
  not save missions.
- `add_component_damage` adds the table `ship_component_damage` (the levels each ship has lost on each component, see
  Repairs above). Until it is applied nothing breaks and ships have no damage. Armour can still be bought at a starbase,
  the Repairs section of the Upgrades page and the player editor say that the update is needed, and the API answers
  `UPDATE_NEEDED` for component repairs.
- `add_combat_replay` adds the columns `attack_logs.seed` and `attack_logs.replay` (the seed and the inputs of a fight
  that used chance in combat). Until it is applied nothing breaks, fights are logged as before without a seed or a replay,
  and Admin -> Replays says that the update is needed.
- `add_lottery` adds the tables `lottery_draws` (the open draw of each kind with its pot, and the settled ones) and
  `lottery_tickets` (who holds how many tickets), and the scheduler task `lottery_draw`. Until it is applied nothing breaks:
  the Lottery page says that the update is needed, no menu link is shown, tickets cannot be bought (the API answers
  `UPDATE_NEEDED`) and no draw runs.
- `add_planet_markets` adds the tables `planet_markets` (which planets are open as markets, and who may buy) and
  `planet_market_goods` (the price and reserve of each good). Until it is applied nothing breaks: the Market box on a planet's
  Manage page says that the update is needed, no planet shows a market and nothing can be bought (the API answers
  `UPDATE_NEEDED`).
- `add_self_destruct` adds the column `ships.last_self_destruct_at` (when a captain last scuttled their ship, for the cooldown).
  Until it is applied nothing breaks: the Self-destruct page says that the update is needed, nothing can be scuttled and the
  API answers `UPDATE_NEEDED`.
- `add_alert_email` adds `ships.alert_email` (the captain's choice), `ships.alert_emailed_at` (when the last alert email went
  out) and `messages.alert_email_due` (an alert that is waiting to be emailed). Until it is applied nothing breaks: the Status
  page does not offer alert emails, the alerts still arrive in the inbox and the `alert_email` task sends nothing.
- `add_damage_ranking` adds four columns to `ships` (`round_ships_destroyed`, `round_fighters_destroyed`,
  `round_planet_damage`, `round_planets_taken`), the round totals behind the damage ranking. Until it is applied nothing
  breaks: no fight is counted, the Damage tab and the profile lines are hidden and the API's `damage` field is `null`.
- `add_ship_docked` adds `ships.docked_sector` and `ships.docked_at`, which mark a ship that is docked at a starbase so the
  Federation tow can wait for it (`starbase.tow_wait_minutes`). Until it is applied nothing breaks: the tow waits for nobody.
- `add_ship_replaced_by` adds `ships.replaced_by`, which links a retired ship to the ship that replaced it when its captain started
  over after a lost ship (issue #328). Until it is applied starting over still works, but the link is missing: a ban made from the
  retired ship stays on that ship and does not reach the captain's new one.
- `add_player_badges` adds the table `player_badges`, which holds the achievement badges each ship has earned (issue #267). Until it
  is applied nothing breaks: no badge is earned, the profile has no badge case and the API's `badges` is `null`. The first time
  badges are used after it is applied (a profile or API view, or the milestone task), it turns what players had already reached into badges.

If a migration reports that it waited for a table another connection is using, it was rolled back and nothing changed. It
gives up after 10 seconds (`database.migration_lock_timeout` in `config/local.php` changes that), and a migration that
runs longer than 120 seconds is stopped too (`database.migration_statement_timeout`). The **Open transactions** section on
the same page then lists the connections that have held a transaction open for more than a few seconds. **End connection**
rolls one back, after which you apply the migrations again.

The dashboard also says when a newer release has been published on GitHub, using the daily update check, and Game
Information has a **Check now** button. It only tells you, and nothing is downloaded. The version this server runs is set
in `src/Version.php`; see [VERSIONING.md](VERSIONING.md).

### More settings for planets and travel

The settings below are on Admin -> Settings -> Planets and Travel.

**NPC starting planets (`universe.npc_planet_pct`).** Admin -> Settings -> Planets sets the share of a new universe's
planets that go to the NPC factions when it is created or reset (0-50 percent, default 10; 0 turns it off). The planets
are taken from the ones just made, so the planet count is what you asked for, and planets a game mode placed itself
(Xenobe hives, Capitals, relays) are left alone. They are split by each faction's `npc.factions` `count_per_1000`
(Federation Police 4, Merchant Guild 10, Xenobe Raiders 3, Free Captains 4; the Galactic Courier gets none). So 200
planets at 10% give about Federation 4, Guild 9, Xenobe 3 and Free Captains 4, and every faction gets at least one once
there are enough planets.

Each planet goes to a sector that suits its owner, never sector 1. Federation planets go in FedSpace first and then the
sectors nearest sector 1. Xenobe planets go in the War Zone first and then the sectors farthest away; in a Xenobe Swarm
round they go in the hive sectors instead, one planet per hive in turn, and the hives themselves are not touched, the Hive
Mind stays a separate NPC, and Capitals and relays get no such treatment. Guild planets go at ports that have a warp link to
another port, and Free Captain planets in the Free Trade Zone first and then at ports. The starting values (colonists,
fighters, torpedoes, a base, credits) are fixed per faction in `NpcStartingPlanets::PLANETS`
(`src/Services/NpcStartingPlanets.php`), while ore, organics, goods and energy stay as generated.

One holder NPC per faction owns its planets: "Federation Holdings", "Guild Holdings", "Xenobe Brood" and "Free Captains'
Holdings". A holder is kept out of play. It never moves, respawns or counts towards the faction's population, so Admin ->
NPC Controls and Living Galaxy do not touch it, and it waits docked on its first planet. Players attack and capture these
planets like any other. The setting is read when a universe is built, and changing it does not touch an existing universe.

**NPC planet claims (`npc.*`, issue #218).** Once the game is running, NPCs can gain planets too. All five settings sit on
Admin -> Settings -> Planets, take effect on the next page load and need no database update, shell or environment variable.

- `npc.planet_claims_enabled` ("NPCs claim planets during play", on) is the master switch. Off, no NPC settles or captures
  a planet, and planets they already hold stay as they are.
- `npc.settle_chance_pct` (10, 0-100) and `npc.settle_cooldown_hours` (12, 0-720) set how often Merchant Guild and Free
  Captain traders settle. Each time one of them acts while it is in a sector with an unowned planet, it settles that
  planet with this chance, and the same NPC then waits this many hours before it settles another. Settling costs the NPC
  5 turns. They never settle in Federation space, in a starbase sector or in sector 1, and never take a derelict planet.
  The Federation police never claim anything.
- The new planet goes to the faction's holder NPC (the same "Guild Holdings" or "Free Captains' Holdings" that owns the
  starting planets, made on the spot if the faction has none yet), so it stays put when a trader is destroyed. It starts
  with a quarter of a starting planet's colonists, fighters, torpedoes and credits and no base (a constant,
  `NpcPlanetClaims::SETTLED_SHARE`), so players can take it with little trouble. The news gets a wire report, "Planet
  settled", that names the holder and the planet and nothing else.
- `npc.xenobe_raid_planets` ("Xenobe raiders attack and capture players' planets outside Xenobe Swarm rounds", off).
  When it is on, a Xenobe raider that is not resting from an earlier attack hunts a player's planet with the same hunt the
  swarm raiders use, avoiding Federation space and starbase sectors and picking only planets with fewer fighters than the
  raider carries. It attacks through the normal planet attack, so the fight is in the attack log like any capture and the
  "Planet captured" news item and the Courier's candidates follow by themselves. A planet it takes is passed to the
  Xenobe holder ("Xenobe Brood"), so the raider can die without giving it back. One planet attack per
  `npc.raider_attack_cooldown_min` (180) minutes, as for ship attacks. In a Xenobe Swarm round this setting is ignored: the
  swarm raiders hunt as they always did, and a captured planet stays with the raider.
- `npc.planet_share_cap_pct` ("most of all planets one NPC faction may hold", 15, 0-50) caps both ways of gaining a
  planet. A faction holds its holder's planets plus those owned by its NPCs, and settling and raids stop once that is the
  cap's share of every planet in the game (15% of 200 planets is 30, counting the starting planets). 0 means no claims at all.

NPCs driven by a language model get no new tools for this. Only the scripted brain settles and raids, which includes an
LLM NPC while it runs on its scripted fallback.

**Planet scans (`planet_scan.turns`).** Admin -> Settings -> Planets sets the turns one planet scan costs (0-10, default
1). The odds are fixed: (10 + the scanner's sensors - the owner's cloak / 2) x 5 percent per value, between 5 and 95.
Players' saved results are in the table `planet_scans`, and deleting a ship or a planet deletes its rows.

**Planet markets (`planet_market.*`).** A player can open a planet as a market (the **Market** box on the planet's Manage
page, or `POST /api/v1/game/planet/:id/market`) so that ships in the same sector can buy its ore, organics, goods and energy.
The owner sets a price per unit and a reserve for each good, who may buy (everyone, or only the owner's team) and whether
ships with an open bounty on them are refused. What the buyer pays goes into the planet, and the owner gets a message for each
sale (the `alerts.market_sale` switch, and repeats are bundled like the other alerts). Buying costs no turns, like a port trade, and
the buyer's free holds and credits and the stock above the reserve cap each purchase. Two settings sit in **Admin -> Settings ->
Planets**: `planet_market.enabled` (on) switches the whole feature on or off, so owners cannot open a market and nothing can be
bought, and `planet_market.max_price` (1,000; from 1 to 1,000,000) is the most credits per unit an owner may ask. The prices an
owner sees at the start are the ports' base prices. A market closes and forgets its prices whenever its planet changes hands:
captured, claimed, broken away, an Ironman wipe, or a new owner set in the planet editor. The settings are in the tables
`planet_markets` (one row per planet that was set up) and `planet_market_goods` (price and reserve per good), and deleting a
planet or a ship deletes its rows. A universe reset clears them. It needs the database update `add_planet_markets` (see below).

**Dump cargo (`dump_cargo.*`).** Admin -> Settings -> Travel has two settings. `dump_cargo.turns` (0-10, default 1) is what
one dump costs, and a ship with fewer turns is refused. `dump_cargo.colonist_penalty` (0-1000, default 10; 0 = none) is the
alignment a captain loses for dumping colonists when Alignment & Bounties is on (log reason `dump_colonists`). Dumping is
never allowed in Federation space. What is dumped becomes debris: one salvage row per sector, shown under Salvage on Main
with no first claim. Later dumps in the same sector add to it, and it lasts as long as a wreck does, which is the round's
wreck lifetime in Ironman and Wreck Fields rounds (`salvage_hours` / `wreck_fields.hours`) and otherwise 48 hours. The
scheduler removes expired debris with the wrecks. No database update is needed.

**Neglected planets (`planet_independence.*`).** Admin -> Settings -> Planets has five settings:

- `planet_independence.enabled` ("Neglected planets declare independence", on). Turn it off to stop planets breaking away,
  and no warnings are sent either.
- `days_without_base` (14) and `days_with_base` (30): the days a planet must go untended before it may break away, 1-365
  each. This is the earliest it can happen.
- `warning_days` (5, 1-30): how many days before that its owner gets the first Courier warning about unrest. The last
  warning always comes 1 day before.
- `daily_chance_pct` (20, 1-100): the chance per day, once past those days, that the planet breaks away.

The hourly scheduler task `planet_independence` sends the warnings and rolls the dice, and it is held once a round is over.
Each planet rolls once per 24 hours however often the task runs (`planets.neglect_rolled_at`). A planet counts as tended
when its owner lands on it, opens its Manage page, moves cargo, colonists or credits, changes its production, builds,
shares it or claims it, or while one of the owner's ships is landed on it (`planets.last_tended_at`; `planets.neglect_warned`
remembers the warning sent, 0 none, 1 first, 2 last). Tending resets the warnings and the roll state. Planets of NPCs and
the capitals and relays of Asymmetric Factions never break away.

A planet that breaks away has no owner and is derelict (`planets.independent_since` says when it broke away, and the planet
editor shows it). It keeps 75-100% of its fighters and torpedoes and its base, and stays until a player claims it. Changing
a planet's owner in the planet editor claims it and restarts its clock. The **Unrest** box in the planet editor
(`planets.unrest_enabled`, on by default) switches this off for one planet, so it never gets warnings or rolls and never
breaks away, whatever the settings say (a database without that column treats every planet as enabled). Ticking the box
again tends the planet, so it does not break away straight after being switched back on. The **Restless now** box in the
same editor does the opposite on purpose, moving a planet to its earliest day so the daily rolls start at the next run, and
unticking it calms the planet. The database update `add_planet_independence` starts every existing planet's clock at the
time it is applied.
