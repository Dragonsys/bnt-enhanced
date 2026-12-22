# Game Modes, Map Topologies & Universe Modifiers

This is the design for letting an admin start a round as one **game mode** on one **map topology**, with any number of
**universe modifiers** layered on top. It is the original design, kept for reference. Most of it has been built, with
changes: variants were added, and computer players and an Alignment & Bounties modifier were not built.
[ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md) describes the game as it is. When this was written, nothing was built yet, and
each section names the existing pieces it reuses.

> **The numbers, setting names and mode details below are the draft's, not the game's.** Several changed when they
> were built (Blitz's target and turn rate, Xenobe Swarm's raider count, Super-Port, the Ironman settings, where
> topologies and modifiers are configured). For how each mode really plays, read [ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md).

## Decisions so far

| # | Question | Decision |
|---|----------|----------|
| 1 | Is "Galactic Hegemony / Faction Dominance" a mode with its own win condition? | No. It is the **Living Galaxy** modifier only (NPC factions on); faction dominance is ordinary play, not a way to win. |
| 2 | Ironman: what happens to a player whose ship is destroyed? | The admin chooses per round: **permadeath** (spectator for the rest of the round) or **cooldown reset** (start over from zero after a cooldown). Either way their planets turn derelict, their sector defences go rogue, and part of the ship drops as salvage. |
| 3 | Can the mode, map or modifiers change during a round? | No. They are **fixed for the round**, chosen when the universe is created or reset (Admin -> Universe), and shown read-only until the next reset. |
| 4 | Do topologies replace today's map generator? | Yes. Today's map becomes the default topology, renamed for admins (see below), and it stays exactly as it is: every link two-way, 2-5 random links per sector, about 57% of sectors with a port. |
| 5 | In score-based modes, does a team or a single player win? | **The team.** A team's score is the sum of its members'; a player without a team competes as a team of one. |
| 6 | What does the Hall of Fame keep? | The winner and the round's **final top 10**, with each team's members, the mode, map and modifiers, and the dates. |
| 7 | Is Smuggling part of Alignment & Bounties? | No, **Smuggling is its own modifier**, and can be switched on with or without Alignment & Bounties. |
| 8 | Can humans recruit computer players into their teams? | An **admin setting** per round (`computer_players_join_humans`). |
| 9 | Are players told that computer players exist? | An **admin setting** per round (`computer_players_disclosure`): one line on the round info and sign-up page, never saying which captains. |

## How it fits together

```
config/game_modes.php      presets: game_modes, map_topologies, modifiers
        |
Admin -> Universe          Create / Reset form: pick mode, map, modifiers; settings prefilled
        |                  from the mode, each one editable before starting
        v
rounds table               the active round: mode, topology, modifiers, effective settings (JSON),
                           started_at, ends_at, state (running | countdown | ended), winner
        |
GameRules service          one place the game asks "what are this round's settings?"
        |                  (falls back to config/config.php when no round is set)
        v
Scheduler                  ... turns, production, NPCs ... then WinConditions::check()
        |
round ends                 universe locked (no movement, trading or combat), Hall of Fame entry
                           written, every page shows the round results
```

Presets are a starting point, not a cage. Choosing a mode fills in its settings, and the admin can change any value before
pressing Create or Reset. What was used is stored with the round.

There is one source of truth for settings. Code that today reads `config['game']['max_turns']` and the like goes through
`GameRules`, so a round's settings win over `config.php`.

The Hall of Fame keeps one entry per round with the winner and the final top 10 (decision 6). It **survives "Start a new
game"**, because the `wipe_all` reset keeps it, the same way it keeps IP bans and announcements.

When a round ends, the round lock makes game actions refuse with a "The round is over" message (API code `ROUND_OVER`).
Players can still log in and read the results, news and Hall of Fame. Admins can still use the admin pages, and they start
the next round from Admin -> Universe.

### Win-condition handler

