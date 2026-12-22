# Migration Guide: From Legacy BNT to Modern Version

This guide walks through how the old BlackNova Traders differs from this modernized version.

## Moving a server from the old version

There is no import from the old PHP/MySQL database: the schemas are too different, and the old passwords were not
securely hashed, so they cannot be carried over.

1. Install this version with a fresh PostgreSQL database ([INSTALL.md](INSTALL.md)).
2. If you want to keep anything (player names, teams), export it from the old database yourself.
3. Players sign up again, or you create their accounts with new passwords.

## Major Changes

### PHP Version
The old game ran on PHP 4/5 and relied on register_globals. This version needs PHP 8.4+ and uses its modern features.

### Database
The old game used MySQL through the ADOdb abstraction layer. This version uses PostgreSQL 16+ through native PDO.

### Security
The old game had SQL injection holes, stored passwords in plain text and had no CSRF protection. This version uses
prepared statements, bcrypt passwords, CSRF tokens and XSS prevention.

### Architecture
The old code was procedural, with logic and presentation mixed together. This version follows the MVC pattern, keeps
concerns apart and uses namespaces.

## Code Comparison

### Database Queries

**Old (Unsafe):**
```php
$result = $db->Execute("SELECT * FROM ships WHERE email='$username'");
```

**New (Safe):**
```php
$ship = $shipModel->findByEmail($email);
// Uses prepared statement internally:
// SELECT * FROM ships WHERE email = :email
```

### Password Handling

**Old (Insecure):**
```php
if ($password == $playerinfo['password']) {
    // Login
}
```

**New (Secure):**
```php
if (password_verify($password, $ship['password_hash'])) {
    // Login
}
```

### Form Security

**Old (No Protection):**
```html
<form action="move.php" method="post">
    <input name="sector" value="123">
</form>
```

**New (CSRF Protected):**
```html
<form action="/move/123" method="post">
    <input type="hidden" name="csrf_token" value="<?= $session->getCsrfToken() ?>">
</form>
```

### Output Escaping

**Old (XSS Vulnerable):**
```php
echo $username;
echo "<p>$message</p>";
```

**New (XSS Safe):**
```php
echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
echo '<p>' . htmlspecialchars($message) . '</p>';
```

## Database Schema Changes

### Ships Table

**Old (MySQL):**
```sql
CREATE TABLE bnt_ships (
    ship_id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(100),
    password VARCHAR(16),
    ...
)
```

**New (PostgreSQL):**
```sql
CREATE TABLE ships (
    ship_id SERIAL PRIMARY KEY,
    email VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    ...
    CONSTRAINT chk_turns CHECK (turns >= 0 AND turns <= 2500)
)
```

### Key Differences
`AUTO_INCREMENT` became `SERIAL`, and plain text passwords became bcrypt hashes (255 chars). The new schema adds
constraints, foreign keys and indexes for performance, and uses boolean types instead of 'Y'/'N' strings.

## Configuration Changes

**Old:**
```php
// db_config.php
$dbhost = "localhost";
$dbuname = "bnt";
$dbpass = "bnt";
$db_type = "mysql";
```

**New:**
```php
// config/local.php (written by the web installer; config/config.php holds the defaults)
return [
    'database' => [
        'host' => 'localhost',
        'port' => 5432,
        'database' => 'blacknova',
        'username' => 'bnt',
        'password' => '...',
    ],
];
```

Environment variables (`DB_HOST` and so on) can still override these, but none is needed.

## Session Management

**Old:**
```php
// Manual cookie handling
SetCookie("username", $username, time()+3600*24*365);
```

**New:**
```php
// Secure session class
$session->setUserId($shipId);
$session->regenerate(); // Prevents session fixation
```

## Routing

**Old:**
```php
// Direct file access
// http://example.com/main.php?sector=123
include("config.php");
include("header.php");
// ... mixed logic and HTML
```

**New:**
```php
// RESTful routing
// http://example.com/main
// http://example.com/move/123
$router->get('/main', fn() => $gameController->main());
$router->post('/move/:sector', fn($s) => $gameController->move((int)$s));
```

## Function to Method Conversion

**Old:**
```php
function checklogin() {
    global $username, $password, $db, $dbtables;
    // ... logic
}
```

