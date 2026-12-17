<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\ShipCapacity;

/**
 * Special devices: buying them at a starbase, using space beacons and warp
 * editors, and the passive fuel scoop and long-range ship detector (LSSD).
 * Shared by the web pages and the REST API so both follow the same rules.
 */
class DeviceService
{
    /**
     * Device catalogue. 'count' devices stack up to 'max' (null = no limit), 'flag' devices are owned or not.
     * Prices are config starbase.<price> with the default given here.
     */
    public const DEVICES = [
        'emergency_warp' => ['column' => 'dev_emerwarp', 'kind' => 'count', 'max' => null,
            'price' => 'emergency_warp_price', 'default_price' => 50000, 'name' => 'Emergency Warp Drive',
            'description' => 'Activates when another player attacks you and warps you to a random sector. Single use.'],
        'mine_deflector' => ['column' => 'dev_minedeflector', 'kind' => 'count', 'max' => null,
            'price' => 'mine_deflector_price', 'default_price' => 25000, 'name' => 'Mine Deflector',
            'description' => 'Activates when you hit mines and prevents the damage. Single use. Only works for ships with hull size 8+.'],
        'escape_pod' => ['column' => 'dev_escapepod', 'kind' => 'flag',
            'price' => 'escape_pod_price', 'default_price' => 100000, 'name' => 'Escape Pod',
            'description' => 'If your ship is destroyed you escape and get a basic ship in sector 1 at your next login, keeping your account. Used up when it saves you. Without one, a small ship still gets an occasional free rebuild (see the rules).'],
        'fuel_scoop' => ['column' => 'dev_fuelscoop', 'kind' => 'flag',
            'price' => 'fuel_scoop_price', 'default_price' => 100000, 'name' => 'Fuel Scoop',
            'description' => 'Gathers energy into your free holds on every warp jump. Permanent.'],
        'lssd' => ['column' => 'dev_lssd', 'kind' => 'flag',
            'price' => 'lssd_price', 'default_price' => 10000000, 'name' => 'Long-Range Ship Detector',
            'description' => 'Your scans show the last other ship to enter this sector and each linked sector. Permanent.'],
        'shielded_holds' => ['column' => 'dev_shieldedholds', 'kind' => 'count', 'max' => 'max_shielded_holds',
            'price' => 'shielded_holds_price', 'default_price' => 250000, 'name' => 'Shielded Cargo Hold',
            'description' => 'Hides contraband from Federation scans. Each one hides a few units; units beyond that can still be found. Permanent. Smuggling rounds only.'],
        'warp_editor' => ['column' => 'dev_warpedit', 'kind' => 'count', 'max' => 'max_warp_editors',
            'price' => 'warp_editor_price', 'default_price' => 100000, 'name' => 'Warp Editor',
            'description' => 'Creates or destroys a warp link between your sector and another one. Not usable in Federation space or at a starbase. Single use.'],
        'beacon' => ['column' => 'dev_beacon', 'kind' => 'count', 'max' => 'max_beacons',
            'price' => 'beacon_price', 'default_price' => 100, 'name' => 'Space Beacon',
            'description' => 'Leaves a message in the current sector for everyone who passes through. Not usable in Federation space or at a starbase. Single use.'],
        'genesis' => ['column' => 'dev_genesis', 'kind' => 'count', 'max' => 'max_genesis',
            'price' => 'genesis_price', 'default_price' => 1000000, 'name' => 'Genesis Torpedo',
            'description' => 'Creates a new, empty planet that you own in the current sector. Not usable in Federation space, at a starbase, where another player has sector defences, or in a sector that already has the most planets allowed. Single use.'],
        'survey_probe' => ['column' => 'dev_surveyprobe', 'kind' => 'count', 'max' => 'max_survey_probes',
            'price' => 'survey_probe_price', 'default_price' => 25000, 'name' => 'Survey Probe',
            'description' => 'Launched at a sector you know, it charts every sector within a few jumps of it in full: ports, links and defences, as they are now. Reveals the map in a Blind Navigation round. Works from anywhere. Single use.'],
    ];

