<?php

declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\GameArtwork;

class Planet extends Model
{
    protected string $table = 'planets';
    protected string $primaryKey = 'planet_id';

    public function getPlanetsInSector(int $sectorId): array
    {
        // owner_faction: the NPC faction, 'player' for an owner without an NPC profile, NULL for an unowned planet (issue #188)
        $sql = "SELECT p.*, s.character_name as owner_name,
                       CASE WHEN p.owner IS NULL THEN NULL ELSE COALESCE(np.faction, '" . GameArtwork::PLAYER . "') END AS owner_faction
                FROM {$this->table} p
                LEFT JOIN ships s ON p.owner = s.ship_id
                LEFT JOIN npc_profiles np ON np.ship_id = p.owner
                WHERE p.sector_id = :sector_id
                ORDER BY p.planet_name";

        return $this->db->fetchAll($sql, ['sector_id' => $sectorId]);
    }

    /** Who owns this planet, for its picture: the NPC faction (xenobe, police, guild, free), 'player', or null when unowned. */
    public function ownerFaction(array $planet): ?string
    {
        if ((int)($planet['owner'] ?? 0) <= 0) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT faction FROM npc_profiles WHERE ship_id = :id', ['id' => (int)$planet['owner']]);
        return $row ? (string)$row['faction'] : GameArtwork::PLAYER;
    }

    public function getPlayerPlanets(int $shipId): array
    {
        $sql = "SELECT p.*, u.sector_id
                FROM {$this->table} p
                JOIN universe u ON p.sector_id = u.sector_id
                WHERE p.owner = :ship_id
                ORDER BY p.planet_name";

        return $this->db->fetchAll($sql, ['ship_id' => $shipId]);
    }

    public function createPlanet(string $name, int $sectorId, int $owner = 0): int
    {
        // Use NULL for unowned planets (owner = 0) to satisfy foreign key constraint
        // The foreign key requires owner to reference an existing ship_id
        $ownerValue = ($owner > 0) ? $owner : null;
        
        return $this->create([
            'planet_name' => $name,
            'sector_id' => $sectorId,
            'owner' => $ownerValue,
            'organics' => random_int(0, 10000),
            'ore' => random_int(0, 10000),
            'goods' => random_int(0, 10000),
            'energy' => random_int(0, 10000),
            'colonists' => random_int(100, 10000),
        ]);
    }

    public function capture(int $planetId, int $newOwner): bool
    {
        $ok = $this->update($planetId, [
            'owner' => $newOwner,
            'corp' => 0,          // a captured planet is no longer shared with the old owner's team
            'defeated' => false,
            'derelict' => false,
        ]);
        $this->tend($planetId);   // a claimed planet starts its clock again and is no longer independent (issue #149)
        $this->closeMarket($planetId);   // the new owner starts with a closed market and no prices (issue #158)
        return $ok;
    }

    /** The planet changed hands: its market closes and its prices are forgotten (issue #158, PlanetMarketService::close). */
    public function closeMarket(int ...$planetIds): void
    {
        \BNT\Services\PlanetMarketService::close($this->db, ...$planetIds);
    }

    /** The owner tended the planet: its neglect clock starts again (issue #149, PlanetIndependenceService::tend). */
    public function tend(int ...$planetIds): void
    {
        \BNT\Services\PlanetIndependenceService::tend($this->db, ...$planetIds);
    }

    /**
     * Share a planet with the owner's team, or stop sharing it. Teammates can then use it as a trade-route end
     * (TradeRouteService). Sharing ends by itself if the owner leaves the team or loses the planet.
     * @return array{success: bool, error?: string, code?: string, message?: string, data?: array}
     */
    public function setShared(int $planetId, int $shipId, bool $shared): array
    {
        $row = $this->db->fetchOne(
            'SELECT p.planet_id, p.planet_name, p.owner, s.team, t.team_name FROM planets p JOIN ships s ON s.ship_id = :me
             LEFT JOIN teams t ON t.id = s.team WHERE p.planet_id = :p',
            ['p' => $planetId, 'me' => $shipId]
        );
        if (!$row) {
            return ['success' => false, 'error' => 'Planet not found', 'code' => 'PLANET_NOT_FOUND'];
        }
        if ((int)$row['owner'] !== $shipId) {
            return ['success' => false, 'error' => 'You do not own this planet', 'code' => 'NOT_OWNER'];
        }
        $team = (int)$row['team'];
        if ($shared && $team <= 0) {
            return ['success' => false, 'error' => 'Join a team before sharing a planet with it', 'code' => 'NOT_IN_TEAM'];
        }
        $this->db->execute('UPDATE planets SET corp = :c WHERE planet_id = :p', ['c' => $shared ? $team : 0, 'p' => $planetId]);
        $this->tend($planetId);   // tending (issue #149)
        return ['success' => true, 'data' => ['shared' => $shared, 'team_id' => $shared ? $team : null],
            'message' => $shared
                ? "{$row['planet_name']} is now shared with {$row['team_name']}: teammates can use it in their trade routes"
                : "{$row['planet_name']} is no longer shared with your team"];
    }

    /** True if the planet is shared with its owner's current team. */
    public static function isShared(array $planet, ?array $owner): bool
    {
        return (int)($planet['corp'] ?? 0) > 0 && $owner && (int)$planet['corp'] === (int)($owner['team'] ?? 0);
    }

    public function destroy(int $planetId): bool
    {
        return $this->delete($planetId);
    }

}
