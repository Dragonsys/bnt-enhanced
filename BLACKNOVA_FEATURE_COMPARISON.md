# BlackNova vs BNT Feature Comparison

This document compares the features of the original [BlackNova Traders](https://github.com/photogabble/blacknova) with the current BNT (BlackNova Traders) implementation at [upperdarkness/bnt](https://github.com/upperdarkness/bnt).

**Last updated:** 2026-12-06, against `main` at `e902eae` (after PR #20, trade routes). The first version of this document (2025-12-02) was written against `5a25ffa`; the statuses below have been re-checked against the code since then.

## Status Legend
- ✅ **Fully Implemented** - Feature is complete and functional
- 🚧 **Partially Implemented** - Feature exists but incomplete
- ❌ **Not Implemented** - Feature missing or only has database schema
- 📋 **Planned** - Feature documented in schema/TODOs
- 🆕 **New since the first comparison** - landed after 2025-12-02

## What Changed Since the First Comparison

| Area | Then | Now |
|------|------|-----|
| Trade routes | 📋 table only | ✅ save port-to-port routes and run them up to 10 times per click, on the web and over the API (PR #20) |
| Emergency warp | 📋 column only | ✅ bought at starbases, fires automatically when attacked |
| Mine deflector | 📋 column only | ✅ bought at starbases, absorbs a minefield hit (hull 8+) |
| Escape pod | 📋 column only | 🚧 respawn works if owned, but it cannot be bought |
| Xenobe / NPC enemies | ❌ | ✅ replaced by an NPC framework: four factions (traders, raiders, police, free captains), scripted behaviour, optional LLM control |
| Bounty system | 📋 table only | ✅ player and Federation bounties, payout on kill |
| Enhanced news | ❌ | 🚧 NPC journalist, planet captures, bounties, Wanted status, rank changes, admin review; no trade or team milestones |
| Pathfinding | ❌ | 🚧 shortest-path travel exists (`MovementService::goTo`); players use it only inside trade routes, with no "plot course" of their own |
| Admin panel | basic | 🚧 sector/link/planet editor, NPC controls, news and rumour review, feature toggles; still no ban UI, announcements or maintenance mode |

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

### Ship Types & Progression
| Feature | Status | Notes |
|---------|--------|-------|
| Scout ship class | ✅ | 70% cargo, 50% turn costs, speed bonus |
| Merchant ship class | ✅ | 200% cargo, 120% turn costs |
| Warship ship class | ✅ | 150% combat, 140% defense |
| Balanced ship class | ✅ | 100% all stats |
| Ship type bonuses | ✅ | Cargo, combat, defense, speed multipliers |

### Character Skill System
| Feature | Status | Notes |
|---------|--------|-------|
| Trading skill (0-100) | ✅ | 0.5% price improvement per level |
| Combat skill (0-100) | ✅ | 1% damage increase per level |
| Engineering skill (0-100) | ✅ | 0.4% upgrade cost reduction per level |
| Leadership skill (0-100) | ✅ | 0.25% general bonus per level |
| Skill point allocation | ✅ | Exponential cost scaling |
| Skill points from gameplay | ✅ | Trading, combat, upgrades award points |

---

## Navigation & Exploration

### Sector Navigation
| Feature | Status | Notes |
|---------|--------|-------|
| Move between linked sectors | ✅ | Turn-based movement (`MovementService`) |
| Turn costs based on ship type | ✅ | Scout uses fewer turns |
| Sector information display | ✅ | Shows ports, planets, ships |
| Safe zones | ✅ | FedSpace (`zones.is_federation`) protects Neutral-or-better ships; starbases prohibit combat |
| Large-ship towing from Sector 1 | ✅ 🆕 | Hull > 5 is towed out |
| Galaxy map | ✅ 🆕 | `/galaxy`: pan/zoom map of every sector and warp link |
| Movement logging | ✅ | Track player movements |

### Advanced Navigation
| Feature | Status | Notes |
|---------|--------|-------|
| Navigation computer | 🚧 | Shortest-path logic exists (`SectorGraph`, `MovementService::goTo`, multi-hop, stops at hazards) and is used by NPC agents (`POST /api/v1/agent/go_to/:sector`) and trade routes. No player "plot course" UI. |
| Long-range scan | 🚧 | `/scan` shows the current sector in detail (defences, ships, links); it does not look beyond adjacent sectors |
| Realspace navigation | ❌ | **MISSING** - Alternative movement mode |

**Work Required (navigation computer):** add a "plot course" form on the main or galaxy page that calls `MovementService::goTo` for the player's ship, with turn-cost preview. The pathfinding and hazard stops are already done.

### Sector Hazards & Defenses
| Feature | Status | Notes |
|---------|--------|-------|
| Mine deployment | ✅ | Players can deploy mines |
| Mine detection on entry | ✅ | Automatic damage; mines no longer hit their owner or the owner's team |
| Fighter deployment | ✅ | Sector defense fighters |
| Fighter attacks on entry | ✅ | Automatic combat |
| Defense degradation | ✅ | 1% per cycle |
| Retrieve defenses | ✅ | When in same sector |
| Defense vs defense combat | ✅ | Automatic resolution |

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
| Contraband (Void Relics) | ✅ 🆕 | Illegal good at black-market sectors; alignment cost, confiscation, salvage. Off by default |
| Cargo management | ✅ | Based on ship type |

### Trade Routes (Done)
| Feature | Status | Notes |
|---------|--------|-------|
| Create trade routes (start/end) | ✅ 🆕 | `/traderoutes` ("Routes" in the menu): two trading ports with different products, up to 20 jumps apart; up to 10 routes per player, optional names |
| Route execution | ✅ 🆕 | Run 1-10 times per click. Each run sells what was brought from the other end, buys this port's product, flies the shortest warp path and sells there |
| Circuit/loop routes | ✅ 🆕 | Runs alternate direction, so two runs make a round trip |
| Turn consumption | ✅ 🆕 | Normal movement turns; a run checks it has enough turns for the whole trip before buying |
| Safety stops | ✅ 🆕 | Stops for mines, sector fighters, hostile ships or an unprofitable load; only the route's two goods are traded |
| Profit tracking and reporting | ✅ 🆕 | Per-run trade log; runs completed and total profit per route |
| API | ✅ 🆕 | `GET/POST /api/v1/game/traderoutes`, `POST .../:id/run`, `POST .../:id/delete` |
| Planet endpoints | ❌ | **MISSING** - original BlackNova could load and unload at your own planets |
| Move type selection (realspace) | ❌ | **MISSING** - warp only; realspace travel does not exist in BNT yet |
| Background (scheduled) runs | ❌ | Not planned: runs are started by the player, as in the original |

Built in `TradeRouteService` on top of `TradeService` and `MovementService`, so prices, alignment, protection and defences apply as in manual play. Config `trade_routes.*`; tests in `tests/php/TradeRouteTest.php`.

### Intergalactic Bank (IGB)
| Feature | Status | Notes |
|---------|--------|-------|
| Deposit/withdraw credits | ✅ | Full banking system |
| Player-to-player transfers | ✅ | With configurable fees |
| Loan system | ✅ | Interest tracking |
| Interest on balances | ✅ | 0.1% per cycle |
| Net worth calculation | ✅ | Total assets |

---

## Combat System

### Ship-to-Ship Combat
| Feature | Status | Notes |
|---------|--------|-------|
| Attack other ships | ✅ | Shared `CombatService` used by web UI, API and NPCs |
| Beam weapons | ✅ | Damage calculation |
| Torpedo weapons | ✅ | Consumption tracking |
| Combat skill multipliers | ✅ | 1% per level |
| Ship type multipliers | ✅ | Warship gets 150% damage |
| Escape mechanics | ✅ | Based on ship stats |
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
| Planet defense (fighters/torps) | ✅ | Defensive capabilities |
| Planet capture | ✅ | Transfer ownership; now generates news |

### Planet Bombing (Missing)
| Feature | Status | Notes |
|---------|--------|-------|
| SOFA (fighter bombing) | ❌ | **MISSING** - Soften defenses with fighters before ship attack |

**Work Required:**
1. Add a SOFA attack option in `CombatService` (so the API and NPCs get it too) and `CombatController.php`
2. Implement fighter-based planet damage
3. Add fighter consumption during bombing
4. Create UI for bombing interface
5. Add combat logs for bombing runs

---

## Planet System

### Planet Ownership & Management
| Feature | Status | Notes |
|---------|--------|-------|
| View planets in sector | ✅ | Complete planet display |
| Colonize unowned planets | ✅ | With 100+ colonists (now carried from ports) |
| Claim ownership | ✅ | Transfer resources |
| Planet transfers | ✅ 🆕 | `PlanetTransferService`, also over the API |
| Planet information display | ✅ | Detailed stats |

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

### Genesis Torpedoes & Terraforming (Missing - MEDIUM PRIORITY)
| Feature | Status | Notes |
|---------|--------|-------|
| Genesis torpedo device | 📋 | **Column exists** (`dev_genesis`); shown on the status page and counted in score only |
| Create new planets | ❌ | **MISSING** - Function to generate planet in empty sector |
| Terraforming mechanics | ❌ | **MISSING** - Modify planet types |
| Genesis device limits | 📋 | Schema supports max 10 devices |
| Starting genesis torps | ❌ | **MISSING** - Players should start with 1 |

**Work Required:**
1. Implement genesis torpedo usage in `PlanetController.php`
2. Add planet generation logic for empty sectors
3. Implement device consumption (use 1 torpedo)
4. Add genesis torpedoes to the starbase device shop (the pattern exists for emergency warp and mine deflector in `PortController`)
5. Create UI for genesis torpedo usage
6. Add validation (sector must be empty; decide whether FedSpace is allowed)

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
| Upgrade/downgrade | ✅ | Refunds on downgrade |
| Upgrades at starbases | ✅ 🆕 | Upgrades and fighters/torpedoes sold at starbases |

### Special Devices (Partly Done - HIGH PRIORITY)
| Feature | Status | Notes |
|---------|--------|-------|
| Emergency warp | ✅ 🆕 | Bought at starbases (default 50,000 cr); auto-fires when attacked, warps to a random sector, single use |
| Mine deflector | ✅ 🆕 | Bought at starbases (default 25,000 cr); absorbs a minefield hit, single use, hull 8+ only |
| Escape pod | 🚧 | Login respawns a destroyed ship with a stripped hull if `dev_escapepod` is set, but nothing sells or grants the pod |
| Warp editor | 📋 | **Column exists** (`dev_warpedit`) - shown and scored, not functional |
| Space beacon | 📋 | **Column exists** (`dev_beacon`) - not functional. Admins can set a sector's beacon text in the sector editor |
| Fuel scoop | 📋 | **Column exists** (`dev_fuelscoop`) - not functional |
| LSSD device | 📋 | **Column exists** (`dev_lssd`) - not functional |

**Work Required for the Remaining Devices:**

#### 1. Escape Pod
- Add it to the starbase device shop
- Decide what the pod keeps (alignment is already kept, per `docs/ALIGNMENT_AND_NPCS.md`) and where it respawns
- Consume the pod on use

#### 2. Warp Editor
- Add functionality to create/remove sector links (admin link editing already exists to borrow from)
- Create UI for warp editing
- Add device consumption logic and max limit (10 devices)
- Sell it at starbases or special ports

#### 3. Space Beacon
- Let players set the sector beacon text that admins can already edit
- Consume a beacon on use
- Sell it at starbases or special ports

#### 4. Fuel Scoop
- Implement energy collection while moving
- Passive device (always active when owned)
- Purchase system

#### 5. LSSD (Long-range Sensor Suite Device)
- Extend `/scan` to show ships in adjacent or further sectors
- Passive device
- Purchase system

---

## Social Features

### Teams/Alliances
| Feature | Status | Notes |
|---------|--------|-------|
| Create and join teams | ✅ | Full team system |
| Team invitations | ✅ | Accept/decline |
| Team membership management | ✅ | Kick members |
| Leave team | ✅ | Voluntary departure |
| Team descriptions | ✅ | Customizable |
| Prevent same-team combat | ✅ | Safety check |
| Team dissolution | ✅ | Founder can delete |

### Team Communication
| Feature | Status | Notes |
|---------|--------|-------|
| Team chat/messaging | ✅ | Post messages |
| View message history | ✅ | 20 recent messages |
| Timestamps | ✅ | All messages |
| Member-only posting | ✅ | Security |

### Team Treasury (Missing - MEDIUM PRIORITY)
| Feature | Status | Notes |
|---------|--------|-------|
| Team credit storage | 🚧 | **Methods stubbed** - commented out with TODOs in `src/Models/Team.php` (around lines 135 and 234-260) |
| Deposit to team bank | 🚧 | Code exists but not functional |
| Withdraw from team bank | 🚧 | Requires implementation |
| Team financial tracking | ❌ | **MISSING** |

**Work Required:**
1. Add `team_credits` column to teams table
2. Complete the credit deposit and withdrawal methods in `Team.php`
3. Add permission system (founder vs members)
4. Create UI for team banking
5. Add transaction logging
6. Update team statistics to include treasury

### Player Messaging
| Feature | Status | Notes |
|---------|--------|-------|
| Send private messages | ✅ | Player to player (also via API) |
| Inbox/sent folders | ✅ | Message organization |
| Read/unread tracking | ✅ | Status tracking |
| Reply to messages | ✅ | Full functionality |
| Delete messages | ✅ | Soft delete |
| Message length limits | ✅ | 5000 chars max |
| Pagination | ✅ | 25 per page |

### Player Profiles & Search
| Feature | Status | Notes |
|---------|--------|-------|
| View player profiles | ✅ | Repaired against the current schema |
| Search players by name | ✅ | Search function |
| View team affiliation | ✅ | Team display |
| Alignment tier | ✅ 🆕 | Tier shown to everyone; exact value only to the owner and admins |
| Combat statistics | ✅ | Win/loss tracking |
| Online status | ✅ | Activity indicator (fixed in PR #17) |

---

## Rankings & Statistics

### Player Rankings
| Feature | Status | Notes |
|---------|--------|-------|
| Score rankings | ✅ | Top 100 leaderboard |
| Multiple sort options | ✅ | Now includes an alignment sort |
| Turn count ranking | ✅ | Activity tracking |
| Efficiency rating | ✅ | Performance metric |
| Rank position display | ✅ | Current rank |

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
| Combat outcomes | ✅ | Success, failure, escaped |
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

### Enhanced News System (Partly Done - LOW PRIORITY)
| Feature | Status | Notes |
|---------|--------|-------|
| Planet capture news | ✅ 🆕 | Scored and written up by the journalist |
| Bounty and Wanted news | ✅ 🆕 | `bounty_claimed`, `wanted_set` |
| Rank change news | ✅ 🆕 | From the rankings |
| NPC journalist (Galactic Courier) | ✅ 🆕 | Newsworthiness scoring, interviews, digests; the LLM only writes prose around game-supplied facts. Off by default |
| Admin review / retractions | ✅ 🆕 | `/admin/news`, review mode toggle |
| NPC attack news | ✅ 🆕 | Combat news covers NPC raiders and police (the Xenobe role) |
| Trade milestone news | ❌ | **MISSING** |
| Team achievement news | ❌ | **MISSING** |
| Player milestone news | 🚧 | Rank changes only |

**Work Required:**
1. Add trade-milestone and team events as new event sources in `NewsService::scan()`
2. Add news filtering by type on the news page

---

## Background Systems

### Scheduler System
| Feature | Status | Notes |
|---------|--------|-------|
| Turn generation | ✅ | Every 2 minutes |
| Missed cycle support | ✅ | Server downtime handling, 24-hour cap |
| Port production | ✅ | Every 2 minutes |
| Planet production | ✅ | Every 2 minutes |
| IGB interest | ✅ | Every 2 minutes |
| Rankings update | ✅ | Every 30 minutes |
| News generation | ✅ | Every 15 minutes |
| Fighter degradation | ✅ | Every 6 minutes (1% decay) |
| Alignment drift / Wanted expiry | ✅ 🆕 | Daily |
| NPC population and scripted ticks | ✅ 🆕 | `npc_population`, `npc_scripted_tick` |
| Police dispatch | ✅ 🆕 | `police_dispatch` |
| Rumour seeds | ✅ 🆕 | Hourly |
| Cleanup tasks | ✅ | Every 60 minutes |
| No external cron needed | ✅ | Runs on page load (the LLM worker is a separate process) |

### NPCs & Scheduled Events
| Feature | Status | Notes |
|---------|--------|-------|
| NPC enemy ships (Xenobe) | ✅ 🆕 | Replaced by NPC factions: traders, raiders, police, free captains, with respawn cooldowns. Optional LLM-driven NPCs via `bin/npc-agent.php` with budgets and a kill switch. See `docs/ALIGNMENT_AND_NPCS.md` |
| Federation police | ✅ 🆕 | Police NPCs hunt Wanted ships |
| Rumours | ✅ 🆕 | Buy tips at ports; true, stale or false by design. Off by default |
| Random events | ❌ | **MISSING** |
| Server-wide events | ❌ | **MISSING** |
| Timed tournaments | ❌ | **MISSING** |

---

## Bounty System (Done)

| Feature | Status | Notes |
|---------|--------|-------|
| Place bounties on players | ✅ 🆕 | `/alignment/bounty` and `POST /api/v1/game/bounty` |
| Bounty collection | ✅ 🆕 | Paid on kill to Neutral-or-better ships; Paragons get 125% |
| Federation bounties | ✅ 🆕 | Set automatically on Wanted ships |
| Bounty display | 🚧 | Open bounty shown to the target on `/alignment`; no public bounty board |
| Anonymous bounties | ❌ | **MISSING** |
| Bounty expiration | ❌ | **MISSING** |

---

## Admin Functionality

### Admin Panel
| Feature | Status | Notes |
|---------|--------|-------|
| Admin login | ✅ | Password authentication |
| Player management | ✅ | View, edit, delete; alignment log/adjust, clear Wanted |
| Team management | ✅ | View, delete |
| View game statistics | ✅ | Dashboard |
| System logs | ✅ | Event tracking |
| Universe regeneration | ✅ | Reset universe |
| Sector editor | ✅ 🆕 | Name, zone, port type and stock, beacon, starbase, black market, links, unowned planets |
| NPC management | ✅ 🆕 | NPC list, per-NPC pages, wake replay, global controls and alerts |
| Content moderation | ✅ 🆕 | News review, rumour line approval, protection overrides |
| Feature toggles | ✅ 🆕 | Protection, journalist, review mode, rumours (`/admin/content/toggle`) |

### Advanced Admin Panel (Missing - LOW PRIORITY)
| Feature | Status | Notes |
|---------|--------|-------|
| Game settings editor | 🚧 | Five feature toggles are editable; `/admin/settings` is otherwise read-only |
| Ban management | 📋 | **Table exists** (`ip_bans`) - No UI |
| Announcement system | ❌ | **MISSING** |
| Maintenance mode | ❌ | **MISSING** |
| Server performance metrics | ❌ | **MISSING** |
| Backup/restore tools | ❌ | **MISSING** |

**Work Required:**
1. Extend the settings editor beyond the feature toggles
2. Implement ban management CRUD
3. Add global announcements system
4. Create maintenance mode toggle
5. Add performance monitoring
6. Implement backup/restore functionality

---

## Tournament & Special Modes (Missing - LOW PRIORITY)

| Feature | Status | Notes |
|---------|--------|-------|
| Tournament mode | ❌ | **MISSING** |
| Ladder/season system | ❌ | **MISSING** |
| Special game modes | ❌ | **MISSING** |
| Tournament brackets | ❌ | **MISSING** |
| Prize/reward system | ❌ | **MISSING** |

**Work Required:**
1. Design tournament structure
2. Create tournament registration system
3. Implement tournament brackets
4. Add special rule sets
5. Create separate tournament universe
6. Implement prize distribution
7. Add tournament history/archives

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
| NPC framework + LLM agents | Scripted factions, optional LLM control with prompt-injection defences and spend budgets |
| REST API | `/api/v1/*` for game state, trading, combat, planets, messaging, bounties; built for an iPhone app |
| Galaxy map and artwork | Interactive map, ship/planet/station art |
| Mobile layout | Responsive design |
| Test suite | `php tests/run.php` (unit, database, API, worker, injection) plus `scripts/npc_simulate.php` |

---

## Security & Infrastructure

### Security Features (Implemented)
| Feature | Status | Notes |
|---------|--------|-------|
| Password hashing (bcrypt) | ✅ | Secure passwords |
| SQL injection prevention | ✅ | PDO prepared statements |
| XSS protection | ✅ | Output escaping |
| CSRF protection | ✅ | Token validation |
| Session management | ✅ | Secure sessions |
| Admin authentication | ✅ | Separate system |
| API rate limiting | ✅ 🆕 | Per token, `429` + `Retry-After` |
| LLM prompt-injection defences | ✅ 🆕 | Untrusted text wrapping, content validation, injection test suite |

---

## Summary: Priority Work Items

Completed since the first comparison: trade routes, emergency warp, mine deflector, NPC enemies (as NPC factions), bounty system, most of the enhanced news.

### 🔴 HIGH PRIORITY (Core Gameplay)
1. **Remaining Special Devices** - 5 devices with database support
   - Escape pod (only the purchase is missing)
   - Warp editor
   - Space beacon
   - Fuel scoop
   - LSSD

### 🟡 MEDIUM PRIORITY (Enhanced Gameplay)
2. **Genesis Torpedoes** - Planet creation functionality
3. **Team Treasury** - Stubbed code exists
4. **SOFA Planet Bombing** - Enhanced combat
5. **Navigation Computer for players** - Pathfinding done and used by trade routes; needs a "plot course" UI
6. **Random / server-wide events** - Rumours are a start

### 🟢 LOW PRIORITY (Nice to Have)
7. **Trade route extras** - Planet endpoints; realspace once it exists
8. **Bounty extras** - Public board, anonymous bounties, expiry
9. **News extras** - Trade and team milestones, filtering
10. **Advanced Admin Panel** - Full settings editor, ban management, announcements, maintenance mode
11. **Tournament Modes** - Special game modes
12. **Long-range Scan** - Scan beyond the current sector (ties in with LSSD)

---

## Estimated Development Effort

Remaining work only. Estimates are rough and assume the existing service layer (`CombatService`, `MovementService`, `TradeService`) is reused so the web UI, API and NPCs stay consistent.

| Feature | Complexity | Estimated Hours | Files to Create/Modify |
|---------|-----------|-----------------|------------------------|
| Remaining Special Devices (5) | High | 25-35h | `PortController` device shop, `MovementService`, `GameController`, views |
| Genesis Torpedoes | Medium | 8-12h | `PlanetController.php`, device shop |
| Team Treasury | Low | 4-6h | `Team.php`, `TeamController.php`, views, migration |
| SOFA Bombing | Medium | 6-8h | `CombatService`, `CombatController.php`, views |
| Navigation Computer (player UI) | Low | 3-5h | `GameController`, main/galaxy views |
| Random / Server-wide Events | Medium | 8-12h | Scheduler tasks, news |
| Trade Route Extras (planet endpoints) | Low | 6-10h | `TradeRouteService`, `Planet` model, traderoutes view |
| Bounty Extras | Low | 3-5h | `BountyService`, views |
| News Extras | Low | 4-6h | `NewsService`, news view |
| Long-range Scan | Low | 4-6h | Scan logic, UI |
| Admin Enhancements | Medium | 10-15h | Admin controllers, views |
| Tournament System | Very High | 40-60h | Complete new system |

**Total Estimated Remaining Effort:** 121-180 hours (down from 184-258 hours in the first comparison, and 135-200 before trade routes)

---

## References

This comparison was compiled from:

### BlackNova Traders (Original)
- [BlackNova Traders on SourceForge](https://sourceforge.net/projects/blacknova/)
- [BlackNova Git Repository](https://github.com/photogabble/blacknova)
- [BlackNova Traders FAQ](https://bnt.wikidot.com/faq)
- [NewRPG BlackNova Overview](https://newrpg.com/browser-games/blacknova-traders/)

### BNT (Current Implementation)
- [BNT GitHub Repository](https://github.com/upperdarkness/bnt)
- BNT README.md, CHANGELOG.md, MIGRATION.md, SCHEDULER.md, docs/ALIGNMENT_AND_NPCS.md
- Database schema analysis (`/database/schema.sql`)
- Codebase review of controllers, services and routes (`public/index.php`)

---

*First generated: 2025-12-02. Updated: 2026-12-06 against `main` at `e902eae` (trade routes added).*
