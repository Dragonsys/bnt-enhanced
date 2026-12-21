# Rounds, Game Modes, Map Layouts and Modifiers

The admin sets each round up when the universe is created or reset:

- a **game mode**, which sets the rules and how the round is won (some modes have **variants**);
- a **map layout**, which decides how the universe is built;
- any number of **universe modifiers**, switches that change the whole galaxy.

All of these are fixed until the next reset. The admin chooses them on **Admin -> Universe** or with options on
`scripts/create_universe.php` ([INSTALL.md](INSTALL.md#6-create-the-universe)).

[GAME_MODES.md](GAME_MODES.md) is the original design draft. What was built differs from it in places: variants were
added, and computer players and an Alignment & Bounties modifier were not built. Where the two differ, this page and
the code are right.

- [Rounds](#rounds)
- [Game modes](#game-modes)
- [Map layouts](#map-layouts)
- [Universe modifiers](#universe-modifiers)

## Rounds

Every universe creation or reset starts a new **round**. It is stored in the `rounds` table with its:

- mode and variant;
- map layout and modifiers;
- settings;
- start and end times.

**Settings.** The admin can change the mode's settings before starting:

- round length;
- starting turns and credits, for a Balanced ship (the other ship types keep their proportion);
- the most turns a ship can bank;
- turns added per tick;
- a production multiplier for planets and port restocking;
- the mode's target, where it has one.

From the command line these are `--round-hours=N` and `--set=KEY=VALUE`. A round's settings override the config for
that round only.

**Where players see it.** Players see the round on the main page and on the public **Round** page: `/round`, or
`GET /api/v1/game/round` without a token. Signed-in players also see the live team standings there.

**Teams win.** A team's score is the sum of its members' scores. A captain without a team competes alone, and NPCs
never count. A score is the square root of net worth, so a score of 100,000 is a net worth of 10 billion. The
scheduler's `round_check` task runs every minute, refreshes the scores and decides whether the round is over.

**Ending a round.** A round ends when it is won, when its time runs out, or when the admin presses **End the round
now** on Admin -> Universe (admin password required). Then:

- Its winner and final top 10 go to the **Hall of Fame** (`/hall-of-fame`, `GET /api/v1/game/hall-of-fame`). Every
  reset keeps the Hall of Fame, even "Start a new game".
- The game is **locked**. Every action is refused: on the web "The round is over", over the API `409 ROUND_OVER`.
  Reading pages still works, and so do signing up, signing in and out, password resets and messages.
- The timed tasks stop, except `round_check`, `cleanup`, `metrics_prune`, `backup` and `update_check`.

The lock lasts until the admin starts the next round from Admin -> Universe. Admin pages are never locked.

## Game modes

| Mode | Length | How it is won |
|------|--------|---------------|
| [Standard](#standard) | 30 days | The highest team score when time runs out |
| [Blitz](#blitz) | 48 hours | The first team to hold a score of 100,000 through a 60-minute countdown |
| [Citadel Control](#citadel-control) | 14 days | The first team to hold sector 1 for 24 hours in total |
| [Xenobe Swarm](#xenobe-swarm) (variants: Extermination, Last Stand) | 14 / 7 days | Co-op: every captain wins or loses together against the Xenobe |
| [Cold War](#cold-war) (variants: Wonder Project, Ascension) | 30 days | The first team to finish a tier-10 Stellar Gate, or to reach 750 upgrade levels |
| [Pirate Havens](#pirate-havens) (variants: Infamy, Bounty Target) | 14 days | The first team to 2,500 Infamy, or to 5,000,000 credits of bounty on its heads |
| [Asymmetric Factions](#asymmetric-factions) | 30 days | The side that captures the enemy Capital |

**Rules where they matter.** `RuleNotices` lists the rules the round's mode and modifiers change, each with the pages
it is shown on: a notice at the top of that page, the full list on the Round page and in `GET /api/v1/game/round`
(`rules`). A new mode or modifier adds its rule to `RuleNotices::all()`.

Every mode and variant is an entry in `config/game_modes.php`, where its defaults can be changed. Variants are entries
with `variant_of`. A mode marked `'available' => false` is listed as coming later; every mode is available today.
Rounds show the mode with its variant, for example "Xenobe Swarm: Last Stand".

### Standard

The classic game. Trade, build and fight for 30 days; the highest team score when time runs out wins.

### Blitz

A fast round with these settings:

- 48 hours long;
- 250 starting and maximum turns, and 50,000 starting credits;
- four turns a tick;
- five times the production.

The first team at or above a score of 100,000 (a net worth of 10 billion) starts a 60-minute countdown. The countdown
is shown on every page and in the news. If the team's score drops below the target, the countdown is cancelled. If it
holds to the end, the team wins. If time runs out first, the highest team score wins.

### Citadel Control

King of the hill on sector 1.

**Sector 1 loses its protection** for the round (`citadel.sector`). It is no longer Federation space, and its starbase
is no safe zone: ships there can be attacked, sector defences laid, and devices used. Planets are the exception: sector
1 never holds one, so genesis torpedoes still do not work there. The starbase still trades and sells equipment, but
no ship is towed out, whether for its hull level or for its score (`starbase.max_hull_level`, `starbase.max_score`).

**Who holds it.** At every check, sector 1 is held by the captain with the most sector fighters there (mines do not
count). The time since the last
check goes to the holder's team, at most five minutes per check (`citadel_control`). An NPC holder blocks everyone
without gaining time.

**Winning.** The first team to the target time (`control_hours`, 24) wins. Teams passing 25, 50, 75 and 90% are
announced in the news. The main page shows a control bar, and the Round page shows every team's time.

### Xenobe Swarm

Co-op: all captains play together against the Xenobe. In both variants:

- Living Galaxy is always on, with three times the Xenobe Raiders (`swarm.raider_multiplier`).
- Captains cannot attack each other or each other's planets, and are not hit by each other's sector defences
  (`coop.no_pvp`; `403 PVP_OFF` on the API).

**Extermination** (14 days).

- *Setup.* When the round starts, `hives` (5) Xenobe hive planets with `hive_fighters` (20,000) fighters each are
  placed outside sector 1 and FedSpace. They are owned by a hive mind that never moves.
- *Waves.* Every `wave_minutes` (60), each standing hive launches a swarm raider, up to three per hive. The raiders
  hunt the captains' planets and are not respawned.
- *Hives.* Capturing a hive kills it, which is reported in the news.
- *Winning.* When every hive has fallen, all captains win together. The Xenobe win if time runs out, or if, after the
  first day, the captains hold no planets (having held some).
- *On screen.* The main page and the Round page show the hives still standing, the raiders out and the next wave.

**Last Stand** (7 days): there are no hives, and the captains defend.

- *The core* is the five sectors nearest sector 1 outside FedSpace.
- *Waves.* Every `wave_minutes` (60), a wave comes in from the rim (the tenth of the sectors farthest from sector 1).
  Wave N has `wave_size` (3) + N - 1 raiders, with at most 60 alive at once. Each raider has N - 1 more levels of
  hull, engines, beams, shields, armour and computer (up to 10), and each wave has 20% more fighters.
- *Raiders.* Half of each wave marches straight on the core. The rest hunt the captains' planets, then march on the
  core when none is left.
- *Winning.* The Xenobe win if `core_raiders` (10) raiders are in the core at once, or if, after the first day, the
  captains hold no planets (having held some). The captains win together if time runs out while they hold a planet.
- *On screen.* The main page and the Round page show the wave, the raiders out and destroyed, the core and how close it
  is to falling.

### Cold War

A tech race, 30 days. In both variants:

- Captains cannot fight each other for the first `ceasefire_percent` (50%) of the round. The API answers
  `403 PVP_OFF` with the time left.
- Ship upgrades cost `upgrade_cost_percent` (200%) of normal.

**Wonder Project.**

- *Building the gate.* A captain landed on their planet can start the next tier of its **Stellar Gate**: Manage
  Planet, or `POST /api/v1/game/planet/{id}/gate`.
- *Cost.* Tier N costs N x 10,000 ore, organics, goods and energy plus N x 1,000,000 credits, all taken from the planet
  (`gate_cost_percent`). Each tier takes `gate_tier_hours` (12) and is announced in the news with the sector.
- *Capture.* The gate belongs to the planet, so whoever captures the planet carries on building it.
- *Winning.* The first team owning a tier-10 gate wins. Otherwise the highest team score wins when time runs out.
- *On screen.* The main page shows the ceasefire and the leading gate, and the Round page the most advanced gates.

**Ascension.** No gates. Instead, the teams race their upgrade levels to `ascension_target` (750; that is three
captains with every component at level 25).

- *Counting.* A team's levels are every component of every member's ship. Destroyed ships and NPCs never count.
- *Winning.* The first team to the target wins. At the end of the round, the team with the most levels wins (the
  highest score if nobody has any).
- *News.* A team passing 25, 50, 75 or 90% of the target is announced, so rivals know whom to strike once the
  ceasefire ends.
- *On screen.* The main page shows your ship's levels and your team's; the Round page shows every team's.

### Pirate Havens

A pirate economy, 14 days. In both variants:

- Only `port_percent` (10%) of sectors get a port, and production is tripled.
- Trading earns nothing towards winning. **Infamy** comes from:
  - destroying a captain's ship: 100 plus a tenth of their score (an NPC ship gives 25);
  - capturing a captain's planet: 75 (any other planet 25);
  - knocking out a planet's base: 10;
  - claiming bounty: 1 per 1,000 credits.
- A team's Infamy is the sum of its members' (`ships.infamy`).

**Infamy.**

- *Automatic bounties.* Every captain carries a bounty of `bounty_per_score` (100) credits per point of score,
  refreshed each minute (`bounties.infamy`). It is shown with the Federation's on the bounty board.
- *Who collects.* Any killer collects the automatic bounty, Outlaws included, so Infamy from bounties never dries up.
  Federation and player bounties still pay only law-abiding captains, and stay open for a lawful hunter when an Outlaw
  makes the kill.
- *Winning.* The first team to `infamy_target` (2,500) wins. At the end of the round, the most infamous team wins (the
  highest score if nobody earned any).
- *On screen.* The main page shows your Infamy and your team's progress. The Round page shows the teams' Infamy and the
  **Most Wanted** board.

**Bounty Target.** The same pirate economy, but the winner is the team with the highest price on its heads.

- *The price.* The Havens' bounty on each captain is `bounty_per_infamy` (1,000) credits per point of Infamy, not per
  point of score.
- *Being destroyed.* A captain who is destroyed, by anyone or anything, loses their Infamy and their price, and the
  killer collects it.
- *A team's bounty* is every open bounty on its members (the Havens', the Federation's and players'), except those its
  own members placed.
- *Winning.* The first team to `bounty_target` (5,000,000) credits wins. At the end, the most wanted team wins (the
  highest score if nobody is wanted).

### Asymmetric Factions

Empire against Rebels, 30 days.

- *The sides.* The round starts with two teams, **The Empire** and **The Rebellion**. Each is led by a command NPC
  that owns its side's planets and never plays.
- *Each side's planets.* A **Capital** with `capital_fighters` (50,000), and `relays` (3) relay planets with
  `relay_fighters` (10,000) each. The Empire's are nearest sector 1. The Rebellion's are far out on the rim, never in
  sector 1, at a starbase or in FedSpace.
- *Joining a side.* Every captain is dealt to the side with fewer players, both at the reset (strongest first) and
  when signing up.
- *Ship bonuses.* An Empire ship gets +2 hull, beams, armour and shields and starts in sector 1. A Rebel ship gets +2
  engines, cloak and sensors and starts at the Rebel Capital.
- *Locked teams.* Nobody can create, join, leave or disband a team, invite or kick.
- *The Capital.* It cannot be attacked while its side holds any of its relays (`CAPITAL_SHIELDED`).
- *Winning.* The side that captures the enemy Capital wins; a third party holding it does not count. Otherwise the side
  with the higher score wins when time runs out.
- *On screen.* The main page shows your side and the enemy Capital. The Round page shows both sides' Capitals and the
  relays they still hold.

## Map layouts

Every layout keeps every sector reachable from sector 1 and back.

**Random Web (standard map)** (`random_web`). The default. Every sector is linked in a loop, plus 2-5 random links
each, and about 57% of sectors have a port.

**Concentric Rings** (`concentric_rings`). A rich core and a poor rim.

- *Sector 1* is a **Super-Port** starbase. It sells all four commodities, is always fully stocked (so at the lowest
  prices) and buys nothing.
- *The rings around it:*

  | Ring | Share of sectors | Links each | Sectors with a port |
  |------|------------------|------------|---------------------|
  | Inner ring | 10% | about 5-6 | 70% |
  | Mid ring | 30% | about 3-4 | 57% |
  | Outer rim | 60% | about 2 | 35% |

- *Joins.* Each ring is a loop of its own, joined to the next ring in by a few spokes.
- *Restocking.* Core ports restock their product 1.5 times as fast as usual, rim ports half as fast.
- *Settings* are under `topology.rings.*`; each sector's ring is stored in `universe.ring_tier`.

**The Gauntlet** (`the_gauntlet`). One long corridor from sector 1 to the last sector, not closed into a loop (about
2.1 links a sector).

- *Shape.* 10-15% of the sectors get a short bypass to a sector 2-3 ids away, or become a dead-end spur that the
  corridor runs past.
- *Warp editors.* They would cut new paths, so they are not sold, and the ones players already carry cannot be used
  (`topology.gauntlet.warp_editors` turns them back on).
- *Settings* are under `topology.gauntlet.*`.

**Dead-End Tycoon** (`dead_end_tycoon`). Isolated clusters of 10-15 sectors (consecutive sector ids), each a two-way
web inside.

- *Federation space* is sector 1's whole cluster.
- *Joins.* Clusters are joined only by one or two **one-way exits** each, plus one or two two-way wormholes across the
  whole map, so the trip back home can be long.
- *No traps.* The first exit out of each cluster is part of a loop through every cluster in random order.
- *Settings* are under `topology.dead_end.*`.

## Universe modifiers

Switches ticked when the universe is created or reset. They are shown in the universe status.

### Living Galaxy

The NPC factions (Merchant Guild, Federation Police, Xenobe Raiders, Free Captains) run this round.

- *Options.* An NPC population of 25-400% of the usual numbers, and LLM control on or off. On the command line:
  `--npc-population=N` and `--npc-llm`. The script ticks Living Galaxy unless `npc.enabled` is false;
  `--no-living-galaxy` unticks it.
- *Settings it sets.* `npc.enabled` and `npc.llm_enabled`, for this round. The buttons on Admin -> NPCs stay as
  emergency switches.
- *Rounds without it.* The faction NPCs kept from the last round stand down: their ships are put away, not deleted,
  until a round with Living Galaxy brings them back. The Galactic Courier stays.
- *Defaults* are under `modifiers.living_galaxy.*`.

See [ALIGNMENT_AND_NPCS.md](ALIGNMENT_AND_NPCS.md) for the factions and the LLM worker.

### Smuggling

Contraband (Void Relics) can be bought and sold at black markets this round. On the command line: `--smuggling` or
`--no-smuggling`; the script follows `contraband.enabled` unless told.

- *Unticked,* black markets are closed, and contraband already in a hold stays there for a later round. Universes
  built before the modifier existed follow `contraband.enabled`.
- *Getting caught.* Starbase inspectors, FedSpace scanners and Federation Police ships find contraband by chance; a
  cloak lowers the chance. Shielded Cargo Holds, sold at starbases in Smuggling rounds, hide 10 units each.
- *At customs* a caught captain chooses:
  - **submit:** the contraband is confiscated and a fine paid;
  - **bribe:** a quarter of their credits, and their alignment goes down;
  - **flee:** a chance based on engines. Success makes the captain Wanted; failure doubles the fine.
- *Seized evidence.* Contraband taken from kills and wrecks is ignored by customs. Lawful captains (anyone, when
  alignment is off) can hand it in at a starbase's customs drop-off for credits and alignment.

### Scarcity

Trading gets harder this round: ports restock more slowly, and each port can trade only so many units, bought and
sold together, until the next round.

- *Options.* The smallest and largest port limit (default 200,000 and 800,000 units) and restocking as a percentage of
  the normal rate (default 50%). On the command line: `--scarcity`, `--quota-min=N`, `--quota-max=N` and
  `--restock-percent=N`.
- *Each port's limit* is drawn at random between the two numbers when the universe is created, then multiplied by its
  zone: Federation space 0.5, the Free Trade Zone 0.75, the Neutral Zone 1 and the War Zone 1.5
  (`modifiers.scarcity.zone_weights`). Safe ports run dry first; remote and dangerous ones trade longest.
- *Trading.* Every unit bought from or sold to a port counts. A trade larger than what is left is refused ("This
  port can trade only N more units this round"), and a port at its limit trades nothing more this round. The port page
  shows what is left; the API's sector data has `trade_quota` and `trade_used`.
- *Sell all and refill, trade routes and NPC traders* trade only what a port has left, and NPC traders skip ports
  that have reached their limit.
- *Defaults* are under `modifiers.scarcity.*`.

### Wreck Fields

Big battles leave something behind: every destroyed ship, NPCs included, drops a wreck that others can scoop.

- *Options.* The share in the wreck (default 35%), the first-claim time (default 30 minutes) and how long wrecks last
  (default 48 hours). On the command line: `--wreck-fields`, `--wreck-percent=N`, `--wreck-claim-minutes=N` and
  `--wreck-hours=N`.
- *What a wreck holds:* that share of the ship's cargo (ore, organics, goods, energy, colonists, contraband) plus that
  share of what its upgrades and devices cost, as credits. The captain keeps their own credits.
- *Claiming* works as in Ironman: the ship that destroyed it (or the owner of the defences or planet that did) first,
  then anyone in the sector, from the Salvage list on the main page or `POST /api/v1/salvage/{id}/claim`, for 1 turn.
- *With Ironman* also on, Ironman's salvage settings apply (its wrecks hold credits too) and one wreck drops per ship.
- *Dumped cargo.* Cargo a player throws out with **Dump cargo** (Ship Status, or `POST /api/v1/game/dump`) drifts in the
  sector as debris in the same Salvage list, scooped for 1 turn like a wreck, with no first claim. It lasts as long as a
  wreck does (this round's wreck time in Ironman and Wreck Fields rounds, otherwise 48 hours).
- *Defaults* are under `modifiers.wreck_fields.*`.

### Fuel-Starved

Energy becomes fuel: every jump burns some, so captains plan their trips around energy ports.

- *Options.* The energy a warp jump burns (default 10) and how many times the turns a drifting ship pays (default 3).
  On the command line: `--fuel-starved`, `--energy-per-jump=N` and `--drift-multiplier=N`.
- *Warp jumps* burn the set amount from the hold on each hop, multi-hop travel included.
- *Realspace jumps* burn the set amount for every turn the jump costs.
- *Drifting.* A ship without enough energy for the jump still makes it, but pays the multiplied turns and burns no
  energy; with too few turns even for that, the jump is refused (`INSUFFICIENT_TURNS`). Nobody is stranded.
- *Fuel scoops* gather nothing and are not sold at starbases this round.
- *Trade routes and NPC traders* keep 20 jumps of fuel aboard: they top it up at ports that sell energy (the purchase
  shows as a refuel line in the route report) and never sell or unload it.
- *Defaults* are under `modifiers.fuel_starved.*`.

### Blind Navigation

The galaxy is not handed to you: captains chart it as they go.

- *Options.* A tick box on Admin -> Universe (command line: `--blind-navigation`); nothing else is set per round. The
  scan penalty is `modifiers.blind_navigation.scan_range_penalty` (default 1).
- *Galaxy map.* Only charted sectors show in full: the player's own sector, sectors they visited and sectors a survey
  probe revealed. A sector seen only by a long-range scan shows that it exists and its link count; every other sector is
  a dim dot with no name, port, starbase or links. Links are drawn only out of charted sectors.
- *Long-range scan.* One jump less (never below 1), and no port, starbase or Federation details for sectors that are not
  charted. It still records what it saw.
- *Course plotter and autopilot.* Only the links the player knows: the exits of their own sector, and of every sector
  they visited or surveyed. With no known route they answer `NO_KNOWN_ROUTE`. A direct warp out of the current sector and
  a realspace jump by sector number always work.
- *Survey probes.* Sold at starbases in every round (`starbase.survey_probe_price`, 25,000; `devices.max_survey_probes`,
  10). A probe charts every sector within `devices.survey_probe_range` (3) jumps of a sector the player knows, as a full
  snapshot recorded as seen from a distance (never a visit).
- *Where it shows.* The rule is listed on the Round page and noticed on Main, the galaxy map, the Navigation Computer,
  the long-range scan and Devices. The API's course preview (`GET /api/v1/game/navigation/plot/:sector`) and long-range
  scan (`POST /api/v1/game/scan/long-range`) carry `blind: true`.
- *NPCs* and their decision code are not affected; the web pages and the API show a player the same things.
- *Needs the update* `add_blind_navigation` (Admin -> Database), which adds the survey-probe count to ships.

### Sudden Death / Ironman

Losing your ship knocks you out. Escape pods and emergency warp drives are not sold or carried; ships kept from the last
round lose them. The free rebuild for small ships does not apply either.

**Knocked out.** A player whose ship is destroyed only sees the **Fallen Commander** page, the news, player profiles
and the rankings. The admin picks what happens next for the round:

- **Start over after a cooldown** (24 hours by default). The player gets a new ship in sector 1 with the starting
  credits and equipment. Skills and the IGB account go back to zero; name, team and alignment are kept.
- **Permadeath.** The player is out until the next universe reset, when everyone knocked out may start over.

**Derelict planets.** Every planet the destroyed ship owned turns derelict: no owner and no production, with its
fighters and goods left in place.

- Nobody can land on or colonise a derelict planet while it still has fighters.
- Attacking one costs no alignment and does not end newbie protection.
- Capturing it makes it an ordinary planet again.

NPCs are never knocked out (they respawn as usual), but their planets turn derelict too.

**Rogue defences.** The knocked-out player's deployed sector fighters and mines go rogue:

- They attack everyone, including the old team and the player's own new ship.
- They show as Rogue on Scan and Combat, and can no longer be recalled or reinforced.
- They are cleared after the round's rogue-defence time (24 hours by default; 0 keeps them until destroyed).

NPC defences never go rogue.

**Salvage.** Every ship destroyed under Ironman, NPCs included, leaves salvage where it died: a share (35% by default)
of its cargo and credits, plus that share of what its upgrades and devices cost, as credits.

- *First claim.* The ship that destroyed it (or the owner of the defences or planet that did) has the first claim for
  30 minutes.
- *After that,* anyone in the sector may scoop it from the Salvage list on the main page, or with
  `POST /api/v1/salvage/{id}/claim`. Scooping costs 1 turn and takes what fits in the free holds; credits always fit,
  and the rest stays.
- *Expiry.* Unclaimed salvage disappears after 48 hours.

Kill credits and bounties are paid as before. The cooldown, rogue time and the three salvage numbers are set per round.
Defaults are under `modifiers.ironman.*`. On the command line: `--ironman` (or `--ironman=permadeath_spectator`),
`--cooldown-hours=N`, `--rogue-hours=N`, `--salvage-percent=N`, `--salvage-claim-minutes=N` and `--salvage-hours=N`.

The Trade Routes page's route ranking is off in Ironman rounds, and the page says so.
