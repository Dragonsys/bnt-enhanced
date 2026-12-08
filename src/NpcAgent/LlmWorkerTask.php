<?php

declare(strict_types=1);

namespace BNT\NpcAgent;

use BNT\Core\Database;
use BNT\Services\NpcService;
use BNT\Services\NpcTokenFile;
use BNT\Services\PressService;

/**
 * The llm_worker scheduler task: the LLM worker for servers without a shell. Webcron (or bin/scheduler.php from cron)
 * runs it every minute; each run wakes NPCs for up to npc.webcron_seconds and lets the Courier write, like one stretch
 * of the long-running bin/npc-agent.php. Page loads never run it (a wake takes seconds of model calls).
 *
 * It also keeps the API tokens current: when an LLM NPC or the Courier has no token in the token file, or a token runs
 * out within three days, it issues new ones, so nobody has to run scripts/npc_spawn.php --rotate-tokens.
 */
final class LlmWorkerTask
{
    public const RENEW_DAYS = 3;

    public function __construct(
        private Database $db,
        private array $config,
        private NpcService $npcs,
        private PressService $press
    ) {}

    public function run(): string
    {
        $npc = $this->config['npc'];
        $store = new Store($this->db->getConnection(), $npc);
        if (!$store->setting('llm_enabled', false)) {
            return 'LLM control is off';
        }
        $apiKey = AgentFactory::apiKey($store, $npc);
        if ($apiKey === '') {
            return 'No OpenRouter API key: add one on Admin -> NPCs -> Global';
        }
        // A long-running bin/npc-agent.php holds this lock the whole time; then it does the work, not this task.
        $lock = @fopen((string)$npc['lock_file'], 'c');
        if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
            return 'Another worker is running';
        }
        try {
            $renewed = $this->renewTokens();
            $lines = [];
            $worker = AgentFactory::build(
                $this->config,
                $store,
                $apiKey,
                AgentFactory::apiBaseUrl($store, $this->config, AgentFactory::requestBase()),
                static function (string $line) use (&$lines): void {
                    $lines[] = $line;
                }
            );
            $deadline = time() + max(5, (int)($npc['webcron_seconds'] ?? 40));
            $wakes = 0;
            do {
                $woke = $worker->loopOnce();
                $wakes += $woke ? 1 : 0;
            } while ($woke && time() < $deadline);
            $errors = array_values(array_filter($lines, static fn(string $l) => stripos($l, 'error') !== false || stripos($l, 'unreachable') !== false));
            return "Woke $wakes NPC" . ($wakes === 1 ? '' : 's') . ($renewed ? ", issued $renewed token" . ($renewed === 1 ? '' : 's') : '')
                . ($errors ? '; ' . mb_substr(implode(' | ', array_slice($errors, -2)), 0, 300) : '');
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** Issue new tokens when one is missing from the file or about to run out. @return int how many were issued */
    public function renewTokens(): int
    {
        $file = new NpcTokenFile((string)$this->config['npc']['tokens_file']);
        $have = $file->load();
        $pressId = $this->press->reporterId();
        $ids = array_map('intval', array_column($this->db->fetchAll(
            "SELECT p.ship_id FROM npc_profiles p JOIN ships s ON s.ship_id = p.ship_id
             WHERE s.ship_destroyed = FALSE AND p.controller = 'llm'"
        ), 'ship_id'));
        if ($pressId !== null) {
            $ids[] = $pressId;
        }
        $missing = array_filter($ids, static fn(int $id) => !isset($have[(string)$id]));
        $soonest = NpcTokenFile::soonestExpiry($this->db);
        $expiring = $soonest !== null && strtotime($soonest) < time() + self::RENEW_DAYS * 86400;
        $unissued = $ids !== [] && (int)$this->db->fetchOne(
            'SELECT COUNT(DISTINCT ship_id) AS c FROM api_tokens WHERE ship_id IN (' . implode(',', $ids) . ') AND (expires_at IS NULL OR expires_at > now())'
        )['c'] < count(array_unique($ids));
        if (!$missing && !$expiring && !$unissued) {
            return 0;
        }
        $r = $file->rotate($this->db, $this->npcs, $this->press);
        if ($r['error'] !== null) {
            throw new \RuntimeException($r['error']);
        }
        return count($r['issued']);
    }
}
