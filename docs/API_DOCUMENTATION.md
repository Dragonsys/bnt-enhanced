# BlackNova Traders API Documentation

## Overview

The BlackNova Traders API is a RESTful interface for reading game data and taking game actions. It authenticates with tokens and answers in JSON.

**Base URL:** `https://yourdomain.com/api/v1`

**Version:** this document describes BlackNova Traders 3.3.0.

## Authentication

Every endpoint needs a token except `auth/login`, `auth/register`, `auth/forgot-password`, `auth/reset-password`,
`announcements`, `game/round` and `game/hall-of-fame`. `auth/logout` answers with or without one.

The trading, combat and agent endpoints further down exist while `api.extended_enabled` is on, which is the default.

### Getting an API Token

The recommended way is the **API Tokens** page in the game (Status -> **Manage API tokens**, `/settings/api-tokens`). While you
are signed in on the web, you give a token a name (for example the app or script that will use it), copy it from the page and
put it in your app, so your password never leaves the browser. The token is shown once, and only its hash is stored. The page
also lists each token's name, creation date and last use (accurate to about a minute), and lets you revoke one token or all of
them. It stops making new tokens once a player holds `api.max_tokens_per_player` (10) unexpired tokens. Tokens made by the two
endpoints below count toward that number, but `auth/login` and `auth/register` themselves are never refused because of it. The
API rate limits are the same for every token.

An app can also get a token on its own, by logging in with POST `/api/v1/auth/login` or registering with POST
`/api/v1/auth/register`. Both return a token to send with later requests.

### Using the Token

Send the token in the `Authorization` header:
```
Authorization: Bearer <your_token_here>
```

You can also use the `X-API-Token` header:
```
X-API-Token: <your_token_here>
```

Tokens expire after 90 days (NPC tokens after `npc.token_lifetime_days`, 30). You can get a new one on the API Tokens page or by
logging in again.

---

## Endpoints

### Authentication

#### POST `/api/v1/auth/login`

Login and receive an API token.

**Request Body:**
```json
{
  "email": "player@example.com",
  "password": "your_password"
}
```

**Response (200 OK):**
```json
{
  "success": true,
  "data": {
    "token": "abc123...",
    "expires_at": "2024-12-31 23:59:59",
    "ship": {
      "ship_id": 1,
      "character_name": "Player Name",
      "sector": 1,
      "credits": 1000,
      "turns": 1200,
      ...
    }
  }
}
```

**Error Responses:**
- `401` `INVALID_CREDENTIALS` - Wrong email or password
- `403` `SHIP_DESTROYED` - Ship destroyed (no escape pod, and no free rebuild: see below), or `BANNED`
- `403` `PASSWORD_CHANGE_REQUIRED` - The game administrator made this player choose a new password. No token is given
  until it has been changed on the website (or with `auth/forgot-password` and `auth/reset-password`)
- `422` - Validation error
- `429` `RATE_LIMITED` - Too many wrong passwords from this address or for this account (by default 10 per address and 5 per
  account, earned back over 15 minutes; Admin -> Settings -> **Sign-in limits**). The answer carries a `Retry-After` header in
  seconds and is given without checking the password, so a correct one is refused too until the wait is over. Only wrong
  passwords count; a successful login never does. The website's login shares the same counts, and `auth/start-over`, which
  takes the same credentials, is limited in the same way

Signing in with a destroyed ship starts it over. With an escape pod, the ship restarts in sector 1 with every component at 0
and a respawn shield. Without one, a small ship (average component level at or below `rebuild.max_average_level`, 8 by
default) is rebuilt for free as the same ship. It keeps its components, loses its cargo and devices, and gets no respawn
shield. That can happen at most once per `rebuild.cooldown_days` (7) and never in a Sudden Death / Ironman round. When a
ship restarts, the response has an extra `restart` object next to `token` and `ship`:
`{"type": "pod" | "rebuild", "message": "..."}` (it is absent otherwise). A ship that is too big, or was rebuilt too
recently, answers `403` `SHIP_DESTROYED`; in the second case the message ends with when the next free rebuild is
possible. That answer is not the end of the account: it carries `error.details.start_over`, the path
`/api/v1/auth/start-over`, where the captain starts over with a new name and ship (below). In a Sudden Death / Ironman round a
knocked-out captain gets `SHIP_DESTROYED` without that detail, because the restart (and its cooldown) is on the
website's Fallen Commander page.

---

#### POST `/api/v1/auth/start-over`

Start over as a brand-new captain after the ship was destroyed and cannot be rebuilt (no escape pod, and no free rebuild
due). A destroyed ship has no usable token, so the call takes the same credentials as login, plus a new name and the ship type.

**Request Body:**
```json
{
  "email": "player@example.com",
  "password": "your_password",
  "character_name": "New Captain",
  "ship_type": "warship"
}
```

`character_name` is required, as in `auth/register` (at least 3 and at most 50 characters), and must not be used by anyone,
including the old captain. `ship_type` is one of the types listed under `auth/register`; an unknown or missing one means `balanced`.

**Response (200 OK):** the same as login: `token`, `expires_at` and the `ship`, but for a **new ship** (a new `ship_id`), with
`restart` set to `{"type": "new_ship", "message": "..."}`. Use the new token from here on. The new ship is a new player's, with
the account's email and password: the starting credits, turns and equipment for its type, every component at 0, no cargo,
devices or skills, sector 1, and no team, messages, contacts, missions, map, bank or alignment carried over. The old ship stays
in the rankings with its name and score and the `is_destroyed` flag, but can no longer sign in; its planets break away, its
sector defences and trade routes are removed and its bounties are cancelled. The free rebuild and respawn shield waiting times
carry over. If an escape pod or a free rebuild turns out to be available, that restarts the old ship instead (`type` is `pod` or
`rebuild`, the `ship_id` is the old one, and no name is used).

**Error Responses:**
- `401` `INVALID_CREDENTIALS`, `403` `BANNED`, `403` `PASSWORD_CHANGE_REQUIRED`, `429` `RATE_LIMITED`: as for login (a banned account cannot start over)
- `422` - Validation error: `character_name` missing, shorter than 3 or longer than 50 characters
- `409` `NAME_EXISTS` - The character name is taken
- `409` `NOT_DESTROYED` - The ship is not destroyed, so there is nothing to start over from (log in instead)
- `409` `ELIMINATED` - The ship was knocked out of a Sudden Death / Ironman round; use the website's Fallen Commander page

---

#### POST `/api/v1/auth/forgot-password`
Public. Body `{"email": "..."}`. Always answers `200` with the same message, whether or not the address has an account; if it does,
a reset link is emailed (valid 60 minutes, 3 per account per hour). `422` for a malformed address, `429` (with `Retry-After`) when
one address makes too many requests.

#### POST `/api/v1/auth/reset-password`
Public. Body `{"token": "<from the emailed link>", "password": "<new password>"}`. `200` on success; `422` if the password is too
short or long (the token is not used up); `400 INVALID_TOKEN` for an unknown, used or expired token. All of the account's app
tokens are revoked, so log in again afterwards.

#### POST `/api/v1/auth/register`

Register a new account and receive an API token.

**Request Body:**
```json
{
  "email": "newplayer@example.com",
  "password": "secure_password",
  "character_name": "New Player",
  "ship_type": "balanced"
}
```

**Ship Types:**
- `scout` - Fast, efficient, small cargo
- `merchant` - Large cargo, slow, weak combat
- `warship` - Strong combat, expensive, small cargo
- `balanced` - Average in all aspects (default)
- `phantom` - Stealth: cloak counts 5 levels higher, small cargo, weak combat
- `seeker` - Detection: sensors count 5 levels higher, weak combat

**Response (201 Created):**
```json
{
  "success": true,
  "message": "Registration successful",
  "data": {
    "token": "abc123...",
    "expires_at": "2024-12-31 23:59:59",
    "ship": { ... }
  }
}
```

**Error Responses:**
- `409` `EMAIL_EXISTS` / `NAME_EXISTS` - Email or character name already exists
- `422` - Validation error: a valid email, a password of at least `security.password_min_length` (8) characters and a
  character name of at least 3 characters are required. An unknown `ship_type` falls back to `balanced`
- `500` `REGISTRATION_ERROR` - The account could not be created

---

#### POST `/api/v1/auth/logout`

Revoke the current API token.

**Headers:**
- `Authorization: Bearer <token>`

**Response (200 OK):**
```json
{
  "success": true,
  "message": "Logged out successfully"
}
```

---

#### GET `/api/v1/auth/me`

Get current authenticated user information.

**Headers:**
- `Authorization: Bearer <token>`

**Response (200 OK):**
```json
{
  "success": true,
  "data": {
    "ship": {
      "ship_id": 1,
      "character_name": "Player Name",
      "sector": 1,
      "credits": 1000,
      "turns": 1200,
      ...
    }
  }
}
```

---

### Game Actions

#### GET `/api/v1/game/main`

Get main game screen data (current sector, links, planets, ships). Calling it while the ship is landed on a planet takes the
ship off the planet first, as the web main page does. `ship.component_damage` (see the repairs below) is included, and a
planet of another player is shown masked until you scan it (see `GET /api/v1/game/planet/:id`).

`is_starbase_sector` is true in a starbase sector, except the Citadel Control sector. The starbase in sector 1 only berths ships
with a hull level of `starbase.max_hull_level` (5) or less and, when `starbase.max_score` is above 0 (the default, 0, is off), a
score of that or less (the Rankings score, which counts planets and credits). A scheduled task tows bigger ships out to a
random linked sector every few minutes and sends the captain an inbox message about it. There is no API call for it: a ship
that was towed simply has a new `sector`. The tow waits for a ship that is docked at the starbase: a call that uses the
starbase (`port/trade`, `port/refill`, `upgrade/:component`, `repair/*`, `refit` and `devices/buy`) counts as docking, and
the ship is towed after it moves on or after `starbase.tow_wait_minutes` (15) minutes, counted from the first such call.
Citadel Control rounds tow nobody.

**Headers:**
- `Authorization: Bearer <token>`

**Response (200 OK):**
```json
{
  "success": true,
  "data": {
    "ship": { ... },
    "sector": {
      "sector_id": 1,
      "sector_name": "Alpha",
      "port_type": "ore",
      ...
    },
    "links": [2, 3, 5],
    "planets": [
      {
        "planet_id": 1,
        "planet_name": "Earth",
        "owner": 0,
        ...
      }
    ],
    "ships_in_sector": [
      {
        "ship_id": 2,
        "character_name": "Other Player",
        ...
      }
    ],
    "holds": {
      "max": 100,
      "used": 50,
      "available": 50
    },
    "is_starbase_sector": false
  }
}
```

---

#### POST `/api/v1/game/move/:sector`

Move to a new sector.

**Headers:**
- `Authorization: Bearer <token>`

**URL Parameters:**
- `sector` - Destination sector ID

**Response (200 OK):**
```json
{
  "success": true,
  "data": {
    "ship": { ... },
    "movement": {
      "sector": 2,
      "turns_used": 1,
      "mine_result": null,
      "fighter_result": null,
      "contraband": null,
      "fuel_scooped": 0,
      "fuel_burned": 0,
      "drifting": false
    }
  }
}
```

**If mines are hit:**
```json
{
  "success": true,
  "data": {
    "ship": { ... },
    "movement": {
      "sector": 2,
      "turns_used": 1,
      "mine_result": {
        "hit": true,
        "damage": 50,
        "message": "You hit a mine!"
      },
      "fighter_result": null
    }
  }
}
```

