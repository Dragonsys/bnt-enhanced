<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Database;
use BNT\Core\LocalConfig;
use BNT\Core\Session;
use BNT\Services\Migrator;

/**
 * The web installer, served from its own folder (public/setup/) so it can be removed once the game is installed.
 *
 * It asks for the database connection (unless environment variables already give it) and the admin password, tests
 * the connection, loads database/schema.sql into the empty database, saves the settings in config/local.php, signs
 * the admin in and then deletes its own folder. It refuses to run against a database that already has tables, so it
 * cannot damage a running game even if the folder is put back.
 *
 * Servers that relied on the old built-in admin password ('secret') get one more step here: with the game installed
 * but no admin password set, it asks for that old password and a new one.
 */
class SetupController
{
    /** The admin password every server had before the installer asked for one. */
    public const OLD_DEFAULT_PASSWORD = 'secret';

    private string $connectError = '';

    public function __construct(
        private array $config,
        private Session $session,
        private string $setupDir
    ) {}

    public function handle(): void
    {
        ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $this->submit() : $this->show();
    }

    // ------------------------------------------------------------------ pages

    private function show(): void
    {
        $state = $this->state();
        if ($state === 'installed') {
            $this->render(['state' => 'installed', 'removal' => $this->removeSetupFolder()]);
            return;
        }
        $this->render(['state' => $state], $state === 'error' ? 503 : 200);
    }