**New:**
```php
class GameController {
    public function __construct(
        private Ship $shipModel,
        private Session $session,
        // ... the other models, the config and the services
    ) {}

    private function requireAuth(): ?array {
        // ... logic
    }
}
```

## Common Tasks in New Version

### Get Current Player
**Old:**
```php
$result = $db->Execute("SELECT * FROM ships WHERE email='$username'");
$playerinfo = $result->fields;
```

**New:**
```php
$shipId = $session->getUserId();
$ship = $shipModel->find($shipId);
```

### Update Player
**Old:**
```php
$db->Execute("UPDATE ships SET credits=credits+1000 WHERE ship_id=$ship_id");
```

**New:**
```php
$shipModel->update($shipId, [
    'credits' => $ship['credits'] + 1000
]);
```

### Player Log
**Old:**
```php
playerlog($sid, LOG_ATTACK_WIN, "You won!");
```

**New:** the services write the `logs` table themselves with a prepared statement, for example in
`CombatService`:
```php
$this->db->execute(
    'INSERT INTO logs (ship_id, log_type, log_data, logged_at) VALUES (:ship_id, 100, :log_data, NOW())',
    ['ship_id' => $shipId, 'log_data' => $message]
);
```

## What's Not Migrated

Nothing from the original game is missing: its features have all been migrated, including trade routes, Genesis
torpedoes and the special devices (beacons, warp editors, emergency warp).
[BLACKNOVA_FEATURE_COMPARISON.md](BLACKNOVA_FEATURE_COMPARISON.md) lists each feature's status. News and the scheduler
are implemented, and the planetary economy covers food, population growth and starvation, tax income, and capped
interest. See [SCHEDULER.md](SCHEDULER.md) for configuration and the upgrade migration.

The other major features, including combat, planets, teams, banking, messaging and rankings, have been fully
implemented with modern security and architecture.

### Successfully Migrated Features

These features of the original game have been completely reimplemented:

- ✅ **Combat System**: ship attacks, planet attacks and defense deployment, with full damage calculations
- ✅ **Planet Management**: colonization, production allocation, base construction and resource management
- ✅ **Sector Defenses**: mine and fighter deployment, and defense vs defense combat
- ✅ **Teams/Alliances**: a full team system with invitations, messaging and management
- ✅ **IGB**: the complete Intergalactic Bank, with deposits, withdrawals, transfers and loans
- ✅ **Mail System**: player-to-player messaging with inbox and sent folders
- ✅ **Rankings**: player and team rankings with several sort options
- ✅ **Ship Upgrades**: a 10 component upgrade system with exponential costs
- ✅ **Player Profiles**: comprehensive player information and search
- ✅ **Attack Logs**: complete combat history tracking

You can extend or enhance any of them with the same patterns the existing features use.

## Extending the Game

### Adding a New Feature

1. **Create the Model** (if needed)
```php
// src/Models/MyFeature.php
namespace BNT\Models;

class MyFeature extends Model {
    protected string $table = 'my_feature';
}
```

2. **Create the Controller**
```php
// src/Controllers/MyFeatureController.php
namespace BNT\Controllers;

class MyFeatureController {
    public function __construct(
        private MyFeature $model,
        private Session $session
    ) {}
}
```

3. **Add Routes**
```php
// public/index.php
$router->get('/myfeature', fn() => $myController->show());
```

4. **Create View**
```php
// src/Views/myfeature.php
<?php
$title = 'My Feature';
$showHeader = true;
ob_start();
?>
<h2>My Feature</h2>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
```

## Performance Comparison

The new version should be significantly faster. It talks to the database through native PDO instead of the ADOdb
abstraction layer, and PostgreSQL caches its prepared statements. Foreign keys have efficient indexes, the PHP 8.4 JIT
compiler is available, register_globals is gone along with its overhead, and opcache is properly used.

## Security Improvements Summary

| Issue | Old | New |
|-------|-----|-----|
| SQL Injection | ❌ Vulnerable | ✅ Protected |
| XSS | ❌ Vulnerable | ✅ Protected |
| CSRF | ❌ None | ✅ Protected |
| Passwords | ❌ Plain text | ✅ Bcrypt |
| Sessions | ❌ Insecure | ✅ Secure |
| Headers | ❌ None | ✅ Security headers |

## Questions?

If you have questions about migrating or the new architecture, open an issue in the repository.