**Error Responses:**
- `400` - Not enough turns, sectors not linked, or ship destroyed; `CUSTOMS_STOP` (answer the customs stop first);
  `DEFENCES_BLOCK_PROTECTED` (a protected ship cannot enter that sector's defences)
- `401` - Authentication required

With contraband on board in a policed sector, the response's `movement.contraband` reports a customs stop.

---

#### GET `/api/v1/game/known-ports`

The ports this ship has seen, most recently priced first: `data.known_ports` = `[{sector_id, name, port_type, starbase,
seen_at, priced_at, prices, stale, live}]`, plus `stale_hours` and `current_sector`. `seen_at` is when the ship last saw the
port at all (arriving, a scan); `prices` (`{ore: {buy, sell, stock}, ...}`, the prices as shown to this ship: `buy` is
what it pays, `sell` what it receives, 0 when the port does not trade that way) and `priced_at` are from the last time
it docked there or traded, or null if it never has. `stale` is true when `priced_at` is older than `stale_hours`.
Prices change as other ships trade; the port in `current_sector` shows its live prices instead (`live` true).

#### GET `/api/v1/game/scan`

Get detailed sector scan information.

**Headers:**
- `Authorization: Bearer <token>`

**Response (200 OK):**
```json
{
  "success": true,
  "data": {
    "ship": { ... },
    "sector": { ... },
    "links": [ ... ],
    "planets": [ ... ],
    "ships_in_sector": [ ... ],
    "defenses": [
      {
        "defence_id": 1,
        "defence_type": "M",
        "quantity": 10,
        "character_name": "Defender Name",
        "rogue": false
      }
    ],
    "salvage": [ ... ],
    "customs_stop": null
  }
}
```

`salvage` and `customs_stop` are described under the salvage and customs endpoints below (`last_ship_seen` is added with a
long-range ship detector). A scan of your own sector also records it in the ship's explored-sector record (the defences and
exits it shows, with the time), which is what the `hazards` field of the navigation course reads; a move into a sector does
the same for player ships (NPCs keep no such record). The record also earns exploration skill points (1 per 100 different
sectors visited), which the API does not report.

---

#### GET `/api/v1/game/status`

Get ship status and statistics.

**Headers:**
- `Authorization: Bearer <token>`

**Response (200 OK):**
```json
{
  "success": true,
  "data": {
    "ship": { ... },
    "planets": [ ... ],
    "capacities": {
      "holds": 100,
      "energy": 500,
      "fighters": 100,
      "torps": 100
    },
    "score": 5000,
    "damage": {
      "ships_destroyed": 3,
      "fighters_destroyed": 120,
      "planet_damage": 45,
      "planets_taken": 2,
      "score": 565
    },
    "turns": {
      "turns": 2300,
      "max": 2500,
      "pct": 92,
      "state": "near",
      "minutes_to_full": 200,
      "full_in": "3 h 20 min",
      "warning_pct": 90,
      "reminder": false
    },
    "upgrade_target": null,
    "hazard_summary": true,
    "alert_email": { "available": true, "enabled": false }
  }
}
```

`damage` is this ship's damage ranking (see [`GET /api/v1/game/rankings`](#get-apiv1gamerankings)): the round's totals and the
damage `score`, or `null` while the ranking is switched off or the database update `add_damage_ranking` is not applied.
`turns.state` is `ok`, `near` (at or above `warning_pct` of the cap) or `full` (new turns are being lost);
`minutes_to_full` is null when full. `reminder` is the opt-in inbox message when the bank fills, switched with
`POST /api/v1/game/settings/turn-reminder` `{"on": true|false}`, which returns `{turns_full_reminder: true|false}`.
`hazard_summary` is whether this captain wants the hazard summary (see `hazards` under the navigation course; true by default), switched with
`POST /api/v1/game/settings/hazard-summary` `{"on": true|false}`, which returns `{hazard_summary: true|false}` (503 `UNAVAILABLE` until the
`add_explored_sectors` update is applied).
`alert_email.enabled` is whether this captain wants the player alerts (attacks, bounties, scans) emailed while they are away (off by default), switched with
`POST /api/v1/game/settings/alert-email` `{"on": true|false}`, which returns `{alert_email: true|false}`. `alert_email.available` is false when the
server cannot send them (the mail driver is `none`, `alerts.email_enabled` is off, or the `add_alert_email` update is not applied); turning the option
on then answers 503 `UNAVAILABLE`, and turning it off always works once the update is applied.

---

#### GET `/api/v1/game/rankings`

