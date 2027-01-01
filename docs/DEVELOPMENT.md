# Development

How the code is laid out, how to add to it, and how to test it. Plain PHP 8.4 and PostgreSQL 16: no framework, no
Composer, no third-party packages.

- [Directory structure](#directory-structure)
- [How a request is handled](#how-a-request-is-handled)
- [Adding a page](#adding-a-page)
- [Database changes](#database-changes)
- [Timed tasks](#timed-tasks)
- [The API](#the-api)
- [Tests](#tests)
- [Continuous integration](#continuous-integration)
- [Contributing](#contributing)

## Directory structure

```
bnt/
├── .htaccess                # serves public/ when the project folder is the web root (Synology Web Station)
├── bin/
│   ├── scheduler.php        # runs the timed tasks from cron (docs/SCHEDULER.md); webcron does the same over HTTP
│   └── npc-agent.php        # optional long-running LLM worker for servers with a shell; normally the
│                            #   llm_worker task does the work (docs/ALIGNMENT_AND_NPCS.md)
├── config/
│   ├── config.php           # every setting and its default; optional environment variables override them
│   ├── local.php            # this server's overrides of any config.php setting (the installer writes the
│   │                        #   database and admin password); not in git
│   ├── game_modes.php       # game-mode and variant presets
│   ├── courier_questions.json   # the Galactic Courier's interview questions
│   ├── courier_npc_answers.json # the written answers NPCs give the Courier
│   └── npc_prompts/         # the LLM prompts (rules, persona, journalist, rumours, ...)
├── database/
│   ├── schema.sql           # the complete schema for a new database
│   └── migrations/          # upgrades for existing databases, applied from Admin -> Database
├── docs/                    # these documents; systemd/ holds an optional service file for bin/npc-agent.php
├── public/                  # the web root
│   ├── index.php            # entry point: wiring, access checks and every route
│   ├── router.php           # for PHP's built-in server
│   ├── setup/               # the web installer (SetupController); deletes itself once the game is installed
│   ├── .htaccess            # Apache rewriting
│   └── assets/              # art, CSS and JavaScript
├── scripts/                 # command-line tools: init_db.sh, create_universe.php, backup.php,
│                            #   build_release.php, set_admin_password.php, npc_spawn.php, npc_simulate.php,
│                            #   make_favicon.php, release/ (the package's INSTALL.txt)
│                            #   and one-off repair/migration scripts
├── src/
│   ├── autoload.php         # PSR-4 autoloader for the BNT\ namespace
│   ├── Core/                # Router, Session, Database, the service container (Services), the scheduler and
│   │                        #   its task list (GameSchedule), access checks (AccessGate), admin and API auth
│   ├── Controllers/         # web pages (*Controller) and the API (Api*Controller)
│   ├── Models/              # table access: Ship, Planet, Universe, ShipType, Skill, Upgrade, ...
│   ├── Services/            # the game rules: trade, combat, movement, rounds and win conditions, NPCs,
│   │                        #   alignment, events, backups, mail, migrations and ~90 more
│   ├── NpcAgent/            # the LLM worker: the llm_worker task (LlmWorkerTask), AgentFactory, API client,
│   │                        #   OpenRouter client, tools, prompts
│   └── Views/               # PHP templates
├── storage/                 # created at run time (backups, uploaded pictures in art/, the LLM worker's npc_tokens.json and lock); not in git
└── tests/
    ├── run.php              # the test runner
    ├── php/                 # *Test.php test classes, TestCase and DbTestCase
    ├── fixtures/            # hostile strings for the prompt-injection tests; schema-2.2.0.sql and
    │                        #   migrations-2.2.0.txt for the upgrade test (never edit them)
    ├── galaxy.test.js       # the galaxy map's JavaScript (node --test, run in CI)
    ├── sortable.test.js     # the click-to-sort table script (node --test, run in CI)
    ├── test_*.py            # older Python integration tests (python3 -m unittest discover -s tests); not run in CI
    └── mock_openrouter.php, mock_smtp.php
```

## How a request is handled

`public/index.php` does everything in order:

1. loads `config/config.php` (which reads `config/local.php`) and connects to the database (or sends a new install to
   the installer at `/setup/`);
2. `Services::create($config, $db)` (`src/Core/Services.php`) applies the Admin -> Settings changes and the round's
   game-mode settings over the config and builds every model and service; `extract()` turns them into variables;
3. registers a shutdown function that records the request's time for Admin -> Performance;
4. answers `/cron` and `/webcron.php` (`CronController`) before the access checks;
5. `AccessGate` refuses requests from banned players, during maintenance, from knocked-out Ironman players and once
   the round is over;
6. runs any scheduler tasks that are due (unless cron does that);
7. builds the controllers from the services, registers every route and dispatches the request.

Most game rules live in `src/Services`, shared by the web pages, the API, the NPCs and the scheduler, so a rule is
written once. Controllers check the input, call a service and render a view or JSON.

## Adding a page

Start with a route in `public/index.php`. Parts written as `:name` are passed to the handler:

```php
$router->get('/widgets', fn() => $widgetController->index());
$router->post('/widgets/:id/polish', fn($id) => $widgetController->polish((int)$id));
```

Put the rule in a service, added to `Services::create()` in `src/Core/Services.php` so every caller gets the same one:

```php
$s['widgetService'] = new \BNT\Services\WidgetService($db, $config);
```

Then write a controller in `src/Controllers` and build it in `public/index.php` from the services:

```php
namespace BNT\Controllers;

class WidgetController
{
    public function __construct(
        private \BNT\Services\WidgetService $widgets,
        private \BNT\Core\Session $session,
    ) {}

    public function index(): void
    {
        if (!$this->session->isLoggedIn()) {   // most controllers have a requireAuth() helper for this
            header('Location: /');
            exit;
        }
        $shipId = $this->session->getUserId();
        // ...
    }
}
```

POST handlers check the CSRF token (`$session->validateCsrfToken($_POST['csrf_token'] ?? '')`), and game actions
rely on `AccessGate` so a finished round stays locked (`TeamController` also checks with its own `refuseIfLocked()`).

The view goes in `src/Views`. A full page sets its title, captures its HTML and includes the layout:

```php
<?php
$title = 'Widgets';
$showHeader = true;
ob_start();
?>
<h2>Widgets</h2>
<p><?= htmlspecialchars($message) ?></p>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
```

Some controllers instead render a fragment through their own `render()` method, which wraps it in the layout. Always
escape output with `htmlspecialchars()`.

`src/Models/Model.php` is a small base class (`$table`, `$primaryKey`, find and update helpers) used by Ship, Planet,
Universe and Bounty. New code usually puts its queries in a service instead.

## Database changes

Every change needs two parts. The first is a migration in `database/migrations/` that can run again without changing
anything already there (`CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS`, ...), added to the end of
`Migrator::ORDER` in `src/Services/Migrator.php`. The second is the same change in `database/schema.sql`, the complete
schema for new databases.

`SchemaTest` fails if the two disagree or a migration is missing from `Migrator::ORDER`. It also upgrades a 2.2.0
database (`tests/fixtures/schema-2.2.0.sql`, with the migrations 2.2.0 recorded in `migrations-2.2.0.txt`) through
`Migrator`, as Admin -> Database does, and checks that it ends up the same as a fresh install, so a change made only in
`schema.sql` fails there. Never edit those two fixtures.

Each migration runs in its own transaction. It gives up if it waits more than `database.migration_lock_timeout` seconds
(default 10) for a table lock or runs longer than `database.migration_statement_timeout` seconds (default 120), so keep
each one short, and put a big data change in a scheduled task. Always use prepared statements (`$db->fetchAll($sql,
$params)` and friends), and never build SQL from user input by hand.

## Timed tasks

Tasks are listed with their intervals in `src/Core/GameSchedule.php`; the work itself is in `src/Core/SchedulerTasks.php`
(and the NPC and content task files) or a service. A task must be safe to run late, twice or after a long gap. See
[SCHEDULER.md](SCHEDULER.md).

## The API

The REST API under `/api/v1` (token auth, rate limits, JSON) uses the same services as the web pages. Every endpoint is
in [API_DOCUMENTATION.md](API_DOCUMENTATION.md). A new web feature should get its API endpoint in the same change.

## Tests

```bash
php tests/run.php            # every test
php tests/run.php Ascension  # only test classes or methods whose name contains "Ascension"
```

Tests are classes in `tests/php/*Test.php`. Database tests (`DbTestCase`) create a throwaway database for each class
with the PostgreSQL client tools, using the usual `PGHOST`, `PGUSER`, `PGPASSWORD` variables (and `PG_BIN` if `psql`
is not on the path); without them they are skipped, not failed. The suite also starts PHP's built-in server for web
and API tests, and mock OpenRouter and SMTP servers. The runner gives every test server the admin password `secret`
and points `BNT_LOCAL_CONFIG` at a temporary file, so your own `config/local.php` is never read or changed.

In a development checkout, the installer deletes `public/setup/` when it finishes, which would remove the folder from
your git checkout. Set `BNT_SETUP_KEEP=1` for the PHP server you develop with to keep it (the tests do).
`BNT_LOCAL_CONFIG=/path/to/file.php` makes the game read and write a different settings file than `config/local.php`.

Randomness in ship fights (chance in combat) comes from one seedable generator, `BNT\Services\CombatRng`, so a test or
an admin can replay a fight roll for roll (`CombatChanceTest`, Admin -> Replays).

`php scripts/npc_simulate.php` runs the NPCs for seven game days on a 1,000-sector galaxy to check their behaviour.

## Continuous integration

On GitHub, `.github/workflows/check.yml` runs on every push to `main` and `dev`, on every pull request, and when started
by hand (Actions -> Check -> Run workflow). It has four jobs:

| Job | What it checks |
|-----|----------------|
| **Lint** | `php -l` on every PHP file with PHP 8.4 (the oldest supported), 8.5 and 8.6; every JSON file with `jq`; the JavaScript with `node --check` and `node --test tests/*.test.js` (on the PHP 8.6 job) |
| **PHPStan** | Static analysis at level 0 (`phpstan.neon.dist`): unknown classes, functions and methods, wrong argument counts, undefined variables. Run it locally with `phpstan analyse` |
| **Tests** | `php tests/run.php` on PHP 8.4, 8.5 and 8.6, each against PostgreSQL 16 (the oldest supported); fails if the database tests were skipped |
| **SonarQube Cloud** | Bugs, security hotspots, code smells and duplication, with a quality gate on new code. Test coverage is not measured, so `sonar.coverage.exclusions` leaves every file out of the coverage condition. Runs once the `SONAR_TOKEN` repository secret is set (`sonar-project.properties`); skipped until then |

To set up SonarQube Cloud for a fork, sign in at [sonarcloud.io](https://sonarcloud.io) with GitHub and import the
repository. Choose **With GitHub Actions** as the analysis method (Automatic Analysis must be off), put its
organization and project keys in `sonar-project.properties`, and add the token it gives you as the `SONAR_TOKEN` secret
(GitHub -> Settings -> Secrets and variables -> Actions).

Fix what SonarQube Cloud finds. Where a finding is a false alarm, say why next to it, either with
`// NOSONAR: <reason>` on the line or, for a whole folder, with an entry under `sonar.issue.ignore.multicriteria` in
`sonar-project.properties` and its reason. The game's dice rolls are an example of the first: they use `mt_rand`, which
is not for security and can be seeded so `scripts/npc_simulate.php --seed` and the tests replay. Never edit a migration
that has been released to change a finding, because servers record each migration's checksum.

None of these files is in the release zip.

## Contributing

Form fields need a label a screen reader can read: a `<label for="...">` pointing at the field's `id`, the field inside
its `<label>`, or an `aria-label` when there is no visible label. A field a loop repeats gets a page-unique id from
`BNT\Core\Html::fieldId('name')`.

To send a change:

1. Fork the repository and create a branch from `dev`, not `main`, which only gets releases (see
   [VERSIONING.md](VERSIONING.md#branches)).
2. Follow PSR-12, with `declare(strict_types=1)` and type declarations on every method.
3. Add tests for new rules, and a migration plus `schema.sql` change for database changes.
4. Update the docs: [PLAYER_GUIDE.md](PLAYER_GUIDE.md), [ADMIN_GUIDE.md](ADMIN_GUIDE.md),
   [API_DOCUMENTATION.md](API_DOCUMENTATION.md) and [CHANGELOG.md](CHANGELOG.md) as needed. Put the CHANGELOG entry
   under the heading that matches the change (Added, Changed, Fixed, Removed...), because that heading decides the next
   version.
5. Run `php tests/run.php` and open a pull request into `dev`; the checks above must pass.

The code is AGPL-3.0-or-later; contributions are accepted under the same licence.
