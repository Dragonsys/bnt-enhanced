<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * The LLM worker's token file: a JSON map of ship_id => API token for every NPC it plays (the LLM-controlled NPCs and
 * the Courier). The database keeps only hashes, so this file is the one place the raw tokens live. It defaults to
 * storage/npc_tokens.json (npc.tokens_file), outside the web root, and is written with mode 0600.
 * Admin -> NPCs -> Global -> "Issue tokens" and scripts/npc_spawn.php --rotate-tokens both use rotate().
 */
final class NpcTokenFile
{
    public function __construct(private string $path) {}

    public function path(): string
    {
        return $this->path;
    }

    /** @return array<string,string> ship_id => token */
    public function load(): array
    {
        if (!is_file($this->path) || !is_readable($this->path)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($this->path), true);
        return is_array($data) ? $data : [];
    }

    /** Write the whole map atomically. @return string|null an error message, or null when it was saved */
    public function save(array $tokens): ?string
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return "Cannot create $dir: the web server needs to be able to write there.";
        }
        $tmp = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old = umask(0177);
        $ok = @file_put_contents($tmp, json_encode($tokens, JSON_PRETTY_PRINT), LOCK_EX) !== false;
        umask($old);
        if (!$ok) {
            return "Cannot write {$this->path}: the web server needs to be able to write to $dir.";
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $this->path)) {
            @unlink($tmp);
            return "Cannot replace {$this->path}.";
        }
        return null;
    }

    /** Add (or replace) one NPC's token. @return string|null an error message */
    public function put(int $shipId, string $token): ?string
    {
        $tokens = $this->load();
        $tokens[(string)$shipId] = $token;
        return $this->save($tokens);
    }

    /**
     * Issue fresh tokens for every LLM-controlled NPC and for the Courier, creating the Courier first if the game has
     * none (it is a scripted NPC, but the worker writes the news as it). Old tokens stop working.
     * @return array{issued: array<int,string>, error: ?string} ship_id => expiry, and a write error if any
     */
    public function rotate(Database $db, NpcService $npcs, PressService $press): array
    {
        $pressId = $press->reporterId();
        $rows = $db->fetchAll(
            "SELECT p.ship_id FROM npc_profiles p JOIN ships s ON s.ship_id = p.ship_id
             WHERE s.ship_destroyed = FALSE AND (p.controller = 'llm' OR p.ship_id = :press) ORDER BY p.ship_id",
            ['press' => $pressId ?? 0]
        );
        $tokens = $this->load();
        $issued = [];
        foreach ($rows as $row) {
            $t = $npcs->issueToken((int)$row['ship_id']);
            $tokens[(string)$row['ship_id']] = $t['token'];
            $issued[(int)$row['ship_id']] = (string)$t['expires_at'];
        }
        return ['issued' => $issued, 'error' => $this->save($tokens)];
    }

    /** Does the Courier have a token in the database that has not expired? (The file itself may be elsewhere.) */
    public static function courierHasToken(Database $db): bool
    {
        return (bool)$db->fetchOne(
            "SELECT 1 AS x FROM npc_profiles p JOIN ships s ON s.ship_id = p.ship_id
             JOIN api_tokens t ON t.ship_id = p.ship_id
             WHERE p.faction = 'press' AND s.ship_destroyed = FALSE AND (t.expires_at IS NULL OR t.expires_at > now())
             LIMIT 1"
        );
    }

    /** When the soonest NPC token runs out, or null when there are none. */
    public static function soonestExpiry(Database $db): ?string
    {
        $row = $db->fetchOne(
            "SELECT MIN(t.expires_at) AS e FROM api_tokens t JOIN npc_profiles p ON p.ship_id = t.ship_id
             JOIN ships s ON s.ship_id = p.ship_id
             WHERE s.ship_destroyed = FALSE AND (p.controller = 'llm' OR p.faction = 'press') AND (t.expires_at IS NULL OR t.expires_at > now())"
        );
        return $row && $row['e'] !== null ? (string)$row['e'] : null;
    }
}