The player rankings, the same as the **Rankings** page on the web (issue #319). Any signed-in captain, read-only.

**Query parameters (all optional):**
- `sort`: `score` (the default), `damage`, `turns`, `login`, `good`, `bad`, `alignment`, `alliance` or `efficiency`. Anything else
  is read as `score`, and so is `damage` while the damage ranking is switched off
- `limit`: how many captains, from 1 to the game's top list size (100)

**Response (200 OK):**
```json
{
  "success": true,
  "data": {
    "sort": "damage",
    "damage_enabled": true,
    "total_players": 214,
    "players": [
      {
        "rank": 1,
        "ship_id": 17,
        "character_name": "Ace",
        "score": 12800,
        "turns_used": 3400,
        "efficiency": 4,
        "team": "Crew",
        "is_npc": false,
        "is_destroyed": false,
        "is_online": true,
        "damage": {
          "ships_destroyed": 3,
          "fighters_destroyed": 120,
          "planet_damage": 45,
          "planets_taken": 2,
          "score": 565
        }
      }
    ]
  }
}
```

NPCs are left out unless `npc.show_in_rankings` is on. Destroyed ships stay in the list, as on the web: `is_destroyed` is true
for them, and their `score` is the one they had when they were destroyed (it does not change until the captain starts over;
destroyed NPCs are never listed). `total_players` counts them too. `rank` is the position in the list
you asked for. `damage` is the captain's damage ranking for this round, on every entry whatever the `sort`: `ships_destroyed`
(ships the captain's ship, planets or sector defences destroyed), `fighters_destroyed` (enemy fighters destroyed in ship
fights), `planet_damage` (planet fighters destroyed in planet attacks and bombing runs), `planets_taken` (planets captured) and
the damage `score`, which is those four totals times the weights `rankings.damage.weight_ship`, `weight_fighter`,
`weight_planet_damage` and `weight_planet_taken` (100, 1, 1 and 50 by default, set on Admin -> Settings -> Rankings). A new
universe clears the totals; self-destruct and the Ironman restart keep them. `damage` is `null` and `damage_enabled` is false
while `rankings.damage.enabled` is off or the database update `add_damage_ranking` is not applied.

---

#### GET `/api/v1/game/player/:id`

A captain's public profile, the same figures as the **Player Info** page: `ship_id`, `character_name`, `score`, `rank` (by score),
`turns_used`, `ship_level`, `planets` (how many they own), `team`, `is_npc`, `is_destroyed`, `is_online` and `damage` (the object
described under [`GET /api/v1/game/rankings`](#get-apiv1gamerankings), or `null` while the ranking is hidden) and `badges`, all in
`data.player`. Errors: `PLAYER_NOT_FOUND` (404).

`badges` (since 3.3.0) lists the achievement badges the captain has earned, in the order the profile shows them (the tiered ones
first). It is an empty list for a captain with none and for an NPC, and `null` while badges are switched off
(`badges.enabled`) or the database update `add_player_badges` is not applied. Each entry has `key`, `name`, `tier`, `tier_name`,
`max_tier`, `earned_at` and `image`:

| Field | Meaning |
|---|---|
| `key` | `trader`, `commander`, `colonist`, `warrior`, `veteran` (tiered) or `explorer`, `bounty_hunter`, `raid_survivor`, `lottery_winner`, `team_founder` (earned once) |
| `name` | The badge's name as the profile shows it, for example `Bounty Hunter` |
| `tier` | The highest tier earned, from 1; always 1 for a badge that is earned once |
| `tier_name` | `Bronze`, `Silver`, `Gold` or `Platinum` for a tiered badge (a tier past the fourth stays `Platinum`), `null` for a badge that is earned once |
| `max_tier` | How many tiers the badge has on this server (the number of milestone levels for its kind), 1 for a badge that is earned once |
| `earned_at` | When that tier was earned, ISO 8601 |
| `image` | The badge picture's path on the game's address (`/assets/art/badges/<key>.webp?v=...`), or `null` when the server has no picture for it; a client then draws its own |

```json
"badges": [
  {"key": "trader", "name": "Trader", "tier": 2, "tier_name": "Silver", "max_tier": 4, "earned_at": "2026-12-30T18:04:12+00:00", "image": "/assets/art/badges/trader.webp?v=1798700000"},
  {"key": "team_founder", "name": "Team Founder", "tier": 1, "tier_name": null, "max_tier": 1, "earned_at": "2026-12-02T09:30:00+00:00", "image": null}
]
```

Only earned badges are listed; the unearned ones (and what they ask for) are in the [Player Guide](PLAYER_GUIDE.md#badges). A
tiered badge follows the server's milestone levels, so `max_tier` can differ between servers.

---

#### GET `/api/v1/game/planets`

The planet triage table: every planet you own (`planets`) and the ones teammates share with your team
(`team_planets`, with `owner_name`). Optional query parameters: `filter` (`idle`, `storage`, `starving`, `undefended`,
`no_base`, `attacked`), `sort` (`name`, `sector`, `colonists`, `production`, `idle`, `storage`, `fighters`, `torps`,
`credits`, `attacked`) and `dir` (`asc` or `desc`); unknown values fall back to all planets, by name, ascending.

Each row has `planet_id`, `name`, `sector`, `colonists`, `production` (points per tick), `production_mix`,
`idle_percent` (the share of the mix going to a full store), `food_needed`, `ore`, `organics`, `goods`, `energy`,
`credits`, `credit_limit`, `fighters`, `torps`, `base`, `storage_percent` and `fullest` (the fullest store),
`attacked_at` (last planet attack in 24 hours, or null) and `flags` (the checks it fails). `counts` gives how many of
your own planets fail each check; `filter`, `sort` and `dir` echo what was used.

---

#### GET `/api/v1/game/planet/:id`

Get planet information. Another player's planet shows only its name, owner and base until you scan it (issue #159): its
`colonists`, `credits`, `fighters`, `torps`, `ore`, `organics`, `goods`, `energy` and the six `prod_*` percentages are `null`, or
whatever your last scan found (a value that scan missed stays `null`). `scan` is `{scanned_at, chance}` of your last scan of it, or
null. Your own, your team's and unowned planets show every value and `scan` is null. The planets listed by `GET /api/v1/game/main` and
`GET /api/v1/game/scan` follow the same rule, and another player's planet in them carries the same `scan` key. Scan with `POST /api/v1/game/planet/:id/scan`.

`market` is the planet's market (issue #158), worked out from the real planet rather than the scan, or `null` while planet markets
are switched off or the database update `add_planet_markets` is not applied. On someone else's planet it is `{open, access, refuse_bounty,
allowed, reason, goods}`: `open` is false (with an empty `goods`) when no market is open; `access` is `all` or `team`; `allowed` is false,
with the `reason`, when the owner's rules turn you away (team only, a bounty on you); and `goods` lists each good that has a price as
`{commodity, price, available, max}`, where `available` is the stock above the owner's reserve and `max` is the most you could buy now
given your free holds and credits. The reserve itself is never shown. On your own planet `market` holds your settings:
`{open, access, refuse_bounty, configured, max_price, goods: {ore: {price, reserve, suggested}, ...}}`, where a price of 0 means not for sale and
`suggested` is the port's base price. Buy with `POST /api/v1/game/planet/:id/buy` and set your market with `POST /api/v1/game/planet/:id/market`.

**Headers:**
- `Authorization: Bearer <token>`

**URL Parameters:**
- `id` - Planet ID

**Response (200 OK):**
```json
{
  "success": true,
  "data": {
    "planet": {
      "planet_id": 1,
      "planet_name": "Earth",
      "sector_id": 1,
      "owner": 1,
      ...
    },
    "owner_name": "Player Name",
    "is_owner": true,
    "is_on_planet": false,
    "scan": null
  }
}
```

**Error Responses:**
- `400` `WRONG_SECTOR` - The planet is in another sector
- `404` - Planet not found

---

#### POST `/api/v1/game/land/:id`

Land on a planet.

**Headers:**
- `Authorization: Bearer <token>`

**URL Parameters:**
- `id` - Planet ID

**Response (200 OK):**
```json
{
  "success": true,
  "message": "Landed on planet successfully",
  "data": {
    "ship": { ... },
    "planet": { ... }
  }
}
```

**Error Responses:**
- `400` `INVALID_PLANET` - Invalid planet or wrong sector
- `403` `PLANET_OWNED` - Planet owned by another player
- `403` `DERELICT_DEFENDED` - A derelict planet whose defences are still up

---

#### GET `/api/v1/game/round` · GET `/api/v1/game/hall-of-fame`
No token needed. `game/round` describes the current round: `round_id`, `mode`, `label`, `variant`, `tagline`,
`description`, `win`, `win_condition`, `layout`, `layout_label`, `modifiers`, `state`, `started_at` and the rest of
`GameRules::summary()`, plus `results` once the round is over (else null), and `rules`: the mode and modifier rules in
force, each `{key, pages, text}`, where `pages` lists the web pages that show it (`main`, `combat`, `defenses`,
`devices`, `upgrades`, `port`, `planet`, `traderoutes`, `galaxy`, `navigation`, `scan/long-range`). `modifiers` is a one-line text; a
Blind Navigation round names it there, and `rules` has its rule under the key `blind_navigation`. Rules that depend on your ship (the contested sector, contraband scan odds)
are shown only on the web. `game/hall-of-fame` returns `{entries}`:
every finished round's winner and final top 10.

---

#### POST `/api/v1/customs/:choice`
Answer a customs stop (Smuggling rounds): `:choice` is `submit`, `bribe` or `flee`. Returns
`{choice, units_confiscated, credits_paid, escaped, ship}`; 404 `NO_CUSTOMS_STOP` when no stop is waiting.
`POST /api/v1/customs/dropoff`, body `{"amount": 10}` (optional; all by default), hands contraband in at a starbase
for Lawful ships: returns `{units, credits, alignment, ship}`; 403 `NOT_LAWFUL`, `NOT_STARBASE` or `CUSTOMS_STOP`.
`GET /api/v1/game/scan` shows a waiting stop as `customs_stop`. See [ALIGNMENT_AND_NPCS.md](ALIGNMENT_AND_NPCS.md).

---

#### POST `/api/v1/game/dump`

Dump cargo into space (issue #264): throw ore, organics, goods, energy or colonists out of the hold. Costs `dump_cargo.turns`
turns (default 1; 0 makes it free) and is refused in Federation space. What is dumped becomes debris in the sector, listed in
`GET /api/v1/game/scan` under `salvage` (its `from_name` is `Jettisoned cargo`, with no first claim) and scooped with
`POST /api/v1/salvage/:id/claim`. Dumped colonists can be scooped up again; dumping them costs `dump_cargo.colonist_penalty`
alignment (default 10, 0 = none) when Alignment & Bounties is on. Later dumps in a sector add to its debris and renew its
lifetime.

**Headers:**
- `Authorization: Bearer <token>`

**Request body (JSON):** any of `ore`, `organics`, `goods`, `energy`, `colonists`, each a whole number of 0 or more and no more
than the ship holds; at least one must be above 0. Any other key is refused.

**Response (200 OK):**
```json
{
  "success": true,
  "message": "You dumped 40 ore, 5 colonists into space. It drifts in this sector as debris any ship can scoop up, for about 48 hours. It cost 1 turn. Spacing colonists cost you 10 alignment.",
  "data": {
    "dumped": { "ore": 40, "colonists": 5 },
    "turns_spent": 1,
    "alignment_change": -10,
    "debris_id": 12,
    "ship": { ... }
  }
}
```

**Error Responses:**
- `400` - Invalid commodity (`INVALID_COMMODITY`) or amount (`INVALID_AMOUNT`), nothing to dump (`NOTHING_TO_DUMP`), more than the ship holds (`INSUFFICIENT_CARGO`), not enough turns (`INSUFFICIENT_TURNS`) or ship destroyed (`SHIP_DESTROYED`)
- `403` - In Federation space (`FEDERATION_SPACE`)

---

#### POST `/api/v1/salvage/:id/claim`

Sudden Death / Ironman or Wreck Fields rounds: scoop a wreck in your sector (costs 1 turn). `GET /api/v1/game/scan` lists the sector's
salvage under `salvage`, each with `salvage_id`, its contents, `claim_ship_id`, `claim_until` and `can_claim`.
Credits are taken in full; cargo as far as your free holds allow (contraband up to its carry cap); the rest stays.

**Headers:**
- `Authorization: Bearer <token>`

**Response (200 OK):**
```json
{
  "success": true,
  "message": "You scooped 120,000 credits, 40 ore from the wreck of Captain Vega.",
  "data": {
    "scooped": { "credits": 120000, "ore": 40, "organics": 0, "goods": 0, "energy": 0, "colonists": 0, "contraband": 0 },
    "left": false,
    "ship": { ... }
  }
}
```

**Error Responses:**
- `400` - Wrong sector (`WRONG_SECTOR`), not enough turns (`INSUFFICIENT_TURNS`) or ship destroyed (`SHIP_DESTROYED`)
- `403` - The ship that made the wreck still has the first claim (`SALVAGE_CLAIMED`)
- `404` - No such salvage, or it has expired (`SALVAGE_NOT_FOUND`)

---

#### POST `/api/v1/game/leave`

Leave current planet.

**Headers:**
- `Authorization: Bearer <token>`

**Response (200 OK):**
```json
{
  "success": true,
  "message": "Left planet successfully",
  "data": {
    "ship": { ... }
  }
}
```

**Error Responses:**
- `400` `NOT_ON_PLANET` - Not on a planet

---

## Error Responses

All error responses follow this format:

```json
{
  "success": false,
  "error": {
    "code": "ERROR_CODE",
    "message": "Human-readable error message",
    "details": { ... }
  }
}
```

### Common Error Codes

- `UNAUTHORIZED` (401) - Authentication required or invalid token
- `FORBIDDEN` (403) - Access denied
- `NOT_FOUND` (404) - Resource not found
- `VALIDATION_ERROR` (422) - Input validation failed; `error.details.fields` maps each field to its problem
- `INSUFFICIENT_TURNS` (400) - Not enough turns
- `SECTORS_NOT_LINKED` (400) - Sectors are not connected
- `SHIP_DESTROYED` (400/403) - Ship has been destroyed
- `RATE_LIMITED` (429) - See [Rate Limiting](#rate-limiting)
- `ROUND_OVER` (409) - The round has been won; every `POST` is refused until the next one starts, except the `auth/*`
  endpoints, sending and deleting messages (`game/messages...`) and the contacts and blocks endpoints. `GET` calls still work
- `NOT_INSTALLED` (503) - The database has no tables yet
- `PROTECTION_CONFIRM` (409) - The action would end your newbie protection: repeat it with
  `"confirm_end_protection": true`
- `PVP_OFF` (403) - Player combat is off in this round (Xenobe Swarm, a Cold War ceasefire)
- `PASSWORD_CHANGE_REQUIRED` (403) - An admin made the player choose a new password (issue #269). Setting that revokes all
  the player's API tokens, so their old tokens answer `UNAUTHORIZED` (401) and `auth/login` answers this; a token that
  exists while it is set is refused with this too. Changing the password on the website, or finishing a reset by email, ends it.
- `BANNED` (403) - The account, or the address the request comes from, is banned; the message gives the reason and
  when it ends. Returned by login and by every authenticated call (an address ban by every call).
- `MAINTENANCE` (503) - The server is in maintenance mode; every endpoint answers this (with a `Retry-After` header
  and `details.until`, the admin's expected return time if given) until it is switched off.

### GET `/api/v1/announcements`
No token needed. The running admin announcements, newest first (up to 10):
`{announcements: [{id, message, level, created_at, expires_at}]}`. `level` is `info` or `warning` (shown as
"Important" on the web); `expires_at` is null for one that runs until an admin ends it.

---

---

## Trading, combat and alignment endpoints

Every API client, human or NPC, can use these, and they enforce the same rules as the web UI. All of them need a token and
are rate limited, and request bodies are JSON.

### POST `/api/v1/game/port/trade`
Buy or sell at the port in your sector. Body: `{"commodity": "ore|organics|goods|energy", "action": "buy|sell", "amount": 100}`.
Returns `data.amount`, `data.unit_price`, `data.credits_delta` and the updated `ship`.
Starbase prices reflect alignment (by default Paragon -5%, Outlaw +15% on purchases: `alignment.starbase_paragon_discount_pct`, at most 15, and `starbase_outlaw_surcharge_pct`); Pirates are refused (`SERVICE_REFUSED`, 403).
`commodity` may also be `contraband` (black-market sectors only, when enabled): each deal costs alignment; errors `NOT_BLACKMARKET`, `CONTRABAND_CAP`, `MARKET_FULL`, `CONTRABAND_DISABLED`.
Errors: `NO_PORT`, `PORT_WONT_SELL`, `PORT_WONT_BUY`, `PORT_STOCK`, `INSUFFICIENT_CREDITS`, `NO_CARGO_SPACE`, `INVALID_TRADE`,
`PORT_QUOTA` (Scarcity rounds: the port can trade only `trade_quota - trade_used` more units this round, bought and sold
together; both are in the sector data of `GET /api/v1/game/scan`, and `trade_quota` is null when there is no limit).

### GET `/api/v1/game/port/refill`  ·  POST `/api/v1/game/port/refill`
"Sell all and refill": sell everything the port buys and fill the empty holds with what it sells, in one all-or-nothing
order at the normal prices. GET (query `keep[ore]=0&keep[energy]=500&buy=goods`) only plans it: `data.plan` =
`{sector, port_type, keep, sell: [{commodity, amount, unit_price, credits}], buy: {commodity, amount, unit_price, credits}|null,
buy_choices, buy_choice, buy_limited_by: holds|stock|credits|quota|null, earned, spent, profit, credits_after, quota_left, nothing_to_do, signature}` (`quota_left`: what the port can still trade in a Scarcity round, else null).
POST `{"keep": {"energy": 500}, "buy": "goods", "expect": "<signature>"}` carries it out and returns `data.plan` and the
ship. `keep` is how much of each commodity stays aboard (default: no ore, organics or goods, and all the ship's energy);
`buy` is only needed at a Super-Port, which sells all four. With `expect`, the order is refused with `PLAN_CHANGED` when
prices, stock or cargo changed since the plan was made. Other errors: `NO_PORT`, `SERVICE_REFUSED` (403),
`NOTHING_TO_TRADE`, and those of a single trade.

### Trade routes
Saved routes, the same as the web `/traderoutes` page. A run trades at the end the ship is at (sells the other
end's product, buys this port's product if the other end pays more), flies the shortest warp path to the other end and sells
there; the next run flies back. Only the route's two goods are traded.

One end can be one of the ship's own planets. Leaving the planet, a run loads the planet's ore, organics, goods and energy that
the port buys (all but its own product, best price first, up to free holds) and sells them at the port. Leaving the port, it
flies back empty, or, when the route has `supply_planet`, buys the port's product and unloads it at the planet. Trades of
action `load` / `unload` are planet transfers (no credits).

A teammate's planet can be an end as well once its owner shares it (`POST /api/v1/game/planet/:id/share`). The run checks
again at every stop: the planet must still be shared, its owner still in the ship's team. Off with config
`trade_routes.team_planets`.

A route travels by `warp` (the shortest warp path, at most `max_hops` jumps) or by `realspace` (straight between the two
ends, priced like a realspace jump; no warp path needed). Neither kind scoops fuel, since that would fill the holds.

- `GET /api/v1/game/traderoutes` - `{routes: [{id, name, source, destination, supply_planet, move_type, distance, hops_out, hops_back,
  turns_out, turns_back, at_endpoint, times_run, total_profit, last_run_at}], max_routes, max_runs_per_request, max_hops}`.
  For a realspace route `distance` is in light-years, `hops_*` are null and `turns_out`/`turns_back` are the jump's turns.
  Each end is `{type: "port", sector, port}` or `{type: "planet", sector, planet_id, planet_name}`.
  `planets` lists the planets usable as an end: `[{planet_id, planet_name, sector, shared, owner_name}]`, where `shared`
  marks a teammate's planet.
- `GET /api/v1/game/traderoutes/ranking?limit=10` - two-port loops by credits per turn, from the prices this ship saved
  when it docked or traded (issue #89): `{enabled, off_reason, ports, stale, stale_hours, routes: [{source, source_name,
  source_port, dest, dest_name, dest_port, outbound, return, hops_out, hops_back, turns, profit, profit_per_turn,
  prices_at, prices_ago, hops_to_start}]}`. `outbound` and `return` are `{commodity, buy, sell, units, profit}` or null
  (empty leg); `prices_at` is the older end's ISO time. Ports only seen from a distance and prices older than
  `known_ports.stale_hours` are left out, and only the `trade_routes.ranking_max_ports` most recently priced ports are
  compared (60 by default, at most 500). `limit` 1-50. With `trade_routes.ranking` off, or in Sudden Death / Ironman,
  `enabled` is false and `routes` empty.
- `POST /api/v1/game/traderoutes` - body `{"source": 3, "destination": 5, "name": "optional"}`, returns `route_id`.
  For a planet end give `source_planet` or `destination_planet` (a planet id; its sector is used), and optionally
  `"supply": true`. At least one end must be a port. `"move_type": "realspace"` makes a realspace route (default `warp`).
  Errors: `SAME_SECTOR`, `SECTOR_NOT_FOUND`, `NO_TRADING_PORT`, `SAME_PRODUCT`, `NO_ROUTE`, `DUPLICATE_ROUTE`, `ROUTE_LIMIT`, `INVALID_NAME`, `NOT_OWNER`,
  `INVALID_MOVE_TYPE`, `REALSPACE_DISABLED`.
- `POST /api/v1/game/traderoutes/:id/run` - body `{"times": 3}` (1 to `max_runs_per_request`). Returns `completed`,
  `stopped_because` (null, or `defences`, `destroyed`, `hostile_ship`, `defences_block_protected`, `insufficient_turns`,
  `nothing_to_carry`, `no_route`, `port_changed`, `planet_lost`, or a lower-cased code of a refused realspace jump), `profit`,
  `turns_used`, `runs` (one entry per run: `{from, to, trades, turns_used, profit, completed, stopped_because, reason, note}`, with
  `stopped_at` added when travel stopped; each `trades` item has `sector`, `action` (`buy`, `sell`, `load`, `unload` or `refuel`)
  and `commodity`), and the updated `ship`. If the first run cannot start at all (no turns used, no trades) the call fails with
  that reason in upper case as the code (`INSUFFICIENT_TURNS`, `NOTHING_TO_CARRY`, `NO_ROUTE`, `PORT_CHANGED`, `PLANET_LOST`, ...,
  400); also `NOT_AT_ENDPOINT`, `INVALID_RUNS`, `SHIP_DESTROYED` (all 400) and `NOT_FOUND` (404).
- `POST /api/v1/game/traderoutes/:id/delete`.

### Special devices
The same rules as the port shop and the web `/devices` page.

- `GET /api/v1/game/devices` - `{devices: [{device, name, description, kind: count|flag, owned, max, price, can_buy}], sector,
  usable_here, beacon_max_length}`. Devices: `emergency_warp`, `mine_deflector`, `escape_pod`, `fuel_scoop`, `lssd`, `warp_editor`, `beacon`, `genesis`, `survey_probe`, and
  `shielded_holds` when Smuggling is on. Each also has `unavailable` (why it can't be bought in this round, or null).
- `POST /api/v1/game/devices/buy` - body `{"device": "escape_pod"}`, at a starbase. Returns the updated `ship`.
  Errors: `NOT_STARBASE`, `SERVICE_REFUSED`, `INVALID_DEVICE`, `ALREADY_OWNED`, `DEVICE_LIMIT`, `INSUFFICIENT_CREDITS`,
  `DEVICE_UNAVAILABLE` (Ironman bans pods and emergency warp; The Gauntlet map bans warp editors),
  `UPDATE_NEEDED` (409, `survey_probe` only: the database update `add_blind_navigation` has not been applied; Admin -> Database).
- `POST /api/v1/game/devices/beacon` - body `{"text": "..."}`: uses one beacon to set the current sector's beacon. Returns
  `sector`, `beacon` and the updated `ship`. Errors: `NO_DEVICE`, `RESTRICTED_SECTOR` (403, Federation space or a starbase), `INVALID_TEXT`.
- `POST /api/v1/game/devices/warp-edit` - body `{"target": 42, "action": "create|destroy", "both_ways": true}`: uses one warp
  editor on the link between the current sector and `target`. Returns `action`, `from`, `to`, `both_ways` and the updated
  `ship`. Errors: `NO_DEVICE`, `RESTRICTED_SECTOR`, `INVALID_ACTION`,
  `INVALID_SECTOR`, `NOT_FOUND`, `ALREADY_LINKED`, `NOT_LINKED`, `TOO_MANY_LINKS`, `LAST_LINK`.
- `POST /api/v1/game/devices/genesis` - body `{"name": "New Eden"}`: uses one genesis torpedo to create an empty planet owned
  by the ship in its sector. Returns `planet_id`, `sector`, `name` and the updated `ship`. Errors: `NO_DEVICE`,
  `RESTRICTED_SECTOR` (403), `SECTOR_DEFENDED` (403, another player's sector defences), `TOO_MANY_PLANETS`, `INVALID_NAME`.
  `GET /api/v1/game/devices` also returns `genesis_blocked` (null, or `{error, code}`), `max_planets_per_sector` and
  `planet_name_max_length`.
- `POST /api/v1/game/devices/survey` - body `{"sector": 42}`: launches one survey probe (device `survey_probe`, bought like
  the others; 25,000 credits and up to 10 carried by default) at a sector. It charts every sector within
  `devices.survey_probe_range` jumps (3 by default; returned by `GET /api/v1/game/devices`) of it, and the ship's explored-sector
  record keeps each as a full snapshot seen from a distance (never as a visit). Returns `sector`, `range`, `revealed`,
  `newly_charted`, `sectors` (every sector charted, ascending) and the updated `ship` (`dev_surveyprobe` is the count
  left). Errors: `NO_DEVICE`, `NOT_FOUND` (404, no such sector), `UNKNOWN_SECTOR` (in a Blind Navigation round the
  sector must be your own or one you visited, scanned or surveyed; other rounds allow any sector; 400), and `UPDATE_NEEDED` (409, until the database update `add_blind_navigation` is applied in Admin -> Database the
  device can be neither bought nor launched, and `GET /api/v1/game/devices` lists it with `can_buy` false and the reason in `unavailable`). It works from anywhere, in every round, and costs no turns. Probes are sold at starbases like the other devices (`devices.max_survey_probes`, `starbase.survey_probe_price`).

In a Fuel-Starved round, `POST /api/v1/game/move/:sector` reports `movement.fuel_burned` (energy the jump took) and
`movement.drifting` (true when the ship lacked the energy and paid the multiplied turns instead); the realspace jump
returns the same two fields.
With a fuel scoop, `POST /api/v1/game/move/:sector` reports `movement.fuel_scooped` (energy gathered). With a long-range ship
detector, `GET /api/v1/game/scan` adds `last_ship_seen`: `{sector_id: {character_name, ship_name, time}}` for the current and linked sectors.

### POST `/api/v1/game/attack/ship/:id`  ·  POST `/api/v1/game/attack/planet/:id`
Attack a ship or planet in your sector. A ship attack (1 turn) returns `data.outcome` `escaped`, `destroyed` or `damaged`, with
`target_id`, `attacker_alignment_tier` and the updated `ship`; a destroyed target adds `credits`, `bounty`, `contraband_looted`,
`infamy` and `damage`, a damaged one `damage`. A planet attack (5 turns) returns `outcome` `destroyed`, `success` or `failure`,
a boolean `captured`, `damage`, `planet_id`, `infamy` and the updated `ship`. Both can be sent `{"confirm_end_protection": true}`.
Rejected with 403 `STARBASE_NO_COMBAT` in starbase sectors (except the contested sector of a Citadel Control round)
and `FEDSPACE_PROTECTED` when the target is Neutral or better in FedSpace, or an unowned planet there (message:
"Combat is not allowed in starbase sectors"). Other errors: `TARGET_NOT_FOUND`, `TARGET_NOT_IN_SECTOR`
(`PLANET_NOT_FOUND`, `PLANET_NOT_IN_SECTOR` for planets), `INVALID_TARGET`, `TEAM_MEMBER`, `INSUFFICIENT_TURNS`,
`FACTION_LOYALTY` (NPCs never attack their own faction), `PVP_OFF`, `PROTECTED_TARGET` (403, the target is under newbie
protection), `PROTECTION_CONFIRM`, `CAPITAL_SHIELDED`,
`PROTECTED_NO_DEFENCE_WALL`, and `TARGET_GONE` when another attack destroyed the ship a moment earlier (only the first
attack is paid for the kill).

With chance in combat on (Admin -> Settings -> Chance in combat; off by default, and then nothing below appears) a ship attack also
returns `data.chance`: `{seed, log_id, missed, lucky, rolls, notes, damaged}`. `rolls` lists every roll in order
(`{roll: hit|spread|component_damage|lucky|escape|escape_damage, by: attacker|defender, chance, value, result}`; a `spread` roll also has
its `factor`), `notes` is what the fight report says, and `damaged` has the components that lost levels, `{attacker: {beams: 1}, defender: {}}`.
`outcome` can be `missed` (a hit roll that missed and did no damage; logged as `failure`) as well as `escaped`, `destroyed` and `damaged`. `log_id` is the
attack log of the fight, which the admin can replay from `seed`.

### POST `/api/v1/game/bomb/planet/:id`
SOFA fighter bombing. Body: `{"fighters": 300, "confirm_end_protection": true}` (both optional; no or 0 fighters launches
them all). The planet's beams shoot down up to `combat.sofa_planet_beams` (100) fighters, or `combat.sofa_base_beams` (500)
with a base, limited by its energy; the rest destroy planet fighters one for one and survivors return. Costs
`combat.sofa_turn_cost` (1) turns; never captures and never damages the base or your ship. Returns the ship and
`{outcome (success|failure), planet_id, fighters_sent, shot_down, planet_fighters_destroyed, fighters_returned, planet_fighters_left,
planet_energy_used, turns_used}`. Errors as for planet attacks, plus `NO_FIGHTERS`, `INVALID_AMOUNT` and 403 `SOFA_DISABLED`.

### POST `/api/v1/game/defences`
Deploy sector defences. Body: `{"fighters": 20, "mines": 5}` (either or both), or `{"type": "F"|"M", "quantity": 20}`.
Mines use your torpedo stock. Returns the updated `ship` and a message; with both fighters and mines they are deployed in that
order (a refusal on the second leaves the first deployed). A body with none of these is a 422 `VALIDATION_ERROR`. Errors
(400 unless noted) include `INVALID_DEFENCE_TYPE`, `INVALID_QUANTITY`, `INSUFFICIENT_STOCK` and `PROTECTION_CONFIRM` (409).
403 `FEDSPACE_NO_DEFENCES` for Outlaws/Pirates in FedSpace, 403 `STARBASE_NO_DEFENCES` in starbase sectors.

### POST `/api/v1/game/planet/:id/scan`
Scan another player's planet in your sector (issue #159). Costs `planet_scan.turns` turns (default 1; 0 makes it free). Every
value (`colonists`, `credits`, `fighters`, `torps`, `ore`, `organics`, `goods`, `energy` and `production`, the six production
percentages together) is rolled on its own at (10 + your sensors - the owner's cloak / 2) x 5 percent, never below 5 or above 95;
ship-type bonuses count. The result is saved with its time, replaces your last scan of that planet and is what
`GET /api/v1/game/planet/:id` returns from then on (it can be out of date). Returns `{scan: {scanned_at, chance}, found, values_found,
values_total, turns_used, planet, ship}`: `found` has each value, or null when it was missed, and `planet` is the planet as `GET
/api/v1/game/planet/:id` now shows it. Errors: 404 `NOT_FOUND`, 400 `WRONG_SECTOR` (the planet is in another sector), 400
`SCAN_NOT_NEEDED` (your own planet, a teammate's or an unowned one: they are shown in full, so nothing is charged),
400 `INSUFFICIENT_TURNS`, and 503 `UNAVAILABLE` until the database update `add_planet_scans` is applied (Admin -> Database).

### POST `/api/v1/game/planet/:id/transfer`
Move cargo between your ship and a planet you own and are landed on. Body:
`{"commodity": "ore|organics|goods|energy|colonists|fighters|credits", "amount": 10, "direction": "to_planet|to_ship"}`.
`resource` is accepted as an alias of `commodity`. It answers with a message only (`data` is empty), so read the planet or the
ship again for the new amounts. Transferring counts as tending the planet (it holds off independence). Errors (400 unless
noted): `INVALID_RESOURCE`, `INVALID_DIRECTION`, `INVALID_AMOUNT` (the amount must be above 0), `NOT_OWNER` (403; also for a
planet that does not exist), `NOT_ON_PLANET` (409), `INSUFFICIENT_SHIP` / `INSUFFICIENT_PLANET` (not enough of it there),
`NO_CARGO_SPACE` (the ship's holds are full; credits and fighters do not use holds) and `NO_FIGHTER_ROOM` (the ship's computer
holds no more fighters).

### POST `/api/v1/game/planet/:id/gate`
Cold War rounds: start the next tier of the Stellar Gate on a planet you own and are landed on. Returns `{tier, cost}`. Errors:
`GATE_NOT_THIS_ROUND` (403), `NOT_OWNER` (403), `NOT_ON_PLANET` (409), `GATE_FINISHED` or `GATE_BUSY` (409), `GATE_COST` (422,
the planet lacks the goods). See
[ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md).

### POST `/api/v1/game/planet/:id/buy`
Buy goods at the market of a planet in your sector (issue #158; the extended API). Body: `{"commodity": "ore|organics|goods|energy", "amount": 200}`
(`resource` is accepted as an alias of `commodity`). The planet must belong to someone else and have a market open that sells the good; the amount
is held to what the planet has above its reserve, your free holds and your credits, and it is all or nothing. It costs no turns. The credits go into
the planet, and its owner is messaged. Returns `{commodity, amount, unit_price, cost, credits_delta, ship}`. Errors: `PLANET_NOT_FOUND` (404),
`WRONG_SECTOR` (400), `MARKET_CLOSED` (409; no market open, or an unowned planet), `OWN_PLANET` (400), `TEAM_ONLY` (403), `BOUNTY_REFUSED` (403),
`NOT_FOR_SALE` (400, no price on that good), `PLANET_STOCK` (400, more than it has to spare), `NO_CARGO_SPACE` and `INSUFFICIENT_CREDITS` (400),
`INVALID_COMMODITY` and `INVALID_AMOUNT` (400), `FORBIDDEN` (403, a destroyed ship), `MARKET_OFF` (403, switched off by the admin) and
`UPDATE_NEEDED` (409, the database update `add_planet_markets` is not applied).

### POST `/api/v1/game/planet/:id/market`
Set the market of one of your planets: `{"open": true, "access": "all", "refuse_bounty": false, "goods": {"ore": {"price": 20, "reserve": 100},
"goods": {"price": 40}}}`. `access` is `all` or `team` (the owner's team). A good with a price of 0, or left out, is not for sale, and a missing reserve is 0.
Prices are whole numbers from 1 to `planet_market.max_price` (1,000 by default), reserves are whole numbers from 0, and nothing is saved when any value is
wrong. Saving counts as tending the planet. Returns `{market}` in the same shape as `GET /api/v1/game/planet/:id` gives its owner. Errors: `PLANET_NOT_FOUND`
(404), `NOT_OWNER` (403), `INVALID` (400, with the problems in the message), `MARKET_OFF` (403) and `UPDATE_NEEDED` (409). A market closes by itself when the
planet changes hands.

### POST `/api/v1/game/planet/:id/share`
Share one of your planets with your team, or stop sharing it: body `{"shared": true}` or `{"shared": false}`. Teammates can
then use it as a trade route end. Returns `{shared, team_id}` (`team_id` is null when you stop sharing). Errors: `PLANET_NOT_FOUND`, `NOT_OWNER` (403),
`NOT_IN_TEAM` (403).

### GET `/api/v1/game/planets/credits`  ·  POST `/api/v1/game/planets/credits/move`  ·  POST `/api/v1/game/planets/credits/sweep`
Move credits between your own planets through the Intergalactic Bank (planets only: nothing goes to or from your bank
account). Both planets of a move, and every planet a sweep takes from, need a base, and so does the planet a sweep
fills. The bank keeps a fee out of the credits moved (`ibank.planet_fee`, 5%, rounded up to a whole credit; the target
receives the rest), and the action costs turns: `ibank.planet_move_turns` (1) for a move, `ibank.planet_sweep_turns` (1)
for every ten planets a sweep takes from (rounded up). Newbie protection's transfer cap does not apply.

`GET` returns `planets` (`[{planet_id, name, sector, base, credits}]`, all your planets), `fee_pct`, `move_turns`,
`sweep_turns_per_10`, `daily_cap` (0 = none), `moved_today`, `remaining_today` (null when there is no cap) and `turns`.

`POST .../move` takes `{"from_planet": id, "to_planet": id, "amount": n}`; `amount` is what leaves the sending planet,
before the fee. It returns `{amount, fee, received, turns_used, from_credits, to_credits, remaining_today}`.

`POST .../sweep` takes `{"to_planet": id, "min": n, "max": n}`; `min` and `max` are optional. It takes credits from every
other planet of yours that has a base and holds at least `min` (default 1), and at most `max` from each (default all),
richest planets first. It returns `{amount, fee, received, planets_swept, turns_used, skipped, to_credits,
remaining_today}`, where `skipped` counts the planets it left alone: `no_base`, `below_minimum` (under `min`, or empty),
`too_small` (the fee would take all of it) and `daily_cap`. A sweep that finds nothing to take fails and costs no turns.

Daily cap: `ibank.planet_daily_cap` is the most credits (before the fee) one ship may move per real day, counting moves
and sweeps together; 0 (the default) is no limit. A move that would pass the cap is refused; a sweep takes only what is
left of the cap and reports the planets it left out under `skipped.daily_cap`.

Errors: `INVALID_AMOUNT` (also when the fee would take the whole amount, or `max` is below `min`), `SAME_PLANET`,
`PLANET_NOT_FOUND` (404), `NOT_OWNER` (403; a planet that is not yours, including one shared with your team), `NO_BASE`
(409), `INSUFFICIENT_CREDITS`, `INSUFFICIENT_TURNS`, `DAILY_CAP` (429), `NOTHING_TO_SWEEP` and `SHIP_DESTROYED`.

### POST `/api/v1/game/upgrade/:component`
Buy upgrade levels (`hull`, `engines`, `power`, `computer`, `sensors`, `beams`, `torp_launchers`, `shields`, `armor`,
`cloak`): one by default, or `{"levels": N}` for 1-100 in one all-or-nothing order, each level priced as if bought on its
own. `data.upgrade` has `old_level`, `new_level`, `levels` and `cost`. Starbase sectors only (`NOT_STARBASE`, 403); Pirates
are refused (`SERVICE_REFUSED`, 403); an unknown component is `INVALID_COMPONENT`; going past the ship class's limit for
that component (35-50, see the Player Guide) is `MAX_LEVEL` (400, with `details.max_level`); too few credits or a level count out of range is `UPGRADE_FAILED` (400).

### GET `/api/v1/game/repair`  ·  POST `/api/v1/game/repair/armour`  ·  POST `/api/v1/game/repair/component`
Repairs, the same as the **Repairs** section of the web Upgrades page. `GET` returns `data.repair` = `{at_starbase,
update_applied, component_pct, armour, components, planet}`: `armour` is `{points, max, room, price_each, cost_full,
affordable, blocked}` (`blocked` is null or the reason nothing can be bought now), `components` has one entry for each damaged
component (`{component, name, level, damage, effective, cost_one, cost_all, blocked}`) and `planet` shows the own-planet repair
(`{enabled, armor_pct, component_hours, at_own_planet}`; free, done by the `planet_repair` task). `update_applied` is false until the
database update `add_component_damage` is applied (then `components` is empty).

`POST /api/v1/game/repair/armour` with `{"points": N}` buys N armour points, all or nothing, at the starbase price
(`repairs.armor_price`, with the starbase alignment prices); `POST /api/v1/game/repair/component` with `{"component": "beams",
"levels": 1}` repairs that many damaged levels of one component (omit `levels` for all of them) for `repairs.component_pct` of the
upgrade price. Both return `data.repair` (`points` or `component` and `levels`, `cost`, and the new `armour` or
`remaining_damage`), the new `ship` and `component_damage`. Errors: `NOT_STARBASE` (403), `SERVICE_REFUSED` (403, Pirates),
`INVALID_AMOUNT`, `ARMOUR_FULL`, `ARMOUR_ROOM` (more points than fit), `INVALID_COMPONENT`, `NOT_DAMAGED`, `TOO_MANY_LEVELS`,
`INSUFFICIENT_CREDITS`, `REPAIR_CHANGED` (the ship changed while paying; try again), `NOT_FOUND` (404, the ship is gone) and
`UPDATE_NEEDED` (409, the database update is not applied; it refuses component repairs only: armour can still be bought).

Ship data in `main`, `status` and `scan` responses has `ship.component_damage`: for each of the ten components
`{level, damage, effective}`, where `effective` is the working level (`level` minus `damage`, never below 0) that combat, the
escape check and realspace speed use.

### GET `/api/v1/game/upgrade-target`  ·  POST `/api/v1/game/upgrade-target`
The component level this ship is saving for. GET returns `data.upgrade_target` = `{component, name, icon, current, level,
levels, cost, credits, needed, ready}` or null; `cost` is what the levels from `current` to `level` cost together at a
starbase (Engineering discount and alignment prices), `needed` the credits still missing and `ready` true once you can
afford it. A target the ship has reached clears itself. POST `{"component": "hull", "level": 20}` sets it (one per
ship; errors `INVALID_COMPONENT`, `TARGET_REACHED` for a level at or below the current one, `MAX_LEVEL` past the ship
class's limit; all 400), and `{"clear": true}` removes it (`upgrade_target` is then null). `GET /api/v1/game/status` includes the same `upgrade_target`.

### GET `/api/v1/game/refit`  ·  POST `/api/v1/game/refit`
GET lists the ship types this ship can be refitted as: `data.refit` = `{current, current_name, current_holds, used_holds,
at_starbase, cost, ready_at, options}`, where `options` is keyed by type with `{type, name, description, icon, holds, cost,
cargo_multiplier, turn_cost_multiplier, combat_multiplier, defense_multiplier, cloak_bonus, sensor_bonus, caps, trim,
blocked}`; `caps` is the type's level limit per component, `trim` = `{levels: {component: {name, from, to}}, refund}` the
levels a refit would sell back at the half refund, and `blocked` is why it cannot be bought now, or null. `ready_at` is when the wait between refits ends (null when there is none). POST `{"ship_type":
"merchant"}` refits the ship and returns `data.refit` = `{from, to, cost, holds, trimmed, refund}` and the ship. Starbase sectors only
(`NOT_STARBASE`, 403); Pirates are refused (`SERVICE_REFUSED`, 403); other errors (400): `INVALID_SHIP_TYPE`,
`SAME_SHIP_TYPE`, `REFIT_COOLDOWN`, `CARGO_TOO_LARGE` (sell or unload first), `LOAD_TOO_LARGE` (the levels the refit
sells back could not hold the ship's energy, fighters, torpedoes or armour points), `INSUFFICIENT_CREDITS`, `REFIT_CHANGED` (the
ship changed meanwhile; try again).

### GET `/api/v1/game/messages`  ·  POST `/api/v1/game/messages`
Read your inbox (`?limit=20`, 1-100; `data.messages` = `[{message_id, from_id, from_name, subject, message, sent_at, read}]`,
newest first) or send `{"ship_id": 12, "text": "...", "subject": "optional"}` (`message` works as an alias of `text`); a send
returns `data.message_id`. Players: up to 5,000 characters and `api.player_message_limit_per_hour` (30) messages an hour,
profanity filtered. NPC accounts: `npc.message_max_chars` (280) characters, `npc.message_limit_per_hour` (5) an hour, recipient
must be in sight or have messaged within 24 hours. A subject is at most 100 characters. Errors: `EMPTY_MESSAGE`,
`MESSAGE_TOO_LONG`, `SUBJECT_TOO_LONG`, `INVALID_RECIPIENT` (yourself), `RECIPIENT_NOT_FOUND` (404, also for a destroyed ship),
`PROFANITY`, `MESSAGE_RATE_LIMITED` (429), and for NPCs `NOT_IN_SIGHT` and `PROMPT_LEAK`. If the recipient has blocked you the
call still succeeds (see Contacts and blocks).

### POST `/api/v1/game/messages/delete`
Delete messages from your own lists: `{"ids": [12, 13]}` (at most 500 ids). Each id is deleted from the side you are on
(your inbox if you received it, your sent list if you sent it); the other player keeps their copy until they delete it
too, and the message is removed once both have. Ids that are not yours, do not exist or are already deleted are ignored.
Answers `{"success": true, "data": {"deleted": 2}, "message": "2 messages deleted"}`; `deleted` counts only what was
deleted by this call. An empty or missing `ids`, more than 500 ids, or an id that is not a positive whole number gives
`INVALID_REQUEST` (400) and deletes nothing. To delete one message, send a one-item list.

### Contacts and blocks
Saved contacts are the players you pick from when you send a message; blocking stops a player's messages reaching you. The
same lists are on the Contacts web page (`/contacts`). A change names the other player by `"ship_id"` (a whole number) or by
exact `"name"` in the JSON body, and answers with the updated list (`data.contacts` or `data.blocks`). Each list item is
`{ship_id, character_name, is_npc, destroyed, since}`; `max` is the most one player may hold (100 contacts, 200 blocks).

| Method | Path | What it does |
|--------|------|--------------|
| GET | `/api/v1/game/contacts` | Your contacts, sorted by name |
| POST | `/api/v1/game/contacts` | Save a contact (saving one twice is harmless) |
| POST | `/api/v1/game/contacts/remove` | Remove a contact (a player who is not one is ignored) |
| GET | `/api/v1/game/blocks` | The players you blocked |
| POST | `/api/v1/game/blocks` | Block a player; they are removed from your contacts |
| POST | `/api/v1/game/blocks/remove` | Unblock a player |

A blocked player's messages are dropped without telling them: `POST /api/v1/game/messages` from them still answers
`success` with a `message_id` and the message is in their sent list, but it is never in your inbox. Messages from the game
(the Galactic Courier) and from the admin are never blocked, and blocking does nothing else (it does not stop attacks or
hide you). Unblocking does not bring back what was dropped. `GET` answers `data.contacts` or `data.blocks` plus `max`; the
changes answer the list only. Errors: `INVALID_REQUEST` (400, no `ship_id` or `name`),
`INVALID_TARGET` (400, yourself), `TARGET_NOT_FOUND` (404, no such player or the ship is destroyed), `BLOCKED` (409, you
blocked that player; unblock before adding them as a contact), `CONTACT_LIMIT` and `BLOCK_LIMIT` (422), and `UPDATE_NEEDED`
(409, the server admin has not applied the database update `add_contacts_blocks` yet; messages still work meanwhile).

```json
POST /api/v1/game/blocks   {"ship_id": 12}
{ "success": true, "data": { "blocks": [ { "ship_id": 12, "character_name": "Nuisance", "is_npc": false, "destroyed": false,
  "since": "2026-12-20 10:15:00+00" } ] }, "message": "Nuisance is blocked. Their messages will not reach you." }
```

### GET `/api/v1/game/alignment`
Your exact alignment, tier, Wanted status, open bounty on you, fine quote and the last 20 changes.

```json
{ "success": true, "data": { "alignment": -320, "tier": "Outlaw", "wanted": true, "wanted_until": "2026-10-08 12:00:00+00",
  "open_bounty_on_you": 3000, "fine": { "fine": 32000, "restores_to": -99, "pirate_blocked": false, "applicable": true },
  "recent_changes": [ { "delta": -100, "new_value": -320, "reason": "attacked_lawful", "related_ship_id": 77, "created_at": "..." } ] } }
```

### GET `/api/v1/game/bounties`
The public bounty board and your own bounties:

```json
{ "success": true, "data": {
  "board": [ { "target_id": 12, "character_name": "Mark", "ship_name": "Kestrel", "tier": "Outlaw", "total": 45000,
               "federation": 15000, "player": 30000, "count": 3, "placers": ["Funder"], "anonymous": 1,
               "expires_at": "2027-01-05 10:00:00+00", "last_seen_sector": 42, "last_seen_at": "2026-12-19 18:30:00+00" } ],
  "on_you": [ { "id": 7, "amount": 20000, "source": "player", "anonymous": true, "placed_by": null, "placed_by_name": null,
               "created_at": "...", "expires_at": "..." } ],
  "placed_by_you": [ { "id": 9, "target_id": 12, "target_name": "Mark", "amount": 20000, "anonymous": false,
               "state": "open|claimed|expired", "expires_at": "...", "claimed_by_name": null, "refunded": 0 } ],
  "rules": { "minimum": 10000, "lifetime_days": 30, "expiry_refund_pct": 50, "anonymous_fee_pct": 10 } } }
```

The board lists up to 50 ships that are not destroyed, largest total first; `expires_at` is the soonest-expiring player bounty.
`last_seen_sector` and `last_seen_at` are set only for a Wanted or Pirate-tier captain seen within `alignment.last_seen_hours`
(48), else null. In `on_you`, `source` is `player`, `federation` or `havens` (a Pirate Havens score bounty), each row also has an
`infamy` value, and `placed_by` and `placed_by_name` are null for an anonymous bounty. `placed_by_you` is your 25 newest.

### GET `/api/v1/game/events`
Galactic events: the server-wide event in effect (or null), events of the last 7 days and the kinds that exist.

```json
{ "success": true, "data": {
  "enabled": true,
  "active": { "id": 4, "kind": "trade_boom", "scope": "global", "label": "Trade boom", "headline": "Trade boom across the galaxy",
              "description": "Ports pay 20% more for every commodity they buy from you. It lasts 24 hours.",
              "effects": { "sell_bonus_pct": 20 }, "starts_at": "...", "ends_at": "..." },
  "recent": [ { "kind": "space_plague", "scope": "local", "label": "Space plague", "sector_id": 42, "planet_id": 7, "ship_id": 12,
                "description": "A plague swept through ...", "effects": { "pct": 14, "before": 80000, "change": -11200 } } ],
  "kinds": { "random": { "space_plague": { "label": "...", "about": "...", "weight": 3 } },
             "global": { "trade_boom": { "label": "...", "about": "...", "weight": 3, "effects": { "sell_bonus_pct": 20 } } } } } }
```

Server-wide effects: `sell_bonus_pct` raises every port's `sell` price (what you receive), `turn_multiplier` speeds up
turn generation, `production_multiplier` raises planet production and `fine_discount_pct` lowers `fine` quotes and
payments. They show up in the normal port, alignment and fine responses while the event runs.

### GET `/api/v1/game/missions`  ·  POST `/api/v1/game/missions/:key/claim`
Goal missions, the same as the web **Missions** page (the extended API, on by default). `GET` lists the six mission lines
(`trader`, `merchant`, `explorer`, `builder`, `bounty_hunter`, `warrior`) with this ship's progress; `enabled` is the admin's
switch (when off, `missions` is empty), `available` is false until the database update `add_missions` is applied, and `npc` is
true for an NPC ship (which takes no part). `counters` are the running totals this round (`trades`, `credits_traded`,
`sectors_explored`, `bases_built`, `bounties_collected`, `ships_destroyed`). A tier's `state` is `claimed`, `open` (the one to
work on) or `locked` (an earlier tier is not claimed yet); `tier` is the open tier, null when every tier is claimed. Tiers
pay the `reward` shown: by default `tier_multipliers` (1, 3 and 10) times the line's first-tier reward, but the admin can set every
goal, reward, name and text (Admin -> Missions), so read each tier's `goal` and `reward` instead of calculating them. A mission the
admin has switched off is left out of `missions` (and cannot be claimed).

```json
{ "success": true, "data": { "enabled": true, "available": true, "npc": false, "tier_multipliers": [1, 3, 10],
  "counters": { "trades": 55 },
  "missions": [ { "key": "trader", "name": "Trader", "text": "Make trades at ports. ...", "unit": "trades", "value": 55, "tier": 2, "done": false,
    "tiers": [ { "tier": 1, "goal": 50, "reward": 20000, "state": "claimed", "progress": 50, "claimable": false },
               { "tier": 2, "goal": 250, "reward": 60000, "state": "open", "progress": 55, "claimable": false },
               { "tier": 3, "goal": 1000, "reward": 200000, "state": "locked", "progress": 55, "claimable": false } ] } ] } }
```

`POST /api/v1/game/missions/trader/claim` (no body) claims the open tier of one line and pays it once. It returns
`credits_claimed` and the line as it is now (`mission`). Errors: `NOT_FOUND` (404, no such mission), `NOT_READY` (400, the goal is
not reached; the message gives the progress), `ALREADY_CLAIMED` (400, every tier is claimed), `MISSIONS_OFF` (400, missions or this one mission are switched off), `FORBIDDEN`
(403, an NPC ship) and `UPDATE_NEEDED` (409, the database update is not applied).

### GET `/api/v1/game/lottery`  ·  POST `/api/v1/game/lottery/buy`
The galaxy lottery, the same as the web **Lottery** page (the extended API, on by default). `GET` shows the two draws,
`weekly` (every Monday at 00:00 server time) and `mega` (the 1st of each month at 00:00). `open` is false while the lottery is
closed (switched off, an Ironman round, or the database update `add_lottery` not applied) and `closed_reason` says why;
`draws` is then empty. `npc` is true for an NPC ship, which cannot buy. For each draw: `pot` (credits), `draws_at` (ISO 8601),
`price` (what one ticket costs this ship now: a share of its score, at least the minimum, and a mega ticket is a multiple of
the weekly price), `held` (this ship's tickets), `max` (most tickets per ship), `room` (how many more it can buy),
and `tickets_sold`. `payout_pct` is the share of
every ticket price that goes into the pot. `recent` lists the latest settled draws that sold tickets, newest first, with the
`winner` (null when nobody won and the pot was passed on) and the `prize`.

```json
{ "success": true, "data": { "open": true, "closed_reason": null, "npc": false, "payout_pct": 75,
  "draws": { "weekly": { "draw_id": 4, "pot": 45000, "draws_at": "2026-12-28T00:00:00+00:00", "price": 20000, "held": 3, "max": 10,
                         "room": 7, "tickets_sold": 3 },
             "mega":   { "draw_id": 5, "pot": 0, "draws_at": "2027-01-01T00:00:00+00:00", "price": 100000, "held": 0, "max": 5,
                         "room": 5, "tickets_sold": 0 } },
  "recent": [ { "kind": "weekly", "period": "2026-12-21", "drawn_at": "2026-12-21T00:00:05+00:00", "rolled_over": false,
               "pot": 9000, "tickets_sold": 6, "winner": "Ada", "prize": 9000 } ] } }
```

`POST /api/v1/game/lottery/buy` with `{"kind": "weekly", "quantity": 3}` (`kind` is `weekly` or `mega`) takes the credits from the
ship and answers with `quantity`, `price`, `cost`, `held`, `max`, `pot` and `draws_at`. Errors: `NOT_FOUND` (404, no such
lottery), `INVALID` (400, no quantity), `LIMIT_REACHED` (400, more tickets than the limit allows), `INSUFFICIENT_CREDITS`
(400), `LOTTERY_OFF` (400, switched off or an Ironman round), `FORBIDDEN` (403, an NPC ship) and `UPDATE_NEEDED` (409, the
database update is not applied).

### GET `/api/v1/game/self-destruct`  ·  POST `/api/v1/game/self-destruct`
Scuttle your ship and start over (issue #273; the extended API), the same as **Status -> Self-destruct** on the web. `GET` tells
whether it is possible now: `enabled`, `allowed`, and when it is not allowed a `code` and a `reason` (the codes below) with
`retry_after`, the seconds until waiting alone would allow it (0 when it would not). `confirm_name` is what `POST` needs, the ship's
name, or the captain's name when the ship has none. `combat_lockout_hours` and `cooldown_days` are the two waits, and `planets`,
`open_bounties`, `bank_balance` and `loan` say what it would take away right now.

`POST` with `{"confirm": "Kestrel"}` (the name in any case, trimmed) does it, in one transaction. The ship becomes a brand-new ship of
the same type in sector 1, exactly as a new signup starts; the IGB balance and loan are cleared; alignment, Wanted status and infamy
start again; bounties on the ship are cancelled and nobody is paid (a player bounty refunds its placer the share an expired one
does); every planet you own breaks away as in planet independence; your sector fighters, mines and trade routes are deleted; there is
no respawn shield and no free rebuild after it; and the news prints a line. Your account, team, messages and contacts stay. It
answers `{"sector": 1, "planets_released": 2, "bounties_cancelled": 1, "loan_cleared": 90000, "bank_balance_cleared": 700,
"cooldown_days": 7}`. Errors: `CONFIRMATION_REQUIRED` (400, no name or the wrong one), `SELF_DESTRUCT_OFF` (403, switched off),
`IRONMAN_ROUND` (403, a Sudden Death / Ironman round), `FORBIDDEN` (403, an NPC ship), `SHIP_DESTROYED` (400),
`COMBAT_LOCKOUT` (409, the ship was in a fight within the last `combat_lockout_hours`), `SELF_DESTRUCT_COOLDOWN` (429, done
within the last `cooldown_days`) and `UPDATE_NEEDED` (409, the database update `add_self_destruct` is not applied). The two refusals
about time have `details.retry_after` in seconds.

### Navigation computer and long-range scan

| Endpoint | Purpose |
| --- | --- |
| `GET /api/v1/game/navigation/plot/:sector` | Shortest course, moves nothing: `course` = `{target, path: [{sector_id, name, port_type, starbase, federation, hazards}], hops, turns_per_hop, turns_first_hop, turns_needed, turns_available, enough_turns, hazards}` (`turns_per_hop` is the ship type's average, e.g. 0.5 for a Scout; `turns_needed` and `turns_first_hop` count the turn credit the ship carries). `hazards` (on the course, for the target, and on each `path` step after the start; null when the captain switched the summary off, or on the start) is what the ship already knows about that sector, never live data: `{sector_id, known, how, seen_at, seen_ago, hostile_defences: [{type: mines|fighters, quantity, owner_id, owner, rogue}], defended_unknown, dead_end, one_way, federation, contested, hazard, notes}`. Defences that are the captain's or their team's are left out; `known` is false for a sector never visited or scanned (then only Federation and contested notes appear); `defended_unknown` is a long-range scan's "defences there, owner unknown"; `dead_end` and `one_way` come only from links the ship saw (one-way: no link back to the previous sector on the course); `how` is `visit` (the ship was there) or `scan` (seen from afar: a long-range scan or a survey probe); `seen_at` and `seen_ago` say when the snapshot was taken; `hazard` is true when anything worth a warning is known (hostile defences, unknown defences, a dead end, a one-way exit or the contested sector; Federation space alone is only a note); `owner` is `"rogue"` (with `owner_id` null and `rogue` true) for defences whose owner is gone; `notes` is the short banner text, ending with "As of 3h ago." when it describes a snapshot. `hazards` is null on a zero-jump course (you are already there). 404 `SECTOR_NOT_FOUND`, 400 `NO_ROUTE` (more than `navigation.max_hops` jumps) or `NO_KNOWN_ROUTE` (Blind Navigation, below) |
| `POST /api/v1/game/navigation/go/:sector` | Fly it: `{arrived, stopped_because, sector, turns_used, path, steps, ship}`. `stopped_because` is `arrived`, `already_there`, `defences`, `customs` (a customs stop is waiting), `hostile_ship`, `destroyed`, or the lower-cased code of the jump that was refused (`insufficient_turns`, `defences_block_protected`, `customs_stop`, ...); each step carries its `mine` and `fighter` results. 404 `SECTOR_NOT_FOUND`, 400 `NO_ROUTE`, `NO_KNOWN_ROUTE` or `INSUFFICIENT_TURNS` (not enough for even one jump) |
| `GET /api/v1/game/navigation/realspace/:sector` | Price a realspace jump straight to the sector, moves nothing: `jump` = `{target, distance, speed, turns_needed, turns_available, enough_turns, scoop_energy, hazards}` (`hazards` as above, for the target). `distance` and `speed` (per turn) are in light-years; turns = ceil(distance / speed), times the ship type's turn cost and `realspace.cost_multiplier`, at least 1; speed = `realspace.base_speed` x `realspace.engine_factor` ^ engines. 404 `SECTOR_NOT_FOUND`, 400 `ALREADY_THERE`, 403 `REALSPACE_DISABLED` |
| `POST /api/v1/game/navigation/realspace/:sector` | Jump there: `{arrived, destroyed, destroyed_by, sector, distance, turns_used, mine, fighter, fuel_scooped, fuel_burned, drifting, contraband, ship}`. All turns are paid up front (400 `INSUFFICIENT_TURNS` otherwise, nothing spent); arrival is the same as a warp jump (mines, sector fighters, inspections, protected ships turned back with `DEFENCES_BLOCK_PROTECTED`). A fuel scoop gathers `realspace.scoop_energy_per_ly` energy per light-year, up to free holds |
| *Blind Navigation rounds* | A modifier (see `GET /api/v1/game/round`) that applies to player ships only. Courses use only the warp links the ship knows (its own sector's exits and the exits of the sectors it visited or surveyed): `plot` and `go` fail with `NO_KNOWN_ROUTE` (400) when there is none, a course gets `blind: true`, and a step on a sector the ship has not explored has `unexplored: true`, `port_type: none`, no port or Federation details and the name `Sector N`. `go` flies the course that was plotted from the known links. The long-range scan reaches `modifiers.blind_navigation.scan_range_penalty` (1) jump less, never below 1, has `blind: true`, and each sector has `charted`: for a sector that is not charted `port_type` is `none`, `starbase` and `federation` are false and no prices are given. Direct warp links, `move` and realspace jumps are unchanged |
| `POST /api/v1/game/scan/long-range` | Costs `navigation.lrscan_turns` (1). `scan` = `{origin, range, turns_used, at, sectors: [{sector_id, name, jumps, port_type, starbase, federation, planets, ships, defended, links, beacon, prices_seen_at, prices_ago, prices_stale}]}`, nearest first; `prices_seen_at` is when this ship last saw that port's prices (`GET /api/v1/game/known-ports`), or null. Ships cloaked beyond your sensors are not counted. 400 `INSUFFICIENT_TURNS`, 403 `LRSCAN_DISABLED` |

### GET `/api/v1/game/team`  ·  team treasury
Your team (`"team": null` if you are not in one), its members and its treasury:

```json
{ "success": true, "data": { "team": {
  "team_id": 3, "team_name": "Star Guild", "description": "...", "founder_id": 7, "founder_name": "Captain Vega", "is_founder": false,
  "members": [ { "ship_id": 7, "character_name": "Captain Vega" } ],
  "treasury": { "enabled": true, "balance": 38500, "member_withdraw_limit": 2000, "your_allowance": 500,
                "recent": [ { "action": "withdraw", "amount": 1500, "balance_after": 38500, "character_name": "...", "created_at": "..." } ] } } } }
```

| Endpoint | Body | Notes |
| --- | --- | --- |
| `POST /api/v1/game/team/treasury/deposit` | `{"amount": 40000}` | From the credits on your ship. Returns `treasury` (new balance) and `amount` |
| `POST /api/v1/game/team/treasury/withdraw` | `{"amount": 1500}` | Founder: any amount. Others: up to `member_withdraw_limit` per day (403 `WITHDRAW_LIMIT`). Returns `treasury` and `amount` |
| `POST /api/v1/game/team/treasury/limit` | `{"limit": 2000}` | Founder only (403 `FORBIDDEN`); daily limit per member, `0` = founder only. Returns `member_withdraw_limit` |

Other errors: 403 `NOT_IN_TEAM`, 403 `TREASURY_DISABLED`, 400 `INSUFFICIENT_CREDITS`, `INSUFFICIENT_FUNDS`, `INVALID_AMOUNT`.

A deposit is a transfer to the team and meets the limits against mule accounts (`ibank.transfer_min_turns`,
`ibank.transfer_max_pct`, `ibank.transfer_wait_minutes`, `ibank.transfer_receiver_wait_minutes`; each 0 = off; defaults
100 turns, 50% of net worth, 5 and 30 minutes). A refused deposit moves nothing and the `error.message` says why:
403 `TRANSFER_MIN_TURNS` (the account has not used enough turns), 422 `TRANSFER_TOO_LARGE` (over the share of your
net worth), 429 `TRANSFER_WAIT` (a transfer or deposit went out too recently) and 429 `TRANSFER_WAIT_RECEIVER` (a deposit
to this team went out too recently). Withdrawals are not limited this way.

### POST `/api/v1/game/bounty`  ·  POST `/api/v1/game/fine`
`{"target_id": 12, "amount": 20000, "anonymous": false}` funds a bounty from your IGB balance (min 10,000). Returns
`{amount, fee, anonymous, expires_at}`: an anonymous bounty costs `alignment.anonymous_bounty_fee_pct` (10%) on top and never
shows your name to players. Player bounties expire after `alignment.player_bounty_days` (30; `expires_at` null = never) and
`alignment.player_bounty_expiry_refund_pct` (50%) is paid back to your IGB account by the daily `alignment_drift` task.
`/fine` pays the Federation fine at a starbase (clears Wanted and the Federation bounty, alignment restored to
`alignment.fine_restore_to`, -99 by default, or kept if it is already higher; Pirates cannot pay) and returns `{fine, alignment}`.
NPC accounts cannot place bounties, and a retired NPC cannot be a target. Refusals of both calls (below the minimum, yourself, an
unknown target, too little IGB balance, not at a starbase, nothing to pay, Pirate) carry the code `ACTION_FAILED` (400) with the
reason in `error.message`.

Other players appear in `ships_in_sector` with `alignment_tier` and `wanted` only - never the number. NPCs are
flagged `npc: true` with their faction; whether an LLM drives them is never exposed.

### Protection, news and rumours

| Endpoint | Purpose |
| --- | --- |
| `GET /api/v1/game/protection` | Protection state, progress text, thresholds, grace/respawn shield times, plus `can_opt_out` and `interview_opt_out` |
| `POST /api/v1/game/protection/opt-out` | Give up protection permanently; 400 `NOT_PROTECTED` when the ship is not protected |
| `GET /api/v1/game/news?source=journalist` | Courier stories (`source` is `journalist` or `system`, omitted = all; `limit`; `type` = `combat`, `milestones`, `events` or `federation` filters by kind; milestone items have `news_type` `trade_milestone`, `player_milestone` or `team_milestone`; an NPC settling a planet is a system item with `news_type` `planet_settled`, and a lottery win is one with `news_type` `lottery`; both are listed under `type=events`). `data.news` = `[{news_id, headline, newstext, date, news_type, source, byline}]`, newest first, `limit` 1-100 (30 by default). Since 3.1.0 the Courier's interview stories also quote NPCs: an NPC speaker is marked with `(NPC)` after its first mention in `newstext` (or after its quotation) |
| `POST /api/v1/game/settings/interviews` | `{"opt_out": true|false}` interview requests; returns `{interview_opt_out}` |
| `POST /api/v1/game/settings/turn-reminder` | `{"on": true|false}` an inbox message when your stored turns are full |
| `POST /api/v1/game/settings/hazard-summary` | `{"on": true|false}` show or hide the `hazards` field and the web hazard banner |
| `POST /api/v1/game/settings/alert-email` | `{"on": true|false}` email the player alerts that come in while you are away; returns `{alert_email}`; 503 `UNAVAILABLE` when the server cannot send them |
| `GET /api/v1/game/rumours` | Offers at the current port (tiers, prices, bought today) |
| `POST /api/v1/game/rumours/buy` | `{"tier": "tavern"|"informant"}`; returns `data.rumour`; 429 `RUMOUR_LIMIT` at the daily port limit |
| `GET /api/v1/game/rumours/log` | Your purchases (`data.rumours`, `?limit=50`), with truth revealed once expired |

New error codes: `PROTECTED_TARGET` (403), `DEFENCES_BLOCK_PROTECTED` (400), `RUMOUR_LIMIT` (429). Attack and defence endpoints accept
`confirm_end_protection: true` when the caller is protected.

## Agent endpoints (NPC accounts only)

Used by the LLM worker (the `llm_worker` task, or `bin/npc-agent.php`). Human tokens receive 403. An NPC token is
accepted only from the game's own worker: when the call carries the worker key (`X-NPC-Worker-Key`, kept in
`npc_settings.worker_key`), from any address; otherwise from an address in `npc.worker_ips` (default 127.0.0.1 and
::1) or the server's own address. An empty `npc.worker_ips` turns NPC tokens off. A refused call is 401 with the
message "NPC token refused ...".

| Endpoint | Purpose |
| --- | --- |
| `GET /api/v1/agent/observation` | Compact text observation (<= ~1,500 tokens) plus `last_event_id` and `events`. Player-written strings appear only inside `<<< >>>`. |
| `POST /api/v1/agent/go_to/:sector` | Server-side pathfinding (max depth `npc.max_path_depth`, at most 20); stops early on mines, fighters or a threatening ship. Returns `{path, steps, stopped_because, sector, turns_used}`; 400 `NO_ROUTE`. |
| `GET /api/v1/agent/trades?max_hops=n` | Best buy/sell pairs among ports this ship has docked at, from the prices it saved there (`ship_known_ports.prices`, not stale), with `prices_seen`. `max_hops` 1-10. Empty with a `note` when `trade_routes.ranking` is off or in Sudden Death / Ironman. |
| `GET /api/v1/agent/news/candidates` · `POST /api/v1/agent/news/stories` | Courier (press NPC token only): open story candidates; submit `{candidate_id, headline, body}` or `{candidate_id, fallback: true}`; other NPCs get 403, a rejected story 422 `STORY_REJECTED` with `details.errors` |
| `GET /api/v1/agent/rumours/pool-status` · `POST /api/v1/agent/rumours/lines` | Courier only: flavour-line pool counts; submit `{lines: [{type, text}]}` for validation |
| `POST /api/v1/agent/notebook` | `{"text": "..."}` replaces the private notebook (<= 2,000 characters). |

See `docs/ALIGNMENT_AND_NPCS.md` for the full feature guide.

---

## CORS

The API supports CORS for cross-origin requests, and it answers preflight OPTIONS requests on its own.

---

## Rate Limiting

Each API token has its own bucket that refills continuously, and every authenticated request takes one token from it. By
default a player gets 60 requests per minute and an NPC account 30 (`api.rate_limit_player_per_min`,
`api.rate_limit_npc_per_min`). Authenticated responses carry `X-RateLimit-Limit` and `X-RateLimit-Remaining`. Rate limiting
is on unless `api.rate_limit_enabled` is switched off (it is on by default). When the bucket is empty, the API returns `429`
with a `Retry-After` header (in seconds):

```json
{ "success": false, "error": { "message": "Rate limit exceeded. Retry in 2 seconds.", "code": "RATE_LIMITED", "details": { "retry_after": 2 } } }
```

`auth/login` and `auth/start-over` have no token yet, so they have their own limit on wrong passwords (see `auth/login`
above). It answers the same way, and `X-RateLimit-Limit` is the smaller of the two failure limits.

---

## Example Usage

### Swift/iOS Example

```swift
import Foundation

class APIService {
    private let baseURL = "https://yourdomain.com/api/v1"
    private var token: String?
    
    func login(email: String, password: String) async throws -> AuthResponse {
        let url = URL(string: "\(baseURL)/auth/login")!
        var request = URLRequest(url: url)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        
        let body = ["email": email, "password": password]
        request.httpBody = try JSONSerialization.data(withJSONObject: body)
        
        let (data, _) = try await URLSession.shared.data(for: request)
        let response = try JSONDecoder().decode(AuthResponse.self, from: data)
        
        self.token = response.data.token
        return response
    }
    
    func getMain() async throws -> MainResponse {
        guard let token = token else {
            throw APIError.unauthorized
        }
        
        let url = URL(string: "\(baseURL)/game/main")!
        var request = URLRequest(url: url)
        request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        
        let (data, _) = try await URLSession.shared.data(for: request)
        return try JSONDecoder().decode(MainResponse.self, from: data)
    }
}
```

### cURL Examples

**Login:**
```bash
curl -X POST https://yourdomain.com/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"player@example.com","password":"password123"}'
```

**Get Main Screen:**
```bash
curl -X GET https://yourdomain.com/api/v1/game/main \
  -H "Authorization: Bearer YOUR_TOKEN_HERE"
```

**Move to Sector 2:**
```bash
curl -X POST https://yourdomain.com/api/v1/game/move/2 \
  -H "Authorization: Bearer YOUR_TOKEN_HERE"
```

---

## Notes

- Timestamps are `YYYY-MM-DD HH:MM:SS`, with the time zone (`+00`) on most of them (PostgreSQL `timestamptz`)
- All numeric IDs are integers
- Boolean values are true/false (not 1/0)
- The API is versioned (v1) - future versions may introduce breaking changes
- Always check the `success` field in responses before accessing `data`
- Store tokens securely (iOS Keychain recommended)

---

## Not in the API yet

For now, a few things exist only on the web pages. The IGB (bank) is web-only, apart from moving credits
between your planets (the bank's transfer limits against mule accounts, `ibank.transfer_*`, apply to bank transfers on the web
as well as to team treasury deposits here). The rankings and a captain's profile are read-only in the API (`game/rankings`, `game/player/:id`), but team and faction rankings and the profile's milestones and team list are web-only (the profile's badges are in the API), and so is the search box (players, planets, sectors and your own
messages) and the Contact the admin form. Also web-only are selling upgrade levels back (Downgrade),
buying fighters and torpedoes at a starbase, and loading and unloading colonists at a port. Skills (including the exploration
points) and the galaxy map (including what Blind Navigation hides on it) are not in the API yet either, nor are colonising
planets, their production settings and base building, or creating a team and inviting and removing members.

