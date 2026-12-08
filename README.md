Each port type sells its own product and buys the other three, so energy can be sold at ore, organics and goods ports:
- Ore ports: sell ore; buy organics, goods, energy
- Organics ports: sell organics; buy ore, goods, energy
- Goods ports: sell goods; buy ore, organics, energy
- Energy ports: sell energy; buy ore, organics, goods

# BlackNova Traders - Modern PHP Edition

A complete rewrite of BlackNova Traders using modern PHP 8.1+, PostgreSQL, and minimal dependencies.

## What's New in This Version

This is a ground-up rewrite of the classic BlackNova Traders game with modern technologies:

### Modern PHP Features
- **PHP 8.1+** with strict types and modern syntax
- **PSR-4 autoloading** with namespaces
- **Type declarations** throughout the codebase
- **No dependencies** - uses only built-in PHP features (PDO)

### Security Improvements
- **Password hashing** using `password_hash()` (bcrypt)
- **Prepared statements** for all database queries (SQL injection prevention)
- **CSRF protection** on all forms
- **XSS protection** with proper output escaping
- **Secure session handling** with regeneration
- **Security headers** (X-Frame-Options, X-Content-Type-Options, etc.)

### PostgreSQL Database
- **Native PostgreSQL** support with proper types
- **Foreign key constraints** for data integrity
- **Indexes** for performance
- **Transactions** where appropriate
- **Modern SQL** features (RETURNING, ON CONFLICT, etc.)

### Architecture
- **MVC-like structure** with separation of concerns
- **Clean routing** with RESTful URLs
- **Reusable components** (Database, Session, Router)
- **Modern views** with template inheritance

### Code Quality
- **No register_globals** workarounds
- **No SQL injection** vulnerabilities
- **No XSS** vulnerabilities
- **Proper error handling**
- **Clean, readable code**

## Requirements

- PHP 8.1 or higher with PDO and the `pdo_pgsql` PostgreSQL driver
- PostgreSQL 12 or higher
- Apache/Nginx web server

## Installation

### 1. Clone or Download

```bash
git clone <repository-url> blacknova
cd blacknova
```

### 2. Install the PHP Database Driver

There are no third-party PHP packages and Composer is not needed: classes load
through `src/autoload.php`.

On Debian/Ubuntu, install the PostgreSQL PHP extension with `sudo apt install php-pgsql`
(use the package matching your PHP version). Verify the CLI runtime with
`php -r 'var_export(PDO::getAvailableDrivers());'` — it must include `pgsql`.
Enable the extension for your web PHP runtime as well, and restart PHP-FPM or
Apache after changing its configuration. The PostgreSQL client alone does not
provide the PHP driver.

### 3. Configure Database

Copy the environment example file:

```bash
cp .env.example .env
```

Edit `.env` with your PostgreSQL credentials:

```env
DB_HOST=localhost
DB_PORT=5432
DB_NAME=blacknova
DB_USER=bnt
DB_PASS=your_secure_password
```

### 4. Create PostgreSQL Database

Create a PostgreSQL user and database:

```bash
sudo -u postgres psql
CREATE USER bnt WITH PASSWORD 'your_secure_password';
CREATE DATABASE blacknova OWNER bnt;
GRANT ALL PRIVILEGES ON DATABASE blacknova TO bnt;
\q
```

### 5. Initialize Database

Run the initialization script:

```bash
./scripts/init_db.sh
```

`database/schema.sql` is the complete schema for a **new** installation (including alignment, NPCs, contraband,
protection, the Courier and rumours): no migrations are needed. The files in `database/migrations/` are only for
upgrading an existing database, and a test (`SchemaTest`) fails if they ever add something the schema lacks.

Or manually:

```bash
psql -h localhost -U bnt -d blacknova -v ON_ERROR_STOP=1 --single-transaction -f database/schema.sql
```

If an older setup reported `fk_zone_owner` errors but printed “setup complete”,
repair that database without dropping existing game data:

```bash
psql -h localhost -U bnt -d blacknova -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/fix_database_setup.sql
```

Use your configured host, user, and database. Do not rerun the full schema on an
existing database; it includes index creation intended for a fresh installation.

