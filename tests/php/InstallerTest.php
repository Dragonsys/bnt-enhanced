<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Controllers\SetupController;
use BNT\Core\AdminAuth;
use BNT\Core\LocalConfig;

/** config/local.php (the installer's saved settings), config.php reading it, admin sign-in without a password, folder removal. */
class InstallerTest extends TestCase
{
    private string $dir = '';
    private string|false $before = false;

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/bnt_installer_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->before = getenv('BNT_LOCAL_CONFIG');
        putenv('BNT_LOCAL_CONFIG=' . $this->dir . '/local.php');
    }

    public function tearDown(): void
    {
        putenv($this->before === false ? 'BNT_LOCAL_CONFIG' : 'BNT_LOCAL_CONFIG=' . $this->before);
        exec('chmod -R u+w ' . escapeshellarg($this->dir) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->dir));
    }

    public function testSavedSettingsAreMergedAndReadBack(): void
    {
        $this->assertSame([], LocalConfig::load(), 'no file yet');
        $this->assertTrue(LocalConfig::writable());
        $r = LocalConfig::save(['database' => ['host' => 'db.example', 'port' => 6543, 'database' => "it's", 'username' => 'u', 'password' => 'p$w\'"']]);
        $this->assertTrue($r['ok']);
        $r = LocalConfig::save(['security' => ['admin_password' => '$2y$10$abc'], 'database' => ['port' => 5432]]);
        $this->assertTrue($r['ok']);
        $saved = LocalConfig::load();
        $this->assertSame('db.example', $saved['database']['host'], 'earlier settings kept');
        $this->assertSame(5432, $saved['database']['port'], 'one setting replaced');
        $this->assertSame("it's", $saved['database']['database']);
        $this->assertSame('p$w\'"', $saved['database']['password'], 'quotes and dollar signs survive');
        $this->assertSame('$2y$10$abc', $saved['security']['admin_password']);
        $this->assertSame([], glob($this->dir . '/*.tmp') ?: [], 'no temporary files left');
        exec('php -l ' . escapeshellarg(LocalConfig::path()), $out, $rc);
        $this->assertSame(0, $rc, 'valid PHP');
    }

    public function testConfigUsesTheSavedSettingsUnlessTheEnvironmentOverridesThem(): void
    {
        LocalConfig::save([
            'database' => ['host' => 'saved-host', 'port' => 6000, 'database' => 'saved_db', 'username' => 'saved_user', 'password' => 'saved_pw'],
            'security' => ['admin_password' => '$2y$10$saved'],
        ]);
        $vars = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'ADMIN_PASSWORD_HASH'];
        $old = array_combine($vars, array_map('getenv', $vars));
        try {
            foreach ($vars as $v) {
                putenv($v);
            }
            $config = require dirname(__DIR__, 2) . '/config/config.php';
            $this->assertSame('saved-host', $config['database']['host']);
            $this->assertSame(6000, $config['database']['port']);
            $this->assertSame('saved_db', $config['database']['database']);
            $this->assertSame('saved_pw', $config['database']['password']);
            $this->assertTrue($config['database']['configured']);
            $this->assertSame('$2y$10$saved', $config['security']['admin_password']);

            putenv('DB_NAME=env_db');
            putenv('ADMIN_PASSWORD_HASH=$2y$10$env');
            $config = require dirname(__DIR__, 2) . '/config/config.php';
            $this->assertSame('env_db', $config['database']['database'], 'environment wins');
            $this->assertSame('saved-host', $config['database']['host'], 'unset variables still come from the file');
            $this->assertSame('$2y$10$env', $config['security']['admin_password']);

            unlink(LocalConfig::path());
            putenv('DB_NAME');
            putenv('ADMIN_PASSWORD_HASH');
            $config = require dirname(__DIR__, 2) . '/config/config.php';
            $this->assertFalse($config['database']['configured'], 'a new server has no database settings');
            $this->assertSame('', $config['security']['admin_password'], 'and no admin password');
        } finally {
            foreach ($old as $v => $value) {
                putenv($value === false ? $v : "$v=$value");
            }
        }
    }

    public function testTheSchedulerCanBeSetInTheSavedSettings(): void
    {
        $old = getenv('SCHEDULER_ON_PAGE_LOAD');
        try {
            putenv('SCHEDULER_ON_PAGE_LOAD');
            $config = require dirname(__DIR__, 2) . '/config/config.php';
            $this->assertTrue($config['scheduler']['run_on_page_load'], 'page loads run tasks by default');
            $this->assertSame(10, $config['scheduler']['cron_fallback_minutes']);

            LocalConfig::save(['scheduler' => ['run_on_page_load' => false, 'cron_fallback_minutes' => 20]]);
            LocalConfig::save(['security' => ['admin_password' => '$2y$10$later']]);   // a later save keeps it
            $config = require dirname(__DIR__, 2) . '/config/config.php';
            $this->assertFalse($config['scheduler']['run_on_page_load']);
            $this->assertSame(20, $config['scheduler']['cron_fallback_minutes']);
            $this->assertSame('', $config['scheduler']['cron_key'], '/cron is off by default');
            LocalConfig::save(['scheduler' => ['cron_key' => 'a-long-enough-cron-key']]);
            $config = require dirname(__DIR__, 2) . '/config/config.php';
            $this->assertSame('a-long-enough-cron-key', $config['scheduler']['cron_key']);
            $this->assertFalse($config['scheduler']['run_on_page_load'], 'adding a key keeps the other scheduler settings');

            putenv('SCHEDULER_ON_PAGE_LOAD=true');
            $config = require dirname(__DIR__, 2) . '/config/config.php';
            $this->assertTrue($config['scheduler']['run_on_page_load'], 'environment wins');
        } finally {
            putenv($old === false ? 'SCHEDULER_ON_PAGE_LOAD' : "SCHEDULER_ON_PAGE_LOAD=$old");
        }
    }

    public function testAnUnreadableSettingsFileGivesAClearError(): void
    {
        LocalConfig::save(['database' => ['database' => 'x']]);
        chmod(LocalConfig::path(), 0000);
        clearstatcache();
        if (is_readable(LocalConfig::path())) {   // root reads anything
            chmod(LocalConfig::path(), 0640);
            $this->assertTrue(true);
            return;
        }
        try {
            require dirname(__DIR__, 2) . '/config/config.php';
            $this->assertTrue(false, 'should throw');
        } catch (\RuntimeException $e) {
            $this->assertContains('cannot read it', $e->getMessage());
            $this->assertContains('root', $e->getMessage());
        } finally {
            chmod(LocalConfig::path(), 0640);
        }
    }

    public function testUnwritableFolderReturnsTheFileToCreateByHand(): void
    {
        chmod($this->dir, 0555);
        if (is_writable($this->dir)) {
            return;   // running as root: permissions are not enforced
        }
        $this->assertFalse(LocalConfig::writable());
        $r = LocalConfig::save(['security' => ['admin_password' => '$2y$10$abc']]);
        $this->assertFalse($r['ok']);
        $this->assertContains('cannot write', $r['error']);
        $this->assertContains("'admin_password' => '\$2y\$10\$abc'", $r['contents']);
    }

    public function testAdminSignInIsOffUntilAPasswordIsSet(): void
    {
        $session = (new \ReflectionClass(\BNT\Core\Session::class))->newInstanceWithoutConstructor();   // no session_start() in the CLI
        $none = new AdminAuth($session, ['security' => ['admin_password' => '']]);
        $this->assertFalse($none->isConfigured());
        $this->assertFalse($none->authenticate(''));
        $this->assertFalse($none->authenticate('secret'));
        $this->assertFalse($none->verifyPassword(''));
        $set = new AdminAuth($session, ['security' => ['admin_password' => password_hash('n3w-admin-pw', PASSWORD_DEFAULT)]]);
        $this->assertTrue($set->isConfigured());
        $this->assertFalse($set->verifyPassword('secret'));
        $this->assertTrue($set->verifyPassword('n3w-admin-pw'));
        $session->remove('admin_authenticated');
    }

    public function testOnlyAnInstallerFolderIsRemoved(): void
    {
        $setup = $this->dir . '/public/setup';
        mkdir($setup . '/nested', 0777, true);
        file_put_contents($setup . '/index.php', '<?php');
        file_put_contents($setup . '/nested/file.txt', 'x');
        $other = $this->dir . '/public/assets';
        mkdir($other);
        file_put_contents($other . '/index.php', '<?php');
        $this->assertFalse(SetupController::removeDirectory($other), 'not named setup');
        $this->assertTrue(is_dir($other));
        mkdir($this->dir . '/setup');
        $this->assertFalse(SetupController::removeDirectory($this->dir . '/setup'), 'no installer in it');
        $this->assertTrue(is_dir($this->dir . '/setup'));

        $this->assertTrue(SetupController::removeDirectory($setup));
        $this->assertFalse(is_dir($setup));
        $this->assertTrue(is_dir($other), 'its neighbours are untouched');
        $this->assertTrue(SetupController::removeDirectory($setup), 'already gone counts as removed');
    }
}