    private ?UniverseModifiers $modifiers = null;

    public function setModifiers(UniverseModifiers $modifiers): void
    {
        $this->modifiers = $modifiers;
    }

    private ?ExploredSectors $explored = null;
    private ?BlindNavigation $blind = null;

    /** Survey probes record what they reveal in the explored-sector record (issue #79). */
    public function setExplored(ExploredSectors $explored, ?BlindNavigation $blind = null): void
    {
        $this->explored = $explored;
        $this->blind = $blind;
    }

    private ?ContrabandService $contraband = null;

    public function setContraband(ContrabandService $contraband): void
    {
        $this->contraband = $contraband;
    }

    public function __construct(
        private Database $db,
        private SectorRules $sectors,
        private SectorGraph $graph,
        private TradeService $trade,
        private TextFilter $filter,
        private array $config
    ) {}

    /** Shop listing for a ship: every device with its price (after starbase adjustments), stock and whether it can be bought. */
    public function catalogue(array $ship): array
    {
        $out = [];
        foreach (self::DEVICES as $key => $d) {
            $owned = $d['kind'] === 'flag' ? (bool)($ship[$d['column']] ?? false) : (int)($ship[$d['column']] ?? 0);
            $max = $this->maxOf($key);
            $price = $this->priceFor($key, $ship);
            $full = $d['kind'] === 'flag' ? $owned === true : $owned >= $max;
            $unavailable = $this->unavailable($key);
            $out[$key] = [
                'device' => $key, 'name' => $d['name'], 'description' => $d['description'],
                'kind' => $d['kind'], 'owned' => $owned, 'max' => $d['kind'] === 'flag' ? 1 : $max,
                'price' => $price, 'can_buy' => !$full && $unavailable === null, 'unavailable' => $unavailable,
            ];
        }
        return $out;
    }

    /**
     * Why a device cannot be bought or used in this universe, or null. Ironman allows no escape pods or emergency warp
     * drives. On The Gauntlet map warp editors would cut new paths through the corridor, so they are off unless
     * topology.gauntlet.warp_editors is true.
     */
    public function unavailable(string $device): ?string
    {
        if ($note = $this->updateNeeded($device)) {
            return $note;
        }
        if ($device === 'fuel_scoop' && $this->modifiers?->fuelStarved() !== null) {
            return 'Fuel scoops gather nothing in a Fuel-Starved round';
        }
        if (($device === 'escape_pod' || $device === 'emergency_warp') && $this->modifiers?->ironman() !== null) {
            return self::DEVICES[$device]['name'] . 's are not allowed in Sudden Death / Ironman';
        }
        if ($device === 'shielded_holds' && !$this->contraband?->enabled()) {
            return 'Shielded cargo holds are only sold when Smuggling is on';
        }
        if ($device !== 'warp_editor' || !empty($this->config['topology']['gauntlet']['warp_editors'])) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT value FROM npc_settings WHERE key = :k', ['k' => UniverseGenerator::LAYOUT_KEY]);
        return ($row['value'] ?? '') === 'the_gauntlet' ? 'Warp editors are not available on The Gauntlet map' : null;
    }

    /**
     * The survey probe is kept in ships.dev_surveyprobe, which the database update add_blind_navigation adds: until the
     * admin has applied it the probe cannot be bought or launched. Returns the note to show, or null.
     */
    public function updateNeeded(string $device): ?string
    {
        if ($device !== 'survey_probe' || $this->db->hasColumn('ships', self::DEVICES['survey_probe']['column'])) {
            return null;
        }
        return 'Survey probes need the database update add_blind_navigation (the admin applies it in Admin -> Database)';
    }

