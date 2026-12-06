<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Maintenance mode: while on, every game page and API call answers 503 with the admin's message; admin pages, and
 * game pages for a signed-in admin, keep working, and the scheduler is paused. Stored in npc_settings (maintenance.*).
 */
class MaintenanceMode
{
    /** True when this request runs during maintenance (an admin playing); set in public/index.php. */
    public static bool $on = false;

    private ?array $state = null;

    public function __construct(private Database $db, private array $config) {}

    public function defaultMessage(): string
    {
        return (string)($this->config['admin_tools']['maintenance_message'] ?? 'The game is down for maintenance. Please check back soon.');
    }

    /** @return array{enabled: bool, message: string, until: string, since: ?string} */
    public function state(): array
    {
        if ($this->state !== null) {
            return $this->state;
        }
        try {
            $rows = $this->db->fetchAll("SELECT key, value, updated_at FROM npc_settings WHERE key LIKE 'maintenance.%'");
        } catch (\Throwable) {
            $rows = [];
        }
        $v = array_column($rows, 'value', 'key');
        $since = array_column($rows, 'updated_at', 'key')['maintenance.enabled'] ?? null;
        $enabled = in_array(strtolower((string)($v['maintenance.enabled'] ?? '')), ['1', 't', 'true', 'yes', 'on'], true);
        return $this->state = [
            'enabled' => $enabled,
            'message' => trim((string)($v['maintenance.message'] ?? '')) ?: $this->defaultMessage(),
            'until' => trim((string)($v['maintenance.until'] ?? '')),
            'since' => $enabled ? $since : null,
        ];
    }

    public function enabled(): bool
    {
        return $this->state()['enabled'];
    }

    /** @return array{success: bool, error?: string, code?: string, message?: string} */
    public function enable(string $message = '', string $until = ''): array
    {
        $message = trim($message);
        $until = trim($until);
        if (mb_strlen($message) > 500 || mb_strlen($until) > 100) {
            return ['success' => false, 'error' => 'The message can be at most 500 characters and the expected return 100', 'code' => 'MESSAGE_TOO_LONG'];
        }
        $this->put('maintenance.message', $message);
        $this->put('maintenance.until', $until);
        $this->put('maintenance.enabled', 'true');
        return ['success' => true, 'message' => 'Maintenance mode is on: players are locked out'];
    }

    /** @return array{success: bool, message: string} */
    public function disable(): array
    {
        $this->put('maintenance.enabled', 'false');
        return ['success' => true, 'message' => 'Maintenance mode is off: the game is open again'];
    }

    private function put(string $key, string $value): void
    {
        // Straight PDO: Database::query() would turn the strings 'true'/'false' into booleans.
        $this->db->getConnection()->prepare(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
        )->execute(['k' => $key, 'v' => $value]);
        $this->state = null;
    }
}
