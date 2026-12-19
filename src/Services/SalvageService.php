<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Upgrade;

/**
 * Salvage, under Sudden Death / Ironman or the Wreck Fields modifier (issue #77). Wreck Fields drops a share of the
 * cargo and parts only: the destroyed captain keeps their credits, as in any normal round. Under Ironman:
 * When a ship is destroyed under Ironman (players and NPCs alike), a share of
 * it (salvage_percent) drops in the sector where it died: that share of its cargo and credits, plus that share of what
 * its component upgrades and devices cost, paid out as credits. The ship that destroyed it (or the owner of the
 * defences or planet that did) has the first claim for salvage_claim_minutes; after that anyone in the sector may scoop
 * it. Unclaimed salvage disappears after salvage_hours. Scooping costs one turn and takes what fits in the free holds
 * (contraband up to its carry cap); credits always fit, and whatever is left stays for the next ship.
 */
class SalvageService
{
    /** Cargo columns on ships => column on salvage, in the order they are scooped into free holds. */
    public const CARGO = ['ship_ore' => 'ore', 'ship_organics' => 'organics', 'ship_goods' => 'goods',
        'ship_energy' => 'energy', 'ship_colonists' => 'colonists'];

    public function __construct(
        private Database $db,
        private UniverseModifiers $modifiers,
        private array $config
    ) {}

    /**
     * The round's salvage settings, else null. Ironman's own settings win (its wrecks hold credits too); otherwise
     * Wreck Fields' (cargo and parts only, 'credits' false).
     */
    public function settings(): ?array
    {
        $ironman = $this->modifiers->ironman();
        if ($ironman !== null) {
            $d = $this->config['modifiers']['ironman'] ?? [];
            return [
                'percent' => (int)($ironman['salvage_percent'] ?? ($d['salvage_percent'] ?? 35)),
                'claim_minutes' => (int)($ironman['salvage_claim_minutes'] ?? ($d['salvage_claim_minutes'] ?? 30)),
                'hours' => (int)($ironman['salvage_hours'] ?? ($d['salvage_hours'] ?? 48)),
                'credits' => true,
            ];
        }
        $wrecks = $this->modifiers->wreckFields();
        if ($wrecks === null) {
            return null;
        }
        $d = $this->config['modifiers']['wreck_fields'] ?? [];
        return [
            'percent' => (int)($wrecks['percent'] ?? ($d['percent'] ?? 35)),
            'claim_minutes' => (int)($wrecks['claim_minutes'] ?? ($d['claim_minutes'] ?? 30)),
            'hours' => (int)($wrecks['hours'] ?? ($d['hours'] ?? 48)),
            'credits' => false,
        ];
    }

    /**
     * The name debris is stored under in salvage.from_name. Debris is a field nobody's wreck made: cargo a captain
     * jettisoned (issue #264), and later random space debris (issue #151). It has no first claim: anyone may scoop it.
     */
    public const DEBRIS = 'Jettisoned cargo';

    /** Hours debris lasts: the round's wreck lifetime when it has one (Ironman, Wreck Fields), else the Wreck Fields default. */
    public function debrisHours(): int
    {
        $hours = $this->settings()['hours'] ?? ($this->config['modifiers']['wreck_fields']['hours'] ?? 48);
        return max(1, (int)$hours);
    }