    public function priceFor(string $device, array $ship): int
    {
        $d = self::DEVICES[$device];
        $price = (int)($this->config['starbase'][$d['price']] ?? $d['default_price']);
        return $this->trade->adjustPurchase($price, $ship);
    }

    public function maxOf(string $device): int
    {
        return self::configuredMax($this->config, $device);
    }

    /**
     * How many of a device a ship may carry under $config: 1 for a flag device, the configured limit, or for a device
     * with no limit (emergency warp drives, mine deflectors) the most its INTEGER column holds.
     */
    public static function configuredMax(array $config, string $device): int
    {
        $d = self::DEVICES[$device] ?? null;
        if (!$d || $d['kind'] === 'flag') {
            return 1;
        }
        return $d['max'] === null ? ShipCapacity::COLUMN_MAX : (int)($config['devices'][$d['max']] ?? 10);
    }

    /** How many jumps from the chosen sector a survey probe charts (config devices.survey_probe_range, 3 by default, 1 to 10). */
    public function surveyRange(): int
    {
        return max(1, min(10, (int)($this->config['devices']['survey_probe_range'] ?? 3)));
    }

    public function beaconMaxLength(): int
    {
        return (int)($this->config['devices']['beacon_max_length'] ?? 100);
    }

    /** Buy one device at a starbase. */
    public function purchase(array $ship, string $device): array
    {
        $d = self::DEVICES[$device] ?? null;
        if (!$d) {
            return $this->fail('Unknown device', 'INVALID_DEVICE');
        }
        if ($note = $this->updateNeeded($device)) {
            return $this->fail($note, 'UPDATE_NEEDED');
        }
        if ($why = $this->unavailable($device)) {
            return $this->fail($why, 'DEVICE_UNAVAILABLE');
        }
        $sector = (int)$ship['sector'];
        if (!$this->sectors->isStarbase($sector)) {
            return $this->fail('Devices can only be bought at a starbase', 'NOT_STARBASE');
        }
        if ($refusal = $this->trade->starbaseRefusal($ship)) {
            return $this->fail($refusal, 'SERVICE_REFUSED');
        }
        $col = $d['column'];
        $max = $this->maxOf($device);
        if ($d['kind'] === 'flag' && !empty($ship[$col])) {
            return $this->fail('You already have a ' . $d['name'], 'ALREADY_OWNED');
        }
        if ($d['kind'] === 'count' && (int)($ship[$col] ?? 0) >= $max) {
            return $this->fail('You can carry at most ' . number_format($max) . ' of these', 'DEVICE_LIMIT');
        }
        $price = $this->priceFor($device, $ship);
        if ((int)$ship['credits'] < $price) {
            return $this->fail('Not enough credits. Need ' . number_format($price) . ' credits.', 'INSUFFICIENT_CREDITS');
        }

        // One guarded UPDATE so a double-click cannot overspend or go past the limit.
        if ($d['kind'] === 'flag') {
            $sql = "UPDATE ships SET credits = credits - :p, $col = TRUE
                    WHERE ship_id = :id AND credits >= :p2 AND NOT COALESCE($col, FALSE)";
            $params = ['p' => $price, 'p2' => $price, 'id' => (int)$ship['ship_id']];
        } else {
            $sql = "UPDATE ships SET credits = credits - :p, $col = COALESCE($col, 0) + 1
                    WHERE ship_id = :id AND credits >= :p2 AND COALESCE($col, 0) < :max";
            $params = ['p' => $price, 'p2' => $price, 'id' => (int)$ship['ship_id'], 'max' => $max];
        }
        if (!$this->db->execute($sql, $params)) {
            return $this->fail('Purchase failed: check your credits and devices', 'PURCHASE_FAILED');
        }
        return ['success' => true, 'device' => $device, 'price' => $price,
            'message' => 'Purchased ' . $d['name'] . ' for ' . number_format($price) . ' credits'];
    }

