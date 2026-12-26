<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\ShipType;

/**
 * Sudden Death / Ironman (a universe modifier, see UniverseModifiers). No escape pods or emergency warp drives
 * (DeviceService refuses them), and a destroyed player is eliminated: under 'cooldown_reset' they may start over with
 * a new ship after the cooldown, under 'permadeath_spectator' they are out until the next universe reset. Either way
 * every planet the ship owned turns derelict: no owner, no production, its defences and goods left in place for
 * anyone who fights through them, and the player's deployed sector fighters and mines go rogue: they attack everyone,
 * the old team and the player's own new ship included, until destroyed or cleared after rogue_defence_hours.
 * NPCs are never eliminated (they respawn as usual), but their planets turn derelict too; their defences stay theirs.
 */
class IronmanService
{
    public function __construct(
        private Database $db,
        private UniverseModifiers $modifiers,
        private array $config
    ) {}

    private ?SalvageService $salvage = null;

    public function setSalvage(SalvageService $salvage): void
    {
        $this->salvage = $salvage;
    }

    public function enabled(): bool
    {
        return $this->modifiers->ironman() !== null;
    }

    /**
     * Called whenever a ship is destroyed (Combat::destroyShip), with the ship (or owner of the defences or planet) that
     * destroyed it when known. Does nothing unless Ironman is on. A share of the wreck drops as salvage (SalvageService).
     */
    public function shipDestroyed(int $shipId, ?int $killerId = null): void
    {
        $ironman = $this->modifiers->ironman();
        if ($ironman === null) {
            return;
        }
        $this->salvage?->drop($shipId, $killerId);
        $hours = $ironman['death_penalty'] === 'cooldown_reset' ? (int)$ironman['cooldown_hours'] : null;
        $this->db->execute(
            'UPDATE ships SET eliminated_at = now(), dev_escapepod = FALSE, dev_emerwarp = 0,
                respawn_at = CASE WHEN CAST(:h AS INT) IS NULL THEN NULL ELSE now() + make_interval(hours => CAST(:h2 AS INT)) END
             WHERE ship_id = :id AND is_npc = FALSE',
            ['h' => $hours, 'h2' => $hours, 'id' => $shipId]
        );
        $this->db->execute(
            "UPDATE planets SET owner = NULL, corp = 0, derelict = TRUE WHERE owner = :id
               AND NOT EXISTS (SELECT 1 FROM npc_profiles h WHERE h.ship_id = :id2 AND (h.state ->> 'planet_holder') = 'true')",   // an NPC planet holder (issue #217) never loses its planets this way
            ['id' => $shipId, 'id2' => $shipId]
        );
        PlanetMarketService::closeOwnedBy($this->db, $shipId);   // the planets it lost sell nothing any more (issue #158)
        $this->db->execute(
            'UPDATE sector_defence SET rogue_since = now()
             WHERE ship_id = :id AND rogue_since IS NULL
               AND EXISTS (SELECT 1 FROM ships WHERE ship_id = :id2 AND is_npc = FALSE)',
            ['id' => $shipId, 'id2' => $shipId]
        );
    }

    /**
     * Clear rogue defences older than the round's rogue_defence_hours (scheduler, with fighter degradation).
     * 0 hours keeps them until destroyed. Returns the number of rows removed.
     */
    public function clearRogueDefences(): int
    {
        $ironman = $this->modifiers->ironman();
        $hours = (int)($ironman['rogue_defence_hours'] ?? ($this->config['modifiers']['ironman']['rogue_defence_hours'] ?? 24));
        if ($ironman === null || $hours <= 0) {
            return 0;
        }
        $n = (int)($this->db->fetchOne(
            'SELECT COUNT(*) AS n FROM sector_defence WHERE rogue_since IS NOT NULL AND rogue_since <= now() - make_interval(hours => CAST(:h AS INT))',
            ['h' => $hours]
        )['n'] ?? 0);
        if ($n > 0) {
            $this->db->execute(
                'DELETE FROM sector_defence WHERE rogue_since IS NOT NULL AND rogue_since <= now() - make_interval(hours => CAST(:h AS INT))',
                ['h' => $hours]
            );
        }
        return $n;
    }

    /**
     * Why a player cannot play right now, or null. 'ready' is true once a cooldown restart is allowed.
     * @return ?array{penalty: string, eliminated_at: string, respawn_at: ?string, ready: bool}
     */
    public function state(int $shipId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT eliminated_at, respawn_at, (respawn_at IS NOT NULL AND respawn_at <= now()) AS ready
             FROM ships WHERE ship_id = :id AND ship_destroyed = TRUE AND eliminated_at IS NOT NULL',
            ['id' => $shipId]
        );
        if (!$row) {
            return null;
        }
        return [
            'penalty' => $row['respawn_at'] === null ? 'permadeath_spectator' : 'cooldown_reset',
            'eliminated_at' => (string)$row['eliminated_at'],
            'respawn_at' => $row['respawn_at'] !== null ? (string)$row['respawn_at'] : null,
            'ready' => (bool)$row['ready'] && $row['ready'] !== 'f',
        ];
    }

    /**
     * Start an eliminated player over once their cooldown is up: a new ship of the same type with the starting credits,
     * turns and equipment in sector 1, skills and IGB account back to zero. They keep their account, name, team and
     * alignment, but no claim on their old (now derelict) planets.
     */
    public function restart(int $shipId): array
    {
        $state = $this->state($shipId);
        if ($state === null) {
            return ['success' => false, 'error' => 'Your ship is not out of the game', 'code' => 'NOT_ELIMINATED'];
        }
        if (!$state['ready']) {
            return $state['penalty'] === 'permadeath_spectator'
                ? ['success' => false, 'error' => 'You are out for the rest of this round', 'code' => 'PERMADEATH']
                : ['success' => false, 'error' => 'You can start over at ' . substr((string)$state['respawn_at'], 0, 16), 'code' => 'COOLDOWN'];
        }
        $type = (string)($this->db->fetchOne('SELECT ship_type FROM ships WHERE ship_id = :id', ['id' => $shipId])['ship_type'] ?? 'balanced');
        // The same starting ship a new player gets (Ship::startOverFields), with the elimination cleared.
        $fresh = (new \BNT\Models\Ship($this->db))->startOverFields($type, $this->config['game']);
        $sets = [];
        foreach (array_keys($fresh) as $col) {
            $sets[] = "$col = :$col";
        }
        $this->db->beginTransaction();
        try {
            $this->db->execute(
                'UPDATE ships SET ' . implode(', ', $sets) . ', eliminated_at = NULL, respawn_at = NULL
                 WHERE ship_id = :id AND ship_destroyed = TRUE AND respawn_at <= now()',
                $fresh + ['id' => $shipId]
            );
            $this->db->execute('UPDATE ibank_accounts SET balance = 0, loan = 0 WHERE ship_id = :id', ['id' => $shipId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return ['success' => true, 'message' => 'A new ship is waiting for you in sector 1. Good luck, commander.'];
    }
}
