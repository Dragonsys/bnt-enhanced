# Alignment, Federation police, NPCs and the LLM agent interface

This document describes what shipped, how to run it, and where the implementation interprets the spec (`BNT Spec:
Alignment, NPCs and LLM Agent Interface`). None of it is on the critical path of ordinary play. Each phase has its own
switch, and the game stays fully playable with all of them off.

| Phase | Switch (config key / env) | Gate to enter |
| --- | --- | --- |
| 1. Alignment, FedSpace rules, Wanted, bounties, fines | `alignment.enabled` / `ALIGNMENT_ENABLED` | migration applied, unit tests green |
| 2. Extended API + rate limiting | `api.extended_enabled`, `api.rate_limit_enabled` | API integration tests green |
| 3. NPC framework + scripted behaviour | `npc.enabled` / `NPC_ENABLED` | `scripts/npc_simulate.php` clean (tick < 200 ms, no violations) |
| 4. LLM worker | `npc.llm_enabled` / `NPC_LLM_ENABLED` (default **false**) + the admin kill switch | mock-server tests green; injection suite passes for every enabled model |
| 5. Pilot | budgets in `npc.*` | 7-day pilot under `npc.global_daily_budget_usd` |

Phases 1-3 cost nothing to run. LLM spend only starts in phase 4.

## Installing

New installs already have everything in `database/schema.sql`, so run `scripts/init_db.sh` and then:

```bash
php scripts/create_universe.php 1000 200      # new universes put sector 1 + neighbours in Federation space (zone 2)
```

Existing databases upgrade with `psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_alignment_npcs.sql` (idempotent). It also moves sector 1 and its neighbours into zone 2 and flags that zone
`is_federation = true` on existing universes, and folds the legacy `bounty` table into the new `bounties` table.

## Alignment