    /**
     * Leave cargo in a sector as debris any ship can scoop. Adds to the debris already drifting there (and renews its
     * lifetime) or starts a new field. $cargo maps ore, organics, goods, energy and colonists to amounts. Returns the
     * salvage id, or null when there was nothing to leave. Call inside the caller's transaction when it has one.
     */
    public function addDebris(int $sectorId, array $cargo): ?int
    {
        $add = [];
        foreach (self::CARGO as $key) {
            $add[$key] = max(0, (int)($cargo[$key] ?? 0));
        }
        if (array_sum($add) === 0) {
            return null;
        }
        $hours = $this->debrisHours();
        $field = $this->db->fetchOne(
            'SELECT salvage_id FROM salvage WHERE sector_id = :s AND from_name = :n AND claim_ship_id IS NULL AND expires_at > now()
             ORDER BY salvage_id LIMIT 1 FOR UPDATE',
            ['s' => $sectorId, 'n' => self::DEBRIS]
        );
        if ($field) {
            $this->db->execute(
                'UPDATE salvage SET ore = ore + :ore, organics = organics + :org, goods = goods + :goods, energy = energy + :en,
                    colonists = colonists + :col, expires_at = now() + make_interval(hours => CAST(:hours AS INT))
                 WHERE salvage_id = :id',
                ['ore' => $add['ore'], 'org' => $add['organics'], 'goods' => $add['goods'], 'en' => $add['energy'],
                 'col' => $add['colonists'], 'hours' => $hours, 'id' => (int)$field['salvage_id']]
            );
            return (int)$field['salvage_id'];
        }
        $this->db->execute(
            'INSERT INTO salvage (sector_id, from_ship_id, from_name, claim_ship_id, claim_until, expires_at,
                credits, ore, organics, goods, energy, colonists, contraband)
             VALUES (:s, NULL, :n, NULL, now(), now() + make_interval(hours => CAST(:hours AS INT)), 0, :ore, :org, :goods, :en, :col, 0)',
            ['s' => $sectorId, 'n' => self::DEBRIS, 'hours' => $hours, 'ore' => $add['ore'], 'org' => $add['organics'],
             'goods' => $add['goods'], 'en' => $add['energy'], 'col' => $add['colonists']]
        );
        return (int)$this->db->lastInsertId();
    }

    /** What a ship's component upgrades and devices cost, at base prices. */
    public function techValue(array $ship): int
    {
        $value = 0;
        foreach (array_keys(Upgrade::getComponents()) as $component) {
            for ($level = 0; $level < (int)($ship[$component] ?? 0); $level++) {
                $value += Upgrade::calculateUpgradeCost($level, $this->config);
            }
        }
        foreach (DeviceService::DEVICES as $d) {
            $have = $ship[$d['column']] ?? 0;
            $count = $d['kind'] === 'flag' ? (!empty($have) && $have !== 'f' ? 1 : 0) : (int)$have;
            $value += $count * (int)($this->config['starbase'][$d['price']] ?? $d['default_price']);
        }
        return $value;
    }

    /**
     * Drop salvage for a ship that was just destroyed (Combat's on-destroyed hook). The share dropped is taken from the
     * wreck's cargo (and its credits under Ironman). Returns the new salvage id, or null (no salvage this round, 0%, or
     * nothing worth dropping).
     */
    public function drop(int $shipId, ?int $killerId = null): ?int
    {
        $s = $this->settings();
        if ($s === null || $s['percent'] <= 0) {
            return null;
        }
        $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        if (!$ship) {
            return null;
        }
        $pct = min(100, $s['percent']) / 100;
        $cash = $s['credits'] ? (int)floor(max(0, (int)$ship['credits']) * $pct) : 0;   // Wreck Fields: the captain keeps their credits
        $row = ['credits' => $cash + (int)floor($this->techValue($ship) * $pct)];
        foreach (self::CARGO as $col => $key) {
            $row[$key] = (int)floor(max(0, (int)$ship[$col]) * $pct);
        }
        $row['contraband'] = (int)floor(max(0, (int)($ship['ship_contraband'] ?? 0)) * $pct);
        if (array_sum($row) === 0) {
            return null;
        }
        $this->db->execute(
            'UPDATE ships SET credits = credits - :cr, ship_ore = ship_ore - :ore, ship_organics = ship_organics - :org,
                ship_goods = ship_goods - :goods, ship_energy = ship_energy - :en, ship_colonists = ship_colonists - :col,
                ship_contraband = ship_contraband - :cb
             WHERE ship_id = :id',
            ['cr' => $cash, 'ore' => $row['ore'], 'org' => $row['organics'],
             'goods' => $row['goods'], 'en' => $row['energy'], 'col' => $row['colonists'], 'cb' => $row['contraband'], 'id' => $shipId]
        );
        $killer = ($killerId !== null && $killerId > 0 && $killerId !== $shipId) ? $killerId : null;
        $this->db->execute(
            'INSERT INTO salvage (sector_id, from_ship_id, from_name, claim_ship_id, claim_until, expires_at,
                credits, ore, organics, goods, energy, colonists, contraband)
             VALUES (:sector, :from, :name, :killer, now() + make_interval(mins => CAST(:mins AS INT)),
                now() + make_interval(hours => CAST(:hours AS INT)), :cr, :ore, :org, :goods, :en, :col, :cb)',
            ['sector' => (int)$ship['sector'], 'from' => $shipId, 'name' => (string)$ship['character_name'], 'killer' => $killer,
             'mins' => $killer === null ? 0 : $s['claim_minutes'], 'hours' => max(1, $s['hours']),
             'cr' => $row['credits'], 'ore' => $row['ore'], 'org' => $row['organics'], 'goods' => $row['goods'],
             'en' => $row['energy'], 'col' => $row['colonists'], 'cb' => $row['contraband']]
        );
        return (int)$this->db->lastInsertId();
    }

    /**
     * Salvage in a sector that has not expired, each with 'can_claim' for $shipId and 'claim_name' (who has first claim).
     * @return list<array>
     */
    public function inSector(int $sectorId, int $shipId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT sv.*, k.character_name AS claim_name,
                CASE WHEN sv.claim_ship_id IS NULL OR sv.claim_ship_id = :me OR sv.claim_until <= now() THEN 1 ELSE 0 END AS can_claim
             FROM salvage sv LEFT JOIN ships k ON k.ship_id = sv.claim_ship_id
             WHERE sv.sector_id = :s AND sv.expires_at > now() ORDER BY sv.salvage_id',
            ['s' => $sectorId, 'me' => $shipId]
        );
        foreach ($rows as &$r) {
            $r['can_claim'] = (int)$r['can_claim'] === 1;
        }
        return $rows;
    }

    /** One line for a salvage row, e.g. "120,000 credits, 40 ore, 12 goods". */
    public static function describe(array $row, string $contrabandName = 'contraband'): string
    {
        $parts = [];
        if ((int)$row['credits'] > 0) {
            $parts[] = number_format((int)$row['credits']) . ' credits';
        }
        foreach (self::CARGO as $key) {
            if ((int)$row[$key] > 0) {
                $parts[] = number_format((int)$row[$key]) . " $key";
            }
        }
        if ((int)$row['contraband'] > 0) {
            $parts[] = number_format((int)$row['contraband']) . " $contrabandName";
        }
        return $parts ? implode(', ', $parts) : 'nothing';
    }

    /**
     * Scoop salvage: one turn; credits in full, cargo as far as free holds allow, contraband up to the carry cap.
     * @return array{success: bool, message?: string, scooped?: array, left?: bool, error?: string, code?: string}
     */
    public function claim(array $ship, int $salvageId): array
    {
        $shipId = (int)$ship['ship_id'];
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $sv = $this->db->fetchOne('SELECT * FROM salvage WHERE salvage_id = :id AND expires_at > now() FOR UPDATE', ['id' => $salvageId]);
            $me = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            $refuse = null;
            if (!$sv) {
                $refuse = ['There is no salvage like that here', 'SALVAGE_NOT_FOUND'];
            } elseif (!$me || (!empty($me['ship_destroyed']) && $me['ship_destroyed'] !== 'f')) {
                $refuse = ['Your ship is destroyed', 'SHIP_DESTROYED'];
            } elseif ((int)$sv['sector_id'] !== (int)$me['sector']) {
                $refuse = ['That salvage is in another sector', 'WRONG_SECTOR'];
            } elseif ($sv['claim_ship_id'] !== null && (int)$sv['claim_ship_id'] !== $shipId
                && $this->db->fetchOne('SELECT 1 AS x FROM salvage WHERE salvage_id = :id AND claim_until > now()', ['id' => $salvageId])) {
                $refuse = ['The ship that made this wreck has the first claim until ' . substr((string)$sv['claim_until'], 0, 16), 'SALVAGE_CLAIMED'];
            } elseif ((int)$me['turns'] < 1) {
                $refuse = ['Not enough turns', 'INSUFFICIENT_TURNS'];
            }
            if ($refuse !== null) {
                if ($own) {
                    $pdo->rollBack();
                }
                return ['success' => false, 'error' => $refuse[0], 'code' => $refuse[1]];
            }

            $free = max(0, TradeService::holds((int)$me['hull'], (string)$me['ship_type']) - TradeService::usedHolds($me));
            $take = ['credits' => (int)$sv['credits']];
            foreach (self::CARGO as $key) {
                $take[$key] = min((int)$sv[$key], $free);
                $free -= $take[$key];
            }
            $cap = (int)($this->config['contraband']['carry_cap'] ?? 50);
            $take['contraband'] = min((int)$sv['contraband'], $free, max(0, $cap - (int)($me['ship_contraband'] ?? 0)));

            $this->db->execute(
                'UPDATE ships SET turns = turns - 1, turns_used = turns_used + 1, credits = credits + :cr,
                    ship_ore = ship_ore + :ore, ship_organics = ship_organics + :org, ship_goods = ship_goods + :goods,
                    ship_energy = ship_energy + :en, ship_colonists = ship_colonists + :col, ship_contraband = ship_contraband + :cb,
                    seized_contraband = LEAST(seized_contraband, ship_contraband) + :cb2
                 WHERE ship_id = :id',
                ['cr' => $take['credits'], 'ore' => $take['ore'], 'org' => $take['organics'], 'goods' => $take['goods'],
                 'en' => $take['energy'], 'col' => $take['colonists'], 'cb' => $take['contraband'], 'cb2' => $take['contraband'], 'id' => $shipId]
            );
            $left = false;
            foreach ($take as $key => $n) {
                if ((int)$sv[$key] - $n > 0) {
                    $left = true;
                }
            }
            if ($left) {
                $this->db->execute(
                    'UPDATE salvage SET credits = credits - :cr, ore = ore - :ore, organics = organics - :org, goods = goods - :goods,
                        energy = energy - :en, colonists = colonists - :col, contraband = contraband - :cb WHERE salvage_id = :id',
                    ['cr' => $take['credits'], 'ore' => $take['ore'], 'org' => $take['organics'], 'goods' => $take['goods'],
                     'en' => $take['energy'], 'col' => $take['colonists'], 'cb' => $take['contraband'], 'id' => $salvageId]
                );
            } else {
                $this->db->execute('DELETE FROM salvage WHERE salvage_id = :id', ['id' => $salvageId]);
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $name = (string)($this->config['contraband']['name'] ?? 'Void Relics');
        $source = $sv['from_name'] === self::DEBRIS ? 'the jettisoned cargo' : 'the wreck of ' . $sv['from_name'];
        $message = 'You scooped ' . self::describe($take, $name) . ' from ' . $source . '.'
            . ($left ? ' The rest did not fit in your holds and is still here.' : '');
        return ['success' => true, 'message' => $message, 'scooped' => $take, 'left' => $left];
    }

    /** Delete expired salvage (scheduler, with fighter degradation). Returns how many wrecks were removed. */
    public function clearExpired(): int
    {
        $n = (int)($this->db->fetchOne('SELECT COUNT(*) AS n FROM salvage WHERE expires_at <= now()')['n'] ?? 0);
        if ($n > 0) {
            $this->db->execute('DELETE FROM salvage WHERE expires_at <= now()');
        }
        return $n;
    }
}
