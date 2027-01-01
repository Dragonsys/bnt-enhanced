# Installing BlackNova Traders

This guide sets up a new server and keeps it up to date. You can install with the web installer, which needs no
terminal on the server (shared hosting, a NAS), or from the command line. Both end in the same place.

- [Requirements](#requirements)
- [1. Get the code](#1-get-the-code)
- [2. Create the database](#2-create-the-database)
- [3. Set the configuration](#3-set-the-configuration)
- [4. Point the web server at `public/`](#4-point-the-web-server-at-public)
- [5. Install the database schema](#5-install-the-database-schema)
- [6. Create the universe](#6-create-the-universe)
- [7. Run the scheduler from cron](#7-run-the-scheduler-from-cron)
- [8. Play](#8-play)
- [Outgoing email](#outgoing-email)
- [Upgrading](#upgrading)
- [Production checklist](#production-checklist)
- [Troubleshooting](#troubleshooting)

## Requirements

- PHP 8.4 or newer with these extensions:
  - `pdo_pgsql`, the PostgreSQL driver;
  - `mbstring`;
  - `zlib`, for backups;
  - `gd` with WebP support, only for Admin -> Images (uploading your own pictures); without it the page says so and the shipped pictures keep showing;
  - `openssl`, for SMTP over TLS;
  - `curl`, only for the optional LLM NPCs (in the web server's PHP, which runs the LLM worker from webcron, and in
    the command-line PHP if you run `bin/` scripts).
- PostgreSQL 16 or newer.
- A web server that sends every request for a missing file to `public/index.php`. Apache with `mod_rewrite`,
  nginx, Synology Web Station (with its Apache back end; see [step 4](#4-point-the-web-server-at-public)) and PHP's
  built-in server all work.

There are no third-party PHP packages and Composer is not needed: classes load through `src/autoload.php`.

On Debian or Ubuntu, `sudo apt install php-pgsql php-mbstring` installs the driver and mbstring. Use the packages that
match your PHP version, for example `php8.4-pgsql`. Check that the driver is there:

```bash
php -r 'var_export(PDO::getAvailableDrivers());'   # must include 'pgsql'
```

The web server's PHP needs the driver as well as the command line's. After enabling it, restart PHP-FPM or Apache.
Installing the PostgreSQL client alone does not give PHP the driver.

## 1. Get the code

The easiest way is to download a release. On the [releases page](https://github.com/Dragonsys/bnt-enhanced/releases), download `bnt-enhanced-<version>.zip` from the latest release and unzip it. The `bnt-enhanced-<version>/` folder inside is the game, and its `INSTALL.txt` is a short version of this guide. To check the download, put the release's `.zip.sha256` file next to the zip and run `sha256sum -c bnt-enhanced-<version>.zip.sha256`.

Or you can clone the repository, to follow `main` between releases:

```bash
git clone https://github.com/Dragonsys/bnt-enhanced.git blacknova
cd blacknova
```

Either way, copy the folder to the server. Only the `public/` folder should be reachable from the web, and the rest
(`config/`, `src/`, `database/`, `storage/`) stays outside the web root.

## 2. Create the database

Create an empty PostgreSQL database and a user that owns it. On a hosting control panel or Synology, use its
database tool. From a terminal:

```bash
sudo -u postgres psql
CREATE USER bnt WITH PASSWORD 'your_secure_password';
CREATE DATABASE blacknova OWNER bnt;
\q
```

## 3. Set the configuration

The game needs two things: a database connection and an admin password.

If you use the web installer, there is nothing to set now. It asks for both in step 5 and saves them in
`config/local.php`. That file is this server's own and is git-ignored, so new versions of the code never overwrite
it. The web server must be able to write the `config/` folder for this, and if it can't, the installer shows you the
file to create by hand. The command-line scripts and cron read `config/local.php` too, so they need no extra settings.

Any other setting in `config/config.php` can go in `config/local.php` too, so nothing needs an environment variable or
a change to `config.php` (which upgrades replace). Name only what you change. Associative sections merge key by key,
and lists are replaced whole:

```php
return [
    'database' => [ /* written by the installer */ ],
    'mail' => ['driver' => 'smtp', 'host' => 'mail.example.com', 'username' => 'bnt', 'password' => '...'],
    'app_url' => 'https://bnt.example.com',
    'scheduler' => ['cron_key' => 'a-long-random-key', 'run_on_page_load' => false],
];
```

`config/local.php` can set any setting in `config/config.php`, using the same keys. Never edit `config/config.php`
itself, because upgrades replace it. Many game settings can also be changed on **Admin -> Settings**. From weakest to
strongest, the order is `config/config.php`'s defaults, `config/local.php`, an environment variable (when set and not
empty), and then Admin -> Settings.

Environment variables are optional. Nothing needs one, but they can give the same settings, and they take precedence
over `config/local.php`. The game does not read a `.env` file by itself. `.env.example` lists the common variables with
a comment, and `config/config.php` shows every one next to its setting.

| Variable | Default | What it is |
|----------|---------|------------|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | from `config/local.php`, else `localhost`, `5432`, `blacknova`, `bnt`, `bnt` | The database |
| `ADMIN_PASSWORD_HASH` | from `config/local.php`, else none | The admin password's hash. With none set, admin sign-in is off. |
| `APP_URL` | empty | The public address, used in emailed links, e.g. `https://bnt.example.com` |
| `SOURCE_URL` | `https://github.com/Dragonsys/bnt-enhanced` | Where players can get the code you run (the AGPL requires it; see the README) |
| `CRON_KEY` | from `config/local.php`, else none | Turns on `/cron`, so cron can run the tasks with curl ([SCHEDULER.md](SCHEDULER.md#cron-with-curl-no-command-line-php)) |
| `SCHEDULER_ON_PAGE_LOAD` | from `config/local.php`, else `true` | Set to `false` once cron runs the scheduler ([step 7](#7-run-the-scheduler-from-cron)) |
| `BACKUP_DIR`, `BACKUP_AUTO_HOURS` | `storage/backups`, `24` | Where backups go and how often one is made automatically (`0` = never) |
| `ART_DIR` | `storage/art` | Where the pictures uploaded on Admin -> Images are kept (`art.dir` in `config/local.php` does the same) |
| `MAIL_*` | email off | See [Outgoing email](#outgoing-email) |

There is no built-in admin password: the installer asks for one. Change it on **Admin -> Settings -> Admin password**,
which saves its hash in `config/local.php`. With a terminal you can also set or reset it with this, which asks for the
password twice:

```bash
php scripts/set_admin_password.php
```

To give variables to the web server, pick whichever way your server allows:

- Apache: add `SetEnv DB_PASS your_secure_password` lines to the virtual host.
- nginx with PHP-FPM: add `fastcgi_param DB_PASS your_secure_password;` lines to the PHP `location` block, or
  `env[DB_PASS] = your_secure_password` lines to the PHP-FPM pool file. nginx reads `$` as the start of a variable, so
  put `ADMIN_PASSWORD_HASH` (which contains `$` signs) in the pool file, in quotes, rather than in nginx.
- No access to the server's configuration (shared hosting, Synology Web Station): use the web installer, or edit
  `config/local.php`.

Command-line scripts work differently. `scripts/init_db.sh` reads only the shell's `DB_*` variables, while
`scripts/create_universe.php`, `bin/scheduler.php` and `scripts/backup.php` also read `config/local.php`. To use
variables, copy `.env.example` to `.env`, fill it in, and load it into the shell. Keep `ADMIN_PASSWORD_HASH` in single
quotes in `.env`, or the shell will mangle its `$` signs:

```bash
cp .env.example .env        # then edit .env; never commit it
set -a; . ./.env; set +a    # export every line of .env to this shell
```

## 4. Point the web server at `public/`

**Apache.** The `public/.htaccess` file already does the rewriting; allow it and enable `mod_rewrite`:

```apache
<VirtualHost *:80>
    ServerName bnt.example.com
    DocumentRoot /var/www/blacknova/public
    <Directory /var/www/blacknova/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

```bash
sudo a2enmod rewrite && sudo systemctl restart apache2
```

**nginx:**

```nginx
server {
    listen 80;
    server_name bnt.example.com;
    root /var/www/blacknova/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri /index.php?$query_string;   # /webcron.php has no file of its own: index.php answers it
        fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;   # your PHP-FPM socket
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

**Synology Web Station** is different: its PHP can only see the portal's document root, which it mounts as
`/home/php/src`. With `public/` as the document root, PHP can't reach `src/` or `config/`, and every page fails with
"Failed opening required '/home/php/src/../src/autoload.php'". So:

1. Copy the whole project, with `public/` kept as it is, into a folder under the `web` share, e.g. `web/bnt`.
2. Create a Web Portal for it in Web Station:
   - the document root is the project folder (`web/bnt`), not `public`;
   - the back-end server is Apache 2.4, so the `.htaccess` files are read;
   - the PHP 8.4+ profile has `pdo_pgsql` ticked, and `display_errors` off.

   The project's own `.htaccess` then serves every request from `public/`. Nothing outside it (`.git`, `config/`,
   `src/`) can be reached: those addresses get the game's 404 page.
3. Give the web server Read/Write on the `web` shared folder (Control Panel -> Shared Folder -> web -> Edit ->
   Permissions). The installer needs it to write `config/local.php` and to delete `public/setup/`.
4. Provide PostgreSQL yourself. DSM's built-in PostgreSQL is for DSM's own use, so run your own, e.g. a PostgreSQL
   container in Container Manager, and create the database in it.

If you turn on the [game list](ADMIN_GUIDE.md#game-list), the game answers
`/.well-known/game-listing.json` itself (it is built on each request, and answers 404 while the game is not listed). Both
`.htaccess` files send exactly that address to `index.php`, ahead of any rule that refuses dot-paths, so Apache and Synology
need nothing more. Do not add a real file there, and leave the rest of `/.well-known/` (such as `acme-challenge`, which
renews HTTPS certificates) alone. The nginx `try_files` above already reaches it; if your configuration refuses paths that
start with a dot (`location ~ /\.`), put this ahead of that rule:

```nginx
location = /.well-known/game-listing.json {
    rewrite ^ /index.php last;
}
```

To try it locally, PHP's built-in server needs no web server at all:

```bash
php -S localhost:8000 -t public public/router.php
```

The web server's user must be able to read the whole folder. It must also be able to write `storage/` (backups,
uploaded pictures, and the LLM worker's token and lock files; created on first use) and PHP's session folder.

## 5. Install the database schema

### With the web installer (no terminal)

Open the game in a browser. While nothing is installed, every page sends you to **`/setup/`**. The installer asks for:

1. The database: host, port, name, user and password. If the server's environment already gives the `DB_*` variables,
   it uses those and does not ask.
2. An admin password, twice. Only its hash is saved.

Then click **Install**. The installer tests the connection, loads `database/schema.sql` in one transaction (if
anything fails, nothing is changed) and records every migration as applied. It then saves the settings in
`config/local.php`, signs you in as admin and deletes its own folder, `public/setup/`. It refuses a database that
already has tables, so it can't damage a running game.

A few things can go differently:

- If the web server isn't allowed to delete `public/setup/`, the installer says so, and you delete the folder yourself.
- If it can't write `config/`, the installer shows the exact contents of `config/local.php` and installs nothing.
  Create the file, then open `/setup/` again, and it asks for the admin password you chose and finishes.
- Copying a new version of the code over the server puts `public/setup/` back. That does no harm, because it won't run
  on an installed game and deletes itself again the first time anyone opens it. You can also leave it out of what you
  copy.
- If `/setup/` says it cannot reach the database, the `DB_*` environment variables are wrong. Fix them, or remove them
  and enter the details in the form instead.

### From the command line

```bash
./scripts/init_db.sh
```

The script creates the database if it is missing (the user needs the right to do that), loads the schema and records
the migrations as applied. It uses the `DB_*` variables from the shell (step 3). Then set the admin password with
`php scripts/set_admin_password.php`, and delete the unused `public/setup/` folder. To load the schema by hand:

```bash
psql -h localhost -U bnt -d blacknova -v ON_ERROR_STOP=1 --single-transaction -f database/schema.sql
```

Loaded by hand, the migrations are not recorded. **Admin -> Database** then shows them all as pending, and applying
them is safe ([Upgrading](#upgrading)).

`database/schema.sql` is the complete schema for a new database, while the files in `database/migrations/` are only for
upgrading an existing one. Never load the full schema into a database that already has the game in it.

## 6. Create the universe

### In the browser

Sign in at **`/admin/login`** (the web installer has already signed you in) and open **Admin -> Universe**. With no
universe yet it shows **Create the universe**, where you choose:

- the game mode and its settings (round length, starting turns and credits, production, the mode's target);
- the map layout;
- the modifiers (Living Galaxy, Smuggling, Sudden Death / Ironman, Scarcity, Fuel-Starved, Wreck Fields, Blind Navigation);
- the number of sectors and planets (default 1,000 and 200; up to 5,000 sectors, config `game.sector_max`). 10% of the
  planets go to the NPC factions (config `universe.npc_planet_pct`, also on Admin -> Settings -> Planets; 0 turns it
  off). During play the factions can gain more, see the `npc.planet_*` settings on the same page.

Creating it takes a few seconds and starts round 1, and the admin dashboard reminds you while there is no universe.
[ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md) explains every mode, layout and modifier.

### From the command line

```bash
php scripts/create_universe.php 1000 200          # 1,000 sectors, 200 planets: Standard mode, Random Web map
```

The options match the browser form; the comment at the top of the script lists them all:

| Option | Default | What it does |
|--------|---------|--------------|
| `--mode=KEY`, `--variant=KEY` | `standard` | Game mode and variant (keys in `config/game_modes.php`) |
| `--round-hours=N`, `--set=SETTING=VALUE` | the mode's | Change the mode's round length or another of its settings |
| `--layout=KEY` | `random_web` | `random_web`, `concentric_rings`, `the_gauntlet` or `dead_end_tycoon` |
| `--no-living-galaxy`, `--npc-population=N`, `--npc-llm` | on, 100%, off | Living Galaxy (on unless `npc.enabled` is false); population 25-400%; LLM-controlled NPCs |
| `--smuggling`, `--no-smuggling` | `contraband.enabled` | Smuggling |
| `--ironman[=cooldown_reset\|permadeath_spectator]` | off | Sudden Death / Ironman, with `--cooldown-hours=24`, `--rogue-hours=24`, `--salvage-percent=35`, `--salvage-claim-minutes=30`, `--salvage-hours=48` |
| `--scarcity` | off | Scarcity, with `--quota-min=200000`, `--quota-max=800000`, `--restock-percent=50` |
| `--fuel-starved` | off | Fuel-Starved, with `--energy-per-jump=10`, `--drift-multiplier=3` |
| `--wreck-fields` | off | Wreck Fields, with `--wreck-percent=35`, `--wreck-claim-minutes=30`, `--wreck-hours=48` |
| `--blind-navigation` | off | Blind Navigation: unexplored sectors are hidden; survey probes chart them |
| `--reset=keep_players`, `--reset=wipe_all` | | Rebuild an existing universe (below) |

You can also start over from the same page. Reset the universe and either keep the players (a new map; accounts, ships,
credits, teams and news stay and every ship moves to sector 1) or start a new game (every player and NPC account is
deleted). It needs the admin password and `RESET` typed to confirm. Make a backup first (Admin -> Backups), because a
reset cannot be undone. From the command line the same is `--reset=keep_players` or `--reset=wipe_all`. See
[ADMIN_GUIDE.md](ADMIN_GUIDE.md#universe-and-rounds).

## 7. Run the scheduler from cron

Turns, production, interest, NPCs, events, round endings and backups run as timed tasks. Out of the box they run
when someone loads a page (all but the LLM worker, which needs cron or webcron). That works, but a quiet galaxy stands
still. Run them every minute from cron instead:

```cron
* * * * * cd /var/www/blacknova && php bin/scheduler.php --quiet
```

If the installer saved the settings in `config/local.php`, run the cron job as the web server's user or as root (the file
is readable only by them); otherwise give it the same `DB_*` variables as the web server. Once it runs, add
`'scheduler' => ['run_on_page_load' => false],` to `config/local.php`, or set `SCHEDULER_ON_PAGE_LOAD=false`.
Where cron can't easily run PHP (Synology, shared hosting), it can call `/webcron.php?key=...` with curl instead:
see [cron with curl](SCHEDULER.md#cron-with-curl-no-command-line-php).
[SCHEDULER.md](SCHEDULER.md#running-from-cron) has the details, including the Synology Task Scheduler setup and what
each task does.

## 8. Play

Open the game's address. New players sign up on the front page (email, password, captain's name and one of six ship
types) and start in sector 1. The admin panel is at `/admin`.

## Outgoing email

Email is used for password reset links and, for captains who opt in, for player alerts while they are away (see the
Admin Guide). Each reset link lasts 60 minutes, an account gets at most 3 reset emails an hour, and one address may ask
5 times a minute (`password_reset.*`). Without email, an admin can make a reset link instead:
Admin -> Players -> Edit -> **Create reset link**.

Settings go in `config/local.php`:

```php
'app_url' => 'https://bnt.example.com',
'mail' => ['driver' => 'smtp', 'host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls',
           'username' => '...', 'password' => '...', 'from' => 'noreply@bnt.example.com'],
```

or in environment variables. Until the driver is set, no email is sent:

```
APP_URL=https://bnt.example.com           # used in the emailed links: always set it in production
MAIL_DRIVER=smtp                          # smtp | mail (PHP mail()) | log | none (the default)
MAIL_LOG_PATH=/tmp/bnt_mail.log           # where the log driver writes (default: the system temp folder)
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls                       # tls (STARTTLS) | ssl | none
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM=noreply@bnt.example.com
MAIL_FROM_NAME="BlackNova Traders"
```

Any transactional email provider works, as does a mailbox on your own domain. Add the provider's SPF and DKIM records
for the sending domain so the messages are not marked as spam.

## Upgrading

1. Back up with Admin -> Backups -> Make a backup, or `php scripts/backup.php --note="before upgrading"`.
2. Replace the code with the new version: download the new release's zip and copy its folder over the old one, or
   `git pull`. `config/local.php` is yours and is never in a release, so it is not replaced, and neither is `storage/`
   (backups and the pictures uploaded on Admin -> Images). If you copy the files over by hand, you may leave out
   `public/setup/`.
3. Apply the migrations. A patch release (3.0.1, 3.0.2) has none, so copying the files is enough and Admin -> Database
   shows nothing pending. Otherwise (3.1.0 has two, see [Upgrading from 3.0.x to 3.1.0](#upgrading-from-30x-to-310);
   3.2.0 has ten, see [Upgrading from 3.1.x to 3.2.0](#upgrading-from-31x-to-320); 3.3.0 has one so far, see
   [Upgrading from 3.2.x to 3.3.0](#upgrading-from-32x-to-330)) open **Admin -> Database**; the
   dashboard reminds you when migrations are pending. It lists every file in `database/migrations/` as applied or
   pending. **Apply** runs the pending ones in order, each in its own transaction. If one fails, it is rolled back, the
   ones after it are not run, and the error is shown. A migration that cannot get a table lock within 10 seconds is
   rolled back the same way, and one that runs for more than 120 seconds is stopped (set
   `database.migration_lock_timeout` and `database.migration_statement_timeout`, in seconds, in `config/local.php` to
   change them). **Open transactions** on that page then lists the database connections that have held a transaction
   open for 5 seconds or more, each with an **End connection** button, so a stuck one can be ended without a shell.

   A server installed before migrations were recorded shows them all as pending the first time. Applying them all is
   safe, because every migration can run again without changing what is already there.
4. If you still used the old built-in admin password (`secret`, from before the installer asked for one), it no
   longer works, and the admin sign-in page says no password is set. You can fix that in any of these ways:
   - open `/setup/` (copy `public/setup/` back if you deleted it), enter `secret` and choose a new password;
   - run `php scripts/set_admin_password.php`;
   - set `ADMIN_PASSWORD_HASH`.

   Servers that set `ADMIN_PASSWORD_HASH` already need do nothing.

Read [CHANGELOG.md](CHANGELOG.md) for what changed. Moving from the original PHP/MySQL BlackNova is covered in
[MIGRATION.md](MIGRATION.md): there is no database import, so start with a fresh database.

### Upgrading from 2.2.0 to 3.0.0

3.0.0 is the first release with breaking changes, so read this before you start. These steps also take 2.2.0 straight
to the latest 3.0.x release (3.0.2), because 3.0.1 and 3.0.2 add no database updates and the same seven are pending. To
go on to 3.1.0, the two updates under [Upgrading from 3.0.x to 3.1.0](#upgrading-from-30x-to-310) are pending too, nine
in all, and one **Apply** runs them together. To go on to 3.2.0, the ten updates under
[Upgrading from 3.1.x to 3.2.0](#upgrading-from-31x-to-320) are pending as well, nineteen in all.

**1. Check the server first.** 3.0.0 needs PHP 8.4 or newer and PostgreSQL 16 or newer (2.2.0 ran on PHP 8.1 and
PostgreSQL 12). On an older PHP the game does not start: pages fail with a server error, and the PHP error log says
"BlackNova Traders requires PHP 8.4 or newer". On an older PostgreSQL, Admin -> Database refuses to apply the updates
and says why. Admin -> Database on 2.2.0 does not show the versions, so check them on the server (`php -v`, and
`SELECT version();` in PostgreSQL) or ask your host. Upgrade PHP and PostgreSQL first, while 2.2.0 is still running
(2.2.0 was checked on PHP 8.4 and tested on PostgreSQL 16).

**2. Tell the players.** Post an announcement (Admin -> Announcements) a day or so ahead. The game will be down for a
short while, and ships with levels above their class's new limit will have those levels sold back for credits. The
list under [What changes for existing players](#what-changes-for-existing-players) below is what to tell them.

**3. Back up.** Use Admin -> Backups -> Make a backup, and download it.

**4. Turn on maintenance mode** (Admin -> Maintenance). Game pages and the API answer "under maintenance", and the
scheduled tasks pause, while the admin pages keep working. This keeps players and the scheduler away from the database
between the new code going in and the updates being applied.

**5. Install 3.0.0 and apply the updates.** Copy the release over the old folder as in [Upgrading](#upgrading) above,
then open **Admin -> Database** and **Apply**. Seven updates are pending, all applied in one go:

| Update | What it does |
|---|---|
| `fix_no_planets_in_sector_1` | Moves any planet in sector 1 to a random sector outside Federation space and starbases, with any ship landed on it, then stops new ones there |
| `add_ship_refit` | Ship refit at starbases (the wait between refits) |
| `add_scarcity` | Port trade limits for the Scarcity modifier |
| `add_ship_classes` | Allows the two new ship classes, Phantom and Seeker |
| `add_port_snapshots` | Saved port prices and their age (Known Ports, route ranking) |
| `add_turn_reminder` | The opt-in "your turns are full" message |
| `add_upgrade_target` | The saved upgrade target |

None of them deletes data, and each can be run again safely.

**6. Turn maintenance mode off.** Within about 6 minutes the scheduler brings every ship within its new ship class
limits (if the round is over, when the next round starts, because the scheduler is held between rounds). Each class now
stops at 35 to 50 per component instead of 50 for everyone: a Scout's hull and armour at 35, a Warship's cloak at 35, a
Balanced ship at 45 on everything. Levels above a limit are sold back at the usual half refund, and the captain gets an
inbox message saying what was sold and for how much. To raise a limit (up to 50), set it under `ship_types.caps` in
`config/local.php` before you turn maintenance off; the example above `ship_types` in `config/config.php` shows how.

There is nothing else to do. The one new scheduled task (`turns_full_reminder`) runs with the others, so cron and
webcron stay as they are. Every new setting has a default, and `config/local.php` keeps working unchanged. The new
settings are on Admin -> Settings, except `ship_types.caps`, `known_ports.stale_hours` and the new modifiers' defaults,
which go in `config/local.php` ([ADMIN_GUIDE.md](ADMIN_GUIDE.md#settings-and-configuration)).

#### What changes for existing players

The upgrade changes some players' ships and planets the moment it goes live. Nothing else in their accounts changes:
credits, cargo, planets, teams, trade routes and skills stay as they were.

- Ship levels above the new class limits are sold back. Each class now stops at 35 to 50 per component (the Upgrades
  page shows the limit, "12 of 35"), and every level above it is sold back at the usual half refund, within about 6
  minutes of maintenance being switched off (or of the next round starting, if the round is over). Energy, fighters,
  torpedoes and armour points the lower levels cannot hold go with them. The captain gets an inbox message listing what
  was sold and for how much. Levels within the limits are not touched.
- The refunds can be very large. Each level costs half as much again as the one before, so the highest levels are by
  far the most expensive: a ship cut from level 48 to 45 on all ten components gets back about 2 trillion credits, and
  a Scout cut from hull 42 and armour 40 to 35 gets about 33 billion. Those credits can be spent on anything else in
  the game, such as planets, fighters or a refit into another class. If that would upset the balance of your round,
  raise the limits in `ship_types.caps` (step 6) before switching maintenance off, and only the levels above your
  limits are sold back.
- The levels cannot be bought back above the class limit. A captain who wants the old levels can refit at a starbase
  into a class whose limit is higher for that component.
- Any planet in sector 1 moves to a random sector outside Federation space and starbases, still owned by the same
  player, with any ship landed on it.
- Known ports start without prices. Ports a ship knew before the upgrade are kept, but their prices are only saved the
  next time it docks or trades there, so the route ranking on the Trade Routes page starts empty and fills in as
  captains visit ports.
- The turns-full reminder and the saved upgrade target are each captain's choice, and both start off.

Players will notice these changes:

- Ship class limits, shown on the Upgrades page ("12 of 35"), and two new classes, Phantom (stealth) and Seeker
  (detection), each with its own ship picture.
- Ship refit at starbases, to change a ship's class.
- Port prices are remembered with their age (Known Ports), and the Trade Routes page ranks loops by credits per turn
  from those prices.
- A warning before stored turns are full, with an optional inbox reminder.
- A saved upgrade target showing the credits still needed, and buying or selling several upgrade levels at once.
- Sell All and Refill at ports, the Planet Triage table, unread messages that stand out, and the round's rules shown on
  the pages they affect.
- New universe modifiers for future rounds: Scarcity, Wreck Fields and Fuel-Starved (Admin -> Universe).

The full list is in [CHANGELOG.md](CHANGELOG.md).

If something goes wrong, keep maintenance mode on, restore the backup from step 3 (Admin -> Backups), and put the 2.2.0
files back. A database updated for 3.0.0 is not meant to be used with 2.2.0.

### Upgrading from 3.2.x to 3.3.0

3.3.0 (in development) has no breaking changes: PHP 8.4 and PostgreSQL 16 stay the minimums, `config/local.php` keeps working
as it is, and every new setting has a default. So far it needs **eight database updates**. Copy the release over the old folder
as in [Upgrading](#upgrading) above, then open **Admin -> Database** and **Apply**:

| Update | What it does |
|---|---|
| `add_lottery` | The galaxy lottery's draws and tickets (the tables `lottery_draws` and `lottery_tickets`) and the `lottery_draw` scheduler task |
| `add_planet_markets` | Planet markets: which planets are open as markets and who may buy (the table `planet_markets`), and the price and reserve of each good (`planet_market_goods`) |
| `add_self_destruct` | Self-destruct: when a captain last scuttled their ship (the column `ships.last_self_destruct_at`), for the cooldown before the next time |
| `add_alert_email` | Alert emails: a captain's choice (`ships.alert_email`), when the last email went out (`ships.alert_emailed_at`) and which alerts still wait for one (`messages.alert_email_due`) |
| `add_damage_ranking` | The damage ranking: each ship's round totals of ships and fighters destroyed, planet fighters destroyed and planets taken (four `round_*` columns on `ships`) |
| `add_ship_docked` | Docked ships: which starbase a ship is docked at and since when (`ships.docked_sector`, `ships.docked_at`), so the Federation tow in sector 1 can wait for it |
| `add_ship_replaced_by` | Starting over after a lost ship: links a retired ship to the ship that replaced it (`ships.replaced_by`), so a ban goes on the captain's live ship |
| `add_player_badges` | Achievement badges: the badges each ship has earned and the tier of each (the table `player_badges`) |

None of them deletes anything, and each can be run again safely. Until `add_lottery` is applied nothing breaks, but the Lottery page says that
the update is needed, the menu has no Lottery link and no draw runs. Until `add_planet_markets` is applied nothing breaks
either: the Market box on a planet's Manage page says the update is needed and no planet shows a market, and until `add_self_destruct` is applied the Self-destruct page says the same and nothing can be scuttled. Until `add_alert_email` is applied the Status page does not offer alert emails and none are sent, and until `add_damage_ranking` is applied no fight is counted and the Rankings page has no Damage tab. Until `add_ship_docked` is applied the Federation tow does not wait for ships docked at the starbase. The lottery's nine
settings (`lottery.*`) are in the new **Lottery** group on **Admin -> Settings**, and the two for planet markets
(`planet_market.enabled` and `planet_market.max_price`) are in the **Planets** group. The three for self-destruct (`self_destruct.*`) are in a new **Self-destruct** group, the three alert-email settings (`alerts.email_enabled`, `alerts.email_away_minutes` and `alerts.email_min_gap_minutes`) are in **Player alerts**, and the five for the damage ranking (`rankings.damage.*`: its switch and four weights) are in a new **Rankings** group, and the tow's waiting time for a docked ship (`starbase.tow_wait_minutes`) is in **Starbase prices**, and the switch for badges (`badges.enabled`) is in **Features**, which brings the page to
176 settings in 22 groups. The draws run from the scheduler (see
[Run the scheduler from cron](#7-run-the-scheduler-from-cron)) and need nothing else set up; the weekly draw is on Mondays and
the mega draw on the 1st of the month, both at 00:00 in the server's time zone.

Until `add_player_badges` is applied nothing breaks: no badges are earned, the profile has no badge case and the API's `badges`
is `null`. Once it is applied, the first time a profile or the API shows badges (or the milestone check runs, every 30 minutes) turns what
players had already reached into badges, so nobody starts from zero.

### Upgrading from 3.1.x to 3.2.0

3.2.0 has no breaking changes: PHP 8.4 and PostgreSQL 16 stay the minimums, `config/local.php` keeps working as it is, and
every new setting has a default. It needs **ten database updates**. Copy the release over the old folder
as in [Upgrading](#upgrading) above, then open **Admin -> Database** and **Apply**. Coming from 3.0.x, the two 3.1.0 updates
([below](#upgrading-from-30x-to-310)) are pending too, and one **Apply** runs them all together:

| Update | What it does |
|---|---|
| `add_free_rebuild` | When each ship last had a free rebuild (the column `ships.last_free_rebuild_at`) |
| `add_planet_scans` | What each ship found when it scanned another player's planet (the table `planet_scans`) |
| `add_planet_independence` | When each planet was last tended, the warning and roll state, when it broke away, and the planet's own unrest switch (five `planets` columns), and the `planet_independence` scheduler task |
| `add_missions` | What each player has done this round (the table `player_counters`) and the goal missions they have claimed (the table `mission_claims`) |
| `add_forced_password_reset` | The switch that makes a player change their password at their next login (the column `ships.must_change_password`) |
| `add_contacts_blocks` | Each player's saved contacts and block list (the tables `player_contacts` and `player_blocks`) |
| `add_contact_requests` | The requests players send to the admin from Contact the admin (the table `contact_requests`) |
| `add_mission_settings` | What the admin changes on Admin -> Missions: each mission's on/off switch, goals, rewards, name and text (the table `mission_settings`) |
| `add_component_damage` | The levels each ship has lost on damaged components, repaired at starbases or slowly at the captain's own planets (the table `ship_component_damage`) |
| `add_combat_replay` | The seed and the inputs of each fight that used chance in combat, so Admin -> Replays can play it again (the columns `attack_logs.seed` and `attack_logs.replay`) |

They delete nothing and can be run again safely. Until an update is applied nothing breaks, but the feature behind it
waits, and each update says so in its own way.

Until `add_free_rebuild` is applied, the free rebuild for small ships does not happen: a destroyed ship without an
escape pod is gone, as before. Its three settings are in the **Free rebuild** group on **Admin -> Settings**
(`rebuild.enabled`, `rebuild.max_average_level`, `rebuild.cooldown_days`). Until `add_planet_scans` is applied, another
player's planet shows ??? for everything except its name, owner and base, and planet scans are refused. The setting is
`planet_scan.turns` in the **Planets** group. Until `add_planet_independence` is applied, no planet breaks away; its
five settings (`planet_independence.enabled`, `days_without_base`, `days_with_base`, `warning_days`,
`daily_chance_pct`) are in the **Planets** group too, and existing planets start their "untended" clock when it is
applied.

Until `add_missions` is applied, nothing is counted and the Missions page asks the admin to apply it; its eight
settings (`missions.enabled`, `missions.trader_min_value` and six `missions.reward_*`) are in the new **Missions**
group. Until `add_mission_settings` is applied, every mission plays on its defaults and Admin -> Missions asks for the
update before it can save a mission. Until `add_contact_requests` is applied, the Contact the admin page and
Admin -> Contact ask for the update. Its two settings (`contact.daily_limit` and `contact.email_admin`) are in the
**Communication** group, and the optional email address is `contact.admin_email` in `config/local.php`.

Until `add_component_damage` is applied, ships have no damaged components, the Repairs section of the Upgrades page
only sells armour points, and component repairs are refused with a message that names the update. Its five settings
(`repairs.armor_price`, `repairs.component_pct`, `repairs.planet_enabled`, `repairs.planet_armor_pct`,
`repairs.planet_component_hours`) are in the new **Repairs** group, and the `planet_repair` scheduler task needs no
setup. Until `add_combat_replay` is applied, fights are logged without a seed or a replay and Admin -> Replays asks for
the update; chance in combat itself is off by default, and its 20 settings (`combat_chance.*`) are in the new **Chance
in combat** group. Until `add_forced_password_reset` is applied, the player editor's "must change password" switch is
not offered. Until `add_contacts_blocks` is applied, messages work as before (nobody is blocked), but the Contacts page
asks for the update and the contact and block buttons are hidden.

**Admin -> Settings now lists 136 settings** in 17 groups (3.1.0 listed 78); the new ones are in the **Free rebuild**, **Missions**,
**Repairs** and **Chance in combat** groups and in **Planets**, **Travel**, **Starbase prices** and **Communication**. Back up first (Admin ->
Backups); if something goes wrong, restore that backup.

### Upgrading from 3.0.x to 3.1.0

3.1.0 has no breaking changes: PHP 8.4 and PostgreSQL 16 stay the minimums, `config/local.php` keeps working as it is, and
every new setting has a default. It needs two database updates. Copy the release over the old folder as in
[Upgrading](#upgrading) above, then open **Admin -> Database** and **Apply**:

| Update | What it does |
|---|---|
| `add_explored_sectors` | The table `ship_explored_sectors` (each ship's record of the sectors it has visited or scanned, with what it saw), and the switch to hide the hazard summary |
| `add_blind_navigation` | The survey probes a ship carries (the column `ships.dev_surveyprobe`) |

Neither deletes data, and each can be run again safely. Until they are applied nothing breaks, but the hazard summary
stays empty and survey probes are shown as unavailable (they cannot be bought or launched until `add_blind_navigation`
is applied). The explored-sector record fills as captains travel and scan. If an update says it could not get a table
lock, **Open transactions** on that page lists the connections in the way. The wait and the run time are the new
`database.migration_lock_timeout` (default 10 seconds) and `database.migration_statement_timeout` (default 120) in
`config/local.php`.

3.1.0 also brings a few changes that need nothing set. Every page now fills the browser window, and an admin can cap
the width (Admin -> Settings -> Look, `ui.max_width`, 0 = the whole window). That group also has the Deep Space page
style (`ui.deep_space`, off by default), a dark panel with a sidebar menu for the game and the admin pages.
**Admin -> Images** lets you replace the game's pictures with your own. Uploads are kept in `storage/art/` (`art.dir`,
or `ART_DIR`), which upgrades leave alone like `config/local.php`, and the PHP `gd` extension with WebP support is
needed (see Requirements). Blind Navigation is a seventh universe modifier (Admin -> Universe, or
`--blind-navigation`), and survey probes are sold at starbases in every round (25,000 credits each,
`starbase.survey_probe_price`, and `devices.max_survey_probes` and `devices.survey_probe_range`, all on
Admin -> Settings). The Galactic Courier now interviews NPCs in big events, with three settings under `news` in
`config/local.php`: `interview_npcs` (default `true`), `npc_ai_answers` (`true`) and `npc_ai_timeout` (15 seconds).
Admin -> Settings now lists 78 settings.

The full list is in [CHANGELOG.md](CHANGELOG.md). If something goes wrong, restore the backup you made first.

## Production checklist

- Choose a long admin password in the installer, and change it on Admin -> Settings (or with
  `scripts/set_admin_password.php`).
- `public/setup/` should not exist once the game is installed.
- Use a strong database password, and give the database user only its own database.
- `config/local.php` holds the database password, so let only the web server's user read it (the installer makes it
  `0640`). Keep `config/` out of the web root, as it is by default.
- Serve the game over HTTPS, and set `app_url` in `config/local.php` (or `APP_URL`) to the https address. The game list
  (Admin -> Game list, [ADMIN_GUIDE.md](ADMIN_GUIDE.md#game-list)) registers the game under this address too (an
  `https://` address with a lower-case host, no port and no trailing slash); the same page can set it for the list when
  you have no shell.
- For the AGPL, set `game.source_url` in `config/local.php` (or `SOURCE_URL`) to the code you actually run.
- Run the scheduler from cron or webcron (step 7).
- Keep the automatic backups on (every 24 hours, the newest 7 kept), and copy them off the server.
- Turn on OPcache for speed. Admin -> Performance shows whether it is on.
- Never commit `.env`, `config/local.php`, real passwords or API keys.

The optional LLM-driven NPCs need an OpenRouter API key, entered on Admin -> NPC Controls, and cron or webcron: the
`llm_worker` task wakes them and issues their API tokens by itself, so no shell or service is needed; see
[ALIGNMENT_AND_NPCS.md](ALIGNMENT_AND_NPCS.md#the-llm-worker).

## Troubleshooting

| Problem | Fix |
|---------|-----|
| `/setup/` or every page says it cannot reach the database | Check PostgreSQL is running. With environment variables, check that the `DB_*` values reach PHP: the web server's own settings, not your shell's (step 3). With the installer, check the `database` section of `config/local.php`. |
| "BlackNova Traders is not installed yet" | The database has no tables, and `public/setup/` is gone. Copy that folder back and open `/setup/`, or install from the command line (step 5). |
| Admin sign-in says no admin password is set | Set one: `/setup/` or `php scripts/set_admin_password.php` (see [Upgrading](#upgrading)). |
| `could not find driver` | The web server's PHP has no `pdo_pgsql`. Install or enable it and restart PHP-FPM or Apache. |
| Synology: "Failed opening required '/home/php/src/../src/autoload.php'" | The portal's document root is `public/`, but Web Station's PHP only sees the document root. Make the project folder the document root, with the Apache back end (step 4). |
| Every page except the front page is 404 | Rewriting is off: enable `mod_rewrite` and `AllowOverride All` (Apache), or add the `try_files` line (nginx). |
| Apache error 500 | Check Apache's error log. If PHP's `display_errors` is on, turn it off in production. |
| Sign-in does not stick | PHP cannot write its session folder, e.g. `sudo chmod 1733 /var/lib/php/sessions` (or check `session.save_path`). |
| Backups fail: "not writable" | Let the web server's user write to `storage/backups`, or set `backup.dir` in `config/local.php` (or `BACKUP_DIR`) to a folder it can write. |
| The galaxy does not move overnight | The scheduler only runs on page loads; set up cron (step 7). `php bin/scheduler.php --list` shows when each task last ran. |