It runs at the end of each scheduler tick, after turns, production and NPCs.

```php
switch ($round['settings']['win_condition']) {
    case 'net_worth_timer':           // Standard: highest score when ends_at passes
    case 'target_networth_countdown': // Blitz
    case 'citadel_timer':             // Citadel Control
    case 'exterminate_hives':         // Xenobe Swarm
    case 'wonder_tier':               // Cold War
    case 'infamy_target':             // Pirate Havens
    case 'destroy_enemy_capital':     // Asymmetric Factions
}
```

Every mode also has a hard end time (`round_duration_hours`), and if nobody has won by then, the highest score wins. "Net
worth" is the existing `ships.score` that the rankings already use.

**Teams win** (decision 5). Every score, timer and target counts per team. A team's score is the sum of its members'
scores, and a player without a team competes as a team of one. Teams are frozen when the handler declares a winner, and a
player who leaves a team during a Blitz countdown takes their score with them, which can cancel the countdown. NPC faction
ships never win (computer players do, see below). NPCs are left out the same way they are left out of the rankings
(`npc.show_in_rankings`).

## Preset file

`config/game_modes.php` returns the three groups. It fixes two problems in the first draft. Every key now has a value
(`inner_warps` and `outer_warps` were empty, which is a PHP parse error), and the units are consistent, with round lengths
in **hours** and timers in **minutes**. Mode settings use the names the game already has, mapped like this:

| Preset key | Existing setting |
|------------|------------------|
| `max_turns`, `start_credits` | `game.max_turns`, `game.start_credits` |
| `turn_minutes` (was `sched_turns_minutes`) | `scheduler.ticks`, which also paces production, interest and news |
| `prod_multiplier` | multiplier on `planet_economy.production_rate` and port production |
| `sector1_safe` | FedSpace combat protection (zone 2: sector 1 and its neighbours) |
| `tow_large_ships` | `starbase.max_hull_level` and `starbase.max_score` towing out of sector 1 (must be off in Citadel Control) |
| `port_density_percent` | share of sectors with a port; today 4 of 7 port-type slots, about 57% |
| `npc_aggression` (was `xenobe_aggression`) | Xenobe Raider faction count and `raider_*` settings |

## Map topologies

| Key | Admin label | Summary |
|-----|-------------|---------|
| `random_web` | **Random Web (standard map)** | Today's map, unchanged. Default. |
| `concentric_rings` | Concentric Rings | Rich, dense core around sector 1; sparse, poor outer rim. |
| `the_gauntlet` | The Gauntlet | A long corridor with rare bypasses; blockades matter. |
| `dead_end_tycoon` | Dead-End Tycoon | Isolated clusters joined by one-way warps and rare wormholes. |

All topologies must keep these guarantees, which tests check:

- every sector can be reached from sector 1, **and** sector 1 can be reached from every sector;
- sector 1 is a starbase in FedSpace (zone 2), as today;
- planet, port and black-market placement work as today unless the topology says otherwise.

Every sector gets a `ring_tier` (or cluster number) stored in `universe`, so prices and stock can depend on it later.

### Random Web (standard map)

Today's generator: a chain through every sector closed into a loop, plus 2-5 random two-way links each. There are no
one-way links (`one_way_chance` = 0).

### Concentric Rings

Sectors fall into tiers by sector id range: 0 is sector 1 (the core), 1 is the inner ring (10% of sectors), 2 the mid ring
(30%) and 3 the outer rim (60%). Sector 1 links to 6-8 inner-ring sectors. Within a tier, links go mostly to neighbours in
the same tier (inner 4-6 links, outer 1-2), plus 1-2 "spokes" inward to the next tier.

Sector 1 is a **Super-Port** with full stock, the best prices and a higher planet limit. Port stock scales down tier by
tier.

### The Gauntlet

A backbone chain 1 -> 2 -> ... -> N, **not** closed into a loop. Of the sectors, 10-15% get one extra bypass or dead-end
spur within ±3 sector ids, which averages under 2.2 links per sector. The **warp editor** device would break the
corridor, so it is not sold in this topology.

