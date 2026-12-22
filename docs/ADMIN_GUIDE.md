# Admin Guide

Running a live server: the admin panel, rounds, settings, moderation, performance and backups. Setting a server up is
in [INSTALL.md](INSTALL.md); the timed tasks are in [SCHEDULER.md](SCHEDULER.md).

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

Sign in at **`/admin/login`** with the admin password chosen in the web installer. To change it, use **Admin ->
Settings -> Admin password** (it asks for the current one and saves the new one in `config/local.php`). With a shell,
`php scripts/set_admin_password.php` does the same; a server that sets `ADMIN_PASSWORD_HASH` (see
[INSTALL.md](INSTALL.md#3-set-the-configuration)) changes it there. Admin pages are never blocked by bans, maintenance mode or a
finished round, and a signed-in admin can still play to check the game.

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
| **Settings** | 136 game settings, including the page style and width |
| **Logs**, **Statistics** | Admin and game logs; game statistics |
| **Replays** | Fights that used chance in combat, each played again roll for roll ([Chance in combat](#chance-in-combat)) |

## Universe and rounds

**Admin -> Universe** shows the universe status (layout, sectors, links, planets, players, NPCs, teams and modifiers)
and the current round.

- **Create the universe** (a new server): game mode and its settings, map layout, modifiers, sectors and planets.
  The modifiers are Living Galaxy, Smuggling, Sudden Death / Ironman, Scarcity (each port's trade limit and the
  restock rate), Fuel-Starved (energy per jump, drift cost), Wreck Fields (share left in a wreck, first-claim
  time, how long wrecks last) and Blind Navigation (a tick box only: unexplored sectors are hidden on the galaxy map,
  the long-range scan reaches one jump less and shows no ports in sectors the player has not charted, and the course
  plotter uses only links the player knows; NPCs are not affected); each one's numbers are set per round on this form
  ([ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md)). Creating or resetting also gives a share of the planets to the NPC
  factions (below, "NPC starting planets"); the result message says how many each faction got.
- **End the round now** (admin password): the team with the highest score wins, the Hall of Fame entry is written
  and the game is locked until the next round.
- **Reset the universe** (admin password and `RESET` typed to confirm) builds a new universe and starts a new round:
  - **New map, keep the players**: accounts, ships, credits, IGB balances, teams, bounties and the news stay; every
    ship moves to sector 1. Planets (owned ones too), sector defences, trade routes and known ports are deleted.
  - **Start a new game**: also deletes every player and NPC account with their teams, messages, logs, bounties and
    news. Admin settings, IP bans, announcements and the Hall of Fame stay.

  A reset cannot be undone: make a backup first.
- **Sector editor**: open a sector to change its name, zone, port type and stock, beacon, starbase and black-market
  flags, warp links and unowned planets. Sector 1 never holds a planet, so its page has no Create Planet form.

The same is possible from a terminal with `scripts/create_universe.php`
([INSTALL.md](INSTALL.md#from-the-command-line-1)). Modes, layouts and modifiers are explained in
[ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md); universe size limits are config `universe.*` and `game.sector_max`
(5,000).

## Settings and configuration

Settings come from these places, each overriding the one before:

1. `config/config.php`: every default (never edit it: upgrades replace it);
2. `config/local.php`: this server's settings, any key of `config/config.php`, written by the installer and kept by
   upgrades ([INSTALL.md](INSTALL.md#3-set-the-configuration));
3. environment variables, optional, which win over `config/local.php` when set;
4. `config/game_modes.php`: each game mode's preset;
5. **Admin -> Settings** (`/admin/settings`): 136 settings in 17 groups (features, look, new players, turns,
   starbase prices, bank, planets, missions, law and bounties, newbie protection, free rebuild, repairs, chance in combat, travel, trade routes, events and combat,
   communication), each checked against a range and taking effect on the next page load;
6. the current **round's** settings (mode, length, starting turns and credits, production and so on), fixed when the
   round starts.

A change on Admin -> Settings is stored in the database (`npc_settings`, key `section.name`) and applied over
`config/config.php`; setting a value back to its default, or pressing **reset**, removes it. The list lives in
`src/Services/GameSettings.php`. NPC settings are on Admin -> NPC Controls. Database, mail, universe size and other
start-up settings go in `config/local.php` (or environment variables). The NPCs' LLM prompts are in
`config/npc_prompts/`.

Settings added in 3.0.0 on Admin -> Settings: **Features** -> route ranking on the Trade Routes page
(`trade_routes.ranking`), **Turns** -> when the "turns nearly full" warning shows (`game.turn_warning_pct`, 90%),
**Starbase prices** -> the refit price, price per ship level and wait between refits (`starbase.refit_price`,
`starbase.refit_price_per_level`, `starbase.refit_cooldown_hours`).

Added in 3.1.0: **Look** -> **Deep Space page style** (`ui.deep_space`, off). On, every page uses the Deep Space
style: a dark see-through panel over a blue nebula, with a sidebar menu grouped by Ship, Trade, Fight, Planets, Talk,
Round and More, and the captain's sector, turns and credits in the top bar. On phones the sidebar folds behind a Menu
button. The admin pages get a sidebar too, with the same menu on every admin page (Overview, Players, Universe, NPCs,
Server and Leave) and the page you are on marked. It applies to the whole game; players do not choose it. Off, the pages
keep the classic style.

Also in 3.1.0: **Look** -> **Page width cap** (`ui.max_width`, 0). At 0 every page fills the browser window, in both
styles; news stories and messages keep a comfortable line length, and the galaxy map grows on big screens. A number of
pixels caps the page width instead (1200 is the look before 3.1.0; anything below 800 counts as 800). Players do not
choose it.

Added in 3.2.0: the **free rebuild for small ships** (#160): the **Free rebuild** group has `rebuild.enabled` (on),
`rebuild.max_average_level` (8) and `rebuild.cooldown_days` (7). A destroyed ship without an escape pod whose average
component level (the ten levels hull, engines, power, computer, sensors, beams, torpedo launchers, shields, armour and
cloak) is at or below the limit is rebuilt at the captain's next sign-in as the same ship: levels kept, repaired, 100
fighters, 100 armour points and 1,000 energy, no torpedoes, cargo and devices lost, back in sector 1, credits, bank and
planets kept, no respawn shield. The same ship gets one free rebuild per cooldown; after it, a destroyed ship without a
pod is gone as before, and the sign-in message says when the next free rebuild would be possible. An escape pod always
comes first and works as before. There is no free rebuild in Sudden Death / Ironman rounds, and NPCs respawn by their
own rules. It needs the database update `add_free_rebuild` (see below).

Also in 3.2.0: **chance in combat** (#142), described under [Chance in combat](#chance-in-combat) below; its 20 settings are in the **Chance in combat** group.

Also in 3.2.0: **repairs** (#140): the **Repairs** group has `repairs.armor_price` (5 credits per armour point at a starbase,
0 to 1,000,000,000; 0 makes armour free), `repairs.component_pct` (60: a damaged component level is repaired at this percentage
of what that upgrade level costs to buy, 0 to 1,000), `repairs.planet_enabled` (on: ships repair for free in a sector with one
of their own planets), `repairs.planet_armor_pct` (0.5%: the share of the armour maximum, at least 1 point, a ship gets back
every 2 minutes there) and `repairs.planet_component_hours` (6: one level of each damaged component comes back for every
this many hours since it was damaged or last repaired; 0 turns component repairs there off). Players buy armour and repairs in
the **Repairs** section of the Upgrades page (and over the API) at a starbase, with the usual starbase alignment prices; the
planet repair is the `planet_repair` scheduler task (every 2 minutes), which skips NPC ships. Damaged components work at their
level minus the damage in combat, the escape check and realspace flight; hull, power, computer and torpedo launchers can be
damaged and repaired but their loads stay as the upgrade level allows. Damage is cleared by an escape pod, a free rebuild and
an NPC respawn, and trimmed by selling levels back. It needs the database update `add_component_damage` (see below); until it
is applied nothing breaks, armour can still be bought, and the Repairs section says the update is needed.

Also in 3.2.0: the **score limit for towing** (#275): **Starbase prices** -> `starbase.max_score` (0 = off, the default),
next to the hull-level limit `starbase.max_hull_level` (5). When it is above 0, the `tow_large_ships` task (every 2 minutes) tows a ship out of sector 1 if its hull is above the hull limit **or** its score is above the
score limit; the captain gets the same Courier message, naming the rule that applied, and the destination is chosen the
same way (a random sector linked from sector 1). NPC ships are treated like players, and Citadel Control still overrides
both rules (nobody is towed). The score is the Rankings score, the square root of the ship's net worth, and it counts the
ship, cargo, credits, planets (their goods, colonists, fighters and credits) and the bank balance, so take care with the
value: a rich captain with a small hull passes a low limit, and a captain's score also rises when their planets grow. To
pick a value, open **Rankings**, look at the scores of the players who should still be able to use sector 1 and set the
limit above them (the tow uses the stored score, the same number Rankings shows; the `ranking_update` task refreshes it
every 30 minutes, and a captain's own status page refreshes it too). Players see the limit in the Starbase Sector notice on the main page and in the
Player Guide.

**Communication** -> **API tokens a player can hold at once** (`api.max_tokens_per_player`, 10, from 1 to 100): the most unexpired
API tokens one player can have. The player's API Tokens page (`/settings/api-tokens`) refuses to make another past it; tokens
made by signing in through the API count too, and expire after 90 days. Lowering it does not remove tokens already made.

Added in 3.2.0: **goal missions** (#268): the **Missions** group has `missions.enabled` (on), `missions.trader_min_value` (1,000, from 1:
the credits a trade must move to count for the Trader mission) and one reward per mission line:
`missions.reward_trader` (20,000), `reward_merchant` (50,000), `reward_explorer` (25,000), `reward_builder` (250,000),
`reward_bounty_hunter` (100,000) and `reward_warrior` (50,000), each 0 to 1,000,000,000. A reward setting is what the
**first tier** of that line pays; the second tier pays 3 times it and the third 10 times it (Trader: 50, 250 and 1,000
trades of at least 1,000 credits; Merchant: 1 million, 10 million and 100 million credits traded; Explorer: 50, 200 and 500
sectors visited; Builder: 1, 3 and 10 bases built; Bounty Hunter: 1, 5 and 20 bounties collected; Warrior: 1, 10 and 50
ships destroyed). Those are the defaults: [Admin -> Missions](#missions) can switch a single mission off and set its goals, rewards, name and
text instead (a reward set there replaces the setting for that mission). A player claims the open tier of a line on the Missions
page (or through the API); a tier is paid once, and the next one opens when it is claimed. Progress is counted while
missions are switched off too, so switching them on finds it; off, the page says so and nothing can be claimed. NPC
ships are never counted and cannot claim. Missions belong to the round: every universe reset (keeping the players or
wiping them) clears the counters and the claims, and credits already paid stay. The reward settings change what later
claims pay, not claims already made. The totals live in the generic table `player_counters` (one row per ship and counter
key), meant to be shared with later features such as a starter checklist. It needs the database update `add_missions`
(see below).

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

**Players** lists every player account (banned ones are marked); NPC ships are left out and are managed under
**NPCs**, and the dashboard's player counts and recent activity leave them out too. A player's **Edit** page changes their ship and account,
links to the ban form (**Ban this player...**), and **Create reset link** makes a password-reset link to send by hand
when the server has no email. The **Alignment** button beside each player opens their alignment page, where you adjust
their alignment or clear Wanted (a reason is required and goes into the alignment log). **Teams** lists and deletes teams.

The **Ship** section of the Edit page changes the ship itself: its name, type and sector, the ten component levels
(0 up to the ship class's limit, see [Ship class limits](#ship-class-limits)), cargo, fighters, torpedoes, armour points and devices. Nothing is saved unless every value is a valid whole
number and the loads fit the ship at its new levels (holds from hull and type, energy from power, fighters from computer,
torpedoes from the launchers, armour points from armour, none above 2,147,483,647); device counts stay within their
limits under `devices` in the config, and emergency warp drives and mine deflectors within 2,147,483,647. Only the values that changed are written, and moving a ship to another sector takes it off any
planet it is on.

The player part of the Edit page checks the captain's name (1-50 characters), the email address and that neither is
used by another player, and keeps credits, turns and score within what the database holds. **Every saved change to
a player or a ship is written to the PHP error log** (`BNT admin edit: ...`, with the old and new values and the
admin's IP address; email addresses are not written), so an edit can be traced later.

**Must change password at next login (#269).** The **Player Information** part of the Edit page has a switch for making a
player choose a new password, for example after a leaked or shared password. Saving it on does three things at once: the
player's **API tokens are all revoked**, so an app or script signed in with the old password stops working straight away
(the API answers 401 for the old tokens); from the player's next page on, the game shows **only the change-password page**
(`/settings/password`, also linked from the Status page) and sign out, whether they were signed in at the time or sign in
later (any other page or game action sends them to it); and the API's `auth/login` refuses to give them a new token
(`403 PASSWORD_CHANGE_REQUIRED`) until the password is changed. The player gives the current password and picks a new one
(the length limits are the usual ones, `security.password_min_length` and `security.password_max_length`); that clears the
switch and revokes any API token again, so apps sign in again with the new password. Finishing a password reset from an
email link or the **Create reset link** button clears the switch too, which is the way out for a player who has forgotten
the current password. Saving the switch off clears it without a password change (revoked tokens stay revoked). Leaving the
switch as it is, in a form saved for other changes, changes nothing about it. Both changes go into the admin log line
(`must_change_password: false -> true; api_tokens: 3 -> 0`) and the message after saving says how many tokens were
revoked. NPC ships have no password and cannot be switched. The switch needs the database update
`add_forced_password_reset` (the column `ships.must_change_password`); until it is applied the Edit page says so and the
switch is not offered, and nothing else breaks.

**Component damage (#140).** Below the Ship section the Edit page has a **Component damage** box that lists each damaged
component of the ship (its level, the damage and the working level) with a **Clear** button per row and **Clear all damage**
for the ship. Clearing is written to the admin log (`BNT admin edit: ... damage beams: 2 -> 0`) and needs no other
change on the form. Components are only damaged by the chance-in-combat rolls (a damaging hit, or an escape that costs a
level; both off by default, see [Chance in combat](#chance-in-combat)); the box is where you undo that damage, or damage from a
test. It needs the database update `add_component_damage`; until it is applied the box says so.

An edit that is not saved always says so: a red message at the top of the Edit page names what was not saved and why
(a value that is not a whole number or is outside its range, a name or email address that is not valid or is taken, a
load that does not fit the ship, a field the form does not know, an expired form, a player that no longer exists, or a
database error), nothing is changed, and the form keeps what you typed so you can correct it. The pages use no browser
pop-up checks, so every message comes from the server. A save that would change nothing says "Player unchanged" or
"Ship unchanged". If the admin session ended while the form was open, the sign-in page says the edit was not saved.

### Ship class limits

Each ship class stops at its own highest level per component, between 35 and 50 (a Scout's hull and armour at 35, a
Warship's cloak at 35, a Balanced ship at 45 on everything; the Upgrades page shows "12 of 35"). To change a limit
(up to 50), set it under `ship_types.caps` in `config/local.php`, for example `'ship_types' => ['caps' => ['scout' =>
['hull' => 40]]]`. When a limit is lowered, the scheduler's `fighter_degradation` task sells the levels above it
back at the usual half refund within about 6 minutes, removes the energy, fighters, torpedoes and armour points the
lower levels cannot hold, and sends the captain an inbox message. NPC ships are left alone. Between rounds the
scheduler is held, so this waits for the next round.

## Planets

**Planets** (`/admin/planets`, in the Universe group of the menu) lists every planet, 50 to a page: its name, sector, owner
("nobody" when it has none, "NPC" marked), colonists and whether it has a base. The search box matches the planet's name,
its owner's name or a sector number. **Edit** (also beside each planet on a sector's page under **Universe**) opens the
planet editor. Planets are still created and deleted on the sector's page.

The editor changes:

- the **name** (1-100 characters);
- the **owner**: any player or NPC that is not destroyed, or Nobody. To give a planet to a faction, pick its holder, listed
  first under "Faction holders" ("Guild Holdings (Merchant Guild)", "Federation Holdings", "Xenobe Brood", "Free Captains'
  Holdings"; they exist once a universe has given planets to the factions, see NPC starting planets below); other NPCs are
  shown with their faction, for example "Name (NPC, Xenobe Raiders)". A new owner takes the planet the way a capture does: the
  planet stops being shared with the old owner's team, is no longer derelict and is no longer defeated. If you also change
  the Defeated box in the same save, your choice for that box stands;
- the **sector**: it must exist, and it cannot be sector 1 (no planet may be there);
- **colonists**, **fighters** and **torpedoes**, and the **Has a base** and **Defeated** boxes;
- the **Unrest** box, "can declare independence when neglected" (ticked by default; shown once the database update
  `add_planet_independence` is applied): untick it and that planet never gets unrest warnings or break-away rolls, however long
  its owner stays away (see Neglected planets below). Unticking it also clears the planet's warnings and roll, and ticking it
  again counts as tending the planet: its clock starts over, so it gets no warning or roll until it has been neglected for the full time again;
- the **Restless now: skip to the 14-day mark** box (30 days for a planet with a base; the days come from the settings), beside
  the Unrest box: tick it and save to make the planet restless at once. Its clock jumps back to exactly that mark, the owner gets
  the "restless" Courier warning immediately (the earlier warnings are not sent late) and the planet rolls its daily chance from
  the next hourly run of the `planet_independence` task, so it may break away then. The box shows ticked while the planet is at or
  past the mark; unticking it and saving calms the planet (a fresh clock, as if the owner had just tended it). It only works for
  a planet a player owns that can have unrest: it is refused, with the reason and nothing saved, for an NPC's planet, an unowned or
  independent one, a faction capital or relay, a planet whose Unrest box is unticked (also in the same save) and when the game-wide
  setting is off, and for those the box is shown disabled with the reason. A ship of the owner landed on the planet tends it again
  at the next run, which undoes the jump. It counts as a changed field (and goes in the audit log) only when its state changes;
- the stores: **ore**, **organics**, **goods**, **energy** and **credits**;
- the six **production** shares (ore, organics, goods, energy, fighters, torpedoes): numbers from 0 to 100 with up to two
  decimals that must add up to exactly 100. The page shows the running total. The database keeps the shares as
  single-precision numbers, so a few decimal splits that add up to 100 on paper (for example 6.30, 0.01, 0.01, 0.01, 0.01
  and 93.66) do not add up there; the editor checks this with the database's own arithmetic and says so instead of failing.
  Whole numbers always work.

The planet's team share, derelict flag, Xenobe hive flag, wonder tier, faction side and role and creation date are shown under
**Not editable here**; the ones that come from a later database update appear once it is applied.

It checks like the player editor does: counts are whole numbers from 0 up to what their database column holds (fighters and
torpedoes 2,147,483,647), nothing is saved unless every value is valid, a refused save says what was not saved and why at the
top of the page and keeps what you typed, a save that would change nothing says "Planet unchanged", a planet deleted while
the form was open says so, and an ended admin session is reported on the sign-in page. **Every saved change is written to
the PHP error log** (`BNT admin edit: planet ...`, with the old and new values and the admin's IP address).

## Chance in combat

Ship fights are fixed by default: the same two ships always give the same numbers. **Admin -> Settings -> Chance in combat**
(`combat_chance.enabled`, **off by default**) turns on four rolls. With the master switch off, every fight gives exactly the
results it always did, whatever the other settings say. Each roll has its own switch that counts only while the master
switch is on, and every number is a setting:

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

Attack previews and NPC targeting still use the expected values (the attack rating and the fixed escape check): only a real fight
rolls. Every random number comes from one seedable generator (`src/Services/CombatRng.php`, a small xorshift on plain integers, so
a seed gives the same rolls on every PHP version). A fight that used chance stores its seed and what a replay needs (the two ships
at their working levels, the settings it used and the skill and ship type multipliers; no account data) with its attack log, and
**Admin -> Replays** lists these fights; **Replay this fight** plays one again from its seed, showing each roll in order, the
notes the players saw, the damaged components and whether the result is the same as the log. A replay only reads: nothing in the
game changes. This needs the database update `add_combat_replay`; until it is applied fights still roll and report their seed,
but nothing is stored and Admin -> Replays says so. The fight report tells the captains when a roll mattered (a miss, a lucky hit,
damaged components, the escape roll); the API returns the same in `data.chance` (see the API documentation).

## Bans, announcements and maintenance mode

Existing servers apply `add_admin_tools.sql` first (Admin -> Database).

**Bans.** Ban a player (by name or ship id), an IP address or range (`203.0.113.0/24`), or both, for 1, 3, 7 or 30
days or permanently, with a reason the player is shown. A banned player is signed out on their next page, cannot log
in on the web or over the API, and their API tokens stop working. An IP ban shuts that network out of every game page,
sign-up included. Bans can be lifted early, and past bans stay listed. NPCs are not banned (use the NPC pages).

**Announcements.** A message at the top of every game page (the newest three, `admin_tools.banner_limit`) for a set
time (1, 2, 6 or 12 hours, or 1, 3 or 7 days) or until ended, as a notice or, in red, as "Important"; it can also be
posted to the news. Also served at `GET /api/v1/announcements`.

**Maintenance mode.** Every game page answers 503 with your message and an optional "expected back" time, and every API
call fails with `MAINTENANCE`. Admin pages keep working and scheduled tasks pause until it is switched off.

## Missions

Added in 3.2.0 (#292). **Admin -> Missions** (`/admin/missions`) changes the goal missions players claim rewards from (see
[Settings and configuration](#settings-and-configuration) for the first-tier reward settings). Each of the six missions (Trader,
Merchant, Explorer, Builder, Bounty Hunter, Warrior) has its own box with:

- **Switched on**: untick it to switch that one mission off. A mission that is off is hidden from the Missions page and the API
  (`GET /api/v1/game/missions` leaves it out) and cannot be claimed (`MISSIONS_OFF`). Players' progress keeps counting, so
  switching it on again finds it. The game-wide switch `missions.enabled` in Admin -> Settings still turns all of them off.
- **Name** and **Text**: what players see (40 and 300 characters). Blank means the default.
- **Goal** and **Reward** for each of the three tiers: the amount of the counter the player needs (for example 50 trades) and the
  credits the tier pays. Goals are whole numbers from 1 and must rise from tier to tier; a reward is a whole number from 0 (a
  reward of 0 still completes the tier). The unit (trades, credits traded, sectors explored, bases built, bounties collected,
  ships destroyed) cannot be changed. Without this page a tier pays the Settings reward times 1, 3 and 10; saving here sets all
  three rewards as typed.

The box shows the defaults under its heading, marks a mission you changed, and has **Reset to defaults** for it. A mission you
never save keeps the built-in goals, texts and the Settings rewards, so a game that never opens the page plays as before. Saving
a mission with exactly the defaults removes its saved row.

**Smallest trade that counts** (top of the page, also `missions.trader_min_value` in Admin -> Settings -> Missions; default
1,000, from 1 to 1,000,000,000,000): a port trade adds to the Trader mission only when it moves at least this many credits. The
default Trader text names the number. Trades already counted stay counted.

**Changing missions while a round runs.** Progress is a running total and claims are kept. Lowering a goal lets every player who
is already past it claim that tier at once (the next open tier, since tiers still open one after another). Raising a goal never
takes back a tier already claimed; players who have not claimed it yet must reach the new goal. Changed rewards pay from the next
claim on and never change claims already made. A universe reset clears counters and claims as before, but keeps your changes.

Every saved change (and every reset or Trader minimum change) is written to the server's PHP error log as a `BNT admin edit:
mission <key> by admin from <address>: ...` line with the old and new values (the text itself is only noted as changed).
Missions need the database update `add_mission_settings` (Admin -> Database): until it is applied every mission plays on its
defaults, the page says so and the missions cannot be saved (the Trader minimum can).

## Contact requests

Added in 3.2.0 (#266). Signed-in players can write to you from **Contact the admin** (`/contact-admin`, linked from the Status page
and the Player Guide page): a category (Bug, Report a player, Question or Other), a subject (100 characters) and a message (2,000).
It needs the database update `add_contact_requests` (Admin -> Database); until it is applied the player page and **Admin -> Contact**
say so. NPC ships cannot send requests.

**The inbox** (**Admin -> Contact**, `/admin/contact`) lists the open requests with the player, category, subject and time, unread
ones first and in bold, then the other open ones; the **Done** and **All** buttons show the closed ones. The dashboard shows a
reminder with the number of unread requests. Opening a request marks it read and shows the whole message, with a link to the
player's edit page and the ban form.

**Answering.** Type a reply on the request's page and press **Send reply**. The reply goes to the player as an in-game message from
the Galactic Courier ("Re: <subject>") and is kept with the request, so the player also reads it on the Contact the admin page.
A request can be answered more than once; the later replies are added below the earlier ones. The tick box **Mark the request done
after sending** is on by default. **Mark done without a reply** and **Open again** change only the status. Requests are never
deleted by the game, except together with the player's account.

**Settings** (Admin -> Settings -> **Communication**): `contact.daily_limit` (default 5, from 0 to 100) is the most requests one
player can send in any 24 hours, counted from their own requests; the page shows the player how many they have used. 0 closes the
page. `contact.email_admin` (off by default) also emails each new request to the address in `contact.admin_email`. That address and
outgoing mail are set in `config/local.php` (for example `'contact' => ['admin_email' => 'admin@example.com']`, with the `mail`
section described in [INSTALL.md](INSTALL.md)); with mail off or no address nothing is emailed and requests only wait in the inbox.
A failed email never stops a request from being saved.

## NPCs, news and rumours

The NPC factions, the optional LLM worker, the Galactic Courier, rumours and newbie protection have their own guide:
[ALIGNMENT_AND_NPCS.md](ALIGNMENT_AND_NPCS.md). In short: **NPCs** lists every NPC with its actions and the LLM's
decisions; **NPC Controls** holds the global switches, budgets and alerts, and the LLM worker's OpenRouter key, API address
and token status (with **Issue tokens now**); **NPCs** also has a **Spawn NPCs** form; **News** and **Rumours** are where the
Courier's articles and rumour lines wait for review when review mode is on (rumour lines can be ticked and approved or
retired together, or approved all at once with **Approve all pending**); **Protection** overrides newbie
protection for a player; **Events** controls galactic events (config `events.*`; the pirate raid threshold `events.pirate_min_credits` is also on Admin -> Settings -> Events and combat).

## Server performance

**Admin -> Performance.** Every page and API request is timed and added to an hourly total for its route (the router's
pattern, e.g. `/admin/players/:id/edit`; `(none)` for a URL no route matched). The page shows:

- requests, average and slowest times, errors (HTTP 500+), slow requests (over `metrics.slow_ms`, 1,000 ms) and peak
  memory for the last hour, day and week, and requests hour by hour for the last day;
- the slowest and busiest routes;
- each scheduled task's runs, failures and times over the last day, what its latest run reported (for example
  `police_dispatch`'s "Wanted 15, assigned 0, ..."; cron's own output is usually thrown away), and when cron last ran;
- PostgreSQL's size, connections, cache hits, transactions, deadlocks and largest tables;
- PHP's version, memory and OPcache, the machine's load and free disk space.

Totals and the scheduler's log are kept for `metrics.keep_days` (14; the `metrics_prune` task). `'metrics' => ['enabled' => false]`
in `config/local.php` (or `METRICS_ENABLED=false`) stops the timing. Existing servers apply `add_request_metrics.sql` first.

## Backups

**Admin -> Backups**, or `scripts/backup.php`, saves the whole game database in one gzipped file. PHP makes it (no
`pg_dump` needed) inside one snapshot, so the game keeps running.

- **Make** one with an optional note, **download**, **upload**, **delete** and **restore**.
- **Restore**: type `RESTORE` to confirm. A backup of the game as it is now is made first, then the restore runs in one
  transaction (foreign keys dropped, every table emptied and reloaded, sequences set and the keys put back, which
  checks the data), so a damaged or unsuitable backup changes nothing.
- A backup made before later migrations restores into the newer database; one made after migrations this server lacks
  is refused until they are applied.
- The maintenance switch stays as it is, and the timed tasks start again from the restore rather than catching up on
  the time since the backup.
- **Automatic backups**: the scheduler's `backup` task makes one every `backup.auto_hours` (`BACKUP_AUTO_HOURS`, 24;
  0 = off) and keeps the newest `backup.keep` (7) automatic ones. Other backups are only deleted by hand.
- Backups live in `backup.dir` (`BACKUP_DIR`, default `storage/backups`, outside the web root; the web server must be
  able to write there). **Copy them somewhere else too**: a backup on the same disk does not survive the disk.

```bash
php scripts/backup.php --note="before the reset"   # make a backup
php scripts/backup.php --list                      # list them
php scripts/backup.php --verify=NAME               # check one is whole and fits this database
php scripts/backup.php --restore=NAME --yes        # replace the game with it (NAME may be a path to a file elsewhere)
php scripts/backup.php --restore=NAME --yes --no-safety-backup   # ...without the backup made first
php scripts/backup.php --help
```

Exit status: 0 done, 1 failed, 2 wrong usage.

## Images

**Admin -> Images** (`/admin/images`) replaces the pictures the game shows with your own, without a shell or a file
manager. There is one card for each of the 15 pictures: the six ship classes, the orbital station, the starbase, the
terran, pirate, Federation, NPC and player planets, the sector nebula and the Deep Space background. A card shows the
picture now on every page, its name, whether it is the **Original** or a **Custom upload**, the size to aim for, an
upload form and, once you have uploaded one, a **Restore original** button.

- **What to upload.** A PNG, JPEG or WebP, up to 8 MB (less if PHP's `upload_max_filesize` or `post_max_size` is
  smaller; the page shows the limit). The file's content is checked, so a renamed file does not fool it and a text or
  PHP file is refused. Ships, stations and planets want a nearly square picture (no more than 1.4 times wider than tall,
  or the other way round) with a transparent background, so a PNG or WebP; they are scaled down to 1280 pixels on the long
  side and need at least 256 on the short side. The nebula and the background want a wide landscape (1.3 to 2.4 times
  wider than tall), 1024 to 2560 pixels wide; the shipped ones are 1536 x 1024 and 1672 x 941. Nothing larger than 4096
  pixels on a side or 12 megapixels is read.
- **What happens to it.** The server re-encodes the picture to WebP (transparency kept) and stores that, so nothing else
  in the file is kept. It shows at once on every page: each link carries the file's version. Uploading again replaces it.
  **Restore original** deletes the upload and the shipped picture shows again; the shipped files in
  `public/assets/art/` are never changed.
- **Where it is kept.** In `storage/art/`, one `<slot>.webp` file per picture (`art.dir` in `config/local.php`, or
  `ART_DIR`; the web server must be able to write there, and it is created on first use). Updates leave `storage/` alone
  like `config/local.php`, so uploads survive them; copy the folder when you move the game to another server. The game
  serves these files itself as `/art/<slot>.webp`, with cache headers. A missing or damaged file falls back to the shipped
  picture.
- **WebP support.** Re-encoding needs PHP's GD extension built with WebP (the `php-gd` package has it), or else Imagick. A
  server with neither shows that on the page and switches uploads off; the shipped pictures keep showing.
- **Log.** Each upload and restore is written to the server's PHP error log, like other admin edits (`BNT admin image:
  uploaded ship-scout ...`).

## Game list

Added in 3.3.0 (#164). **Admin -> Game list** (`/admin/game-list`) puts the game on the **game list**, a public directory of
running games at <https://games.dragonsys.org> where players find a game to join (the protocol is RealmForge's
[GAME_LIST.md](https://github.com/Dragonsys/realmforge/blob/dev/docs/GAME_LIST.md), format 1; bnt-enhanced is the engine
`bnt-enhanced`). It is **off by default**: the game is never listed unless you turn it on, and turning it off takes it off the list.

The page has four settings and saves them as one form: a form with any bad value stores nothing and comes back with what you typed.

| Setting | Default | Rule |
|---------|---------|------|
| **List this game** | off | While off, the listing file answers 404. |
| **Description** | empty | 1 to 500 characters of plain text (line breaks are kept; no other control characters or text-direction marks). Needed while the game is listed. |
| **Show the number of players** | on | Off hides the total number of players (`players` is `null` in the listing). |
| **Show the number of active players (last 7 days)** | on | Off hides the number who played in the last 7 days (`active_players` is `null`). Each count is its own choice: either, both or neither can be shown. |
| **The list's address** | `https://games.dragonsys.org` | An `https://` address (a port is fine) with no path, query, fragment or sign-in details. Plain `http://` is only for a test list on this computer (`localhost`, `*.localhost`, `*.test`, `127.x.x.x`). A closing slash is dropped. Empty means the default. |
| **The game's public address** | the `app_url` setting of `config/local.php` | The address players use: `https://`, the host in lower case, no port and no trailing slash, at most 255 characters, such as `https://bnt.example.com` (a game served from a sub-folder adds a path of letters, digits and `. _ ~ -` only, such as `https://example.org/game`). Set here, it replaces `app_url` for the game list (so an admin without shell access can set it); `app_url` itself still decides the links in password-reset emails. |

**What becomes public.** The description you write, the game's name (`game.name`, "BlackNova Traders" unless you change it in `config/local.php`)
and address, the game mode and round dates, and (unless you hide them) the two player counts. It never names a player or an admin.
The page says so, shows the game address it will use, and, once the game is listed, shows the listing as it is published
(pretty-printed). The **By hand** links are `<list>/join?url=<game address>` and `<list>/leave?url=<game address>`, for a server
that cannot make the request below.

**Registering.** After a save has committed, the game sends the list one small request with its own address (the form field
`url`, nothing else: no cookie, token or key), and the list then reads the game's listing file itself:

| What you do | What the game sends |
|-------------|---------------------|
| Turn the listing on | `POST <list>/register` |
| Save while it is on | The same, so the list refreshes its entry |
| Turn it off | `POST <list>/unregister` to the list it was on (the file now answers 404) |
| Save with it off and it was off | Nothing |
| **Register again** (a button while the game is listed) | `POST <list>/register`; refused with a note when the game is not listed |

The request is sent from the server with `User-Agent: bnt-enhanced/<version> (+<game address>)`, over `https` only (plain `http` only to a
list on this computer), follows no redirect, gives up after 10 seconds and reads at most 16 KB of the answer. It uses curl when
PHP has it and PHP's own http streams otherwise (which need `openssl` for `https`). **The address sent is the game's public address
above**; without a good one (see the rule above) nothing is sent and the page says why: a guess from the admin's request
could register the wrong address.

**The result** of the last request is kept and shown on the page: "Listed on games.dragonsys.org (added 2026-12-18 05:10 UTC)" with a
link to the game on the list (`<list>/bnt-enhanced/<game mode key>`), "Removed from ...", "... still lists the game, because its
listing still answers", "The game was not on ...", "The list refused it: <reason>", or "Could not reach the list: <reason>". The
list's own words are escaped, cut to one line and 300 characters. **A failed request never blocks a save**: the settings are saved
first, and the page says what the list said; try again with **Register again**. Changing the list's address while the listing is on
registers with the new list and leaves the old one as it was (it keeps the game while the file answers); to leave the old list,
turn the listing off first, with the old address still saved, then change the address.

**Where it is kept.** The four settings and the last result are two rows in the `npc_settings` table (`game_list.settings` and
`game_list.result`), so **no database update is needed**. They are not on Admin -> Settings, so resetting a setting there never
changes them. Every saved change is written to the PHP error log as a `BNT admin edit: game list ...` line.

**The listing file** is `GET /.well-known/game-listing.json` (and `HEAD`), built from the game's live state on every request and
answered before any session starts: no cookie, no redirect, no page layout. While the game is listed it answers `200` with
`Content-Type: application/json; charset=utf-8`, `Access-Control-Allow-Origin: *` and `Cache-Control: public, max-age=300`;
otherwise, and for any other method, a plain `404` "Not found" (and `503` while the database cannot be read, which the list counts
as a failed read and not as you leaving). It holds:

| Field | Where it comes from |
|-------|---------------------|
| `format`, `url` | `1`; the game's public address (when none is set, the address this request came in on, if that is an `https` address on a plain host name; `404` rather than a guess when the address is not one the list reads) |
| `name`, `description`, `language` | `game.name` (at most 80 characters), your description, `en` |
| `engine` | `bnt-enhanced`, `BlackNova Traders`, and the version without `-dev` or `-rc` |
| `game` | The current round's game mode: its key (`standard`, `blitz`, `citadel-control`, `xenobe-last-stand`, ...) and name; left out when there is no round |
| `signup_open` | `true` while the round is not over and the game is not in maintenance mode |
| `players`, `active_players` | Player ships without NPCs, and those who played in the last 7 days. Both keys are always there, each a whole number or `null` on its own (a count you hide is `null`); when both are numbers, the active count is never more than the total |
| `round` | `name` ("Round 3"), `starts_at` and `ends_at` in UTC |
| `icon` | The game's `apple-touch-icon.png` (else `favicon.ico`) on its own host, with a version in the query; left out unless the address is plain `https` |
| `updated_at` | The later of your last save and the round start |
| `extra` | Facts only this game has: Modifiers, Sectors, Turns a day, Map layout |

Before it answers, the game checks the listing against every limit of format 1 (text without control characters or text-direction marks and not blank, `language` 2 to 35 characters, `engine.version` three numbers without `-dev`, at most 8 `extra` facts with names of 1 to 32 and values of 1 to 100 characters, times in UTC with a `Z`, at most 16 KB). A listing that would break one is not published (the file answers 404, and this page says which limit). The icon is a real file the web server answers with `200` directly, never through a redirect.

**Players** see a "Find other games" link in the page footer (to `<list>/bnt-enhanced`) while the game is listed.

**Web server.** The shipped `.htaccess` files (the project's and `public/.htaccess`) send exactly this one address to the game,
ahead of any rule that refuses paths starting with a dot, and leave the rest of `/.well-known/` alone (hosts use
`/.well-known/acme-challenge/` to renew HTTPS certificates). Do not put a real `game-listing.json` file there: it would be served
even while the game is not listed. With nginx the `try_files` line of [INSTALL.md](INSTALL.md#4-point-the-web-server-at-public)
sends it to the game; if your configuration refuses dot-paths (`location ~ /\.`), add an exception ahead of it:

```nginx
location = /.well-known/game-listing.json {
    rewrite ^ /index.php last;
}
```

To check it: with the listing off, `curl -i https://<game>/.well-known/game-listing.json` should give `404` from the game (not the
host's error page, and no `403`); turn it on and it should give `200` and the JSON; then check that `/.well-known/acme-challenge/`
still works. PHP's built-in server (`php -S`) runs one request at a time: the list reads the listing while the admin's own
request waits, so registering from it times out. A real web server (Apache, nginx with PHP-FPM) handles both.

## Database upgrades

After installing a new version, open **Admin -> Database** (the dashboard reminds you when migrations are pending) and
**Apply** the pending migrations; see [INSTALL.md](INSTALL.md#upgrading). Coming from 2.2.0, follow
[Upgrading from 2.2.0 to 3.0.0](INSTALL.md#upgrading-from-220-to-300): new PHP and PostgreSQL minimums, seven
updates, and ship levels above the new class limits sold back.

Coming from 3.0.x, 3.1.0 has two updates: `add_explored_sectors` (the record of sectors each ship has seen, behind the
hazard summary, exploration skill points and Blind Navigation) and `add_blind_navigation` (the survey-probe column on
ships). Until the first is applied the hazard summary just stays empty; until the second is applied survey probes are
shown as unavailable (they cannot be bought or launched; the API answers `UPDATE_NEEDED`), and starting over after a
destroyed ship or in an Ironman round works as usual.

Coming from 3.1.x, 3.2.0 has ten updates, which one **Apply** runs together (from an older version the earlier updates are pending too):
`add_free_rebuild`, `add_planet_scans`, `add_planet_independence`, `add_missions`, `add_forced_password_reset`, `add_contacts_blocks`,
`add_contact_requests`, `add_mission_settings`, `add_component_damage` and `add_combat_replay`. They delete nothing and can be run again
safely. What each adds, and what happens until it is applied: `add_free_rebuild` adds the column `ships.last_free_rebuild_at` (when each ship last
had a free rebuild), `add_planet_scans` the table `planet_scans` (the results of players' planet scans) and
`add_planet_independence` the planet columns `last_tended_at`, `neglect_warned`, `neglect_rolled_at`, `independent_since` and `unrest_enabled`, and the scheduler task
`planet_independence`. Until the first is applied nothing breaks, but there is no free rebuild for small ships. Until the second is
applied nothing breaks either: another player's planet shows ??? for everything but its name, owner and base, and a scan is
refused with a message that names the update. Until the third is applied nothing breaks: no planet is tracked, nothing breaks
away, and the task reports that the update is not applied. The fourth, `add_missions`, adds the tables `player_counters` (what each
player has done this round) and `mission_claims` (the mission tiers claimed): until it is applied nothing breaks, nothing is
counted, and the Missions page says that the update is needed (the API answers `UPDATE_NEEDED`). The fifth,
`add_forced_password_reset`, adds the column `ships.must_change_password` behind the player editor's "must change password"
switch: until it is applied nothing breaks, the switch is not offered and no player is asked to change a password. The sixth,
`add_contacts_blocks`, adds the tables `player_contacts` and `player_blocks` (players' saved contacts and block lists):
until it is applied messages work as before and nobody is blocked, the Contacts page says that the update is needed, and
the contact and block buttons are hidden.
The seventh, `add_contact_requests`, adds the table `contact_requests` (the requests players send from Contact the admin): until it is applied nothing breaks, the player page and Admin -> Contact say that the update is needed.
The eighth, `add_mission_settings`, adds the table `mission_settings` (what you change on Admin -> Missions): until it is applied nothing breaks, every mission plays on its defaults, and Admin -> Missions says that the update is needed and does not save missions.
The ninth, `add_component_damage`, adds the table `ship_component_damage` (the levels each ship has lost on each component, see Repairs above): until it is applied nothing breaks, ships have no damage, armour can still be bought at a starbase, the Repairs section of the Upgrades page and the player editor say that the update is needed, and the API answers `UPDATE_NEEDED` for component repairs.
The tenth, `add_combat_replay`, adds the columns `attack_logs.seed` and `attack_logs.replay` (the seed and the inputs of a fight that used chance in combat): until it is applied nothing breaks, fights are logged as before without a seed or a replay, and Admin -> Replays says that the update is needed.

**NPC starting planets (`universe.npc_planet_pct`).** Admin -> Settings -> Planets sets the share of a new universe's
planets that go to the NPC factions when it is created or reset (0-50 percent, default 10; 0 turns it off). The planets
are taken from the ones just made, so the planet count is what you asked for, and planets a game mode placed itself
(Xenobe hives, Capitals, relays) are left alone. They are split by each faction's `npc.factions` `count_per_1000`
(Federation Police 4, Merchant Guild 10, Xenobe Raiders 3, Free Captains 4; the Galactic Courier gets none), so 200 planets
at 10% give about Federation 4, Guild 9, Xenobe 3 and Free Captains 4, and every faction gets at least one once there are
enough planets. Each goes to a sector that suits its owner, never sector 1: Federation planets in FedSpace first and then
the sectors nearest sector 1; Xenobe planets in the War Zone first and then the sectors farthest away (in a Xenobe Swarm round, in the hive sectors instead, one planet per hive in turn; the hives
themselves are not touched and the Hive Mind stays a separate NPC; Capitals and relays get no such treatment); Guild planets at
ports that have a warp link to another port; Free Captain planets in the Free Trade Zone first and then at ports. The
starting values (colonists, fighters, torpedoes, a base, credits) are fixed per faction in
`NpcStartingPlanets::PLANETS` (`src/Services/NpcStartingPlanets.php`); ore, organics, goods and energy stay as generated.
One holder NPC per faction owns its planets: "Federation Holdings", "Guild Holdings", "Xenobe Brood" and "Free Captains'
Holdings". A holder is kept out of play (it never moves, respawns or counts towards the faction's population, so
Admin -> NPC Controls and Living Galaxy do not touch it) and waits docked on its first planet. Players attack and capture
these planets like any other. The setting is read when a universe is built; changing it does not touch an existing
universe.

**Planet scans (`planet_scan.turns`).** Admin -> Settings -> Planets sets the turns one planet scan costs (0-10, default 1).
The odds are fixed: (10 + the scanner's sensors - the owner's cloak / 2) x 5 percent per value, between 5 and 95. Players'
saved results are in the table `planet_scans`; deleting a ship or a planet deletes its rows.

**Dump cargo (`dump_cargo.*`).** Admin -> Settings -> Travel has two settings. `dump_cargo.turns` (0-10, default 1) is what
one dump costs; a ship with fewer turns is refused. `dump_cargo.colonist_penalty` (0-1000, default 10; 0 = none) is the alignment
a captain loses for dumping colonists, when Alignment & Bounties is on (log reason `dump_colonists`). Dumping is never allowed in
Federation space. What is dumped becomes debris: one salvage row per sector (shown under Salvage on Main, with no first claim),
which later dumps in the same sector add to and which lasts as long as a wreck: the round's wreck lifetime in Ironman and Wreck
Fields rounds (`salvage_hours` / `wreck_fields.hours`), else 48 hours. The scheduler removes expired debris with the wrecks. No
database update is needed.

**Neglected planets (`planet_independence.*`).** Admin -> Settings -> Planets has five settings: `planet_independence.enabled`
("Neglected planets declare independence", on), `days_without_base` (14) and `days_with_base` (30), the days a planet must go
untended before it MAY break away (1-365 each; the earliest it can happen), `warning_days` (5, 1-30), how many days before that its
owner gets the first Courier warning about unrest (the last warning always comes 1 day before), and `daily_chance_pct` (20, 1-100),
the chance per day, once past those days, that the planet breaks away. The hourly scheduler task `planet_independence` sends the
warnings and rolls the dice, and is held once a round is over; each planet rolls once per 24 hours however often the task runs
(`planets.neglect_rolled_at`). A planet counts as tended when its owner lands on it, opens its Manage page, moves cargo, colonists or
credits, changes its production, builds, shares it or claims it, or while one of the owner's ships is landed on it
(`planets.last_tended_at`; `planets.neglect_warned` remembers the warning sent, 0 none, 1 first, 2 last); tending resets the warnings and
the roll state. Planets of NPCs and the capitals and relays of Asymmetric Factions never break away. A planet that breaks away has no
owner, is derelict (`planets.independent_since` says when it broke away; the planet editor shows it), keeps 75-100% of its fighters and
torpedoes and its base, and stays until a player claims it. Changing a planet's owner in the planet editor claims it and restarts its
clock. The **Unrest** box in the planet editor (`planets.unrest_enabled`, on by default) switches this off for one planet: it never
gets warnings or rolls and never breaks away, whatever the settings say (a database without that column treats every planet as
enabled). Ticking the box again tends the planet, so it does not break away straight after being switched back on. The **Restless now**
box in the same editor does the opposite on purpose: it moves a planet to its earliest day so the daily rolls start at the next
run (and unticking it calms the planet). The database update `add_planet_independence` starts every existing planet's clock at the time it is applied. Turn the first
setting off to stop planets breaking away (no warnings are sent either).
If a migration reports that it waited for a table another connection is using, it was rolled back and nothing changed (it gives up
after 10 seconds; `database.migration_lock_timeout` in `config/local.php` changes that), and a migration that runs longer than 120 seconds is stopped too (`database.migration_statement_timeout`). The **Open transactions** section on
the same page then lists the connections that have held a transaction open for more than a few seconds; **End connection**
rolls one back, after which you apply the migrations again.

The dashboard also says when a newer release has been published on GitHub (the daily update check, with a **Check now**
button in Game Information). It only tells you; nothing is downloaded. The version this server runs is set in
`src/Version.php`; see [VERSIONING.md](VERSIONING.md).
