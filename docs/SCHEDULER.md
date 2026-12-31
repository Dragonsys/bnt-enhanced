# BlackNova Traders Scheduler

The scheduler runs the game's timed tasks, such as handing out turns, producing goods at ports and planets, and paying interest, so the game keeps moving without anyone pressing a button.

## Overview

The scheduler is built into the web application. Out of the box it runs on page loads: each visit checks which tasks are due and runs them, so a basic game needs no cron setup. On a quiet server, where nobody may visit for hours, it is better to run the scheduler every minute from cron. You can do that by calling `/webcron.php?key=...` with curl, which needs no shell or command-line PHP (see [cron with curl](#cron-with-curl-no-command-line-php)), or with `bin/scheduler.php` (see [Running from cron](#running-from-cron)). The optional LLM NPCs need one of the two, because their `llm_worker` task never runs on a page load.

### How It Works

The scheduler runs on page loads through `public/index.php` (unless `scheduler.run_on_page_load` is off), from cron every minute through `/webcron.php` or `bin/scheduler.php`, or both. It stores each task's last run time in the database and only runs a task once its interval has passed. Due tasks run before the page is drawn. Most take a few milliseconds, but a slow one, such as an automatic backup, delays the page that happens to run it, which is one more reason to use cron. If one task fails, the others still run.

### Architecture

`Scheduler` (`src/Core/Scheduler.php`) handles task registration, timing and execution, and `SchedulerTasks` (`src/Core/SchedulerTasks.php`) holds the task implementations themselves. Two tables back them: `scheduler_tasks` keeps the last run time of each task, and `scheduler_log` records every run with its status and duration.

### Execution Flow

```
Page Load → Initialize Scheduler → Check Each Task:
  ├─ Time since last run >= interval? 
  │  ├─ YES → Execute task → Update last_run → Log result
  │  └─ NO  → Skip task (not due yet)
  └─ Continue with normal page rendering
```

## Scheduled Tasks

These are the tasks the scheduler runs. The core economy tasks come first, followed by two tables for the alignment, NPC and other game tasks, and then the housekeeping tasks.

### Turn Generation

This task runs every 2 minutes (`SchedulerTasks::generateTurns()`). It adds `scheduler.turns` turns per cycle (2 by default, also on Admin -> Settings) to every player who signed in within the last 30 days, up to the maximum limit (2500 by default).

It also makes up for time the server was quiet. It works out how many cycles were missed since the last run and adds turns for all of them, so 10 minutes of silence adds 5 cycles' worth. A safety cap limits a single run to 24 hours of turns (1440), so players do not lose turns to downtime or low traffic, and nothing piles up without bound.

### Port Production

This task runs every 2 minutes (`SchedulerTasks::portProduction()`). Each port type refills its own product (ore, organics, goods or energy) by `regeneration_rate` of the gap to its `limit` on every run, whatever it has imported. Each commodity a port buys is used up at `consumption_rate` of the stock it holds. The two rates are equal (0.5%), so a product recovers as fast as an import drains it. Stock never exceeds the per-commodity `limit` (100,000, or 200,000 for energy), and anything above it is clamped on the next run. The settings are `trading.*` in `config/config.php`. In a Scarcity round, ports restock at `modifiers.scarcity.restock_percent` (50%) of that rate.

### Planet Production

This task runs every 2 minutes (`SchedulerTasks::planetProduction()`). Planets produce resources according to how their colonists are allocated. Production, food consumption, population growth or starvation, tax income and capped interest all use the same calculation as the forecast on the planet management page.

When cycles have been missed, the task replays up to 720 of them in order, compounding and food depletion included. At the default two-minute interval that is 24 hours, and older cycles beyond it are discarded. Unowned and empty planets do not produce.

### IGB Interest

This task runs every 2 minutes (`SchedulerTasks::igbInterest()`). It pays `ibank.interest` (0.03%) per cycle on positive balances in the Interplanetary Galactic Bank and charges `ibank.loan_interest` (0.1%) on outstanding loans. Missed cycles compound.

### Rankings Update

This task runs every 30 minutes (`SchedulerTasks::updateRankings()`). It recalculates every ship's score with the same calculation as the player's status page (`Ship::calculateScore`), so the rankings board stays current even for players who have not logged in.

### News Generation

This task runs every 15 minutes (`SchedulerTasks::generateNews()`). It turns recent combat events into news by publishing ship destructions and planet captures from the structured attack logs. A run handles up to 500 unpublished events, including ones older than one interval, and the latest 100 articles are kept. Publication markers stop an event from being published again after it has aged out. Event names and outcomes are public, while locations, cargo and combat details stay private.

Players read the stories at `/news`, which is linked from the game navigation and the front page and, like the rankings, is open to visitors too.

### Fighter Degradation

This task runs every 6 minutes (`SchedulerTasks::degradeFighters()`). Deployed fighters lose 1% per cycle, so nobody can leave a fighter garrison in place forever. The same run clears rogue defences and expired wrecks (Ironman and Wreck Fields rounds). It also sells back any player ship levels above their class limits at the half refund, removes whatever the lower levels cannot hold, and tells the captain by inbox message (`ShipClassCaps::trimAll()`).

### Alignment and NPC tasks

| Task | Interval | Work |
| --- | --- | --- |
| `npc_population` | 10 min | Spawns/respawns NPCs to faction targets, refreshes the sector-graph cache, runs health checks and alerts |
| `npc_scripted_tick` | 2 min | Runs scripted NPCs (and LLM NPCs that fell back); at most 25 NPCs and 200 ms per run |
| `police_dispatch` | 2 min | Assigns police to Wanted ships, recalls units, stands down temporary units |
| `protection_tick` | 10 min | Ends expired respawn shields, applies natural protection exits and grace expiry |
| `news_candidates` | 30 min | Scores recent events into Courier story candidates, creates interview requests, daily digest |
| `rumour_seeds` | 60 min | Expires old rumour seeds and tops up seeds per type |
| `alignment_drift` | 24 h | Applies drift, expires Wanted, renews Pirate Wanted, prunes `npc_action_log` / old events / rate buckets |
| `llm_worker` | 1 min | **Cron runs only** (webcron.php, `bin/scheduler.php`), never page loads: with LLM control on and an OpenRouter key set, wakes LLM-controlled NPCs and lets the Courier write for up to `npc.webcron_seconds` (40 s), and issues or renews their API tokens. Skipped while a long-running `bin/npc-agent.php` holds its lock. Webcron works out the game's API address from the address it was called on; from `bin/scheduler.php` set `app_url` (or the API address on Admin -> NPC Controls), or it uses `http://localhost:8000/api/v1` |

Page loads never call an LLM; see `docs/ALIGNMENT_AND_NPCS.md`.

### Other game tasks

| Task | Interval | Work |
| --- | --- | --- |
| `turns_full_reminder` | 2 min | Sends one inbox message to each captain who asked for it when their stored turns reach `game.max_turns` |
| `alert_email` | 2 min | Emails each captain who asked for it the unread player alerts that came in while they were away, in one message, at most one every `alerts.email_min_gap_minutes` (60); skipped while the mail driver is `none`, `alerts.email_enabled` is off, or until the database update `add_alert_email` is applied |
| `tow_large_ships` | 2 min | Tows ships with a hull above `starbase.max_hull_level` (5), and, when `starbase.max_score` is above 0 (off by default), ships whose stored score is above it, out of sector 1 (not in Citadel Control rounds), and tells each towed captain where it went and why by inbox message. A ship docked at the starbase is left alone until it leaves or until `starbase.tow_wait_minutes` (15) have passed since it docked |
| `planet_repair` | 2 min | Repairs ships that are in a sector with one of their own planets: `repairs.planet_armor_pct` (0.5%) of the armour maximum, at least 1 point, per tick, and one level of each damaged component per `repairs.planet_component_hours` (6) hours; NPC and destroyed ships are skipped; off with `repairs.planet_enabled` (see [PLAYER_GUIDE.md](PLAYER_GUIDE.md)) |
| `random_events` | 60 min | Random events (see [PLAYER_GUIDE.md](PLAYER_GUIDE.md)) |
| `milestone_news` | 30 min | News for player and team milestones, and the badge tiers and badges backfill (issue #267) |
| `lottery_draw` | 10 min | Settles the weekly lottery draw (Mondays 00:00) and the mega draw (the 1st of the month, 00:00) when they are due, pays the winner and opens the next draw; skipped while the lottery is off, in an Ironman round, or until the database update `add_lottery` is applied |
| `planet_independence` | 60 min | Warns the owners of neglected planets about unrest (5 days and 1 day before the earliest day, by Courier message) and, once a planet has gone 14 days untended (30 with a base), rolls its daily chance (20%) to break away, once per planet per 24 hours: ownerless, derelict, 75-100% of its defences kept, a news item. Never for NPC planets or faction capitals and relays; `planet_independence.*` settings; skipped until the database update `add_planet_independence` is applied |
| `round_check` | 1 min | Checks the round's win condition ([ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md)) |

Once a round is over, every task except `round_check`, `cleanup`, `metrics_prune`, `backup` and `update_check` is held until the next round starts.

### Cleanup

The cleanup task runs every 60 minutes (`SchedulerTasks::cleanup()`) and keeps the database tidy. It removes old password reset tokens, logs older than 30 days and team invitations older than 7 days. PHP clears its own sessions.

### Metrics prune

Once a day (`PerformanceMetrics::prune()`), this task deletes the hourly request totals shown on Admin -> Performance, along with `scheduler_log` rows older than `metrics.keep_days` (14).

### Backup

The backup task runs every `backup.auto_hours` (24 by default, or `BACKUP_AUTO_HOURS`; 0 leaves the task out) through `BackupService::autoBackup()`. It saves the whole database to `backup.dir` and deletes the oldest automatic backups beyond `backup.keep` (7). It keeps running after a round is over. On a server without cron, a page load runs it, and that page is slower by as long as the backup takes.

### Update check

Once a day (`UpdateCheck::run()`), this task asks the game's GitHub repository for its latest release and stores the answer. Admin -> Dashboard shows a notice when that release is newer than `src/Version.php`. Nothing is downloaded. You can turn the check off with `update_check.enabled` (Admin -> Settings) or `UPDATE_CHECK=false`, and the request gives up after 5 seconds. See [VERSIONING.md](VERSIONING.md#the-update-check).

## Configuration

Set these in `config/local.php` (never edit `config/config.php`, which upgrades replace):

```php
'scheduler' => [
    'turns' => 2,                   // turns added per 2-minute cycle (also on Admin -> Settings)
    'planets' => 2,                 // planet production interval, in minutes
    'news' => 15,                   // news generation interval, in minutes
    'run_on_page_load' => true,     // false once cron runs the tasks (env SCHEDULER_ON_PAGE_LOAD)
    'cron_fallback_minutes' => 10,  // with page loads off, they still run tasks if cron is silent this long (0 = never)
    'cron_key' => '',               // turns on /cron and /webcron.php: at least 16 characters (env CRON_KEY)
],
```

The other intervals are fixed: turns, ports, IGB interest and towing every 2 minutes, fighter degradation every 6, and rankings every 30. The `ticks`, `ports`, `igb`, `ranking` and `degrade` keys in `config/config.php` are left over from the original game and are not read.

## Running from cron

`bin/scheduler.php` runs the same tasks as a page load, from the command line. Run it every minute. Each task still runs only when its interval has passed, and catch-up works as before. Two overlapping runs never run the same task twice, because each task's row is locked while it runs.

```bash
php bin/scheduler.php                 # run every task that is due; prints what ran
php bin/scheduler.php --list          # each task, its interval, last run and next due, and when cron last ran
php bin/scheduler.php --task=cleanup  # run one task now, due or not
php bin/scheduler.php --quiet         # print errors only (for cron mail)
```

Exit status: 0 means ok, 1 means a task failed (the error is on stderr and in `scheduler_log`), and 2 means it could not run at all (no database connection, database not installed yet, or an unknown task). During maintenance mode it does nothing, just as page loads do.

It reads `config/config.php` and `config/local.php`, like the web server. Environment variables are only needed when the web server gets its settings from them, and then the cron job needs the same `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASS`.

**crontab (Linux):**
```
* * * * * cd /var/www/bnt && php bin/scheduler.php --quiet
```

If the web installer saved the settings in `config/local.php`, the cron job reads them from there and needs no variables. That file is readable only by the web server's user because it holds the database password, so run the job as that user or as root.

**Synology DSM:** the simplest way is [cron with curl](#cron-with-curl-no-command-line-php) below. The tasks then run in Web Station's PHP, and none of the following is needed. To run `bin/scheduler.php` itself, go to Control Panel -> Task Scheduler -> Create -> Scheduled Task -> User-defined script. Set the user to **root**, since another user can't read `config/local.php` and the log shows "Failed opening required .../config/local.php". Set the schedule to daily, every 1 minute, and under Task Settings -> Run command enter:
```
cd /volume1/web/bnt && /usr/local/bin/php84 bin/scheduler.php --quiet
```
- Use the Web Station PHP package's binary (`/usr/local/bin/php84`, `php85` and so on; the game needs PHP 8.4 or newer, and `ls /usr/local/bin/php*` shows what is installed). Plain `php` is DSM's own PHP, which has no PostgreSQL driver and fails with "could not find driver". The extensions ticked in a Web Station profile don't apply to the command line. Check with `/usr/local/bin/php84 -m | grep -E 'pdo_pgsql|mbstring'`, and if one is missing, add `-d extension=pdo_pgsql.so` (or the full path of the `.so` file) after the binary.
- With PostgreSQL in a container (Container Manager), the host name the web site uses, such as `database`, only resolves inside Docker's network, so the task fails with "could not translate host name". Publish the container's port to the NAS (in a Project's YAML, `ports: ["127.0.0.1:5432:5432"]` keeps it off the LAN, and `docker ps` shows what is published) and point only the task at it: `cd /volume1/web/bnt && DB_HOST=127.0.0.1 DB_PORT=5432 /usr/local/bin/php84 bin/scheduler.php --quiet`. The other settings still come from `config/local.php`. If PostgreSQL then answers "no pg_hba.conf entry for host \"127.0.0.1\"", add `host  bnt  bnt  127.0.0.1/32  scram-sha-256` to the file that `docker exec database psql -U postgres -tAc "SHOW hba_file"` names, and reload with `docker exec database psql -U postgres -c "SELECT pg_reload_conf()"`.
- Without `config/local.php`, put all the `DB_*` variables before the binary, as in `DB_NAME=blacknova DB_USER=bnt DB_PASS=secret /usr/local/bin/php84 bin/scheduler.php --quiet`.
- To check it, use `--list` in place of `--quiet`. It shows when cron last ran.

**Once cron is running**, turn off the page-load runs so page loads stop doing the work. Either add this to `config/local.php` (inside the `return [ ... ];`, next to `'database'`), which deploys never overwrite:
```php
    'scheduler' => ['run_on_page_load' => false],
```
or set `SCHEDULER_ON_PAGE_LOAD=false` in the web server's environment, which wins over the file. `cron_fallback_minutes` can go in the same section. As a safety net, page loads take over again whenever the cron runner has not run for `cron_fallback_minutes` (10), so a stopped cron job slows the game down instead of freezing it. Leaving page loads on as well is harmless, because whichever comes first runs a due task and the other skips it.

### Cron with curl (no command-line PHP)

Running PHP from cron is awkward on Synology, on shared hosting, and wherever the web server can reach the database but the host's command line can't. In those cases cron can call the web site instead. `/webcron.php` (or `/cron`, which is the same thing) runs the due tasks in the web server's own PHP, with its extensions, `config/local.php` and database access, and it counts as a cron run just as `bin/scheduler.php` does.

1. Pick a secret key of at least 16 characters, for example from `openssl rand -hex 24` or a password manager.
   `/cron` is off (404) until one is set.
2. Add it to `config/local.php`, inside the `return [ ... ];` next to `'database'`, or set `CRON_KEY` in the web
   server's environment:
   ```php
       'scheduler' => ['cron_key' => 'paste-the-key-here'],
   ```
3. Call it every minute at the site's public address, from a crontab, a web-cron service or, on Synology, a Task Scheduler
   user-defined script (any user, every 1 minute):
   ```
   curl -fsS -o /dev/null "https://bnt.example.com/webcron.php?key=paste-the-key-here"
   ```
   The `-f` flag makes curl fail when a task fails (status 500), so the task's log or cron mail shows it. A key in the URL ends
   up in web server and proxy access logs. To keep it out of them, send it as a header instead:
   `curl -fsS -o /dev/null -H "X-Cron-Key: paste-the-key-here" https://bnt.example.com/webcron.php`.
4. Check it by opening `https://bnt.example.com/webcron.php?list&key=paste-the-key-here` in a browser. It lists each task,
   when it is next due and when the cron runner last ran.
5. Then turn off page-load runs as described above, in the same section:
   `'scheduler' => ['cron_key' => '...', 'run_on_page_load' => false],`.

The answer is plain text: what ran, `Nothing was due.`, or the failures. A wrong or missing key gets 403. The tasks
finish even if curl or a proxy in front (such as Cloudflare, which gives up after 100 seconds) stops waiting, and two
overlapping calls never run the same task twice.

## Database Tables

The scheduler requires these tables (created by `database/migrations/add_scheduler.sql`):

### scheduler_tasks
Tracks last run times for each task:
```sql
CREATE TABLE scheduler_tasks (
    task_name VARCHAR(50) PRIMARY KEY,
    last_run TIMESTAMP NOT NULL DEFAULT NOW(),
    interval_minutes INTEGER NOT NULL,
    enabled BOOLEAN DEFAULT TRUE,
    description TEXT
);
```

### scheduler_log
Logs all scheduler executions:
```sql
CREATE TABLE scheduler_log (
    log_id SERIAL PRIMARY KEY,
    task_name VARCHAR(50) NOT NULL,
    status VARCHAR(20) NOT NULL CHECK (status IN ('success', 'error', 'skipped')),
    result TEXT,
    duration_ms FLOAT,
    run_time TIMESTAMP DEFAULT NOW()
);
```

## How Tasks Are Registered

Tasks are registered in `src/Core/GameSchedule.php` (`GameSchedule::build()`), which both `public/index.php` and `bin/scheduler.php` use:

```php
$scheduler = new Scheduler($db, $config);
$tasks = new SchedulerTasks($db, $config);

// Register scheduled tasks (excerpt)
$scheduler->registerTask('turn_generation', [$tasks, 'generateTurns'], 2);
$scheduler->registerTask('port_production', [$tasks, 'portProduction'], 2);
$scheduler->registerTask('ranking_update', [$tasks, 'updateRankings'], 30);
$scheduler->registerTask('cleanup', [$tasks, 'cleanup'], 60);
// ...
```

`public/index.php` then calls `GameSchedule::build(...)->run()` unless maintenance mode is on or `GameSchedule::runOnPageLoad()` says cron is doing the work.

## Monitoring

**Admin -> Performance** lists every task with its runs, failures and times over the last day, plus what its latest run
reported, so you can follow the tasks without cron's output. For more history, query the log directly.

### View Recent Activity
```sql
SELECT * FROM scheduler_log ORDER BY run_time DESC LIMIT 20;
```

### Check Task History
```sql
SELECT task_name, status, result, duration_ms, run_time
FROM scheduler_log
WHERE task_name = 'turn_generation'
ORDER BY run_time DESC
LIMIT 10;
```

### Verify Tasks Are Running
```sql
SELECT task_name, last_run,
       EXTRACT(EPOCH FROM (NOW() - last_run)) / 60 AS minutes_since_last_run
FROM scheduler_tasks;
```

### Check Task Status
To see which tasks are due, look at the database:
```sql
SELECT 
    task_name,
    last_run,
    EXTRACT(EPOCH FROM (NOW() - last_run)) / 60 AS minutes_ago,
    CASE 
        WHEN EXTRACT(EPOCH FROM (NOW() - last_run)) / 60 >= interval_minutes 
        THEN 'DUE'
        ELSE 'NOT DUE'
    END AS status
FROM scheduler_tasks;
```

## Troubleshooting

### Tasks Not Running

Start with `php bin/scheduler.php --list`, which shows when cron last ran and whether page loads run tasks. With `run_on_page_load` off and `cron_fallback_minutes` at 0, nothing runs unless cron does. After that, check that the database connection works, look for error entries in the `scheduler_log` table, and make sure the task is registered in `src/Core/GameSchedule.php`.

### Task Errors

Look for failures with `SELECT * FROM scheduler_log WHERE status = 'error'`, then read the PHP error log for exceptions and confirm the database connection is healthy. If those show nothing, the cause is probably in the task's own method in `SchedulerTasks.php`.

### Performance Issues

Page loads only run the tasks that are due, but once cron is in place you should turn page-load runs off (`run_on_page_load`). Watch `duration_ms` in `scheduler_log` to spot slow tasks. If one is a problem, you can lengthen its interval or tune its queries in `SchedulerTasks.php`.

## Handling Inactivity and Missed Cycles

The scheduler copes with quiet periods such as server downtime or low traffic by counting the cycles it missed and catching up.

### How It Works

When a task runs, the scheduler works out how many cycles went by since its last run:

```php
$missedCycles = floor(timeSinceLastRun / interval)
```

That number is capped at 720 (24 hours) so a long outage does not cause excessive processing. A task that accepts a `$cycles` parameter receives the missed cycle count:

```php
public function generateTurns(int $cycles = 1): string
{
    $turnsToAdd = $turnsPerCycle * $cycles;
    // ... apply turns
}
```

Tasks without that parameter work as they always did, and a task can set its own limits on top, as turn generation does with its cap of 24 hours' worth of turns.

### Example Scenarios

- Normal operation: the scheduler runs every 2 minutes, which is 1 cycle and adds 2 turns.
- A 10 minute gap: 5 cycles missed, so 10 turns (5 × 2).
- 1 hour of downtime: 30 cycles missed, so 60 turns (30 × 2).
- 24 hours or more of downtime: capped at 720 cycles, so 1440 turns, the 24-hour maximum.

Players therefore don't lose turns to server problems, the game catches up by itself once activity resumes, and the caps keep too much from piling up.

## Why It Works This Way

A basic game needs no cron, because the tasks run on page loads. Cron or webcron is still recommended, and the LLM NPCs need it. Tasks only run when they are due, so the overhead is small when nothing is, and an error in one task does not stop the others. Every run is logged, nothing outside the project is needed, and cron, where used, is a single line. Missed cycles during downtime are accounted for automatically.

## Development

### Adding New Tasks

1. Add the task method to `src/Core/SchedulerTasks.php`:
```php
// Simple task (no cycle awareness)
public function myNewTask(): string
{
    // Task logic here
    // Return status message
    return "Task completed successfully";
}

// Cycle-aware task (handles missed cycles)
public function myCycleAwareTask(int $cycles = 1): string
{
    // Use $cycles to scale the task appropriately
    $amount = $baseAmount * $cycles;
    // ... apply changes
    return "Processed $amount items ($cycles cycles)";
}
```

A task that accepts a `$cycles` parameter automatically receives the missed cycle count, because the scheduler uses reflection to see whether a task takes parameters.

2. Register the task in `GameSchedule::build()` (`src/Core/GameSchedule.php`):
```php
$scheduler->registerTask('my_task', [$tasks, 'myNewTask'], 10); // 10 minutes
```

3. Optionally, add the interval to the config for reference:
```php
'scheduler' => [
    // ...
    'my_task' => 10,
],
```

### Testing Tasks

Tasks run on their own, so to test one, first clear its last run time in the database:
```sql
UPDATE scheduler_tasks SET last_run = NOW() - INTERVAL '1 hour' WHERE task_name = 'my_task';
```
Then trigger it by loading a page (when page loads run tasks), by calling `/webcron.php?key=...`, or by running `php bin/scheduler.php --task=my_task`. The `scheduler_log` table shows the result.

## Security

The scheduler runs with the database credentials from the config, in the same context as the web application. Logs may contain sensitive data, so protect database access. Task methods should validate their inputs and handle errors gracefully.

`/cron` is off until a key of 16 or more characters is set, and the key is compared in constant time. Someone with the key can only run tasks that are already due, and each still runs at most once per interval. Treat the key like a password. In a URL it appears in access logs, so change it if those logs are shared.

## Performance Optimization

Intervals should match how active the game is. Shorter ones make the game more responsive but run tasks more often, and longer ones do the opposite. Watch `duration_ms` in the logs to find slow tasks, use batch operations for large updates, and consider database indexes on tables that are queried often.

## Best Practices

Check `scheduler_log` for errors regularly, and keep intervals reasonable so responsiveness is balanced against server load. Test new tasks in development before deploying them. Tasks should catch exceptions and return error messages, and they should return descriptive status messages so the log is useful.

## Planet economy defaults

Rates apply per `scheduler.planets` interval and are set in `config/config.php` under
`planet_economy`. They are modern balance defaults, not an exact copy of every
historical BNT server's settings. Each cycle works in this order:

1. Produce resources using existing allocations and unit costs (0.01 production
   units per starting colonist, rounded down before allocation).
2. Feed the starting population from stored organics plus this cycle's harvest:
   0.001 organics per colonist, rounded up.
3. If food is sufficient, population grows by 0.05%, rounded down, up to 100 million.
   Otherwise, no growth occurs and 1% die, rounded up, with food clamped to zero.
4. Fed colonies earn 0.001 credits per starting colonist, rounded down. Starving
   colonies earn no tax. Existing savings earn 0.05% interest, rounded down,
   calculated before this cycle's tax is added.
5. Credit growth stops at 10 million without a base or 100 billion with one.
   Existing balances, populations, and stockpiles above their growth caps are
   preserved; consumption and starvation can still reduce them.

Credits stay on the planet and can be collected through the existing transfer
form. Small populations still consume food; integer rounding may prevent growth
or tax income at very small populations. The management page previews one cycle
and warns about food shortages.

## Upgrade an existing database

Back up your database (Admin -> Backups), then open **Admin -> Database** and apply the pending migrations; that
includes `add_planet_economy_news`. From a shell, if you prefer, with your own connection details:

```bash
psql -h localhost -U bnt -d blacknova -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_planet_economy_news.sql
```

This migration can be run again safely. It installs the scheduler and attack-log prerequisites if they are missing,
adds durable news publication markers and registers the news task, while keeping
existing planets, credits, news and task schedules as they are. Fresh databases get
these changes from `database/schema.sql`. The first news runs backfill qualifying attack
history in batches, and news that was created by hand is not matched to old events.

## Regression tests

With PHP, the bundled autoloader, PostgreSQL client tools, and a disposable server:

```bash
PGHOST=localhost PGPORT=5432 PGUSER=bnt python3 -m unittest discover -s tests -v
```

The role must be allowed to create databases. Tests create and remove separate
databases and test growth, starvation, caps, catch-up, simultaneous requests,
rollback, news retention, HTML escaping, migration reruns, and authenticated pages.
