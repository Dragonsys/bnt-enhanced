<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Sector classification used by every combat/defence path.
 *
 * A contested sector (Citadel Control: config citadel.sector, set for the round by GameRules) keeps its starbase port
 * and device shop, but is not Federation space and its starbase is no safe zone: combat, sector defences and devices
 * work there as anywhere else.
 */
class SectorRules
{
    private array $cache = [];

    public function __construct(private Database $db, private array $config = []) {}

    /** The round's contested sector (Citadel Control), or null. */
    public function contestedSector(): ?int
    {
        $s = $this->config['citadel']['sector'] ?? null;
        return $s !== null ? (int)$s : null;
    }

    /** No player-versus-player combat this round (Xenobe Swarm: config coop.no_pvp, set for the round by GameRules). */
    public function noPvp(): bool
    {
        return !empty($this->config['coop']['no_pvp']);
    }

    /** Why players cannot fight each other this round (Xenobe Swarm, or Cold War's ceasefire). */
    public function noPvpMessage(): string
    {
        $left = $this->config['coop']['ceasefire_left'] ?? null;
        if ($left !== null) {
            return 'The Cold War ceasefire holds for another ' . GameRules::timeLeft((int)$left) . ': you cannot attack another captain or their planets yet';
        }
        return 'Captains fight the Xenobe this round, not each other: you cannot attack another captain or their planets';
    }

    /** @return array{starbase: bool, federation: bool, contested: bool} */
    public function flags(int $sectorId): array
    {
        if (!isset($this->cache[$sectorId])) {
            $row = $this->db->fetchOne(
                'SELECT u.is_starbase, COALESCE(z.is_federation, FALSE) AS is_federation
                 FROM universe u LEFT JOIN zones z ON z.zone_id = u.zone_id
                 WHERE u.sector_id = :id',
                ['id' => $sectorId]
            );
            $contested = $this->contestedSector() === $sectorId;
            $this->cache[$sectorId] = [
                'starbase' => (bool)($row['is_starbase'] ?? false),
                'federation' => !$contested && (bool)($row['is_federation'] ?? false),
                'contested' => $contested,
            ];
        }
        return $this->cache[$sectorId];
    }

    public function isStarbase(int $sectorId): bool
    {
        return $this->flags($sectorId)['starbase'];
    }

    public function isFederation(int $sectorId): bool
    {
        return $this->flags($sectorId)['federation'];
    }

    /** A starbase that is a safe zone: no combat, no sector defences, no devices (every starbase but a contested one). */
    public function isSafeStarbase(int $sectorId): bool
    {
        $f = $this->flags($sectorId);
        return $f['starbase'] && !$f['contested'];
    }

    public function forget(): void
    {
        $this->cache = [];
    }
}