For existing installations adding planetary economy and Galactic News, apply
`database/migrations/add_planet_economy_news.sql` with `psql -v ON_ERROR_STOP=1 --single-transaction`.
See [economy rules and upgrade instructions](docs/SCHEDULER.md#planet-economy-defaults).

#### No terminal on the server?

Both steps work from the browser. Create the (empty) database in your hosting control panel and set the `DB_*`
settings and `ADMIN_PASSWORD_HASH` (see [Change Admin Password](#change-admin-password)), then:

- **New install:** open `http://your-server/setup` (any page sends you there while the database is empty), enter the
  admin password and click **Install database schema**. It loads `database/schema.sql` in one transaction and signs
  you in as admin. The page refuses to run once the database has any table, so it cannot damage a running game.
  Next, create the universe in **Admin -> Universe -> Create universe** (step 6).
- **Upgrades:** after installing a new version, open **Admin -> Database** (the dashboard reminds you when
  migrations are pending). It lists every file in `database/migrations/` as applied or pending; **Apply** runs the
  pending ones in order, each in its own transaction, and shows the result. If one fails it is rolled back, the
  ones after it are not run, and the error is shown. A single file can also be applied on its own.

Applied migrations are recorded in the `schema_migrations` table. A server installed before that table existed
shows every migration as pending the first time: applying them all is safe, because every migration can be run
again without changing anything that is already there. `scripts/init_db.sh` and the setup page record all
migrations as applied, since `schema.sql` already contains them. New migrations must be re-runnable
(`IF NOT EXISTS`) and are added to the end of `Migrator::ORDER` in `src/Services/Migrator.php`, and to
`schema.sql` (`SchemaTest` checks both).

### 6. Create Universe

Generate sectors and planets:

```bash
php scripts/create_universe.php 1000 200
```

This creates 1000 sectors and 200 planets. Adjust as needed. Add `--layout=concentric_rings`, `--layout=the_gauntlet` or
`--layout=dead_end_tycoon` for another map (see [Map layouts](#map-layouts)); the default is the standard Random Web.
Add `--ironman` (or `--ironman=permadeath_spectator`, and `--cooldown-hours=N`) for the Sudden Death / Ironman
[modifier](#universe-modifiers). Add `--mode=blitz` (and `--round-hours=N`, `--set=KEY=VALUE`) for another
[game mode](#game-modes); the default is Standard.

**No terminal on the server?** Skip this step: once the web server is set up (step 7), sign in at `/admin/login`
and open **Admin -> Universe**. With no universe yet it offers a **Create universe** form (sectors and planets), which
does the same as the script, with a **Game mode**, a **Map layout** choice and the **Modifiers**. The admin dashboard reminds you while the universe is missing.

**Starting over.** The same page can reset an existing universe. You choose between a new map that keeps the
players (accounts, ships, credits, teams and news stay; every ship moves to sector 1; planets, sector defences and
trade routes go) and a new game that also deletes every player and NPC account. A reset needs the admin password
again and the word `RESET` typed to confirm. From a terminal, the same is
`php scripts/create_universe.php 1000 200 --reset=keep_players` (or `--reset=wipe_all`). Back up the database first.
Limits are in config `universe.*` and `game.sector_max`.

### 7. Configure Web Server

#### Apache

Point your virtual host to the `public` directory:

```apache
<VirtualHost *:80>
    ServerName blacknova.local
    DocumentRoot /path/to/blacknova/public

    <Directory /path/to/blacknova/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

Enable mod_rewrite:

```bash
sudo a2enmod rewrite
sudo systemctl restart apache2
```

#### Nginx

```nginx
server {
    listen 80;
    server_name blacknova.local;
    root /path/to/blacknova/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.1-fpm.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

### 8. Set Permissions

```bash
chmod -R 755 public
chmod -R 750 config
```

### 9. Visit Your Game

Open your browser and visit:
- http://localhost (or your configured domain)
- Register a new account
- Start playing!

## Alignment, NPCs and the LLM agent interface

Players have an **alignment** (Paragon .. Pirate) that decides FedSpace protection, starbase prices and whether
Federation police hunt them. The universe is populated by **NPC factions** (Federation Police, Merchant Guild,
Xenobe Raiders, Free Captains) that follow the same rules as players, and an optional **LLM worker** can drive
selected NPCs through the public API via OpenRouter. Everything is off the critical path: scripted behaviour is the
default and the fallback, and LLM control is disabled until you turn it on.

* Install: new databases already include it; existing ones apply `database/migrations/add_alignment_npcs.sql`. See **[docs/ALIGNMENT_AND_NPCS.md](docs/ALIGNMENT_AND_NPCS.md)**.
* API additions (trading, combat, messaging, alignment, rate limits, agent endpoints): see [docs/API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md).
* Tests: `php tests/run.php` (needs PostgreSQL client tools for the database tests); simulation: `php scripts/npc_simulate.php`.

## Password reset and outgoing email

Players who forget their password use **Forgot your password?** on the login page (or `POST /api/v1/auth/forgot-password` in the app).
The game emails a one-time link (valid 60 minutes; asking again cancels the earlier link; at most 3 emails an hour per account). The
answer never reveals whether an address has an account, and a successful reset also signs the account out of the app.

Email needs an SMTP server. Set these (PHP-FPM environment, `.env`, or `config/config.php`):

```
APP_URL=https://your-game.example.com      # used in emailed links - always set this in production
MAIL_DRIVER=smtp                           # smtp | mail (PHP mail()) | log (writes to MAIL_LOG_PATH) | none
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls                        # tls (STARTTLS) | ssl | none
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM=noreply@your-game.example.com
MAIL_FROM_NAME="BlackNova Traders"
```

Any transactional-email provider works (Amazon SES, Mailgun, Brevo, a mailbox on your own domain, ...); add the provider's SPF/DKIM
records for the sending domain so messages are not treated as spam. **Without email**, an administrator can open a player in the
admin panel (Players, Edit) and press **Create reset link**, then send the link to the player.

## Security Configuration

### Change Admin Password

Generate a hash (see below) and either set the `ADMIN_PASSWORD_HASH` environment variable or paste the hash into
`config/config.php`:

```php
'admin_password' => '$2y$10$...your generated hash...',
```

### Generate Strong Passwords

```bash
php -r "echo password_hash('your_password', PASSWORD_DEFAULT) . PHP_EOL;"
```

### Bans, announcements and maintenance mode

Three admin pages (Admin -> Bans, Announcements, Maintenance) for running a live server. Existing servers apply
`database/migrations/add_admin_tools.sql` first.

- **Bans**: ban a player (by name or ship id), an IP address or range (`203.0.113.0/24`), or both, for 1, 3, 7 or 30
  days or permanently, with a reason the player is shown. A banned player is signed out on their next page, cannot log
  in on the web or over the API, and their API tokens stop working; an IP ban shuts that network out of every game page,
  sign-up included. Bans can be lifted early, and past bans stay listed. A player's edit page links to the ban form
  with their sign-up address shown, and the player list marks banned players. NPCs are not banned (use the NPC pages).
- **Announcements**: a message shown at the top of every game page (the newest three, config
  `admin_tools.banner_limit`) for a set time or until ended, as a notice or, in red, as "Important"; it can also be
  posted to the news. Also served at `GET /api/v1/announcements`.
- **Maintenance mode**: every game page answers 503 with your message and an optional "expected back" time, and every
  API call fails with `MAINTENANCE`. Admin pages keep working, and a signed-in admin can still play to check the game.
  Scheduled tasks are paused until it is switched off.

Admin pages are never blocked by bans or maintenance mode.

### Server performance and backups

Two admin pages for keeping a live server healthy. Existing servers apply
`database/migrations/add_request_metrics.sql` first (Admin -> Database).

- **Performance** (Admin -> Performance): every page and API request is timed and added to an hourly total for its route
  (the router's pattern, e.g. `/admin/players/:id/edit`; `(none)` for a URL no route matched or a request stopped
  before routing). The page shows requests, average and slowest times, errors (HTTP 500+), slow requests (over
  `metrics.slow_ms`, 1,000 ms) and peak memory for the last hour, day and week; requests hour by hour for the last day;
  the slowest and busiest routes; each scheduled task's runs, failures and times over the last day and when cron last
  ran; PostgreSQL's size, connections, cache hits, transactions, deadlocks and largest tables; and PHP's version, memory,
  OPcache, the machine's load and free disk space. Totals and the scheduler's log are kept for `metrics.keep_days` (14;
  the `metrics_prune` task). `METRICS_ENABLED=false` stops the timing.
- **Backups** (Admin -> Backups, or `php scripts/backup.php`): the whole game database in one gzipped file, made by PHP
  (no `pg_dump` needed) inside one snapshot, so the game can keep running. Make one with an optional note, download,
  upload, delete, and **restore**: you type `RESTORE` to confirm, a backup of the game as it is now is made first, and
  the restore runs in one transaction (foreign keys are dropped, every table emptied and reloaded, sequences set and
  the keys put back, which checks the data), so a damaged or unsuitable backup changes nothing. A backup made before
  later migrations restores into the newer database; one made after migrations this server lacks is refused until they
  are applied. The maintenance switch stays as it is, and the scheduled tasks start again from the restore rather than
  catching up on the time since the backup. Backups live in `backup.dir` (`BACKUP_DIR`, default `storage/backups`,
  outside the web root; the web server must be able to write there). The scheduler's `backup` task makes one every
  `backup.auto_hours` (`BACKUP_AUTO_HOURS`, 24; 0 = off) and keeps the newest `backup.keep` (7) automatic ones; other
  backups are only deleted by hand. Copy them somewhere else too: a backup on the same disk does not survive the disk.

  ```bash
  php scripts/backup.php --note="before the reset"   # make a backup
  php scripts/backup.php --list                      # list them
  php scripts/backup.php --verify=NAME               # check one is whole and fits this database
  php scripts/backup.php --restore=NAME --yes        # replace the game with it (NAME may be a path to a file elsewhere)
  ```

## Directory Structure

```
blacknova/
├── config/              # Configuration files
│   └── config.php       # Main configuration
├── database/            # Database schemas
│   └── schema.sql       # PostgreSQL schema
├── public/              # Web root (point your web server here)
│   ├── index.php        # Application entry point
│   └── .htaccess        # Apache rewrite rules
├── bin/
│   ├── npc-agent.php    # LLM NPC worker (OpenRouter), run under systemd or cron
│   └── scheduler.php    # Runs the game's timed tasks from cron (every minute)
├── scripts/             # Utility scripts
│   ├── create_universe.php  # Universe generator
│   ├── npc_spawn.php    # Create NPC accounts and issue their API tokens
│   ├── npc_simulate.php # NPC simulation harness (7 game days on 1,000 sectors)
│   └── init_db.sh       # Database initialization
├── src/                 # Application source code
│   ├── Controllers/     # Request handlers
│   ├── Core/            # Core framework components
│   ├── Models/          # Database models
│   ├── Services/        # Shared rules: alignment, combat, movement, trade, NPCs, police
│   ├── NpcAgent/        # LLM worker (API client, OpenRouter client, tools, prompts)
│   ├── Views/           # HTML templates
│   └── autoload.php     # Class autoloader (no Composer needed)
└── README.md           # This file
```

## Key Features Implemented

### ✅ Completed Features

#### Core Systems
- User registration and authentication with bcrypt password hashing
- Session management with CSRF protection
- Secure database layer with prepared statements
- Modern responsive UI with template inheritance
- Score calculation and player statistics

#### Gameplay Features
- **Ship Types**: Four distinct ship classes with full gameplay integration
  - Scout, Merchant, Warship, and Balanced ship types
  - Type-specific cargo capacity, turn costs, combat effectiveness, and speed
  - Starting bonuses tailored to each ship class
  - Real-time multipliers applied to all gameplay systems
  - Ship type bonuses stack with skill system bonuses
  - Displayed prominently on status page with detailed stats
- **Character Skill System**: Progressive skill development
  - Four skill types: Trading, Combat, Engineering, Leadership
  - Earn skill points through gameplay activities
  - Allocate points to improve specific bonuses
  - Skills stack multiplicatively with ship type bonuses
  - Beautiful UI showing current bonuses and upgrade costs
- **Ship/Player Management**: Full ship status, equipment tracking, and character management
- **Sector Navigation**: Real-time movement through the universe with turn management
- **Navigation Computer**: Plot the shortest course to any sector with its turn cost, then fly it on autopilot (`/navigation`)
- **Realspace Navigation**: Jump straight to any sector, linked or not, for turns set by the distance and your engines
- **Long-Range Scan**: Look at every sector within a few jumps for ports, planets, ships and defences (`/scan/long-range`)
- **Port Trading**: Buy/sell commodities (ore, organics, goods, energy) with dynamic pricing
- **Trade Routes**: Save port-to-port or port-to-planet routes (your planets or ones a teammate shares) and run them several times per click (Routes in the menu)
- **Special Devices**: Escape pod, fuel scoop, long-range ship detector, warp editors, space beacons, genesis torpedoes, emergency warp and mine deflectors (bought at starbases, used under Devices)
- **Planet System**:
  - Planet viewing and scanning
  - Planet colonization with colonist management
  - Resource production (ore, organics, goods, energy, fighters, torpedoes)
  - Planetary base construction and management
  - Transfer and production allocation controls

#### Combat & Defense
- **Combat System**:
  - Ship-to-ship combat with beam/torpedo attacks
  - Planet attacks with base destruction and capture mechanics
  - SOFA fighter bombing to wear down a planet's fighters before attacking
  - Defense deployment (mines and fighters)
  - Defense vs defense combat in sectors
  - Combat results with damage calculation
- **Attack Logs**:
  - Comprehensive combat history tracking
  - View attacks made and received
  - Combat statistics and filtering

#### Social Features
- **Teams/Alliances**:
  - Team creation and management
  - Invitation system with accept/decline
  - Team messaging and communication
  - Team rankings and statistics
  - Team treasury with founder-set member withdrawal limits and a transaction log
  - Member management (kick, leave)
- **Player Messaging**:
  - Send/receive private messages between players
  - Inbox and sent message folders
  - Message read/unread tracking
  - Soft delete with trash functionality
  - Mark all as read feature

#### Economy & Progression
- **Intergalactic Bank (IGB)**:
  - Deposit and withdraw credits
  - Secure fund transfers between players
  - Loan system with configurable interest rates
  - Loan repayment tracking
  - Account balance management
- **Ship Upgrades**:
  - 10 upgradeable components (hull, engines, power, computer, sensors, beams, torpedo launchers, shields, armor, cloak)
  - Exponential cost scaling for balance
  - Upgrade and downgrade functionality
  - Component level tracking

#### Information & Rankings
- **Rankings System**:
  - Player rankings with 7 sort options (score, ships destroyed, planets, defenses, etc.)
  - Team rankings with aggregate statistics
  - Online/offline player detection
  - Efficiency calculations
  - Top 100 leaderboard with pagination
- **Player Info & Search**:
  - Comprehensive player profiles
  - Player search functionality
  - Team affiliation display
  - Combat statistics and achievements

#### Background Systems
- **Automatic Scheduler**: Background task automation on page loads, or from cron with `bin/scheduler.php` so a quiet galaxy keeps moving ([SCHEDULER.md](docs/SCHEDULER.md#running-from-cron))
  - Turn generation every 2 minutes
  - Port production cycles
  - Planet production cycles
  - IGB interest calculations
  - Ranking updates
  - News generation
  - Fighter degradation
  - Cleanup tasks
  - Runs automatically on page loads with interval-based execution

### 🚧 Features to Implement

The original game had additional features that could be added:

- Terraforming
- Tournament modes

## Feature Guide

### Getting Started

After registering and logging in, you'll start with a basic ship and limited resources. Your goal is to build your empire through trading, combat, and strategic alliances.

### Ship Types

Choose your ship class during registration to match your preferred playstyle. Each type has unique strengths and weaknesses:

**🚀 Scout - Fast & Efficient**
- **Best for**: Exploration, hit-and-run tactics, turn efficiency
- Cargo: 70% capacity (smaller holds)
- Turn Cost: 50% (moves cost half as much)
- Combat: 80% damage dealt
- Defense: 70% armor/shields
- Speed: 150% (fastest ship, better escape chance)
- Starting Resources: 2000 credits, 200 turns
- **Strategy**: Maximize movement and exploration. Use speed to avoid dangerous situations.

**🚢 Merchant - Trading Specialist**
- **Best for**: Trading, economic dominance, cargo hauling
- Cargo: 200% capacity (huge holds)
- Turn Cost: 120% (more expensive to move)
- Combat: 60% damage dealt
- Defense: 80% armor/shields
- Speed: 80% (slower movement)
- Starting Resources: 5000 credits, 100 turns, full cargo
- **Strategy**: Focus on trading runs. Avoid combat. Join a team for protection.

**⚔️ Warship - Combat Dominator**
- **Best for**: Combat, piracy, military operations
- Cargo: 60% capacity (limited holds)
- Turn Cost: 150% (expensive to operate)
- Combat: 150% damage dealt
- Defense: 140% armor/shields
- Speed: 90% (slightly slower)
- Starting Resources: 1000 credits, 150 turns, 10 torpedoes, 5 fighters
- **Strategy**: Hunt other players. Capture planets. Dominate through superior firepower.

**🛸 Balanced - All-Arounder**
- **Best for**: Flexible gameplay, learning the game, adaptation
- Cargo: 100% capacity
- Turn Cost: 100% (normal)
- Combat: 100% damage dealt
- Defense: 100% armor/shields
- Speed: 100% (normal)
- Starting Resources: 3000 credits, 150 turns, moderate cargo
- **Strategy**: Adapt to any situation. Switch between trading and combat as needed.

**Ship Type Impact** (Fully Integrated):
- **Cargo Capacity**: Directly affects maximum commodities you can carry in ports and storage
- **Turn Costs**: Movement between sectors costs different amounts based on ship type
- **Combat Damage**: All damage dealt is multiplied by your ship's combat multiplier
- **Defense**: All damage taken is reduced by your ship's defense multiplier
- **Speed/Escape**: Better speed improves your chance to escape from combat
- **Starting Resources**: Initial credits, turns, and cargo shape your early game strategy

**Bonus Stacking**:
Ship type bonuses stack multiplicatively with character skills:
- Scout with 50 combat skill: 80% × 150% = 120% total combat effectiveness
- Merchant with 50 trading skill: 200% cargo × (100% - 25% price bonus) = massive trading profit
- Warship with 100 combat skill: 150% × 200% = 300% total damage output!
- All bonuses apply in real-time to trading, movement, combat, and escape calculations

**Choosing Your Type**:
- **New Players**: Balanced or Merchant (safer, easier to learn, forgiving gameplay)
- **Aggressive Players**: Warship (combat-focused, dominate through firepower)
- **Experienced Players**: Scout (requires skill and strategy, very rewarding efficiency)
- **Economic Focus**: Merchant (trading powerhouse with massive cargo capacity)
- **Min-Maxers**: Any type + complementary skills = extreme specialization

### Character Skills & Progression

Develop your character's expertise through gameplay to gain permanent bonuses. Skills stack with ship type multipliers for powerful combinations.

**Skill Types**:

**📈 Trading Skill** (0-100)
- **Bonus**: 0.5% price improvement per level (max 50% at level 100)
- **Effect**: Better buy prices at ports, higher sell prices
- **How to Earn**: Trade at ports (1 point per 50,000 credits traded)
- **Best For**: Merchant ships, economic players

**⚔️ Combat Skill** (0-100)
- **Bonus**: 1% damage increase per level (max 100% at level 100)
- **Effect**: All combat damage doubled at max level
- **How to Earn**: Ship combat victories (3-5 points), planet captures (3 points)
- **Best For**: Warship ships, aggressive players
- **Stacking**: Warship (150%) × Combat 100 (200%) = 300% total damage!

**🔧 Engineering Skill** (0-100)
- **Bonus**: 0.4% upgrade cost reduction per level (max 40% at level 100)
- **Effect**: Ship upgrades cost significantly less
- **How to Earn**: Upgrade ship components (1 point per 5 upgrades)
- **Best For**: All players, especially those focusing on ship development

**👑 Leadership Skill** (0-100)
- **Bonus**: 0.25% general bonus per level (max 25% at level 100)
- **Effect**: Improves team coordination and efficiency
- **How to Earn**: Team activities, leadership actions
- **Best For**: Team leaders, alliance builders

**Skill Point Allocation**:
- Visit the Skills page from the main menu
- Spend earned skill points to increase any skill
- Cost increases with skill level: 1 point for levels 0-9, 2 points for 10-19, etc.
- Maximum level 100 in each skill
- Plan your build carefully - specialization vs versatility

**Skill Strategies**:
- **Pure Trader**: Max Trading skill with Merchant ship = massive profit margins
- **Ultimate Warrior**: Max Combat skill with Warship = devastating damage output
- **Efficient Builder**: Max Engineering skill = affordable rapid expansion
- **Balanced Build**: Spread points across skills for flexibility
- **Ship Synergy**: Match skills to your ship type for maximum effectiveness

### Trading & Economy

**Port Trading**: Visit ports to buy low and sell high. Each port specializes in different commodities:
- Ore ports: Buy ore cheap, sell goods/energy
- Organics ports: Buy organics cheap, sell ore/energy
- Goods ports: Buy goods cheap, sell ore/organics
- Energy ports: Buy energy cheap, sell other commodities

**Trade Routes**: Under Routes, save a route between two ports that sell different goods and run it up to 10 times per click.
Each run buys this port's product, flies to the other port and sells it; the next run carries the other product back.
Runs stop for sector defences, hostile ships, too few turns, or a load that would not make a profit.
One end can be one of your planets instead: from the planet a run loads its ore, organics, goods and energy that the port
buys (best price first) and sells them at the port; the way back is empty, or, with "supply the planet", carries the port's
product to unload at the planet.
A teammate's planet works as an end too once its owner shares it with the team ("Share with your team" on the planet's
management page). Sharing stops when the owner unshares it, either of you leaves the team, or the planet changes hands;
a route through it then stops with "planet lost". Admins can switch team planets off with `trade_routes.team_planets`.

**Navigation computer**: Enter a sector under "Plot a course" on the main page (or pick one on the galaxy map) and the
navigation computer shows the shortest warp route, every stop on it and the turns it costs your ship. "Engage autopilot"
flies it jump by jump; it drops out of warp early if mines or sector fighters hit you, a hostile ship is waiting on the way
or your turns run out. Courses are limited to `navigation.max_hops` (20) jumps.

**Realspace**: Every sector has a place in space, measured in light-years from sector 1 at the centre; the galaxy map
draws them there. Instead of following warp links you can jump straight to any sector: the navigation computer and the
galaxy map show the distance and the turns it costs (distance divided by your speed, rounded up; every engine level makes
you 20% faster), and "Jump through realspace" pays them all at once and puts you there, where mines, sector fighters and
inspections wait as usual. Close by, warp is usually cheaper; across the galaxy, with good engines, realspace wins. A fuel
scoop gathers 1 energy per light-year flown. Trade routes can travel by realspace too. Settings are under `realspace.*`;
admins can switch it off with `realspace.enabled` (env `REALSPACE_ENABLED`). Galaxies created before realspace get their
positions automatically the first time they are needed.

<a id="map-layouts"></a>**Map layouts**: Chosen when the universe is created or reset (Admin -> Universe, or
`--layout=` on `scripts/create_universe.php`). **Random Web (standard map)** links every sector in a loop plus 2-5
random links each. **Concentric Rings** builds a rich core and a poor rim: sector 1 is a **Super-Port** starbase that
sells all four commodities, always fully stocked (so at the lowest prices) and buys nothing; around it an inner ring
(10% of the sectors, about 5-6 links each, 70% have ports), a mid ring (30%, about 3-4 links, 57% ports) and an outer rim
(60%, about 2 links, 35% ports), each a loop of its own joined to the next ring in by a few spokes. Core ports restock
their product 1.5 times as fast as usual, rim ports half as fast. Each sector's ring is stored in `universe.ring_tier`
(migration `add_ring_tier.sql`); the settings are under `topology.rings.*`. **The Gauntlet** is one long corridor from
sector 1 to the last sector, not closed into a loop (about 2.1 links a sector): 10-15% of the sectors get a short
bypass to a sector 2-3 ids away or become a dead-end spur that the corridor runs past. Warp editors would cut new paths
through it, so they are not sold and the ones players already carry cannot be used (`topology.gauntlet.warp_editors`
turns them back on); the other settings are under `topology.gauntlet.*`. **Dead-End Tycoon** splits the universe into
isolated clusters of 10-15 sectors (consecutive sector ids), each a two-way web inside; sector 1's whole cluster is
Federation space. Clusters are joined only by one or two **one-way exits** each and one or two two-way wormholes across
the whole map, so the trip back home can be long. The first exit out of each cluster is part of a loop through every
cluster in random order, so no cluster is a trap. Settings `topology.dead_end.*`. Every layout keeps every sector
reachable from sector 1 and back.

<a id="game-modes"></a>**Game modes and rounds**: Every universe creation or reset starts a new **round**, stored in
the `rounds` table (migration `add_rounds.sql`) with its game mode, map layout, modifiers, settings and end time. The
admin picks the mode on Admin -> Universe (or `--mode=` on `scripts/create_universe.php`) and can change its settings
there (`--round-hours=N`, `--set=KEY=VALUE`): round length, starting turns and credits (for a Balanced ship; the other
ship types keep their proportion), most turns a ship can bank, turns per tick, a production multiplier (planets and
port restocking) and, where the mode has one, its target. A round's settings override the config for that round only.
**Standard** (30 days, highest score wins) and **Blitz** (48 hours, 250 turns, 50,000 credits, four turns
a tick, five times the production; the first team to a score of 100,000, a net worth of 10 billion, starts a 60-minute countdown) and
**Citadel Control** (14 days; hold sector 1 for 24 hours in total), **Xenobe Swarm** (14 days, co-op), **Cold War** (30 days, Stellar Gate), **Pirate Havens** (14 days, Infamy) and **Asymmetric Factions** (30 days,
Empire against Rebels) can be picked; a mode marked `'available' => false` in `config/game_modes.php` is listed as coming
later. Three modes have **variants**, picked after the mode (a Variant list on Admin -> Universe, `--variant=KEY` on the
script): Xenobe Swarm (Extermination, or Last Stand), Cold War (Wonder Project, or Ascension) and Pirate Havens
(Infamy, or Bounty Target). Each variant is an entry of its own in `config/game_modes.php` (`variant_of`), with
its own settings, rules and win condition, and rounds show the mode with its variant, e.g. "Xenobe Swarm: Last Stand". Players see the round on the main page and on the
public **Round** page (`/round`, `GET /api/v1/game/round` without a token), with live team standings for signed-in players.
**Teams win**: a team's score is the sum of its members' scores (a captain without a team competes alone; NPCs never
count). A score is the square root of net worth, so Blitz's target of 100,000 is a net worth of 10 billion. The scheduler's
`round_check` task (every minute) refreshes the scores and decides: in Standard the highest team score wins when time runs
out; in Blitz the first team at or above the target starts a countdown, shown on every page and in the news, which is
cancelled if its score drops below the target and wins the round if it holds to the end (otherwise the highest team score
wins when time runs out). In **Citadel Control** sector 1 loses its protection for the round (`citadel.sector`): it is no
longer Federation space, its starbase is no safe zone (ships and planets there can be attacked, sector defences laid,
genesis torpedoes and other devices used) but still trades and sells equipment, and large ships are not towed out. Every
check, the owner of the strongest planet in sector 1 (most fighters, then torpedoes), or with no owned planet there the
captain with the most sector fighters, holds it; the time since the last check (at most five minutes) goes to their
team (`citadel_control`, migration `add_citadel.sql`). The first team to the target time (`control_hours`, 24) wins;
25, 50, 75 and 90% are announced in the news. An NPC holder blocks everyone without gaining time. The main page shows
a control bar and the Round page every team's time. **Xenobe Swarm** is co-op: when the round starts, `hives` (5) Xenobe
hive planets with `hive_fighters` (20,000) fighters are placed outside sector 1 and FedSpace, owned by a hive mind
that never moves. Living Galaxy is always on, with three times the Xenobe Raiders (`swarm.raider_multiplier`), and
captains cannot attack each other, their planets, or be hit by each other's sector defences (`coop.no_pvp`, `403
PVP_OFF` on the API). Every `wave_minutes` (60) each standing hive launches a swarm raider (up to three per hive) that
hunts the captains' planets and is not respawned. Capturing a hive kills it (in the news); when every hive has fallen
all captains win together. The Xenobe win if time runs out, or if the captains held planets and, after the first day,
hold none. The main page and the Round page show the hives still standing, the raiders out and the next wave
(migration `add_xenobe_swarm.sql`). **Xenobe Swarm: Last Stand** (7 days) turns that around: there are no hives, and the
captains defend. The core is the five sectors nearest sector 1 outside FedSpace. Every `wave_minutes` (60) a wave comes
in from the rim (the tenth of the sectors farthest from sector 1): wave N has `wave_size` (3) + N - 1 raiders (at most 60
alive), each with N - 1 more levels of hull, engines, beams, shields, armour and computer (up to 10) and 20% more
fighters a wave. Half of each wave marches straight on the core; the rest hunt the captains' planets and march on the
core when none is left. The Xenobe win if `core_raiders` (10) raiders are in the core at once, or if the captains held
planets and, after the first day, hold none; the captains win together if time runs out while they hold a planet. The
main page and the Round page show the wave, the raiders out and destroyed, the core and how close it is to falling
(migration `add_last_stand.sql`). In **Cold War** captains cannot fight each other for the first `ceasefire_percent`
(50%) of the round (`403 PVP_OFF`, with the time left), and ship upgrades cost `upgrade_cost_percent` (200%) of normal.
A captain landed on their planet can start the next tier of its **Stellar Gate** (Manage Planet, or `POST
/api/v1/game/planet/{id}/gate`): tier N costs N x 10,000 ore, organics, goods and energy and N x 1,000,000 credits from
the planet (`gate_cost_percent`), takes `gate_tier_hours` (12), and is announced in the news with the sector. The gate
belongs to the planet, so whoever captures it carries on. The first team owning a tier-10 gate wins; otherwise the
highest team score wins when time runs out. The main page shows the ceasefire and the leading gate, the Round page the
most advanced gates (migration `add_cold_war.sql`). **Cold War: Ascension** keeps the ceasefire and the dearer upgrades
but has no gates: a team's upgrade levels (every component of every member's ship; destroyed ships and NPCs never
count) race to `ascension_target` (750, three captains with every component at level 25). The first team there wins;
at the end the team with the most levels (the highest score if nobody has any). A team passing 25, 50, 75 or 90% of the
target is announced in the news, so rivals know whom to strike once the ceasefire ends. The main page shows your ship's
and your team's levels, the Round page every team's (migration `add_ascension.sql`). In **Pirate Havens** only `port_percent` (10%) of sectors get a port
when the universe is built, and production is tripled. Only **Infamy** wins (`ships.infamy`; a team's is the sum of its
members'), and trading earns none: destroying a captain's ship gives 100 plus a tenth of their score (an NPC ship 25),
capturing a captain's planet 75 (another planet 25), knocking out a planet's base 10, and every 1,000 credits of bounty
claimed 1 more. Every captain carries an automatic bounty of `bounty_per_score` (100) credits per point of score,
refreshed each minute (`bounties.infamy`; shown with the Federation's on the bounty board). Any killer collects it,
Outlaws included, so Infamy from bounties never dries up; Federation and player bounties still pay only law-abiding
captains and stay open for a lawful hunter when an Outlaw makes the kill. The first team to
`infamy_target` (2,500) wins; at the end of the round the most infamous team wins (the highest score if nobody earned
any). The main page shows your Infamy and your team's progress, the Round page the teams' Infamy and the **Most Wanted**
board (migration `add_pirate_havens.sql`). **Pirate Havens: Bounty Target** plays the same (sparse ports, production
tripled, Infamy from kills, captures, raids and bounties claimed) but wins on the price on a team's heads: the Havens'
bounty on each captain is `bounty_per_infamy` (1,000) credits per point of Infamy, not per point of score, and a captain
who is destroyed (by anyone or anything) loses their Infamy and their price, which the killer collects. A team's bounty
is every open bounty on its members (the Havens', the Federation's and players'), except those its own members placed.
The first team to `bounty_target` (5,000,000) credits wins; at the end the most wanted team wins (the highest score if
nobody is wanted). The main page shows the price on your head and your team's progress, the Round page each team's
bounty and the Most Wanted board. In **Asymmetric Factions** the round starts with two teams, **The Empire** and
**The Rebellion**, each led by a command NPC that owns its side's planets and never plays: a **Capital** with
`capital_fighters` (50,000) and `relays` (3) relay planets with `relay_fighters` (10,000) each, the Empire's nearest
sector 1 and the Rebellion's far out on the rim (never sector 1, a starbase or FedSpace). Every captain is dealt to the
side with fewer players, at the reset (strongest first) and when signing up: an Empire ship gets +2 hull, beams, armour
and shields and starts in sector 1, a Rebel ship +2 engines, cloak and sensors and starts at the Rebel Capital. Teams
are locked for the round: nobody can create, join, leave or disband a team, invite or kick. A Capital cannot be attacked
while its side holds any of its relays (`CAPITAL_SHIELDED`); the side that captures the enemy Capital wins (a third party
holding it does not count), else the side with the higher score when time runs out. The main page shows your side and
the enemy Capital, the Round page both sides' Capitals and the relays they still hold (migration
`add_asymmetric_factions.sql`). An admin can also **End the round now** on Admin -> Universe (admin password). When a round
ends, its winner and final top 10 go to the **Hall of Fame** (`/hall-of-fame`, `GET /api/v1/game/hall-of-fame`), which
every reset keeps, even "Start a new game" (migration `add_hall_of_fame.sql`). The game is then **locked**: every action
is refused (web: "The round is over", API: `409 ROUND_OVER`) except signing in and out, password resets and messages,
and the scheduler stands still, until the admin starts the next round from Admin -> Universe. The modes' design notes are
in `docs/GAME_MODES.md` on the `docs/game-modes` branch.

<a id="universe-modifiers"></a>**Universe modifiers**: Switches ticked when the universe is created or reset (Admin ->
Universe, or options on `scripts/create_universe.php`), fixed until the next reset and shown in the universe status.
**Living Galaxy**: the NPC factions (Merchant Guild, Federation Police, Xenobe Raiders, Free Captains) run this round,
with an NPC population of 25-400% of the usual numbers and LLM control on or off (`--npc-population=N`, `--npc-llm`;
the script ticks it unless `npc.enabled` is false, `--no-living-galaxy` unticks it). It sets `npc.enabled` and
`npc.llm_enabled` for the round; the buttons on Admin -> NPCs stay as emergency switches. In a round without it the
faction NPCs kept from the last round stand down (their ships are put away, not deleted) until a round with Living
Galaxy brings them back; the Galactic Courier stays. Defaults under `modifiers.living_galaxy.*`.
**Smuggling**: contraband trading at black markets is open this round (`--smuggling` / `--no-smuggling`; the script
follows `contraband.enabled` unless told). Unticked, black markets are closed and contraband already in a hold stays
there for a later round. Universes built before the modifier existed follow `contraband.enabled`. Starbase inspectors,
FedSpace scanners and Federation Police ships find contraband by chance (cloak lowers it), and Shielded Cargo Holds,
sold at starbases in Smuggling rounds, hide 10 units each. A player who is caught is stopped at customs and chooses:
submit (confiscation and a fine), bribe (a quarter of their credits, alignment down) or flee (a chance on engines; Wanted
if it works, double fine if not). Contraband taken from kills and wrecks is seized evidence: customs ignores it, and
Lawful captains (anyone, without Alignment & Bounties) hand it in at a starbase's customs drop-off for credits and
alignment.
**Sudden Death / Ironman**: escape pods and emergency warp drives are not sold or carried (ships kept from the last round
lose them). A player whose ship is destroyed is knocked out: they only see the **Fallen Commander** page, the news and
the rankings. The admin picks what happens next for the round: **start over after a cooldown** (24 hours by default: a
new ship with the starting credits and equipment in sector 1, skills and IGB account back to zero; name, team and
alignment kept) or **permadeath** (out until the next universe reset, when everyone knocked out may start over). Every
planet the destroyed ship owned turns **derelict**: no owner and no production, its fighters and goods left in place.
Nobody can land on or colonise a derelict planet while it still has fighters; attacking one costs no alignment and does
not end newbie protection, and capturing it makes it an ordinary planet again. NPCs are never knocked out (they respawn
as usual), but their planets turn derelict too. The knocked-out player's deployed sector fighters and mines go
**rogue**: they attack everyone, the old team and the player's own new ship included, show as Rogue on Scan and Combat,
and can no longer be recalled or reinforced. They are cleared after the round's rogue-defence time (24 hours by default,
`--rogue-hours=N`; 0 keeps them until destroyed). NPC defences never go rogue. Every ship destroyed under Ironman, NPCs
included, leaves **salvage** where it died: a share (35% by default) of its cargo and credits, plus that share of what its
upgrades and devices cost, as credits. The ship that destroyed it (or the owner of the defences or planet that did) has
the first claim for 30 minutes, then anyone in the sector may scoop it from the Salvage list on the main page or with
`POST /api/v1/salvage/{id}/claim`. Scooping costs 1 turn and takes what fits in the free holds; credits always fit and the
rest stays. Unclaimed salvage disappears after 48 hours. All three are set per round (`--salvage-percent`,
`--salvage-claim-minutes`, `--salvage-hours`). Kill credits and bounties are paid as before. Defaults under
`modifiers.ironman.*`; migrations `add_ironman.sql`, `add_rogue_defences.sql` and `add_salvage.sql`.

**Long-range scan**: From Scan or the main page, a long-range scan costs 1 turn and lists every sector within 2 jumps,
nearest first, with its port, planets, ships and whether defences are deployed there. Every 10 levels of sensors add a
jump (up to 4), and ships whose cloak is above your sensors do not show up. Settings are under `navigation.*`.

**Special Devices**: Buy them at a starbase port. An escape pod rebuilds a basic ship in sector 1 at your next login after
your ship is destroyed (your other devices are lost with the ship). A fuel scoop gathers energy into free holds on every jump
(not on trade-route runs). A long-range ship detector shows on Scan and Devices the last other ship to enter your sector and
each linked one. Under Devices, a space beacon leaves a message in the current sector and a warp editor creates or destroys a
warp link (one or both ways) between your sector and another; neither works in Federation space or at a starbase, a sector
keeps at least one link out and has at most `game.max_links` links. A genesis torpedo creates a new, empty planet you own in the
current sector (not in Federation space, at a starbase, where another player has sector defences, or past
`devices.max_planets_per_sector` planets); bring colonists to make it produce.

**SOFA bombing**: On the Combat page, "Bomb" launches some or all of your fighters at another player's planet in your
sector for one turn (`combat.sofa_turn_cost`). The planet's beams shoot down up to 100 of them (500 with a base), each costing
the planet one energy; the rest destroy the planet's fighters one for one and any left over come home. It never captures the
planet, damages its base or harms your ship, so it softens a planet before a full attack. It follows the attack rules
(no starbases, team mates, FedSpace protection or newbie-protected planets) and ends your own newbie protection.
Turn it off with `combat.sofa_enabled`.

**Bounties**: The Bounties page (`/bounties`, in the menu) is the public bounty board: every captain with an open bounty,
largest first, with the Federation's and players' shares, who placed them, where a Wanted captain was last seen (within
`alignment.last_seen_hours`, 48) and when the next one expires. Place a bounty
there (or from a player's profile) from your IGB balance, minimum 10,000 credits. Tick "Anonymous" to hide your name from
everyone, the target included, for a 10% fee on top (`alignment.anonymous_bounty_fee_pct`). Player bounties expire after
30 days (`alignment.player_bounty_days`, 0 = never) and half is paid back to your IGB account
(`alignment.player_bounty_expiry_refund_pct`); Federation bounties last as long as the target is Wanted. The page also
lists the bounties on you and the ones you placed (open, claimed or expired).

**Galactic events**: Each hour the `random_events` task may hit one place in the galaxy: a space plague kills 10-25% of a
crowded planet's colonists, a plasma storm drains 25-60% of a planet's energy, a meteor swarm destroys 20-50% of the
defences in a sector, a colonist boom grows a planet by 5-15%, or a port windfall fills a port's warehouses so its product
sells cheaply. Plagues and storms never hit players under newbie protection. Now and then a server-wide event runs for
12-48 hours: a trade boom (ports pay 20% more), a turn surge (turns 1.5x as fast), a harvest season (planets produce 1.5x)
or a Federation amnesty (fines half price). Active events show as a banner on every game page; the Events page (`/events`,
in the menu) lists them, and everything is reported in the news. Admins can turn events off, start or end a server-wide
event and fire a random one under Admin -> Events. Odds, lengths and every effect are in config `events.*`.

**Milestone news**: Every 30 minutes the `milestone_news` task checks each captain and team against a set of milestones and
reports new ones in the news: lifetime trade (1 million, 10 million, 100 million and 1 billion credits), score, planets
owned, ships destroyed, turns used, and for teams their member count, combined score, planets, trade and kills. Each level
is reported once, and a captain who jumps several levels at once only makes the news for the highest. Milestones are listed
on player profiles. The news page has filters for combat, milestones, events and Federation reports. Levels are set in
config `milestones.levels` (an empty list switches a kind off); NPCs only take part with `milestones.include_npcs`.
Existing servers apply `database/migrations/add_milestones.sql`; the first scan records what was already reached
without announcing it.

**Intergalactic Bank (IGB)**: Access from the main menu
- Deposit credits for safekeeping
- Withdraw when needed
- Transfer funds to other players (with configurable fee)
- Take loans to finance expansion (with interest)
- Repay loans to maintain good standing

Rates live in config `ibank`: `interest` is paid on balances and `loan_interest` is added to loans on every run of the
`igb_interest` task (missed runs compound); `transfer_fee` is paid by the sender on top of a transfer; `loan_fee` is
kept back from a new loan; and the total you owe may not exceed `loan_limit` x net worth, where net worth is your score
(at least `min_net_worth`). Defaults: 0.03%, 0.1%, 5%, 10%, 25% and 10,000.

### Combat & Defense

**Ship Combat**: Attack other ships in your sector
- Requires beams and/or torpedoes
- Success depends on ship upgrades and tactics
- Destroy ships to earn bounties and salvage
- View combat history in Attack Logs

**Planet Attacks**: Assault planets to capture them
- Attack planetary bases and defenses
- Capture planets for resource production
- Successful captures transfer ownership

**Sector Defense**: Deploy mines and fighters
- Place defensive units in sectors
- Automatic defense vs defense combat
- Retrieve defenses when needed
- View deployed defenses across all sectors

### Planets & Production

**Colonization**: Land on unowned planets to colonize
- Requires colonists from ports
- Each planet can produce resources
- Build bases for enhanced production

**Production Management**:
- Allocate colonists to different resources
- Produce: ore, organics, goods, energy, fighters, torpedoes
- Transfer resources to/from your ship
- Balance production for optimal efficiency

### Ship Upgrades

Enhance your ship with 10 upgradeable components:
- **Hull**: Increases ship armor and durability
- **Engines**: Improves speed and turn efficiency
- **Power**: Boosts overall ship performance
- **Computer**: Enhances targeting and calculations
- **Sensors**: Improves scanning and detection
- **Beams**: Increases beam weapon damage
- **Torpedo Launchers**: More torpedo capacity and damage
- **Shields**: Better defensive shielding
- **Armor**: Additional hull protection
- **Cloak**: Stealth capabilities

Costs increase exponentially with each level. You can also downgrade for partial refunds.

### Social Features

**Teams/Alliances**:
- Create or join teams
- Team messaging and coordination
- Shared team statistics
- Team treasury: members pay in from their ship's credits; the founder withdraws freely and sets a daily
  limit for the other members (0 = founder only). Every movement is logged on the team page, only members see the
  treasury, and disbanding the team pays the balance to the founder. Existing servers apply
  `database/migrations/add_team_treasury.sql`, which also creates the invitation and team chat tables the team pages need.
- Team rankings
- Invite system with accept/decline
- Team leadership and member management

**Player Messaging**:
- Send private messages to any player
- Inbox for received messages
- Sent folder to track outgoing messages
- Mark messages as read/unread
- Delete unwanted messages

**Player Profiles**:
- View detailed stats of any player
- Search for players by name
- See team affiliations
- View combat achievements
- Check online status

### Rankings & Statistics

**Player Rankings**: View top players sorted by:
- Overall score
- Ships destroyed
- Planets owned
- Deployed defenses
- Cash on hand
- Net worth
- Efficiency rating

**Team Rankings**: See top teams by:
- Combined team score
- Total team members
- Team assets and achievements

**Attack Logs**: Review your combat history
- Attacks you've made
- Attacks you've received
- Damage statistics
- Combat outcomes (success, failure, destroyed, escaped)
- Sector locations and timestamps

### Strategy Tips

1. **Start Small**: Begin with port trading to build capital
2. **Upgrade Wisely**: Focus on engines early for better movement
3. **Defend Yourself**: Deploy defenses in key sectors
4. **Join a Team**: Team play offers protection and coordination
5. **Diversify**: Balance trading, planet production, and combat
6. **Bank Your Credits**: Use IGB to protect wealth from attackers
7. **Scout First**: Check sector information before engaging
8. **Track Enemies**: Use attack logs to identify threats
9. **Plan Production**: Allocate planet colonists efficiently
10. **Stay Active**: Regular play helps you climb the rankings

## Migration from Old Version

If you're migrating from the old PHP/MySQL version:

1. **Do NOT** try to migrate the old database directly
2. **Export player data** if you want to preserve it
3. Start with a fresh database using the new schema
4. Manually recreate players with secure password hashes
5. The old passwords cannot be migrated (they weren't securely hashed)

## Development

### Adding New Routes

Edit `public/index.php`:

```php
$router->get('/myroute', fn() => $controller->myMethod());
$router->post('/myroute/:id', fn($id) => $controller->myMethod((int)$id));
```

### Creating New Models

Extend the `Model` base class:

```php
namespace BNT\Models;

class MyModel extends Model
{
    protected string $table = 'my_table';
    protected string $primaryKey = 'id';

    // Add your custom methods
}
```

### Creating New Controllers

```php
namespace BNT\Controllers;

class MyController
{
    public function __construct(
        private MyModel $model,
        private Session $session
    ) {}

    public function myAction(): void
    {
        // Your logic here
    }
}
```

### Creating Views

Create a new file in `src/Views/`:

```php
<?php
$title = 'My Page';
$showHeader = true;
ob_start();
?>

<h2>My Content</h2>
<!-- Your HTML here -->

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
```

## Configuration

All configuration is in `config/config.php`:

- Database settings
- Game parameters (starting credits, turns, etc.)
- Trading configuration
- Scheduler settings
- Security settings

About 70 gameplay settings can also be changed from the browser: **Admin -> Settings** (`/admin/settings`). They are
grouped (features, new players, turns, starbase prices, bank, planets, law and bounties, newbie protection, travel,
trade routes, events and combat, communication), checked against a range, and take effect on the next page load. A
change is stored in the database (`npc_settings`, key `section.name`) and applied over `config/config.php`, which stays
the default; setting a value back to its default, or pressing **reset**, removes the change. The list lives in
`src/Services/GameSettings.php`. NPC settings have their own page (Admin -> NPC Controls); database, mail, universe
size and other start-up settings are only in `config/config.php`.

## Performance Tips

1. **Enable opcache** in php.ini for production (Admin -> Performance shows whether it is on)
2. **Use connection pooling** for PostgreSQL
3. **Add indexes** to frequently queried columns
4. **Enable gzip compression** in your web server
5. **Use CDN** for static assets if needed

## Security Best Practices

1. **Never commit** `.env` or sensitive config files
2. **Use HTTPS** in production
3. **Keep PHP updated** to the latest version
4. **Restrict database user** privileges
5. **Enable PostgreSQL SSL** connections
6. **Regular backups** of the database (Admin -> Backups, automatic every day by default; keep copies off the server)
7. **Monitor logs** for suspicious activity

## Troubleshooting

### Database Connection Errors

Check your `.env` file and ensure PostgreSQL is running:

```bash
sudo systemctl status postgresql
```

### 404 Errors on All Pages

Ensure mod_rewrite is enabled (Apache) or try_files is configured (Nginx).

### Permission Denied Errors

Check file permissions:

```bash
chmod -R 755 public
```

### Session Issues

Ensure PHP can write to the session directory:

```bash
sudo chmod 1777 /var/lib/php/sessions
```

## Credits

- **Original BlackNova Traders**: Created by the BlackNova development team
- **Modern Rewrite**: Completely rewritten with modern PHP and PostgreSQL
- **License**: GNU Affero General Public License v3 or later (see [License](#license))

## Contributing

To contribute to this project:

1. Fork the repository
2. Create a feature branch
3. Follow PSR-12 coding standards
4. Add type declarations to all methods
5. Test your changes thoroughly
6. Submit a pull request

## Support

For issues, questions, or contributions:
- Check the documentation
- Review existing issues
- Create a new issue with details

## License

BlackNova Traders - Modern PHP Edition is free software: you can redistribute it and/or modify it under the terms of
the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License,
or (at your option) any later version (`AGPL-3.0-or-later`). The full text is in [LICENSE](LICENSE).

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU Affero General Public License for more
details.

It is a modernized version of [BlackNova Traders](https://sourceforge.net/projects/blacknova/), released under the
Affero GNU Public License by its original authors; their later version,
[bnt2](https://github.com/harwoodr/bnt2), is AGPL-3.0. Copyright remains with the original BlackNova Traders
authors and the contributors to this version.

**Running a public server:** the AGPL requires that players who use a modified version over the network can get its
source code. Every page footer links to it: set `SOURCE_URL` (config `game.source_url`) to the public repository of
the code you actually run, including your changes. It defaults to https://github.com/upperdarkness/bnt.

---

**Enjoy playing BlackNova Traders!** 🚀