    /**
     * Launch a survey probe at $sector (issue #79): it charts every sector within surveyRange() jumps of it. The
     * sectors are recorded in the explored-sector record with their full snapshot, as 'scan' (the ship was not there,
     * so they do not count as visited), and a visited sector is never downgraded. In a Blind Navigation round the
     * sector must be one the ship knows: its own, or one it visited, scanned or surveyed.
     * @return array{success: bool, error?: string, code?: string, sector?: int, range?: int, revealed?: int, newly_charted?: int, sectors?: int[], message?: string}
     */
    public function launchSurvey(array $ship, int $sector): array
    {
        $shipId = (int)$ship['ship_id'];
        if ($note = $this->updateNeeded('survey_probe')) {
            return $this->fail($note, 'UPDATE_NEEDED');
        }
        if ((int)($ship['dev_surveyprobe'] ?? 0) < 1) {
            return $this->fail('You have no survey probes', 'NO_DEVICE');
        }
        if (!$this->explored) {
            return $this->fail('Survey probes are not available', 'DEVICE_UNAVAILABLE');
        }
        if (!$this->db->fetchOne('SELECT 1 FROM universe WHERE sector_id = :s', ['s' => $sector])) {
            return $this->fail('That sector does not exist', 'NOT_FOUND');
        }
        if ($this->blind?->appliesTo($ship) && $sector !== (int)$ship['sector'] && !$this->explored->forSectors($shipId, [$sector])) {
            return $this->fail("Sector $sector is not on your charts. Launch a probe at your own sector or at one you have visited, scanned or surveyed", 'UNKNOWN_SECTOR');
        }
        if (!$this->db->execute('UPDATE ships SET dev_surveyprobe = dev_surveyprobe - 1 WHERE ship_id = :id AND dev_surveyprobe > 0', ['id' => $shipId])) {
            return $this->fail('You have no survey probes', 'NO_DEVICE');
        }
        $range = $this->surveyRange();
        $ids = array_keys($this->graph->distances($sector, $range));
        $before = $this->explored->forSectors($shipId, $ids);
        $new = 0;
        foreach ($ids as $id) {
            if (!isset($before[$id]) || $before[$id]['links'] === null) {
                $new++;
            }
        }
        $this->explored->recordSurvey($shipId, $ids);
        // The ports it found are known ports (without prices: those come from docking).
        foreach ($this->db->fetchAll("SELECT sector_id, port_type FROM universe WHERE sector_id = ANY(CAST(:ids AS INT[])) AND port_type NOT IN ('none', 'special') ORDER BY sector_id",
            ['ids' => '{' . implode(',', $ids) . '}']) as $r) {
            $this->trade->recordKnownPort($shipId, (int)$r['sector_id'], (string)$r['port_type']);
        }
        sort($ids);
        return ['success' => true, 'sector' => $sector, 'range' => $range, 'revealed' => count($ids), 'newly_charted' => $new, 'sectors' => $ids,
            'message' => 'Survey probe launched at sector ' . $sector . ': ' . number_format(count($ids)) . ' sectors charted within ' . $range
                . ($range === 1 ? ' jump' : ' jumps') . ' (' . number_format($new) . ' new)'];
    }