Each ship has an integer alignment from -10,000 to +10,000 (the spec's assumption, and an escape pod keeps it). The tiers
come from `alignment.tiers` in config, and the numbers in the spec are only the shipped defaults.

Every change goes through `AlignmentService::apply()`, which writes an `alignment_log` row (delta, new value, reason,
related ship). A simulation invariant checks that the log always sums to the ship's current value. Other players see only
the tier, in sector lists, rankings, profiles, combat logs and the API. The exact number appears only to the owner
(`/alignment`, `GET /api/v1/game/alignment`) and in the admin panel.

Every 24 hours the daily drift (`alignment_drift`) moves alignment 1% toward zero, with a minimum step of 1 and never
overshooting. **NPC accounts are exempt**, so that a Police NPC does not slowly stop being police. Setting
`'alignment' => ['drift_npcs' => true]` in `config/local.php` includes them. The key is not in `config/config.php` and
defaults to false. Trading earns +1 per 10,000 credits traded, capped at +20 per calendar day, and remainders carry
between trades.

### Interpretation notes

* **NPC kill rows replace the generic "destroy" row instead of adding to it.** Destroying a Xenobe NPC gives +100 (not
  +150 +100), and destroying a Guild/Police/Free NPC that is Neutral or better costs -300 (not -250 -300). The attack row
  (+50 / -100) still applies. All values are in `alignment.deltas`.
* Dumping colonists into space (Dump cargo, issue #264) costs `dump_cargo.colonist_penalty` points (10 by default, Admin
  -> Settings -> Travel; 0 = none), logged as `dump_colonists`. It is a setting, not an `alignment.deltas` row, and
  dumping other cargo costs nothing.
* Defences that destroy a ship penalise the defence owner (-100 and -250) only if the victim was Neutral or better at the
  moment of the kill, and never for team-mates.
* Blocked FedSpace attacks return the same message as today's safe-zone block, the existing text *"Combat is not allowed
  in starbase sectors"* (`AlignmentRules::SAFE_ZONE_MESSAGE`).
* The starbase surcharge or discount applies to what a ship **pays** at a starbase (commodities, equipment, devices,
  upgrades). Paragons get 5% off (`starbase_paragon_discount_pct`, capped at 15% so that buying upgrade levels and
  selling them back at half price can never pay), and Outlaws pay 15% more (`starbase_outlaw_surcharge_pct`). Selling is
  unaffected, and Pirates are refused all starbase services.

## FedSpace, Wanted, bounties, police

FedSpace is any sector whose zone has `is_federation = true`. Starbase sectors forbid all combat for everyone, police
included, except the contested sector of a Citadel Control round (`citadel.sector`), where combat and defences are
allowed and which is not FedSpace. One decision table (`AlignmentRules::combatDecision`) covers ships and planets and is
used by the web UI, the REST API and NPCs alike (`CombatService`).

Sector defences (mines, fighters) only act in FedSpace against Outlaws and Pirates, and only if their owner is Neutral or
better. Outlaws and Pirates cannot deploy in FedSpace.

**Wanted** is set by a FedSpace offence (lasting 7 days from the last offence) or automatically while a Pirate. A
Federation bounty (1,000 credits per 100 points below 0) is placed when Wanted is set, resized as alignment changes, and
removed when Wanted ends. Galactic News announces it when it is first set.

**Fines** are paid at a starbase (`/port`, `POST /api/v1/game/fine`). A fine restores alignment to -99 and clears Wanted.
The amount scales with depth (100 credits per point below 0, minimum 10,000), and Pirates cannot pay.

**Player bounties** are placed on the `/bounties` page or with `POST /api/v1/game/bounty`, paid from the IGB balance for
at least 10,000, and never by NPCs. They can be anonymous (10% fee, name hidden from players) and expire after 30 days,
when `BountyService::expireDue()` (the daily `alignment_drift` task) pays 50% back to the placer's IGB account. An expired
bounty is never paid out, even before the sweep. Federation bounties do not expire. The public board is
`BountyService::board()` (`/bounties`, `GET /api/v1/game/bounties`). **There is one payout path**: `BountyService::claim()`,
called by `Combat::collectBounty`. Only Neutral-or-better killers can claim, never on a team-mate, and Paragons get 125%.

**Police.** The `police_dispatch` task assigns idle police to Wanted ships (one per 500 points below 0, minimum 1, cap 5),
nearest first. For human offenders it spawns temporary police if none are idle, and they stand down in FedSpace once free.
Pursuit follows `ships.last_known_sector`, refreshed by scans and whenever a Wanted ship and police share a sector. Police
never pursue into a starbase sector and return home after 48 hours without contact.

## NPCs

NPCs are ordinary `ships` rows with `is_npc = TRUE` plus an `npc_profiles` row. They act through the same service methods
the API uses (`MovementService`, `TradeService`, `CombatService`), so they cannot bypass a rule. Accounts are created by
`scripts/npc_spawn.php` or by the `npc_population` task, with the email `<slug>@npc.invalid`, an unusable password hash
and no web or API login (`Ship::authenticate` rejects NPCs). Names carry the faction tag, as in `[Xenobe] Kraal Vesh`.

**Respawn keeps the same ship row** rather than making a new one. A destroyed NPC is marked dead, waits the cooldown (2 h,
`npc.respawn_cooldown_hours`), and then its ship is reset to the faction loadout. Persona, notebook and API token carry
over, so an LLM NPC remembers who killed it and the worker's token file never changes.

The NPC advantages are explicit, and all of them are visible on the admin NPC page. A faction can have a `turn_multiplier`
(default 1.0) and free repair and restock in its home zone (`npc.repair_at_home`). A Federation tax caps NPC wealth at
`npc.credit_cap_multiplier` x loadout credits, so successful traders don't compound without bound. Guild NPCs have a
trading skill of 20 and Free Captains 10, because without a skill the default price model leaves no margin to trade on.

NPCs never attack their own faction (the combat service refuses and raises an anomaly alert). Raiders pace themselves with
`npc.raider_attack_cooldown_min` (180) and only attack ships rated below `npc.raider_target_ratio` (0.5) of their own.
Ordinary Raiders hunt ships, not planets, unless the admin turns on `npc.xenobe_raid_planets` (off by default; see Planet
claims below). The raiders of a Xenobe Swarm round always go after the captains' planets (see
[ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md#xenobe-swarm)).

**Chance in combat and repairs (issues #142 and #140).** When the admin turns chance in combat on, NPC fights roll like any
other ship fight, but the rating NPCs use to size up a target (`CombatRating`) keeps the expected values and ignores
component damage. NPC ships are left out of the slow, free repair at their own planets, they keep their free repair and
restock at home, and a respawn clears any component damage.

The scripted tick, `npc_scripted_tick`, runs at most 25 NPCs and 200 ms per run (least recently run first) and never starts
an action with less than `scripted_tick_margin_ms` left. Pathfinding is BFS over a cached graph rebuilt every 10 minutes,
to depth 20.

**Round modifiers.** In a Scarcity round, scripted traders keep within each port's trade limit and skip ports that have
reached it. In a Fuel-Starved round they keep a reserve of 20 jumps' energy, top it up at ports that sell energy and never
sell it. An NPC docking at a port saves its prices like a player, and `find_trade` ranks only those saved prices (it
returns nothing, with a note, when `trade_routes.ranking` is off or in Sudden Death / Ironman). Blind Navigation does not
apply to NPCs, which see the whole map and keep no explored-sector record.

**Planet holders (issue #217).** When a universe is created or reset, `universe.npc_planet_pct` (default 10%) of its
planets go to the factions, split by `count_per_1000` (the Courier and zero-count factions are excluded; see
[ADMIN_GUIDE.md](ADMIN_GUIDE.md) for the placement and values). Each faction that gets planets has one holder NPC
("Federation Holdings", "Guild Holdings", "Xenobe Brood", "Free Captains' Holdings"). It is spawned like the Xenobe Hive
Mind and the Asymmetric Factions command NPCs, so `npc_profiles.state` has `retired` and `planet_holder`, and it has 0
turns and waits docked on its first planet.

Retired means the population task does not count or respawn it, and the scripted tick, the LLM worker and the faction
rankings skip it. The Federation police do not hunt it (it is a pirate in the Xenobe case), and it is never marked Wanted
and carries no Federation bounty. The daily alignment sweep clears one an older game left on it, and players cannot place
a bounty on it ("That captain can't be reached"). Living Galaxy being off does not remove its planets. A later reset that
keeps the accounts reuses the same four holders, and Ironman does not strip a holder's planets.

Players attack and capture these planets with the normal rules. In a Xenobe Swarm round the Xenobe holder's planets are
placed in the hive sectors, one per hive in turn (the Hive Mind and the hives are untouched, and Capitals and relays get
no such treatment). The planet pictures follow the holder's faction (issue #188). NPC-owned planets, these included, never
break away when neglected (issue #149), because the `planet_independence` task only looks at planets owned by players. A
pirate raid on a very rich planet (issue #156), on the other hand, does not skip NPC-owned planets.

**Planet claims (issue #218).** The factions can also gain planets while the game runs (`NpcPlanetClaims`, five
`npc.*` settings on Admin -> Settings -> Planets, described in [ADMIN_GUIDE.md](ADMIN_GUIDE.md)). Merchant Guild and Free
Captain traders occasionally settle an unowned planet they are in, outside FedSpace, starbase sectors and sector 1, at
the cost of 5 turns and with a cooldown per NPC, and the planet goes to the faction's holder with a quarter of a starting
planet's values and no base. Settling gets a system news line (type `planet_settled`, shown with the Events filter). The
Federation police never claim. With `npc.xenobe_raid_planets` on, Xenobe raiders outside Xenobe Swarm rounds run the swarm
raiders' planet hunt (planets with fewer fighters than the raider carries), attack through the ordinary planet attack, and
pass a planet they capture to "Xenobe Brood". `npc.planet_share_cap_pct` (default 15) stops both once a faction holds that
share of all planets, and `npc.planet_claims_enabled` switches the lot off. LLM NPCs get no tools for it; the scripted
brain does it, also as an LLM NPC's fallback.

**Fallback.** An LLM NPC runs scripted when `npc.llm_enabled` is off, when its daily or the global budget is spent, after
three OpenRouter calls in a row failed, or when the worker's heartbeat is older than 15 minutes. The worker retries a
failing NPC after a 30-minute cool-down.

## The LLM worker

The worker calls an [OpenRouter](https://openrouter.ai) model for the LLM-controlled NPCs and the Courier's stories. It
needs no shell and no environment variables, because everything is on **Admin -> NPC Controls** (`/admin/npcs/global`):

1. **OpenRouter:** create an account and an API key at openrouter.ai (set a spending limit on the key there too), and
   pick a model on [openrouter.ai/models](https://openrouter.ai/models). Its id looks like `provider/model-name`.
2. **Admin -> NPC Controls:** paste the key under *LLM worker* (it is kept in the database and never shown again, apart
   from its last four characters), enter the model as the default model, and check the budgets.
3. **Webcron:** have `/webcron.php?key=...` called every minute ([SCHEDULER.md](SCHEDULER.md#cron-with-curl-no-command-line-php)).
   Each call also runs the `llm_worker` task, which wakes NPCs for up to `npc.webcron_seconds` (40) and lets the
   Courier write. Page loads never run it.
4. **Turn it on:** use *Enable LLM control* on the same page. LLM-controlled NPCs can be spawned on **Admin -> NPCs**.

**Tokens** look after themselves. The worker (the `llm_worker` task, or `bin/npc-agent.php`, which checks hourly) issues
an API token for the Courier and each LLM-controlled NPC on its first run, and new ones three days before they expire (30
days). *Issue tokens now* replaces them early. They are kept in `storage/npc_tokens.json` (mode 0600, outside the web
root; `npc.tokens_file`), and the database keeps only hashes.

**The game's API address.** The worker calls the game's REST API as each NPC. Left empty, it uses `app_url` + `/api/v1`,
or else the address webcron was called on, and it connects over loopback (127.0.0.1, keeping the host name) when the
server answers there, so the call does not leave the server or pass through a proxy such as Cloudflare. NPC tokens are
only accepted from the game's own worker. Its calls carry a worker key (`X-NPC-Worker-Key`, made once and kept in the
database, never shown), so they work even when they arrive through a proxy or on a shared host. Without the key, a call
must come from `npc.worker_ips` (default loopback) or the server's own address. An empty `npc.worker_ips` turns NPC tokens
off altogether. A refused call says so ("NPC token refused ...") in the wake replay.

**With a shell** you can run the worker as a long-running service instead. It reads the same settings and issues and
renews the tokens itself, and while it runs, the webcron task leaves the work to it:

```bash
sudo cp docs/systemd/bnt-npc-agent.service /etc/systemd/system/ && sudo systemctl enable --now bnt-npc-agent
# or from cron:  * * * * * php /path/bin/npc-agent.php --once
php scripts/npc_spawn.php --faction=free --count=2 --controller=llm --model=provider/model-id   # spawn from the shell
php scripts/npc_spawn.php --rotate-tokens                                                         # re-issue every token now
```

Any worker setting can also go in `config/local.php` (for example `'npc' => ['openrouter_api_key' => '...']`) or an
environment variable (`OPENROUTER_API_KEY`, `NPC_TOKENS_FILE`, `NPC_API_BASE_URL`), and the admin page wins over both.

The worker reads the wake queue, budgets and the audit log from PostgreSQL directly, but plays **only** through the
public REST API as each NPC. The game server never calls an LLM.

An NPC wakes at a regular interval (10 min, needs >= 10 turns), on queued events (debounced to one per 5 min), or when an
admin presses "Wake now". The worker handles one NPC per loop pass with a 1 s stagger. Each wake is limited by
`npc.max_steps` (8) and `npc.wake_budget_usd` ($0.25), plus per-NPC and global daily USD caps. The daily caps are on the
admin page, while `max_steps` and `wake_budget_usd` go in `config/local.php`. OpenRouter's reported `usage.cost` is used,
and if it is absent, a conservative `npc.price_per_million` estimate applies.

The NPC has 15 tools, each schema-validated before any call: `go_to`, `scan`, `scan_planet`, `find_trade`, `trade`,
`buy_rumour`, `attack_ship`, `deploy_defences`, `land`, `leave`, `planet_transfer`, `buy_upgrade`, `send_message`,
`update_notebook` and `end_turn`. There is no tool that moves credits to another player, touches the IGB, or manages
teams.

Prompts live in `config/npc_prompts/` (rules digest, persona, untrusted-data rule, output contract, and the Courier's
journalist, rumour and interview prompts). Everything is recorded in `npc_action_log`, including the observation, every
model call with tokens and cost, and every tool call with arguments and result, and admins can replay any wake from the
NPC page. Retention is `npc.log_retention_days` (30).

### Security model

Injection is treated as certain, so the controls make it harmless rather than relying on the model:

| Threat | Control in this implementation |
| --- | --- |
| Asset theft | No money-moving tools; the server validates every action |
| Behaviour hijack | Player text only inside `<<< >>>` (delimiter characters stripped, length-limited); persona goals restated every wake; same-faction attacks refused + alert |
| Prompt leak | `send_message` blocked by prompt-fragment filter in the worker and again on the server |
| Spam via NPC | 280 chars, 5/hour, recipients must be in sight or have messaged within 24 h, profanity filter, all stored |
| Cost exhaustion | Event wake debounce, per-wake / per-NPC / global caps, kill switch |
| Key leak | Key kept in the database (`npc_settings`; write-only on the admin page, which shows only its last 4 characters) or in `config/local.php`; `.env` untracked and ignored; no token or key is ever logged |
| NPC token misuse | NPC tokens honoured only with the worker key or from `npc.worker_ips` (default loopback), 30-day expiry, `npc_spawn.php --rotate-tokens` |

**Repository history.** `.env` has been removed from the index and is in `.gitignore`. It only ever held default local
database settings, but if you ever stored real values in it, rewrite history (`git filter-repo --path .env
--invert-paths`) and rotate those credentials. That is intentionally not done automatically.

## Testing

```bash
export PATH=/opt/homebrew/opt/postgresql@16/bin:$PATH PGHOST=localhost PGPORT=5432 PGUSER=postgres   # as needed
php tests/run.php                 # unit + database + API integration + worker (mock OpenRouter) tests
php tests/run.php AlignmentRules  # run one class
php scripts/npc_simulate.php --days=7 --sectors=1000    # simulation harness (creates and drops its own database)
INJECTION_LIVE=1 OPENROUTER_API_KEY=... INJECTION_MODELS=a/b,c/d php tests/run.php InjectionLive   # costs money
```

Database tests create a throw-away database per class, and they are skipped (not failed) without PostgreSQL tools.

## Monitoring and operations

Admins have `/admin/npcs` (list, spawn form), `/admin/npcs/:id` (persona, wakes, replay at
`/admin/npcs/:id/wakes/:wake`), `/admin/npcs/global` (kill switch, budgets, heartbeat, error rate, alerts, LLM worker
settings) and `/admin/players/:id/alignment` (with a Clear Wanted button).

Alerts show on the admin page, and also go by email when `npc.alert_email` is set. They cover a stale heartbeat (> 15
min), an OpenRouter error rate above 20% over an hour, global spend at or above 80% of its cap, same-faction attack
attempts, an NPC token the API rejects (expired, rotated or wrong source IP), and an LLM NPC with no model configured.
Set a spending limit on the OpenRouter key itself as the backstop.

## Decisions on the spec's open questions

| Question | Implemented default |
| --- | --- |
| Existing bounty payout? | Yes (`Combat::collectBounty`). Federation and player bounties now share that one path. |
| Alignment per ship or account? | Per ship. |
| Reveal LLM NPCs? | Hidden. Profiles show "NPC" + faction only. |
| `go_to` NPC-only? | Yes in v1 (`/agent/go_to`). |
| NPC turn multipliers? | Supported per faction (`turn_multiplier`), default 1.0, shown to admins. |
| Models / spend? | Not chosen: `npc.default_model` is empty until an admin sets it; budgets default to $1/NPC/day, $10/day global. |
| Can Raiders capture player planets? | Only when the admin allows it (`npc.xenobe_raid_planets`, off by default, outside Xenobe Swarm rounds), and then up to the faction's planet cap. Otherwise scripted Raiders only attack ships and lay mines; the raiders of a Xenobe Swarm round are the exception, they hunt and attack planets. |

## Contraband (Void Relics)

A rare, very valuable, illegal trade good. It is off by default (`contraband.enabled` / `CONTRABAND_ENABLED`).

**Where it trades.** Only at black-market sectors (`universe.is_blackmarket`, about 7 per 1,000 sectors, never FedSpace
or starbases). `create_universe.php` marks them, and for an existing universe you run `php
scripts/mark_blackmarkets.php` after applying `database/migrations/add_contraband.sql`. Ordinary ports never deal in it.

**Price.** About 1,000 credits a unit (roughly 40x goods), rising up to +50% as a market's stock runs low, with a 10%
spread. Stock caps at 200 per market and recovers 1% of the gap per port-production cycle, so the profitable loop is to
buy where it is plentiful and sell where it is scarce. A ship may carry at most 50, and it uses hold space. Every buy or
sell action costs 200 alignment (`alignment.deltas.contraband_trade`, logged as `contraband_buy` / `contraband_sell`),
and it never earns the +1 per 10,000 credits trading bonus.

**Risk.** Arriving somewhere watched gets your hold scanned. Each scan finds the cargo by chance (`contraband.detection`:
starbase 90%, FedSpace 60%, a Federation Police ship in the sector you arrive in 50%), less 3% per cloak level
(`cloak_per_level`; a Phantom's cloak counts 5 levels higher), and never below 10% (`min_chance`). FedSpace scans run
with or without Alignment & Bounties.

**Customs.** A player whose cargo is found is stopped. They cannot move (warp, multi-jump or realspace) or deal in
contraband until they answer on the main page or with `POST /api/v1/customs/{submit|bribe|flee}` (the scan shows
`customs_stop`). There are three answers:

* **Submit:** the found units are confiscated and the fine taken (`contraband.starbase_fine`, `federation_fine` or
  `police_fine`).
* **Bribe:** pay `customs.bribe_percent` (25%) of your credits, at least `bribe_min` (5,000), and keep everything, at a
  cost of alignment -250 (`contraband_bribe`).
* **Flee:** the chance is `flee_base` 40% + 3% per engine level (10-90%). Getting away keeps the cargo but costs alignment
  -500 (`contraband_flee`) and sets Wanted with a Federation bounty, while getting caught means confiscation and twice the
  fine (`flee_fail_multiplier`).

A stop not answered within `customs.decide_minutes` (15) counts as a submission, and NPC ships always submit. Fines are
never more than the credits you have.

**Shielded Cargo Holds** are a starbase device, up to `devices.max_shielded_holds` = 5 at `starbase.shielded_holds_price`
= 250,000 each, sold only when Smuggling is on. Each hides `contraband.shielded_hold_units` = 10 units. Hidden units are
never found or taken, and a hold that hides everything is never rolled against. If you are destroyed, the killer salvages
what fits in their hold (up to the carry cap) and the rest is lost.

**Seized evidence and the customs drop-off.** Contraband taken from a kill or scooped from a wreck is held as seized
evidence (`ships.seized_contraband`), and customs scans ignore it. At a starbase port, the **Customs drop-off** (or
`POST /api/v1/customs/dropoff {amount?}`) pays `customs.dropoff_price` (500) credits and alignment `contraband_dropoff`
(+5) a unit for it. With Alignment & Bounties only Lawful and Paragon captains may hand it in, and without it anyone may.
Selling at a black market spends the evidence first.

**Last seen.** The bounty board shows where and when a Wanted or Pirate captain was last seen, if within
`alignment.last_seen_hours` (48). Sightings come from police contact, Federation scanners as the ship enters FedSpace or a
starbase sector, and a customs flight.

**Players and NPCs.** Both use the same endpoint as other trade (`commodity: "contraband"`), and the web port page shows a
black-market panel with a warning. Xenobe Raiders smuggle between markets (never through FedSpace or starbases, one run
about every two hours), while Guild and Police never touch it. LLM NPCs see the market and their cargo in the observation,
and the rules digest tells them it is illegal.

**Admin.** The sector editor (`/admin/universe/sector/:id`) has a Black Market checkbox and a stock field. It refuses
starbases and Federation zones, caps stock at `contraband.stock_limit`, and switches a port-less sector to the `special`
port type so the port page opens.

**Not included:** planet storage, and sale to ordinary ports.

## Newbie protection, the Galactic Courier and generated rumours

Apply `database/migrations/add_protection_news_rumours.sql` (idempotent; existing ships are set to `none`, and only new
ships start protected). Protection is on by default (`PROTECTION_ENABLED`). The journalist (`NEWS_JOURNALIST_ENABLED`, with
`NEWS_REVIEW_MODE=true` until you trust it) and rumours (`RUMOURS_ENABLED`) are off by default, and they can also be
switched from `/admin/news` and `/admin/rumours` without a restart.

### Protection

**Who is protected.** New ships start `protected`, and a ship rebuilt after an escape pod gets a 24 h respawn shield (once
per 7 days; the free rebuild of a small ship, which keeps its levels, gets none). Protected ships and their oldest three
planets cannot be attacked (`PROTECTED_TARGET`, 403). Mines, fighters and defences in a sector don't hurt them and don't
block their moves (`DEFENCES_BLOCK_PROTECTED`, 400), and scripted Raiders cannot see them.

**How it ends.** Protection ends when the score reaches 25% of the active-player median (floor 10,000), after 14 active
days, on attacking or deploying defences, or on an opt-out. A first aggressive action needs confirmation
(`confirm_end_protection`), and then protection ends at once. Natural exits start a 12 h grace period during which the
ship is attackable, and the player gets a message and a news item from the Courier.

**Abuse limits.** Credit transfers between protected and unprotected accounts are capped at 50,000 a day, and teams may
hold at most two protected members. A protected ship cannot capture a planet to build a defence wall
(`PROTECTED_NO_DEFENCE_WALL`), and signup IP and device matches are flagged on `/admin/protection`. Attacking a target
scoring under 25% of your score doubles the alignment penalty (a mismatch, logged as `*_mismatch`). The scheduler's
`protection_tick` runs every 10 minutes to end expired shields and apply natural exits.

### The Courier (Talia Venn)

The game scores events (`news_candidates`: base x magnitude x prominence x rivalry x recency), at most 6 stories plus a
daily digest. Events of score 50 or more may generate interview requests, sent as messages to the participants, and
replies of at most 25 words are quoted. Each request is one short question picked at random from a pool of seven for the
kind of event and the player's role (`config/courier_questions.json`, read by `NewsService::questions()`), filled in from
the fact sheet only with the captain's name, the other party and the sector.

**NPCs are interviewed too** (`news.interview_npcs`, default on; the Courier's own ship never is). They get the same
questions but answer at once, so their quote runs in the same story with no reply window and no message. Players are asked
first and fill the `news.interview_max_participants` places (default 2) before any NPC, and quotes are numbered in that
order. An NPC's answer comes from one of two sources:

* **Written answers (always available).** `config/courier_npc_answers.json`, read by `NewsService::npcAnswers()`, holds a
  pool per `faction:side`. The faction is the kind of NPC (`xenobe` Raiders sneer in the hive's alien voice, `police`
  sound official, `guild` talk business, and `free` captains are cheerful), and the side is `win` (attacker or hunter),
  `lose` (defender or target) or `wanted` (the captain of a Wanted notice). `default:<side>` and `default` cover anything
  else. Placeholders are `{name}`, `{other}` and `{where}`, filled from the fact sheet only.
* **AI answers.** An NPC with `controller = 'llm'` writes its own short in-character reply to the actual question
  (`NpcAgent\NpcInterviewAnswerer`, prompt `config/npc_prompts/interview.md`), through the same OpenRouter settings as the
  NPC worker: LLM control on, the key, the NPC's own model (else the default model) and the daily budgets, all on Admin ->
  NPC Controls. The call is logged under the NPC in `npc_action_log` (tool `courier_interview`), and the question reaches
  the model as `<<< >>>` data. The answer is cut to `news.quote_max_words` and filtered like a player's reply.
  `news.npc_ai_answers = false` turns AI answers off, and `news.npc_ai_timeout` (default 15 s) is how long the Courier
  waits for the model. With the AI off, no key or model, the budget spent, a failed call, or an answer that is not fit to
  print, the written answer is used. `NewsService::setNpcAnswerer()` is the test seam, so tests never reach the network.

The story gets "(NPC)" after the NPC's name where it is first mentioned. The server adds it, never the model, and a player
cannot type it into a quote. `/news` draws it as a small tag (`.news-npc`).

The worker (`ContentWorker`, part of the LLM worker) gets a fact sheet and writes prose with `{{slot}}` placeholders. The
**server** validates it (no digits, capitalised words, unknown or missing slots, accusations next to player names,
profanity, real-world terms, length), substitutes the real names, sectors and quotes, and then publishes it (or queues it
when review mode is on). The worker gets one retry with the validator's feedback, and then the template news item stands.
Quotations are only ever a captain's own reply (a player's, or an NPC's answer) via `{{quote_n}}`. Everything the model
saw, said and was told is in `npc_action_log` under the Courier. Admins can approve, reject (with a reason) or retract
(which publishes a correction) from `/admin/news`.

**Turning the Courier on.** Switch on the Journalist on `/admin/news`, then set up the LLM worker as above (OpenRouter key,
webcron, LLM control), and the worker gives the Courier its token by itself. While the Journalist is on and any of these
is missing, `/admin/news` lists what is missing.

**Without an LLM** the Courier still exists. It sends protection notices, the template news items are published as usual,
and players in big events still get interview questions. Only the written stories and the daily digest need the worker.

### Rumours

There are six types (fat cargo, soft target, price spike, Wanted sighting, Raider nest, rich world). Each purchase draws a
truth state (60 true, 25 stale, 15 false, and the informant moves 15 points towards true) from a real game fact, and
perturbs it for stale and false ones. The wording comes from the approved `rumour_lines` pool (LLM-written, validated and
approved on `/admin/rumours`, one by one or in bulk) with template fallbacks. Protected players never appear in rumours.

Prices are 1,000 (tavern, naming a region of ten sectors) and 10,000 (informant, exact sector), at 1 turn each and three
per port per day. Seeds expire after 6-24 h. Players can see their rumour log (and, afterwards, whether each was true) on
the status page.

### Interpretation notes

* "Active median" uses players seen in the last 7 days (`protection.active_player_days`), and the percentile is
  configurable.
* Grace period ships are attackable, and you can set `protection.grace_protects` to change that.
* Existing ships are not retro-protected, but admins can grant protection from `/admin/protection`.
* The endpoints are `/game/protection`, `/game/protection/opt-out`, `/game/news?source=journalist`, `/game/rumours`,
  `/game/rumours/buy` and `/game/rumours/log`, and for the agent (press token only) `/agent/news/candidates`,
  `/agent/news/stories`, `/agent/rumours/pool-status` and `/agent/rumours/lines`.
* A suggested rollout is protection first, then the journalist in review mode, then rumours with manual line approval,
  and finally relaxing review once the rejection rate is low.