### Dead-End Tycoon

Clusters of 10-15 sectors, each a normal two-way web inside. Each cluster gets 1-2 one-way exits to another cluster, plus
1-2 two-way "wormholes" across the whole map. The one-way exits are laid out as a loop through all clusters, so no
cluster is a trap, and any extra exits are random. Sector 1's cluster is FedSpace.

## Game modes

Each mode below gives its preset (recommended topology and modifiers), its win condition, and what has to be built.
"Exists" points at code already in the game.

### Standard

The win is the highest team score when the round ends (`net_worth_timer`), after 30 days by default. It builds on the
rankings (`ships.score`), and what is new is rounds, the handler, the Hall of Fame and the results page. **Phase 1.**

### Blitz / Weekend War ("First to the Billions")

The settings are 1-minute turns, 250 max turns, 5x production, 50,000 starting credits and a 48-hour round. The first
team to reach the target score (10 billion) starts a 60-minute countdown, announced to everyone. If its score drops below
the target before the countdown ends, the countdown is cancelled. If nobody wins by the deadline, the highest team score
wins. New work is the countdown state on the round and a banner and news for "countdown started / broken". **Phase 1.**

### Citadel Control (King of the Hill)

The settings are `sector1_safe` off and `tow_large_ships` off, and planets still cannot exist in sector 1 (issue #71). The
recommended map is Concentric Rings. To win, a team must hold sector 1 for a **cumulative** 24 or 48 hours. Each tick, the
controller is the player with the most sector fighters there, and team members' time counts for the team. New work is
`control_minutes` per player and per team, news at 25%, 50%, 75% and 90%, and a control bar on the main page.

### Xenobe Swarm (Co-op: "Extermination")

The settings are PvP off and raiders at maximum, over 14 days. Players win together when every **Hive** planet is
destroyed. The Xenobe win if the round ends first, or if no player-owned planet is left. This builds on the Xenobe Raider
NPC faction (which exists). New work is `is_hive` planets placed at creation (heavily defended, owned by the faction),
raider fleets spawning from hive sectors every few ticks, and a co-op results page.

### Cold War ("Ascension / Wonder Project")

The settings are no combat between players for the first half of the round (`ceasefire_percent`) and raised upgrade
costs, and the recommended map is Dead-End Tycoon. The win goes to the team owning the first planet to complete a
**Stellar Gate** at tier 10. Each tier costs ore, organics, goods, energy and credits, and starting a tier announces the
planet's sector to everyone. It builds on newbie protection (which exists) for the ceasefire, and new work is
`planets.wonder_tier`, the build screen and the announcements.

### Pirate Havens ("Infamy")

The settings are ports at 10% of sectors and production x3, with Living Galaxy, Alignment & Bounties and Smuggling as the
recommended modifiers. The win goes to the first team to the target **Infamy** score (the sum of its members'). Infamy
comes only from destroying ships, raiding planets and claiming bounties, and trading gives none. Every player carries a
bounty that grows with their score. It builds on bounties and the bounty board (which exist), and new work is
`ships.infamy`, points in combat and a "Most Wanted" board.

### Asymmetric Factions (Empire vs. Rebels: "Capital Siege")

Players are placed on one of two locked teams when they sign up. The Empire starts with better ships in the core, while
the Rebels start with cheap, stealthy ships and scattered outer bases. The recommended map is Concentric Rings. To win, a
side must destroy the other side's **Capital** planet, which cannot be hurt while its side still holds any of its
**Relay** planets, so the fighting moves across the map first. New work is locked teams, per-side starting loadouts, and
capital and relay planets.

## Universe modifiers

Modifiers can be switched on with any mode. Each maps onto settings that already exist where possible.

### Living Galaxy

NPC captains of the four factions (Merchant Guild, Federation Police, Xenobe Raiders, Free Captains). It has no win
condition (decision 1). **Exists:** the whole NPC framework (`npc.enabled`, factions, scripted or LLM decisions, the
faction leaderboard). New work is the switch per round, plus a population setting (`count_per_1000` multiplier) and an LLM
on/off on the form.

### Alignment & Bounties

**Exists:** alignment (-10,000 to +10,000, tiers Paragon / Lawful / Neutral / Outlaw), Wanted, Federation and player
bounties, the bounty board, and starbase discounts and surcharges by alignment, all switched by `alignment.enabled`
today. New work is the switch per round on the form. The thresholds from the notes (+250, -100, ±1000) map onto the
existing tiers (Lawful +100, Paragon +1,000, Outlaw -999).

### Smuggling

This is its own modifier (decision 7), usable with or without Alignment & Bounties.

**Exists:** Void Relics contraband (`contraband.enabled`, off by default), black-market ports, confiscation and a fine at
starbases, Wanted in FedSpace (only when alignment is on), and loot from kills.

Without Alignment & Bounties, getting caught means confiscation, fines and bribes only. There is no alignment, Wanted or
Federation bounty, and Lawful-only options are open to everyone. With it, you get the full cat-and-mouse loop from the
notes, with Outlaw smugglers against Lawful bounty hunters.

New work, from the smuggling notes:

- **Scan roll** instead of today's certain detection: sector sensors vs. the ship's cloak and shielded holds.
- **Customs choice** when caught: submit (confiscation and fine), bribe (a share of credits, alignment down), or flee /
  fight (Wanted and a Federation bounty).
- **Shielded cargo holds** upgrade: hides part of the hold from scans.
- Scans by **Federation Police** NPCs sharing the sector, not only at starbases and FedSpace.
- **Last seen** sector and time for Wanted ships, shown on the bounty board.
- **Customs drop-off** at starbases: Lawful players turn in seized contraband for credits and alignment (with Alignment &
  Bounties; without it, anyone can turn it in for credits).

### Scarcity

Ports restock more slowly and each port can trade only so many units per round (issue #76). **Exists:** port restocking
(`trading.*.regeneration_rate`), which the modifier scales by `restock_percent`. **Added:** `universe.trade_quota` and
`trade_used`. At creation each trading port draws a limit between `quota_min` and `quota_max`, times its zone's weight
(Federation 0.5, Free Trade 0.75, Neutral 1, War Zone 1.5). Units bought and sold both count, and trades, sell all and
refill, trade routes and NPC traders stay within it.

### Wreck Fields

Salvage in any round (issue #77; the "Scrapyards" idea). **Exists:** Ironman salvage (`SalvageService`, the `salvage`
table, the Salvage list and the claim endpoint). **Added:** a per-round modifier with `percent`, `claim_minutes` and
`hours`. Every destroyed ship drops a wreck holding that share of its cargo and of its upgrade and device value (as
credits). Unlike Ironman, the ship's own credits stay with its captain. With Ironman on as well, Ironman's salvage
settings apply and only one wreck drops.

### Fuel-Starved

Jumps burn energy from the hold (issue #83). **Exists:** ship energy as cargo, bought and sold at energy ports, and the
fuel scoop device. **Added:** a warp jump burns `energy_per_jump` (default 10), and a realspace jump burns that much per
turn it costs. Without enough energy the ship drifts, paying `drift_multiplier` (default 3) times the turns and burning no
energy. Fuel scoops gather nothing and are not sold. Trade routes and NPC traders keep 20 jumps of fuel aboard and refuel
at energy ports.

### Blind Navigation

Unexplored sectors are hidden (issue #79; the explored-sector record is #92). **Exists:** each ship's explored-sector
record (`ship_explored_sectors`), which holds the sectors it visited and the ones it saw by long-range scan, with a
snapshot of what it saw.

**Added:** a switch with no settings, for player ships only (NPCs keep the whole map). The galaxy map shows only charted
sectors in full (own sector, visited, surveyed). A sector seen only by a scan shows that it exists and its link count, and
the rest are unknown dots with no port, starbase, zone or links. The long-range scan reaches one jump less (never below
1) and shows no ports in sectors that are not charted. The course plotter and autopilot use only the warp links the
player knows (exits of their own sector and of charted sectors) and say so when there is no known route, while direct
warps and realspace jumps are unchanged. **Survey probes** (a device sold in every round) chart every sector within 3
jumps of a known sector in full, recorded as seen from a distance, never as a visit.

### Sudden Death / Ironman

Escape pods and emergency warp are not sold at starbases, and new ships start without them. When a player's ship is
destroyed, the admin's choice for the round decides what happens to the player (decision 2):

- **`permadeath_spectator`:** they are out for the rest of the round and see a "Fallen Commander" page. They can still
  read the news, rankings and results.
- **`cooldown_reset`:** after the cooldown they start over as a new ship with the starting credits and equipment.

In both cases, what they leave behind stays in the galaxy.

1. **Derelict planets.** Every planet they owned becomes a **derelict** planet. It keeps its fighters, shields, torpedoes
   and stored goods, but has no owner and produces nothing.
   - Anyone, NPC raiders included, must fight through its defences to claim it. Today an unowned planet can be colonised
     with no fight, so colonising is refused while a derelict planet still has fighters or shields.
   - Attacking a derelict planet carries no alignment penalty and does not end newbie protection.
   - A player restarting under `cooldown_reset` gets no claim on their old planets, and has to take them back like anyone
     else.
2. **Rogue sector defences.** Their deployed sector fighters and mines become **rogue** hazards that attack everyone,
   former teammates included. The new ship of a restarting player is not their owner either.
   - After `rogue_defence_hours` (24 by default) they are cleared, so no sector stays locked to a player who is gone. 0
     means they stay until destroyed.
   - New: `sector_defence.rogue_since`. The rows stay tied to the old ship for the record. Movement and sector-defence
     combat treat rogue rows as hostile to all.
3. **Salvage.** A share of the ship (`salvage_percent`, 35% by default, 25-50% suggested) drops as **salvage** in the
   sector where it died. It holds cargo (ore, organics, goods, energy, colonists, contraband), credits, and the value of
   the ship's upgrades and devices paid out as credits.
   - The attacker has the first claim for `salvage_claim_minutes` (30 by default), and after that anyone in the sector can
     scoop it.
   - Unclaimed salvage disappears after `salvage_hours` (48 by default).
   - Scooping costs one turn and is limited by free holds. Credits always fit.
   - New: a `salvage` table, a Salvage line on the sector page, and `POST /api/v1/salvage/{id}/claim`.
   - Today's kill reward (`awardKillCredits`) and bounty collection stay as they are. Salvage comes on top, and only in
     Ironman.

NPC ships destroyed in Ironman also leave salvage. Their planets (NPCs rarely own any) follow the same rules, and the NPCs
themselves keep their normal respawn.

The preset looks like this:

```php
'ironman' => [
    'label'       => 'Sudden Death / Ironman',
    'description' => 'Disables escape pods and emergency warps. Ship destruction triggers permadeath or a respawn lockout.',
    'defaults'    => [
        'allow_escape_pods'     => 0,
        'allow_ewarp'           => 0,
        'ironman_death_penalty' => 'cooldown_reset', // 'cooldown_reset' or 'permadeath_spectator'
        'ironman_cooldown_hrs'  => 24,
        'salvage_percent'       => 35,   // share of cargo, credits and tech value dropped as salvage
        'salvage_claim_minutes' => 30,   // the attacker's exclusive claim
        'salvage_hours'         => 48,   // unclaimed salvage disappears after this
        'rogue_defence_hours'   => 24,   // rogue fighters and mines cleared after this; 0 = until destroyed
    ],
],
```

The modifier is stored with the round's settings rather than as a separate flag, so `db_flag` is not needed.

New for Ironman, overall: the switch and its settings on the form, `ships.eliminated_at`, `ships.respawn_at`,
`planets.derelict`, `sector_defence.rogue_since`, the `salvage` table, and the spectator page.

## Computer Players

These are computer-controlled captains who play the game as ordinary players, so a round can run with few humans or a
single one. They are separate from the Living Galaxy NPC factions, which stay as they are (openly labelled).

### What they are

They are ordinary ships driven by the NPC framework (`is_npc`, an `npc_profiles` row, no login) with a new archetype,
`player`. They act through the same services as players, so they cannot break a rule.

They leave no tells. They have ordinary names, no faction tag and no NPC badge, and they are listed in rankings, news,
milestones and the Hall of Fame. They get no NPC perks (no turn multiplier, home repair or wealth tax), and they respawn,
buy escape pods and die under Ironman exactly as players do. Only admins can see which captains are computer-controlled.

Unlike NPC factions, computer players can win the round, alone or as a team.

The settings for the round are on the Create/Reset form: how many, the mix of difficulty (easy / normal / hard) and the
mix of personality (trader, pirate, builder, turtle). Admin -> Computer Players lists them with what each is doing, and
adds or removes them during the round.

### How they play

**Whole-game strategy.** A scripted brain covers the full game: trade routes and ship upgrades, colonising planets and
building production and defences, the IGB, devices and genesis torpedoes, attacking weaker rivals and defending against
attacks, placing and hunting bounties, and forming and joining teams. The personality weights these choices, and the
difficulty sets how efficient it is and how many mistakes it makes. This is the largest piece of work.

**Human rhythm.** Each has a time zone and a daily schedule. It plays in sessions with gaps, sometimes skips a day, builds
up turns and spends them the way players do, so its last-seen time looks normal.

**Chat.** When scripted, a computer player is a quiet one. It rarely starts a conversation and replies late and briefly
from a set of varied stock replies. With LLM on, it replies in character with a typing delay, within the per-captain and
global daily budgets, and the existing defences against instructions hidden in player messages apply.

**Single player.** The scheduler already runs on page loads, so the galaxy moves whenever the human plays, even without
cron, and computer players catch up for the time that passed.

### Admin settings

| Setting | Values | Default |
|---------|--------|---------|
| `computer_players` | number of computer players | 0 |
| `computer_player_mix` | share of each difficulty and personality | even mix, normal difficulty |
| `computer_players_llm` | on / off (LLM chat and decisions, within budgets) | off |
| `computer_players_join_humans` | whether computer players accept invitations to human teams (decision 8) | on |
| `computer_players_disclosure` | whether the round info and sign-up page say "Some captains in this galaxy are computer-controlled", without saying which (decision 9) | on |

Admins may want `computer_players_join_humans` off on a busy server, where recruiting computer players could tip who wins,
and `computer_players_disclosure` off for a private single-player game.

## Phases

1. **Foundation:** preset file, `rounds` table, `GameRules`, the form fields on Admin -> Universe, the win-condition
   handler with round lock, Hall of Fame and results page, and the Standard and Blitz modes. The Living Galaxy, Alignment
   & Bounties and Smuggling modifiers as switches on the existing systems.
2. **Topologies:** Concentric Rings, The Gauntlet and Dead-End Tycoon in `UniverseGenerator`, with the reachability tests.
3. **Modes,** one PR each: Citadel Control, Xenobe Swarm, Cold War, Pirate Havens, Asymmetric Factions.
4. **Modifiers:** Ironman, then the smuggling additions; later Scarcity, Fuel-Starved, Wreck Fields and Blind Navigation
   (all built).
5. **Computer players:** the `player` archetype and its admin page, then the whole-game strategy one area at a time
   (trading and upgrades, planets, combat, teams), then LLM chat.

## Open questions

None at the moment.
