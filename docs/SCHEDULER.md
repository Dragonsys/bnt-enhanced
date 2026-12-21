# BlackNova Traders Scheduler

The scheduler system manages automated game tasks that run periodically to keep the game running smoothly.

## Overview

The scheduler is **integrated into the web application**. Out of the box it runs on page loads: it checks which tasks are due and executes them, so a basic game needs no cron setup. On a quiet server, where nobody may visit for hours, run it every minute from cron instead, either by calling `/webcron.php?key=...` with curl (no shell or command-line PHP needed; see [cron with curl](#cron-with-curl-no-command-line-php)) or with `bin/scheduler.php` (see [Running from cron](#running-from-cron)). The optional LLM NPCs need one of the two: their `llm_worker` task never runs on a page load.

### How It Works

1. **Automatic Execution**: The scheduler runs on page loads via `public/index.php` (unless `scheduler.run_on_page_load` is off), and/or every minute from cron via `/webcron.php` or `bin/scheduler.php`
2. **Smart Timing**: It tracks last run times in the database and only executes tasks when their interval has elapsed
3. **Mostly quick**: Due tasks run before the page is drawn; most take milliseconds, but a slow one (such as an automatic backup) delays the page that runs it, which is one more reason to use cron
4. **Error Resilient**: If one task fails, others continue to run

### Architecture

- **`Scheduler`** (`src/Core/Scheduler.php`): Manages task registration, timing, and execution
- **`SchedulerTasks`** (`src/Core/SchedulerTasks.php`): Contains the actual task implementations
- **Database Tables**: 
  - `scheduler_tasks`: Tracks last run times for each task
  - `scheduler_log`: Logs all task executions with status and duration

### Execution Flow

```
Page Load → Initialize Scheduler → Check Each Task:
  ├─ Time since last run >= interval? 
  │  ├─ YES → Execute task → Update last_run → Log result
  │  └─ NO  → Skip task (not due yet)
  └─ Continue with normal page rendering
```

## Scheduled Tasks

The scheduler handles the following tasks:

### Turn Generation
- **Interval**: Every 2 minutes
- **Function**: Adds `scheduler.turns` turns per cycle (2 by default; Admin -> Settings) to every player who signed in within the last 30 days
- **Details**: Players receive turns up to the maximum limit (2500 by default)
- **Method**: `SchedulerTasks::generateTurns()`
- **Missed Cycles**: Automatically accounts for periods of inactivity
  - Calculates how many scheduler cycles were missed since last run
  - Adds turns for all missed cycles (e.g., if 10 minutes passed, adds 5 cycles worth of turns)
  - Safety cap: Maximum 24 hours worth of turns (1440 turns) can be added at once
  - Prevents players from losing turns due to server downtime or low traffic

### Port Production
- **Interval**: Every 2 minutes
- **Function**: Ports generate commodities
- **Details**: Each port type refills its own product (ore, organics, goods, energy) by `regeneration_rate` of the gap to its `limit` per run, whatever it has imported. Each commodity it buys is consumed by `consumption_rate` of the stock it holds. The two rates are equal (0.5%), so a product recovers as fast as an import drains. Stock never exceeds the per-commodity `limit` (100,000; energy 200,000) and anything above it is clamped on the next run. Settings: `trading.*` in `config/config.php`. In a Scarcity round, ports restock at `modifiers.scarcity.restock_percent` (50%) of that rate.
- **Method**: `SchedulerTasks::portProduction()`

### Planet Production
- **Interval**: Every 2 minutes
- **Function**: Planets produce resources based on colonist allocation
- **Details**: Production, food consumption, population growth/starvation, tax income, and capped interest share the same calculation shown in the planet management forecast.
- **Missed cycles**: Replays up to 720 cycles in order, including compounding and food depletion; at the default two-minute interval this is 24 hours. Older excess cycles are discarded. Unowned and empty planets do not produce.
- **Method**: `SchedulerTasks::planetProduction()`

### IGB Interest
- **Interval**: Every 2 minutes
- **Function**: Applies interest to Interplanetary Galactic Bank accounts
- **Details**: Pays `ibank.interest` (0.03%) per cycle on positive balances and charges `ibank.loan_interest` (0.1%) on outstanding loans; missed cycles compound
- **Method**: `SchedulerTasks::igbInterest()`

### Rankings Update
- **Interval**: Every 30 minutes
- **Function**: Recalculates every ship's score, so the rankings board is current for players who have not logged in
- **Details**: Uses the same calculation as the player's status page (`Ship::calculateScore`).
- **Method**: `SchedulerTasks::updateRankings()`

### News Generation
- **Interval**: Every 15 minutes
- **Function**: Creates news from recent combat events
- **Details**: Publishes ship destructions and planet captures from structured attack logs. Processes up to 500 unpublished events per run, including events older than one interval. Keeps the latest 100 articles. Publication markers prevent replay after retention; event names and outcomes are public, but locations, cargo, and combat details remain private.
- **Player feed**: `/news`, linked from the game navigation and the front page; open to visitors too, like the rankings.
- **Method**: `SchedulerTasks::generateNews()`

### Fighter Degradation
- **Interval**: Every 6 minutes
- **Function**: Deployed fighters decay over time, and the ship class limits are enforced
- **Details**: 1% degradation per cycle to prevent indefinite fighter deployments. The same run clears rogue defences and expired wrecks (Ironman and Wreck Fields), and sells back player ship levels above their class limits at the half refund, removing what the lower levels cannot hold and telling the captain by inbox message (`ShipClassCaps::trimAll()`)
- **Method**: `SchedulerTasks::degradeFighters()`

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
| `tow_large_ships` | 2 min | Tows ships with a hull above `starbase.max_hull_level` (5), and, when `starbase.max_score` is above 0 (off by default), ships whose stored score is above it, out of sector 1 (not in Citadel Control rounds), and tells each towed captain where it went and why by inbox message |
| `planet_repair` | 2 min | Repairs ships that are in a sector with one of their own planets: `repairs.planet_armor_pct` (0.5%) of the armour maximum, at least 1 point, per tick, and one level of each damaged component per `repairs.planet_component_hours` (6) hours; NPC and destroyed ships are skipped; off with `repairs.planet_enabled` (see [PLAYER_GUIDE.md](PLAYER_GUIDE.md)) |
| `random_events` | 60 min | Random events (see [PLAYER_GUIDE.md](PLAYER_GUIDE.md)) |
| `milestone_news` | 30 min | News for lifetime trade milestones |
| `planet_independence` | 60 min | Warns the owners of neglected planets about unrest (5 days and 1 day before the earliest day, by Courier message) and, once a planet has gone 14 days untended (30 with a base), rolls its daily chance (20%) to break away, once per planet per 24 hours: ownerless, derelict, 75-100% of its defences kept, a news item. Never for NPC planets or faction capitals and relays; `planet_independence.*` settings; skipped until the database update `add_planet_independence` is applied |
| `round_check` | 1 min | Checks the round's win condition ([ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md)) |

Once a round is over, every task except `round_check`, `cleanup`, `metrics_prune`, `backup` and `update_check` is held until the next round starts.

### Cleanup
- **Interval**: Every 60 minutes
- **Function**: Maintains database hygiene
- **Details**: Removes old password reset tokens, logs older than 30 days and team invitations older than 7 days (PHP clears its own sessions)
- **Method**: `SchedulerTasks::cleanup()`

### Metrics prune
- **Interval**: Every 24 hours
- **Details**: Deletes the hourly request totals (Admin -> Performance) and `scheduler_log` rows older than `metrics.keep_days` (14)
- **Method**: `PerformanceMetrics::prune()`

### Backup
- **Interval**: Every `backup.auto_hours` (24 by default, `BACKUP_AUTO_HOURS`; 0 leaves the task out)
- **Details**: Makes an automatic backup of the whole database in `backup.dir` and deletes the oldest automatic backups beyond `backup.keep` (7). It keeps running after a round is over. On a server without cron a page load runs it, which makes that page slower by the time a backup takes.
- **Method**: `BackupService::autoBackup()`

### Update check
- **Interval**: Every 24 hours
- **Details**: Asks the game's GitHub repository for its latest release and stores it; Admin -> Dashboard shows a notice when it is newer than `src/Version.php`. Nothing is downloaded. Off with `update_check.enabled` (Admin -> Settings) or `UPDATE_CHECK=false`. The request gives up after 5 seconds. See [VERSIONING.md](VERSIONING.md#the-update-check).
- **Method**: `UpdateCheck::run()`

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

The other intervals are fixed: turns, ports, IGB interest and towing every 2 minutes, fighter degradation every 6, rankings every 30. (`ticks`, `ports`, `igb`, `ranking` and `degrade` in `config/config.php` are left over from the original game and not read.)

## Running from cron

`bin/scheduler.php` runs the same tasks as a page load, from the command line. Run it **every minute**: each task still only runs when its interval has passed, and catch-up works as before. Two runs that overlap never run the same task twice (each task's row is locked while it runs).

```bash
php bin/scheduler.php                 # run every task that is due; prints what ran
php bin/scheduler.php --list          # each task, its interval, last run and next due, and when cron last ran
php bin/scheduler.php --task=cleanup  # run one task now, due or not
php bin/scheduler.php --quiet         # print errors only (for cron mail)
```

Exit status: 0 ok, 1 a task failed (the error is on stderr and in `scheduler_log`), 2 cannot run (no database connection, database not installed yet, unknown task). During maintenance mode it does nothing, as page loads do.

It reads `config/config.php` and `config/local.php`, like the web server. Environment variables are only needed if the web server gets its settings from them: then give the cron job the same `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASS`.

**crontab (Linux):**
```
* * * * * cd /var/www/bnt && php bin/scheduler.php --quiet
```

If the web installer saved the settings in `config/local.php`, the cron job reads them from there and needs no variables. That file is readable only by the web server's user (it holds the database password), so run the job as that user or as root.

**Synology DSM:** the simplest way is [cron with curl](#cron-with-curl-no-command-line-php) below: the tasks then run in Web Station's PHP, so none of the following is needed. To run `bin/scheduler.php` itself: Control Panel -> Task Scheduler -> Create -> Scheduled Task -> User-defined script. User: **root** (another user can't read `config/local.php`: the log shows "Failed opening required .../config/local.php"); Schedule: daily, every 1 minute; Task Settings -> Run command:
```
cd /volume1/web/bnt && /usr/local/bin/php84 bin/scheduler.php --quiet
```
- **Use the Web Station PHP package's binary** (`/usr/local/bin/php84`, `php85`, ...; the game needs PHP 8.4 or newer; `ls /usr/local/bin/php*`). Plain `php` is DSM's own PHP, which has no PostgreSQL driver ("could not find driver"). The extensions ticked in a Web Station profile don't apply to the command line; check with `/usr/local/bin/php84 -m | grep -E 'pdo_pgsql|mbstring'`, and if one is missing, add `-d extension=pdo_pgsql.so` (or the full path of the `.so` file) after the binary.
- **PostgreSQL in a container** (Container Manager): the host name the web site uses, such as `database`, only resolves inside Docker's network, so the task fails with "could not translate host name". Publish the container's port to the NAS (in a Project's YAML, `ports: ["127.0.0.1:5432:5432"]` keeps it off the LAN; `docker ps` shows what is published) and point only the task at it: `cd /volume1/web/bnt && DB_HOST=127.0.0.1 DB_PORT=5432 /usr/local/bin/php84 bin/scheduler.php --quiet`. The other settings still come from `config/local.php`. If PostgreSQL then answers "no pg_hba.conf entry for host \"127.0.0.1\"", add `host  bnt  bnt  127.0.0.1/32  scram-sha-256` to the file `docker exec database psql -U postgres -tAc "SHOW hba_file"` names, and reload with `docker exec database psql -U postgres -c "SELECT pg_reload_conf()"`.
- Without `config/local.php`, put all the `DB_*` variables before the binary, as in `DB_NAME=blacknova DB_USER=bnt DB_PASS=secret /usr/local/bin/php84 bin/scheduler.php --quiet`.
- Check it with `--list` in place of `--quiet`: it shows when cron last ran.

**Once cron is running**, turn off the page-load runs so page loads stop doing the work. Either add this to `config/local.php` (inside the `return [ ... ];`, next to `'database'`), which deploys never overwrite:
```php
    'scheduler' => ['run_on_page_load' => false],
```
or set `SCHEDULER_ON_PAGE_LOAD=false` in the web server's environment (it wins over the file). `cron_fallback_minutes` can go in the same section. As a safety net, page loads take over again whenever the cron runner has not run for `cron_fallback_minutes` (10), so a stopped cron job slows the game down instead of freezing it. Leaving page loads on as well is harmless: whichever comes first runs a due task, and the other skips it.

### Cron with curl (no command-line PHP)

Where running PHP from cron is awkward (Synology, shared hosting, a database the web server reaches but the host's
command line can't), cron can call the web site instead. `/webcron.php` (or `/cron`; they are the same) runs the due tasks in the web server's own PHP, with
its extensions, `config/local.php` and database access, and counts as a cron run just as `bin/scheduler.php` does.

1. **Pick a secret key** of at least 16 characters, for example from `openssl rand -hex 24` or a password manager.
   `/cron` is off (404) until one is set.
2. **Add it to `config/local.php`**, inside the `return [ ... ];` next to `'database'` (or set `CRON_KEY` in the web
   server's environment):
   ```php
       'scheduler' => ['cron_key' => 'paste-the-key-here'],
   ```
3. **Call it every minute** at the site's public address. Crontab, on Synology a Task Scheduler user-defined script
   (any user, every 1 minute), or a web-cron service:
   ```
   curl -fsS -o /dev/null "https://bnt.example.com/webcron.php?key=paste-the-key-here"
   ```
   `-f` makes curl fail when a task fails (status 500), so the task's log or cron mail shows it. A key in the URL ends
   up in web server and proxy access logs; to keep it out of them, send it as a header instead:
   `curl -fsS -o /dev/null -H "X-Cron-Key: paste-the-key-here" https://bnt.example.com/webcron.php`.
4. **Check it:** open `https://bnt.example.com/webcron.php?list&key=paste-the-key-here` in a browser: each task, when it
   is next due and when the cron runner last ran.
5. **Then turn off page-load runs** as below, in the same section:
   `'scheduler' => ['cron_key' => '...', 'run_on_page_load' => false],`.

The answer is plain text: what ran, `Nothing was due.`, or the failures. A wrong or missing key gets 403. The tasks
finish even if curl or a proxy in front (such as Cloudflare, which gives up after 100 seconds) stops waiting, and two
calls that overlap never run the same task twice.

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

**Admin -> Performance** lists every task with its runs, failures and times over the last day and what its latest run
reported, so you can follow the tasks without cron's output. For more history, query the log:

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
You can check which tasks are due by examining the database:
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
1. **Check what runs the scheduler**: `php bin/scheduler.php --list` shows when cron last ran and whether page loads run tasks. With `run_on_page_load` off and `cron_fallback_minutes` at 0, nothing runs unless cron does
2. **Check database connectivity**: Ensure database connection is working
3. **Check scheduler_log table**: Look for error entries
4. **Verify task registration**: Ensure tasks are registered in `src/Core/GameSchedule.php`

### Task Errors
1. Check scheduler log table: `SELECT * FROM scheduler_log WHERE status = 'error'`
2. Check PHP error logs for exceptions
3. Verify database connectivity
4. Check individual task methods in `SchedulerTasks.php` for issues

### Performance Issues
- Page loads (when they run tasks) only execute the tasks that are due; with cron in place, turn page loads off (`run_on_page_load`)
- Monitor `duration_ms` in `scheduler_log` to identify slow tasks
- Adjust intervals to reduce frequency if needed
- Optimize individual task queries in `SchedulerTasks.php`

## Handling Inactivity and Missed Cycles

The scheduler intelligently handles periods of inactivity (e.g., server downtime, low traffic):

### How It Works

1. **Cycle Calculation**: When a task runs, the scheduler calculates how many cycles were missed:
   ```php
   $missedCycles = floor(timeSinceLastRun / interval)
   ```

2. **Cycle Cap**: Missed cycles are capped at 720 (24 hours) to prevent excessive processing

3. **Task Execution**: Tasks that accept a `$cycles` parameter receive the missed cycle count:
   ```php
   public function generateTurns(int $cycles = 1): string
   {
       $turnsToAdd = $turnsPerCycle * $cycles;
       // ... apply turns
   }
   ```

4. **Safety Limits**: Individual tasks can apply their own limits (e.g., turn generation caps at 24 hours worth)

### Example Scenarios

- **Normal Operation**: Scheduler runs every 2 minutes → 1 cycle → adds 2 turns
- **10 Minute Gap**: 5 cycles missed → adds 10 turns (5 × 2)
- **1 Hour Downtime**: 30 cycles missed → adds 60 turns (30 × 2)
- **24+ Hour Downtime**: Capped at 720 cycles → adds 1440 turns (24-hour maximum)

### Benefits

- **Fairness**: Players don't lose turns due to server issues
- **Automatic Recovery**: System catches up automatically when activity resumes
- **Abuse Prevention**: Safety caps prevent excessive accumulation
- **Backward Compatible**: Tasks without cycle parameters work normally

## Benefits of This Approach

1. **No Cron Required** for a basic game: runs on page loads (cron or webcron is recommended, and the LLM NPCs need it)
2. **Self-Regulating**: Only executes tasks when due
3. **Efficient**: Minimal overhead when tasks aren't due
4. **Resilient**: Errors in one task don't stop others
5. **Observable**: Full logging of all executions
6. **Simple**: No external dependencies; cron, where used, is one line
7. **Inactivity-Aware**: Automatically accounts for missed cycles during downtime

## Development

### Adding New Tasks

1. **Add task method to `src/Core/SchedulerTasks.php`**:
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

**Note**: Tasks that accept a `$cycles` parameter will automatically receive the missed cycle count. The scheduler uses reflection to detect if a task accepts parameters.

2. **Register task in `GameSchedule::build()`** (`src/Core/GameSchedule.php`):
```php
$scheduler->registerTask('my_task', [$tasks, 'myNewTask'], 10); // 10 minutes
```

3. **Add interval to config** (optional, for reference):
```php
'scheduler' => [
    // ...
    'my_task' => 10,
],
```

### Testing Tasks

Since tasks run automatically, you can test them by:
1. Clearing the last_run time in the database:
```sql
UPDATE scheduler_tasks SET last_run = NOW() - INTERVAL '1 hour' WHERE task_name = 'my_task';
```
2. Loading a page (when page loads run tasks), calling `/webcron.php?key=...`, or running `php bin/scheduler.php --task=my_task`
3. Check the `scheduler_log` table for results

## Security

- Scheduler runs with database credentials from config
- Executes in the same context as the web application
- Logs may contain sensitive data - protect database access
- Task methods should validate inputs and handle errors gracefully
- `/cron` is off until a key of 16+ characters is set, and compares it in constant time. Someone with the key can only run tasks that are already due (each still runs at most once per interval). Treat it like a password: in a URL it appears in access logs, so change it if those are shared

## Performance Optimization

- Intervals should match game activity levels
- Shorter intervals = more responsive but more frequent execution
- Longer intervals = less frequent execution but less responsive
- Monitor `duration_ms` in logs to identify slow tasks
- Use batch operations for large updates
- Consider database indexes on frequently queried tables

## Best Practices

1. **Monitor regularly**: Check `scheduler_log` for errors
2. **Keep intervals reasonable**: Balance responsiveness with server load
3. **Test changes**: Test new tasks in development before deploying
4. **Handle errors gracefully**: Tasks should catch exceptions and return error messages
5. **Log meaningful results**: Return descriptive status messages from tasks

## Planet economy defaults

Rates are per `scheduler.planets` interval, configured in `config/config.php` under
`planet_economy`. These are modern balance defaults, not an exact reproduction
of every historical BNT server's settings.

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

This repeatable migration installs scheduler/attack-log prerequisites if absent,
adds durable news publication markers, and registers the news task. It preserves
existing planets, credits, news, and task schedules. Fresh databases include these
changes in `database/schema.sql`. The first news runs backfill qualifying attack
history in batches. Existing manually created news is not matched to old events.

## Regression tests

With PHP, the bundled autoloader, PostgreSQL client tools, and a disposable server:

```bash
PGHOST=localhost PGPORT=5432 PGUSER=bnt python3 -m unittest discover -s tests -v
```

The role must be allowed to create databases. Tests create and remove separate
databases and test growth, starvation, caps, catch-up, simultaneous requests,
rollback, news retention, HTML escaping, migration reruns, and authenticated pages.
