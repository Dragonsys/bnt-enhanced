# Installing BlackNova Traders

This guide sets up a new server and keeps it up to date. There are two ways to install: the **web installer**, which
needs no terminal on the server (shared hosting, a NAS), and the **command line**. Both end in the same place.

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

- **PHP 8.1 or newer** with these extensions:
  - `pdo_pgsql`, the PostgreSQL driver;
  - `mbstring`;
  - `zlib`, for backups;
  - `openssl`, for SMTP over TLS;
  - `curl`, only for the optional LLM NPC worker.
- **PostgreSQL 12 or newer.**
- **A web server** that sends every request for a missing file to `public/index.php`. Apache with `mod_rewrite`,
  nginx, Synology Web Station and PHP's built-in server all work.

There are no third-party PHP packages and Composer is not needed: classes load through `src/autoload.php`.

On Debian or Ubuntu, `sudo apt install php-pgsql php-mbstring` installs the driver and mbstring. Use the packages that
match your PHP version, for example `php8.2-pgsql`. Check that the driver is there:

```bash
php -r 'var_export(PDO::getAvailableDrivers());'   # must include 'pgsql'
```

The web server's PHP needs the driver as well as the command line's. After enabling it, restart PHP-FPM or Apache.
Installing the PostgreSQL client alone does not give PHP the driver.

## 1. Get the code

```bash
git clone https://github.com/Dragonsys/bnt-enhanced.git blacknova
cd blacknova
```

You can also download the code and copy it to the server. Only the `public/` folder should be reachable from the web.
The rest (`config/`, `src/`, `database/`, `storage/`) stays outside the web root.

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

Settings come from **environment variables**, with defaults in `config/config.php`. The game does **not** read a `.env`
file by itself. `.env.example` lists every variable with a comment; give the values to PHP in one of the ways below.