    /** Use a space beacon to set the current sector's beacon message. */
    public function setBeacon(array $ship, string $text): array
    {
        $sector = (int)$ship['sector'];
        if ((int)($ship['dev_beacon'] ?? 0) < 1) {
            return $this->fail('You have no space beacons', 'NO_DEVICE');
        }
        if ($why = $this->restricted($sector)) {
            return $this->fail("Beacons cannot be placed $why", 'RESTRICTED_SECTOR');
        }
        $text = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        if ($text === '') {
            return $this->fail('Enter a beacon message', 'INVALID_TEXT');
        }
        $max = $this->beaconMaxLength();
        if (mb_strlen($text) > $max) {
            return $this->fail("Beacon messages are at most $max characters", 'INVALID_TEXT');
        }
        if ($this->filter->hasProfanity($text)) {
            return $this->fail('That message is not allowed', 'INVALID_TEXT');
        }

        $this->db->beginTransaction();
        try {
            if (!$this->db->execute('UPDATE ships SET dev_beacon = dev_beacon - 1 WHERE ship_id = :id AND dev_beacon > 0',
                ['id' => (int)$ship['ship_id']])) {
                $this->db->rollback();
                return $this->fail('You have no space beacons', 'NO_DEVICE');
            }
            $this->db->execute('UPDATE universe SET beacon = :b WHERE sector_id = :s', ['b' => $text, 's' => $sector]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return ['success' => true, 'sector' => $sector, 'beacon' => $text, 'message' => "Beacon placed in sector $sector"];
    }

    /**
     * Use a warp editor on a link between the ship's sector and $target.
     * $action is 'create' or 'destroy'; $bothWays also adds or removes the link back.
     */
    public function warpEdit(array $ship, int $target, string $action, bool $bothWays): array
    {
        $from = (int)$ship['sector'];
        if ($why = $this->unavailable('warp_editor')) {
            return $this->fail($why, 'DEVICE_UNAVAILABLE');
        }
        if ((int)($ship['dev_warpedit'] ?? 0) < 1) {
            return $this->fail('You have no warp editors', 'NO_DEVICE');
        }
        if (!in_array($action, ['create', 'destroy'], true)) {
            return $this->fail('Choose create or destroy', 'INVALID_ACTION');
        }
        if ($target === $from) {
            return $this->fail('Pick a different sector', 'INVALID_SECTOR');
        }
        if (!$this->db->fetchOne('SELECT 1 FROM universe WHERE sector_id = :s', ['s' => $target])) {
            return $this->fail('That sector does not exist', 'NOT_FOUND');
        }
        if ($why = $this->restricted($from)) {
            return $this->fail("Warp editors cannot be used $why", 'RESTRICTED_SECTOR');
        }
        if ($why = $this->restricted($target)) {
            return $this->fail("Sector $target is protected: links to Federation space and starbases cannot be edited", 'RESTRICTED_SECTOR');
        }

        $out = $this->linked($from, $target);
        $back = $this->linked($target, $from);
        $maxLinks = (int)($this->config['game']['max_links'] ?? 10);

        if ($action === 'create') {
            if ($out && (!$bothWays || $back)) {
                return $this->fail("Sector $from already links to $target", 'ALREADY_LINKED');
            }
            if (!$out && $this->linkCount($from) >= $maxLinks) {
                return $this->fail("Sector $from already has the most links allowed ($maxLinks)", 'TOO_MANY_LINKS');
            }
            if ($bothWays && !$back && $this->linkCount($target) >= $maxLinks) {
                return $this->fail("Sector $target already has the most links allowed ($maxLinks)", 'TOO_MANY_LINKS');
            }
        } else {
            if (!$out) {
                return $this->fail("Sector $from has no link to $target", 'NOT_LINKED');
            }
            // Never strand a sector: each one must keep a way out.
            if ($this->linkCount($from) <= 1) {
                return $this->fail("That is the only link out of sector $from", 'LAST_LINK');
            }
            if ($bothWays && $back && $this->linkCount($target) <= 1) {
                return $this->fail("That is the only link out of sector $target", 'LAST_LINK');
            }
        }

        $this->db->beginTransaction();
        try {
            if (!$this->db->execute('UPDATE ships SET dev_warpedit = dev_warpedit - 1 WHERE ship_id = :id AND dev_warpedit > 0',
                ['id' => (int)$ship['ship_id']])) {
                $this->db->rollback();
                return $this->fail('You have no warp editors', 'NO_DEVICE');
            }
            $pairs = [[$from, $target]];
            if ($bothWays) {
                $pairs[] = [$target, $from];
            }
            foreach ($pairs as [$a, $b]) {
                $this->db->execute($action === 'create'
                    ? 'INSERT INTO links (link_start, link_dest) VALUES (:a, :b) ON CONFLICT DO NOTHING'
                    : 'DELETE FROM links WHERE link_start = :a AND link_dest = :b', ['a' => $a, 'b' => $b]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        $this->graph->refresh();
        $this->sectors->forget();

        $dir = $bothWays ? '↔' : '→';
        $verb = $action === 'create' ? 'created' : 'destroyed';
        return ['success' => true, 'action' => $action, 'from' => $from, 'to' => $target, 'both_ways' => $bothWays,
            'message' => "Warp link $from $dir $target $verb"];
    }

    public function maxPlanetsPerSector(): int
    {
        return (int)($this->config['devices']['max_planets_per_sector'] ?? 5);
    }

    public function planetNameMaxLength(): int
    {
        return (int)($this->config['devices']['planet_name_max_length'] ?? 40);
    }

    /** Why a genesis torpedo cannot be launched by this ship in its sector, as [message, code], or null when it can. */
    public function genesisBlocked(array $ship): ?array
    {
        $sector = (int)$ship['sector'];
        if ((int)($ship['dev_genesis'] ?? 0) < 1) {
            return ['You have no genesis torpedoes', 'NO_DEVICE'];
        }
        if ($sector === 1) {
            // Sector 1 never holds a planet, in any game mode (Citadel Control included).
            return ['Planets cannot be created in Sector 1', 'RESTRICTED_SECTOR'];
        }
        if ($why = $this->restricted($sector)) {
            return ["Planets cannot be created $why", 'RESTRICTED_SECTOR'];
        }
        $max = $this->maxPlanetsPerSector();
        if ($this->planetCount($sector) >= $max) {
            return ["Sector $sector already has the most planets allowed ($max)", 'TOO_MANY_PLANETS'];
        }
        // Another player's (not a team-mate's) mines or fighters, or rogue ones, claim the sector.
        if ($this->db->fetchOne(
            'SELECT 1 AS x FROM sector_defence sd JOIN ships s ON s.ship_id = sd.ship_id
             WHERE sd.sector_id = :sector AND sd.quantity > 0
               AND (sd.rogue_since IS NOT NULL OR (sd.ship_id <> :me AND (:team = 0 OR s.team <> :team2))) LIMIT 1',
            ['sector' => $sector, 'me' => (int)$ship['ship_id'], 'team' => (int)($ship['team'] ?? 0), 'team2' => (int)($ship['team'] ?? 0)]
        )) {
            return ['Another player\'s sector defences block the genesis torpedo', 'SECTOR_DEFENDED'];
        }
        return null;
    }

    /**
     * Launch a genesis torpedo: create a new empty planet owned by the ship in its current sector.
     * The planet starts with no colonists, goods or defences; bring colonists to make it produce.
     */
    public function launchGenesis(array $ship, string $name): array
    {
        if ($blocked = $this->genesisBlocked($ship)) {
            return $this->fail($blocked[0], $blocked[1]);
        }
        $name = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name)));
        $max = $this->planetNameMaxLength();
        if ($name === '') {
            return $this->fail('Name your new planet', 'INVALID_NAME');
        }
        if (mb_strlen($name) > $max) {
            return $this->fail("Planet names are at most $max characters", 'INVALID_NAME');
        }
        if ($this->filter->hasProfanity($name)) {
            return $this->fail('That name is not allowed', 'INVALID_NAME');
        }

        $sector = (int)$ship['sector'];
        $this->db->beginTransaction();
        try {
            // Lock the sector so two launches cannot both take its last planet slot.
            $this->db->fetchOne('SELECT sector_id FROM universe WHERE sector_id = :s FOR UPDATE', ['s' => $sector]);
            if ($this->planetCount($sector) >= $this->maxPlanetsPerSector()) {
                $this->db->rollback();
                return $this->fail("Sector $sector already has the most planets allowed", 'TOO_MANY_PLANETS');
            }
            if (!$this->db->execute('UPDATE ships SET dev_genesis = dev_genesis - 1 WHERE ship_id = :id AND dev_genesis > 0',
                ['id' => (int)$ship['ship_id']])) {
                $this->db->rollback();
                return $this->fail('You have no genesis torpedoes', 'NO_DEVICE');
            }
            $row = $this->db->fetchOne(
                'INSERT INTO planets (planet_name, sector_id, owner, organics, ore, goods, energy, credits, colonists)
                 VALUES (:n, :s, :o, 0, 0, 0, 0, 0, 0) RETURNING planet_id',
                ['n' => $name, 's' => $sector, 'o' => (int)$ship['ship_id']]
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        $planetId = (int)$row['planet_id'];
        return ['success' => true, 'planet_id' => $planetId, 'sector' => $sector, 'name' => $name,
            'message' => "Genesis torpedo launched: planet $name formed in sector $sector"];
    }

    private function planetCount(int $sector): int
    {
        return (int)($this->db->fetchOne('SELECT COUNT(*) AS n FROM planets WHERE sector_id = :s', ['s' => $sector])['n'] ?? 0);
    }

    /**
     * Fuel scoop: energy gathered on a jump (warp: devices.fuel_scoop_energy; realspace: by distance), limited by free
     * holds. Returns the amount added.
     */
    public function scoopFuel(array $ship, ?int $energy = null): int
    {
        if (empty($ship['dev_fuelscoop'])) {
            return 0;
        }
        $free = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']) - TradeService::usedHolds($ship);
        $amount = min($energy ?? (int)($this->config['devices']['fuel_scoop_energy'] ?? 100), $free);
        if ($amount <= 0) {
            return 0;
        }
        $this->db->execute('UPDATE ships SET ship_energy = ship_energy + :e WHERE ship_id = :id', ['e' => $amount, 'id' => (int)$ship['ship_id']]);
        return $amount;
    }

    /**
     * LSSD: the last other ship to enter each of the given sectors.
     * @param int[] $sectorIds
     * @return array<int, array{character_name: string, ship_name: ?string, time: string}> keyed by sector id
     */
    public function lastShipsSeen(array $ship, array $sectorIds): array
    {
        if (empty($ship['dev_lssd']) || !$sectorIds) {
            return [];
        }
        $ids = '{' . implode(',', array_map('intval', $sectorIds)) . '}';
        $rows = $this->db->fetchAll(
            'SELECT DISTINCT ON (m.sector_id) m.sector_id, s.character_name, s.ship_name, m.time
             FROM movement_log m JOIN ships s ON s.ship_id = m.ship_id
             WHERE m.sector_id = ANY(CAST(:ids AS INT[])) AND m.ship_id <> :me
             ORDER BY m.sector_id, m.time DESC, m.movement_id DESC',
            ['ids' => $ids, 'me' => (int)$ship['ship_id']]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['sector_id']] = ['character_name' => (string)$r['character_name'],
                'ship_name' => $r['ship_name'], 'time' => (string)$r['time']];
        }
        return $out;
    }

    /** Why devices cannot be used in a sector, or null when they can. */
    public function restricted(int $sector): ?string
    {
        if ($this->sectors->isFederation($sector)) {
            return 'in Federation space';
        }
        if ($this->sectors->isSafeStarbase($sector)) {
            return 'at a starbase';
        }
        return null;
    }

    private function linked(int $a, int $b): bool
    {
        return (bool)$this->db->fetchOne('SELECT 1 FROM links WHERE link_start = :a AND link_dest = :b', ['a' => $a, 'b' => $b]);
    }

    private function linkCount(int $sector): int
    {
        return (int)($this->db->fetchOne('SELECT COUNT(*) AS n FROM links WHERE link_start = :s', ['s' => $sector])['n'] ?? 0);
    }

    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }
}
