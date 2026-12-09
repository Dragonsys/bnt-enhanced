<?php

declare(strict_types=1);

namespace BNT\Tests;

/**
 * config/local.php can set any setting in config/config.php, so a server needs no environment variables; an
 * environment variable, when one is set, still wins.
 */
final class LocalConfigTest extends TestCase
{
    /** Load config/config.php in a fresh PHP process with $env and a local.php holding $local; return the setting at each path. */
    private function load(array $local, array $env, array $paths): array
    {
        $file = sys_get_temp_dir() . '/bnt_local_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($file, '<?php return ' . var_export($local, true) . ';');
        $code = '$c = require ' . var_export(dirname(__DIR__, 2) . '/config/config.php', true) . ';'
            . '$out = []; foreach (' . var_export($paths, true) . ' as $p) { $v = $c; foreach (explode(".", $p) as $k) { $v = $v[$k] ?? null; } $out[$p] = $v; }'
            . 'echo json_encode($out);';
        $vars = $env + ['BNT_LOCAL_CONFIG' => $file];
        foreach (['DB_HOST', 'MAIL_DRIVER', 'MAIL_HOST', 'NPC_WORKER_IPS', 'NPC_DAILY_BUDGET_USD', 'OPENROUTER_API_KEY', 'UPDATE_CHECK'] as $name) {
            $vars[$name] ??= '';   // whatever the test runner has set, these start empty
        }
        $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $vars + getenv());
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($file);
        $data = json_decode($out, true);
        $this->assertTrue(is_array($data), "config loaded: $out $err");
        return $data;
    }

    public function testLocalPhpCanSetAnySetting(): void
    {
        $c = $this->load([
            'mail' => ['driver' => 'smtp', 'host' => 'mail.example.com'],
            'npc' => ['worker_ips' => ['203.0.113.5'], 'daily_budget_usd' => 2.5, 'openrouter_api_key' => 'sk-or-local'],
            'combat' => ['sofa_enabled' => false],
            'update_check' => ['enabled' => false],
            'database' => ['host' => 'db.local'],
        ], [], ['mail.driver', 'mail.host', 'mail.port', 'npc.worker_ips', 'npc.daily_budget_usd', 'npc.openrouter_api_key',
            'combat.sofa_enabled', 'update_check.enabled', 'database.host', 'database.configured', 'npc.max_steps']);
        $this->assertSame('smtp', $c['mail.driver'], 'a setting that has an environment variable');
        $this->assertSame('mail.example.com', $c['mail.host']);
        $this->assertSame(587, $c['mail.port'], 'keys local.php leaves out keep their defaults');
        $this->assertSame(['203.0.113.5'], $c['npc.worker_ips'], 'lists are replaced whole, not merged');
        $this->assertSame(2.5, $c['npc.daily_budget_usd']);
        $this->assertSame('sk-or-local', $c['npc.openrouter_api_key']);
        $this->assertSame(false, $c['combat.sofa_enabled'], 'a setting that has no environment variable');
        $this->assertSame(false, $c['update_check.enabled']);
        $this->assertSame('db.local', $c['database.host']);
        $this->assertSame(true, $c['database.configured']);
        $this->assertSame(8, $c['npc.max_steps']);
    }

    public function testAnEnvironmentVariableStillWins(): void
    {
        $c = $this->load(
            ['mail' => ['host' => 'from-local'], 'npc' => ['daily_budget_usd' => 2.5, 'worker_ips' => ['203.0.113.5']]],
            ['MAIL_HOST' => 'from-env', 'NPC_DAILY_BUDGET_USD' => '4', 'NPC_WORKER_IPS' => '198.51.100.1,198.51.100.2'],
            ['mail.host', 'npc.daily_budget_usd', 'npc.worker_ips']
        );
        $this->assertSame('from-env', $c['mail.host']);
        $this->assertSame(4.0, (float)$c['npc.daily_budget_usd']);   // JSON writes 4.0 as 4
        $this->assertSame(['198.51.100.1', '198.51.100.2'], $c['npc.worker_ips']);
        // An empty variable counts as not set.
        $c = $this->load(['mail' => ['host' => 'from-local']], ['MAIL_HOST' => ''], ['mail.host']);
        $this->assertSame('from-local', $c['mail.host']);
    }
}