| Variable | Default | What it is |
|----------|---------|------------|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | `localhost`, `5432`, `blacknova`, `bnt`, `bnt` | The database |
| `ADMIN_PASSWORD_HASH` | the hash of `secret` | The admin password. **Change it before you install.** |
| `APP_URL` | empty | The public address, used in emailed links, e.g. `https://bnt.example.com` |
| `SOURCE_URL` | `https://github.com/Dragonsys/bnt-enhanced` | Where players can get the code you run (the AGPL requires it; see the README) |
| `SCHEDULER_ON_PAGE_LOAD` | `true` | Set to `false` once cron runs the scheduler ([step 7](#7-run-the-scheduler-from-cron)) |
| `BACKUP_DIR`, `BACKUP_AUTO_HOURS` | `storage/backups`, `24` | Where backups go and how often one is made automatically (`0` = never) |
| `MAIL_*` | email off | See [Outgoing email](#outgoing-email) |

Make the admin password hash with:

```bash
php -r "echo password_hash('your_password', PASSWORD_DEFAULT) . PHP_EOL;"
```

**Giving the variables to the web server.** Pick whichever your server allows:

- **Apache:** add `SetEnv DB_PASS your_secure_password` lines to the virtual host.
- **nginx with PHP-FPM:** add `fastcgi_param DB_PASS your_secure_password;` lines to the PHP `location` block, or
  `env[DB_PASS] = your_secure_password` lines to the PHP-FPM pool file. nginx reads `$` as the start of a variable,
  so put `ADMIN_PASSWORD_HASH` (which contains `$` signs) in the pool file, in quotes, rather than in nginx.
- **No access to the server's configuration** (shared hosting, Synology Web Station): edit the defaults in
  `config/config.php` instead. The hash goes in `'admin_password'` under `'security'`. Remember the edit when you
  update the code, because a new version replaces the file.

**Giving them to command-line scripts.** `scripts/init_db.sh`, `scripts/create_universe.php`, `bin/scheduler.php` and
`scripts/backup.php` need the same values. Copy `.env.example` to `.env`, fill it in, and load it into the shell first. Keep `ADMIN_PASSWORD_HASH` in single
quotes there, or the shell will mangle its `$` signs:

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
        fastcgi_pass unix:/var/run/php/php8.2-fpm.sock;   # your PHP-FPM socket
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

**Synology Web Station:** create a virtual host (or a folder under the `web` share) whose document root is the
`public` folder, with a PHP 8.1+ profile that has the `pdo_pgsql` extension ticked.

**Trying it locally:** PHP's built-in server needs no web server at all:

```bash
php -S localhost:8000 -t public public/router.php
```

**Permissions.** The web server's user must be able to read the whole folder. It must be able to write `storage/`
(backups; created on first use) and PHP's session folder.

## 5. Install the database schema

### With the web installer (no terminal)

Open the game in a browser. While the database is empty, every page sends you to **`/setup`**. Enter the admin
password and click **Install database schema**.

The installer loads `database/schema.sql` in one transaction, so if anything fails nothing is changed. It records
every migration as applied and signs you in as admin. It refuses to run once the database has any table, so it cannot
damage a running game.

If `/setup` says it **cannot reach the database**, the `DB_*` settings (step 3) are wrong or not reaching PHP. The
connection error is shown on the page.

### From the command line

```bash
./scripts/init_db.sh
```

The script creates the database if it is missing (the user needs the right to do that), loads the schema and records
the migrations as applied. It uses the `DB_*` variables from the shell (step 3). To do the same by hand:

```bash
psql -h localhost -U bnt -d blacknova -v ON_ERROR_STOP=1 --single-transaction -f database/schema.sql
```

Loaded by hand, the migrations are not recorded. **Admin -> Database** then shows them all as pending, and applying
them is safe ([Upgrading](#upgrading)).

`database/schema.sql` is the complete schema for a **new** database. The files in `database/migrations/` are only for
upgrading an existing one. Never load the full schema into a database that already has the game in it.

## 6. Create the universe

### In the browser

Sign in at **`/admin/login`** (the web installer has already signed you in) and open **Admin -> Universe**. With no
universe yet it shows **Create the universe**, where you choose:

- **game mode** and its settings (round length, starting turns and credits, production, the mode's target);
- **map layout**;
- **modifiers** (Living Galaxy, Smuggling, Sudden Death / Ironman);
- number of **sectors** and **planets** (default 1,000 and 200; up to 5,000 sectors, config `game.sector_max`).

Creating it takes a few seconds and starts round 1. The admin dashboard reminds you while there is no universe.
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
| `--reset=keep_players`, `--reset=wipe_all` | | Rebuild an existing universe (below) |

**Starting over** is on the same page: reset the universe and either keep the players (a new map; accounts, ships,
credits, teams and news stay and every ship moves to sector 1) or start a new game (every player and NPC account is
deleted). It needs the admin password and `RESET` typed to confirm. **Make a backup first** (Admin -> Backups): a reset
cannot be undone. From the command line the same is `--reset=keep_players` or `--reset=wipe_all`. See [ADMIN_GUIDE.md](ADMIN_GUIDE.md#universe-and-rounds).

## 7. Run the scheduler from cron

Turns, production, interest, NPCs, events, round endings and backups run as timed tasks. Out of the box they run
when someone loads a page. That works, but a quiet galaxy stands still. Run them every minute from cron instead:

```cron
* * * * * cd /var/www/blacknova && php bin/scheduler.php --quiet
```

Give the cron job the same `DB_*` variables as the web server. Once it runs, set `SCHEDULER_ON_PAGE_LOAD=false`.
[SCHEDULER.md](SCHEDULER.md#running-from-cron) has the details, including the Synology Task Scheduler setup and what
each task does.

## 8. Play

Open the game's address. New players sign up on the front page (email, password, captain's name and one of four ship
types) and start in sector 1. The admin panel is at `/admin`.

## Outgoing email

Email is only used for **password reset** links. Each link lasts 60 minutes. An account gets at most 3 emails an hour,
and one address may ask 5 times a minute (`password_reset.*`). Without email, an admin can make a reset link instead: Admin -> Players -> Edit -> **Create reset link**.

Settings (environment or `config/config.php`). Until `MAIL_DRIVER` is set, no email is sent:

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

1. **Back up:** Admin -> Backups -> Make a backup, or `php scripts/backup.php --note="before upgrading"`.
2. Replace the code with the new version (`git pull`), keeping your configuration.
3. **Apply the migrations.** Open **Admin -> Database**; the dashboard reminds you when migrations are pending. It
   lists every file in `database/migrations/` as applied or pending. **Apply** runs the pending ones in order, each in
   its own transaction. If one fails, it is rolled back, the ones after it are not run, and the error is shown.

   A server installed before migrations were recorded shows them all as pending the first time. Applying them all is
   safe, because every migration can run again without changing what is already there.

Read [CHANGELOG.md](CHANGELOG.md) for what changed. Moving from the original PHP/MySQL BlackNova is covered in
[MIGRATION.md](MIGRATION.md): there is no database import, so start with a fresh database.

## Production checklist

- **Admin password:** set `ADMIN_PASSWORD_HASH`. The default password is `secret`.
- **Database password:** set a strong `DB_PASS`. Give the database user only its own database.
- **HTTPS and email links:** serve the game over HTTPS, and set `APP_URL` to the https address.
- **AGPL:** set `SOURCE_URL` to the code you actually run.
- **Scheduler:** run it from cron (step 7).
- **Backups:** keep the automatic backups on (every 24 hours, the newest 7 kept), and copy them off the server.
- **Speed:** turn on OPcache. Admin -> Performance shows whether it is on.
- **Secrets:** never commit `.env`, real passwords or API keys.

The optional LLM-driven NPCs have their own setup (an OpenRouter key and a worker service); see
[ALIGNMENT_AND_NPCS.md](ALIGNMENT_AND_NPCS.md).

## Troubleshooting

| Problem | Fix |
|---------|-----|
| `/setup` or every page says it cannot reach the database | Check PostgreSQL is running and that the `DB_*` values reach PHP: the web server's own settings, not your shell's (step 3). |
| `could not find driver` | The web server's PHP has no `pdo_pgsql`. Install or enable it and restart PHP-FPM or Apache. |
| Every page except the front page is 404 | Rewriting is off: enable `mod_rewrite` and `AllowOverride All` (Apache), or add the `try_files` line (nginx). |
| Apache error 500 | Check Apache's error log. If PHP's `display_errors` is on, turn it off in production. |
| Sign-in does not stick | PHP cannot write its session folder, e.g. `sudo chmod 1733 /var/lib/php/sessions` (or check `session.save_path`). |
| Backups fail: "not writable" | Let the web server's user write to `storage/backups`, or set `BACKUP_DIR` to a folder it can write. |
| The galaxy does not move overnight | The scheduler only runs on page loads; set up cron (step 7). `php bin/scheduler.php --list` shows when each task last ran. |