    private function submit(): void
    {
        $state = $this->state();
        if ($state === 'installed') {
            $this->render(['state' => 'installed', 'removal' => $this->removeSetupFolder()], 409);
            return;
        }
        if ($state === 'error') {
            $this->render(['state' => 'error'], 503);
            return;
        }
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->render(['state' => $state, 'error' => 'The form expired. Please try again.'], 400);
            return;
        }
        $state === 'upgrade' ? $this->setPassword() : $this->install();
    }

    /** Load the schema into a new, empty database and save this server's settings. */
    private function install(): void
    {
        $fail = fn(string $error, int $status = 422) => $this->render(['state' => 'form', 'error' => $error, 'old' => $_POST], $status);

        $db = $this->dbFromEnvironment() ? $this->dbSettings() : $this->postedDbSettings();
        if (is_string($db)) {
            $fail($db);
            return;
        }
        $password = (string)($_POST['password'] ?? '');
        if ($this->adminPasswordSet()) {
            if (!password_verify($password, (string)$this->config['security']['admin_password'])) {
                $fail('That is not the admin password.');
                return;
            }
            $hash = null;   // already saved
        } else {
            if (($error = $this->checkNewPassword($password, (string)($_POST['password_confirm'] ?? ''))) !== null) {
                $fail($error);
                return;
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
        }

        Database::disconnect();
        $database = new Database(['database' => array_replace($this->config['database'], $db)]);
        try {
            $database->getConnection();
        } catch (\Throwable $e) {
            $fail('Could not connect to the database: ' . self::clean($e->getMessage()));
            return;
        }
        $migrator = new Migrator($database);
        if ($migrator->schemaInstalled()) {
            $fail('That database already has tables, so setup will not load the schema into it. Use an empty database, '
                . 'or, to upgrade an existing game, sign in and use Admin -> Database instead.');
            return;
        }

        $save = [];
        if (!$this->dbFromEnvironment()) {
            $save['database'] = $db;
        }
        if ($hash !== null) {
            $save['security'] = ['admin_password' => $hash];
        }
        if ($save !== [] && !LocalConfig::writable()) {
            // Nothing installed yet: the admin creates the file by hand and runs setup again.
            $this->render(['state' => 'manual', 'path' => LocalConfig::path(), 'contents' => LocalConfig::render(array_replace(LocalConfig::load(), $save))], 422);
            return;
        }

        $result = $migrator->install();
        if (!$result['success']) {
            $fail($result['error'], 500);
            return;
        }
        $saved = $save === [] ? ['ok' => true] : LocalConfig::save($save);
        $this->signIn();
        $this->render([
            'state' => 'done', 'result' => $result, 'saved' => $saved, 'path' => LocalConfig::path(),
            'removal' => $saved['ok'] ? $this->removeSetupFolder() : 'kept',
        ]);
    }

    /** An installed game with no admin password (it used the old built-in one): set a new one. */
    private function setPassword(): void
    {
        $fail = fn(string $error) => $this->render(['state' => 'upgrade', 'error' => $error], 422);
        if (!hash_equals(self::OLD_DEFAULT_PASSWORD, (string)($_POST['current_password'] ?? ''))) {
            $fail('That is not the old admin password.');
            return;
        }
        $password = (string)($_POST['password'] ?? '');
        if (($error = $this->checkNewPassword($password, (string)($_POST['password_confirm'] ?? ''))) !== null) {
            $fail($error);
            return;
        }
        $saved = LocalConfig::save(['security' => ['admin_password' => password_hash($password, PASSWORD_DEFAULT)]]);
        if (!$saved['ok']) {
            $this->render(['state' => 'manual', 'path' => LocalConfig::path(), 'contents' => $saved['contents']], 422);
            return;
        }
        $this->signIn();
        $this->render(['state' => 'done', 'result' => null, 'saved' => $saved, 'path' => LocalConfig::path(), 'removal' => $this->removeSetupFolder()]);
    }

    // ------------------------------------------------------------------ state

    /**
     * form (ready to install), installed (refuse; remove the folder), upgrade (installed, but no admin password yet),
     * or error (the environment names a database that cannot be reached: the form cannot fix that).
     */
    private function state(): string
    {
        if (!($this->config['database']['configured'] ?? false)) {
            return 'form';
        }
        try {
            $installed = (new Migrator(new Database($this->config)))->schemaInstalled();
        } catch (\Throwable $e) {
            $this->connectError = self::clean($e->getMessage());
            return $this->dbFromEnvironment() ? 'error' : 'form';
        }
        if (!$installed) {
            return 'form';
        }
        return $this->adminPasswordSet() ? 'installed' : 'upgrade';
    }

    /** True when any DB_* environment variable is set: those win over the installer, so its fields are not shown. */
    public function dbFromEnvironment(): bool
    {
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $name) {
            if (getenv($name) !== false) {
                return true;
            }
        }
        return false;
    }

    private function adminPasswordSet(): bool
    {
        return (string)($this->config['security']['admin_password'] ?? '') !== '';
    }

    /** @return array{host:string,port:int,database:string,username:string,password:string} */
    private function dbSettings(): array
    {
        $c = $this->config['database'];
        return ['host' => (string)$c['host'], 'port' => (int)$c['port'], 'database' => (string)$c['database'],
            'username' => (string)$c['username'], 'password' => (string)$c['password']];
    }

    /** @return array{host:string,port:int,database:string,username:string,password:string}|string the settings or an error */
    private function postedDbSettings(): array|string
    {
        $host = trim((string)($_POST['db_host'] ?? ''));
        $port = trim((string)($_POST['db_port'] ?? ''));
        $name = trim((string)($_POST['db_name'] ?? ''));
        $user = trim((string)($_POST['db_user'] ?? ''));
        $pass = (string)($_POST['db_pass'] ?? '');
        if ($pass === '' && isset(LocalConfig::load()['database']['password'])) {
            $pass = (string)LocalConfig::load()['database']['password'];   // left blank: keep the saved one
        }
        if ($host === '' || $name === '' || $user === '') {
            return 'Enter the database host, name and user.';
        }
        if (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
            return 'The database port must be a number from 1 to 65535 (PostgreSQL uses 5432).';
        }
        return ['host' => $host, 'port' => (int)$port, 'database' => $name, 'username' => $user, 'password' => $pass];
    }

    private function checkNewPassword(string $password, string $confirm): ?string
    {
        $min = (int)($this->config['security']['password_min_length'] ?? 8);
        $max = (int)($this->config['security']['password_max_length'] ?? 72);
        if (strlen($password) < $min || strlen($password) > $max) {
            return "The admin password must be $min to $max characters.";
        }
        if ($password !== $confirm) {
            return 'The two admin passwords do not match.';
        }
        return null;
    }

    private function signIn(): void
    {
        $this->session->regenerate();
        $this->session->set('admin_authenticated', true);
        $this->session->set('admin_login_time', time());
    }

    // ------------------------------------------------------------------ removal

    /**
     * Delete the installer's folder: removed, kept (BNT_SETUP_KEEP is set, for development checkouts) or failed
     * (the web server may not delete it: the page asks the admin to).
     */
    public function removeSetupFolder(): string
    {
        if (filter_var(getenv('BNT_SETUP_KEEP') ?: 'false', FILTER_VALIDATE_BOOLEAN)) {
            return 'kept';
        }
        return self::removeDirectory($this->setupDir) ? 'removed' : 'failed';
    }

    /** Remove an installer folder and everything in it. Only a folder named "setup" holding index.php is touched. */
    public static function removeDirectory(string $dir): bool
    {
        if (!is_dir($dir)) {
            return true;
        }
        if (basename($dir) !== 'setup' || !is_file($dir . '/index.php')) {
            return false;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
        clearstatcache();
        return !is_dir($dir);
    }

    // ------------------------------------------------------------------ output

    private function render(array $data, int $status = 200): void
    {
        http_response_code($status);
        $session = $this->session;
        $config = $this->config;
        $showHeader = false;
        $connectError = $this->connectError;
        $dbFromEnvironment = $this->dbFromEnvironment();
        $adminPasswordSet = $this->adminPasswordSet();
        $db = $this->dbSettings();
        $title = 'Install - BlackNova Traders';
        extract($data);
        ob_start();
        include __DIR__ . '/../Views/setup.php';
        echo ob_get_clean();
    }

    /** One line, without the SQLSTATE noise. */
    private static function clean(string $message): string
    {
        return trim((string)preg_replace('/\s+/', ' ', (string)preg_replace('/^SQLSTATE\[[^\]]*\]\s*(\[[^\]]*\]\s*)*/', '', $message)));
    }
}
