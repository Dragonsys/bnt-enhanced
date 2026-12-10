<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Contraband ("Void Relics"): rare, very valuable, illegal.
 *  - Traded only at black-market sectors, never at ordinary ports.
 *  - Every buy or sell action costs alignment and never earns the trading bonus.
 *  - Federation scans (starbase, FedSpace, police ships) find it by chance; shielded cargo holds hide some units.
 *    A player who is found is stopped at customs: submit (confiscation and fine), bribe, or flee (Wanted if caught out).
 *  - Lost with the ship: the killer takes what fits in their hold.
 */
class ContrabandService
{
    public function __construct(
        private Database $db,
        private AlignmentService $alignment,
        private SectorRules $sectors,
        private array $config
    ) {}

    /** npc_settings key holding the round's Smuggling switch (written when the universe is created or reset). */
    public const ROUND_KEY = 'smuggling.round_enabled';

    private ?bool $round = null;

    /**
     * Is contraband trading on? The Smuggling universe modifier decides per round; a universe built before the modifier
     * existed has no round switch and follows config contraband.enabled.
     */
    public function enabled(): bool
    {
        if ($this->round === null) {
            try {
                $row = $this->db->fetchOne('SELECT value FROM npc_settings WHERE key = :k', ['k' => self::ROUND_KEY]);
            } catch (\Throwable) {
                $row = null;
            }
            $this->round = $row === null ? (bool)($this->config['contraband']['enabled'] ?? false) : $row['value'] === 'true';
        }
        return $this->round;
    }

    /** Store the round's Smuggling switch (UniverseGenerator, at create and reset). */
    public function setRoundSwitch(bool $on): void
    {
        $this->db->getConnection()->prepare(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
        )->execute(['k' => self::ROUND_KEY, 'v' => $on ? 'true' : 'false']);
        $this->round = $on;
    }

    /** Forget the cached switch (the npc_settings row may have changed under this instance). */
    public function forget(): void
    {
        $this->round = null;
    }

    public function name(): string
    {
        return (string)($this->config['contraband']['name'] ?? 'Void Relics');
    }

    private function cfg(string $key, mixed $default = null): mixed
    {
        return $this->config['contraband'][$key] ?? $default;
    }

    /** @return array{buy: int, sell: int, stock: int} credits per unit the ship pays / receives */
    public function prices(array $sector): array
    {
        $limit = max(1, (int)$this->cfg('stock_limit', 200));
        $stock = (int)($sector['port_contraband'] ?? 0);
        $mid = (float)$this->cfg('base_price', 1000) * (1 + (float)$this->cfg('price_swing', 0.5) * (1 - min(1, $stock / $limit)));
        $spread = (float)$this->cfg('spread', 0.10);
        return ['buy' => (int)ceil($mid * (1 + $spread)), 'sell' => (int)floor($mid * (1 - $spread)), 'stock' => $stock];
    }

    /** Value used for score calculation (mid price). */
    public function unitValue(): int
    {
        return (int)$this->cfg('base_price', 1000);
    }

    /** @return array{success: bool, error?: string, code?: string, message?: string, credits_delta?: int, amount?: int, unit_price?: int} */
    public function trade(int $shipId, string $action, int $amount): array
    {
        if (!$this->enabled()) {
            return $this->fail('Nobody here trades in that', 'CONTRABAND_DISABLED');
        }
        if (!in_array($action, ['buy', 'sell'], true) || $amount <= 0) {
            return $this->fail('Invalid trade parameters', 'INVALID_TRADE');
        }
        if ($this->pendingStop($shipId)) {
            return $this->fail('Customs has stopped your ship: submit, bribe or flee first', 'CUSTOMS_STOP');
        }
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$ship) {
                throw new TradeRefused('Ship not found', 'NOT_FOUND');
            }
            $sector = $this->db->fetchOne('SELECT * FROM universe WHERE sector_id = :id FOR UPDATE', ['id' => (int)$ship['sector']]);
            if (!$sector || !$sector['is_blackmarket']) {
                throw new TradeRefused('There is no black market in this sector', 'NOT_BLACKMARKET');
            }
            $prices = $this->prices($sector);
            $limit = (int)$this->cfg('stock_limit', 200);
            if ($action === 'buy') {
                $cost = $amount * $prices['buy'];
                if ($prices['stock'] < $amount) {
                    throw new TradeRefused('The dealer does not have that many', 'PORT_STOCK');
                }
                if ((int)$ship['ship_contraband'] + $amount > (int)$this->cfg('carry_cap', 50)) {
                    throw new TradeRefused('You cannot carry more than ' . (int)$this->cfg('carry_cap', 50) . ' ' . $this->name(), 'CONTRABAND_CAP');
                }
                if (TradeService::usedHolds($ship) + $amount > TradeService::holds((int)$ship['hull'], (string)$ship['ship_type'])) {
                    throw new TradeRefused('Not enough cargo space', 'NO_CARGO_SPACE');
                }
                if ((int)$ship['credits'] < $cost) {
                    throw new TradeRefused('Not enough credits', 'INSUFFICIENT_CREDITS');
                }
                $this->db->execute('UPDATE universe SET port_contraband = port_contraband - :a WHERE sector_id = :s', ['a' => $amount, 's' => (int)$sector['sector_id']]);
                $this->db->execute('UPDATE ships SET credits = credits - :c, ship_contraband = ship_contraband + :a WHERE ship_id = :id', ['c' => $cost, 'a' => $amount, 'id' => $shipId]);
                $delta = -$cost;
                $unit = $prices['buy'];
                $message = "Bought $amount {$this->name()} for $cost credits";
            } else {
                if ((int)$ship['ship_contraband'] < $amount) {
                    throw new TradeRefused("You do not have that much {$this->name()}", 'INSUFFICIENT_CARGO');
                }
                if ($prices['stock'] + $amount > $limit) {
                    throw new TradeRefused('The dealer cannot take that many right now', 'MARKET_FULL');
                }
                $earn = $amount * $prices['sell'];
                $this->db->execute('UPDATE universe SET port_contraband = port_contraband + :a WHERE sector_id = :s', ['a' => $amount, 's' => (int)$sector['sector_id']]);
                $this->db->execute('UPDATE ships SET credits = credits + :c, ship_contraband = ship_contraband - :a,
                    seized_contraband = GREATEST(0, LEAST(seized_contraband, ship_contraband) - :a2) WHERE ship_id = :id',
                    ['c' => $earn, 'a' => $amount, 'a2' => $amount, 'id' => $shipId]);
                $delta = $earn;
                $unit = $prices['sell'];
                $message = "Sold $amount {$this->name()} for $earn credits";
            }
            // The price of dealing in contraband: a large alignment hit per action. No trading bonus is recorded.
            $this->alignment->apply($shipId, $this->alignment->rules()->delta('contraband_trade'), $action === 'buy' ? 'contraband_buy' : 'contraband_sell');
            if ($own) {
                $pdo->commit();
            }
            return ['success' => true, 'message' => $message, 'credits_delta' => $delta, 'amount' => $amount, 'unit_price' => $unit];
        } catch (TradeRefused $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return $this->fail($e->getMessage(), $e->errorCode);
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @var null|callable(int): bool rolls a scan at a percent chance; tests replace it */
    private $roller = null;

    /** Replace the scan roll (tests). The callable gets the percent chance and returns true when the scan finds cargo. */
    public function setRoller(?callable $roller): void
    {
        $this->roller = $roller;
    }

    /** Units of contraband a ship's shielded cargo holds hide. */
    public function shieldedCapacity(array $ship): int
    {
        return max(0, (int)($ship['dev_shieldedholds'] ?? 0)) * max(0, (int)$this->cfg('shielded_hold_units', 10));
    }

    /** Percent chance a scan of this kind (starbase, federation, police) finds exposed cargo on this ship. */
    public function detectionChance(string $kind, array $ship): int
    {
        $d = (array)$this->cfg('detection', []);
        $base = (int)($d[$kind] ?? ['starbase' => 90, 'federation' => 60, 'police' => 50][$kind] ?? 0);
        $chance = $base - max(0, \BNT\Models\ShipType::effectiveCloak($ship)) * (int)($d['cloak_per_level'] ?? 3);
        return max(min($base, (int)($d['min_chance'] ?? 10)), min(100, $chance));
    }

    private function roll(int $chance): bool
    {
        return $this->roller ? (bool)($this->roller)($chance) : random_int(1, 100) <= $chance;
    }

    /** A Federation Police ship (not destroyed) in the sector, other than the arriving ship, or null. */
    private function policeIn(int $sector, int $shipId): ?array
    {
        return $this->db->fetchOne(
            "SELECT s.ship_id, s.character_name FROM ships s JOIN npc_profiles p ON p.ship_id = s.ship_id
             WHERE p.faction = 'police' AND s.sector = :s AND s.ship_id <> :id AND NOT s.ship_destroyed
             ORDER BY s.ship_id LIMIT 1",
            ['s' => $sector, 'id' => $shipId]
        ) ?: null;
    }

    /**
     * Called when a ship arrives somewhere carrying contraband. A starbase inspection, a FedSpace scanner sweep or a
     * Federation Police ship in the sector scans the hold; the scan finds the cargo by chance (detection config, less
     * the ship's cloak). Units in shielded cargo holds are never found. A player whose cargo is found is stopped at
     * customs until they submit, bribe or flee (resolve()); computer players submit at once.
     * Returns what happened ('stopped', 'confiscated' or 'evaded'), or null when nobody scanned.
     */
    public function inspectArrival(array $ship): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $shipId = (int)$ship['ship_id'];
        $row = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        $carried = (int)($row['ship_contraband'] ?? 0);
        if ($carried <= 0) {
            return null;
        }
        $sector = (int)$row['sector'];
        $flags = $this->sectors->flags($sector);
        $police = null;
        if ($flags['starbase']) {
            $kind = 'starbase';
        } elseif ($flags['federation']) {
            $kind = 'federation';
        } elseif ($police = $this->policeIn($sector, $shipId)) {
            $kind = 'police';
        } else {
            return null;
        }
        // Seized evidence (from kills and wrecks) is declared, so customs ignores it; shielded holds hide the rest.
        $exposed = max(0, $carried - self::seized($row) - $this->shieldedCapacity($row));
        $who = $this->scannerName($kind, $police['character_name'] ?? null);
        if ($exposed === 0 || !$this->roll($this->detectionChance($kind, $row))) {
            return ['type' => 'evaded', 'scan' => $kind, 'units' => 0,
                'message' => "$who scanned your ship and found nothing."];
        }
        $fine = $this->fineFor($kind);
        if (!empty($row['is_npc'])) {
            // Computer players always submit.
            $fine = min((int)$row['credits'], $fine);
            $this->db->execute('UPDATE ships SET ship_contraband = ship_contraband - :u, credits = credits - :f WHERE ship_id = :id',
                ['u' => $exposed, 'f' => $fine, 'id' => $shipId]);
            return ['type' => 'confiscated', 'scan' => $kind, 'units' => $exposed, 'fine' => $fine,
                'message' => "$who confiscated $exposed {$this->name()} and fined you " . number_format($fine) . ' credits.'];
        }
        $this->stopShip($shipId, $sector, $kind, $exposed, $fine, $police);
        $kept = $carried - $exposed;
        return ['type' => 'stopped', 'scan' => $kind, 'units' => $exposed, 'fine' => $fine,
            'bribe' => $this->bribeFor((int)$row['credits']), 'flee_chance' => $this->fleeChance($row),
            'message' => "$who found $exposed {$this->name()} in your hold"
                . ($kept > 0 ? " (your shielded holds kept $kept hidden)" : '')
                . '. Customs has stopped your ship: submit, bribe or flee.'];
    }

    // ---------------------------------------------------------------- customs

    private function customs(string $key, mixed $default): mixed
    {
        return $this->config['contraband']['customs'][$key] ?? $default;
    }

    /** Fine for a scan of this kind (starbase, federation, police). */
    private function fineFor(string $kind): int
    {
        return match ($kind) {
            'starbase' => (int)$this->cfg('starbase_fine', 50000),
            'federation' => (int)$this->cfg('federation_fine', 25000),
            default => (int)$this->cfg('police_fine', 25000),
        };
    }

    /** What a bribe costs a ship with these credits: bribe_percent of them, never under bribe_min. */
    public function bribeFor(int $credits): int
    {
        return max((int)$this->customs('bribe_min', 5000), (int)ceil(max(0, $credits) * (int)$this->customs('bribe_percent', 25) / 100));
    }

    /** Percent chance of slipping away from customs: flee_base plus flee_per_engine per engine level, within flee_min..flee_max. */
    public function fleeChance(array $ship): int
    {
        $chance = (int)$this->customs('flee_base', 40) + max(0, (int)($ship['engines'] ?? 0)) * (int)$this->customs('flee_per_engine', 3);
        return max((int)$this->customs('flee_min', 10), min((int)$this->customs('flee_max', 90), $chance));
    }

    private function scannerName(string $kind, ?string $police): string
    {
        return ['starbase' => 'Federation inspectors', 'federation' => 'Federation scanners'][$kind] ?? 'The police ship ' . $police;
    }

    /** Hold the ship at customs until the player submits, bribes or flees. */
    private function stopShip(int $shipId, int $sector, string $kind, int $units, int $fine, ?array $police): void
    {
        $this->db->execute(
            "INSERT INTO customs_stops (ship_id, sector_id, scan, units, fine, police_ship_id, police_name, expires_at)
             VALUES (:id, :s, :k, :u, :f, :p, :pn, now() + make_interval(mins => :m))
             ON CONFLICT (ship_id) DO UPDATE SET sector_id = EXCLUDED.sector_id, scan = EXCLUDED.scan, units = EXCLUDED.units,
                 fine = EXCLUDED.fine, police_ship_id = EXCLUDED.police_ship_id, police_name = EXCLUDED.police_name,
                 created_at = now(), expires_at = EXCLUDED.expires_at",
            ['id' => $shipId, 's' => $sector, 'k' => $kind, 'u' => $units, 'f' => $fine,
             'p' => $police ? (int)$police['ship_id'] : null, 'pn' => $police['character_name'] ?? null,
             'm' => max(1, (int)$this->customs('decide_minutes', 15))]
        );
    }

    /**
     * The ship's open customs stop with what each choice costs, or null. A stop past its time is settled as a
     * submission first (the inspectors take the cargo and the fine), so it never blocks the ship again.
     */
    public function pendingStop(int $shipId): ?array
    {
        $row = $this->db->fetchOne('SELECT *, expires_at <= now() AS expired FROM customs_stops WHERE ship_id = :id', ['id' => $shipId]);
        if (!$row) {
            return null;
        }
        if ($row['expired']) {
            $this->resolve($shipId, 'submit');
            return null;
        }
        $ship = $this->db->fetchOne('SELECT credits, engines FROM ships WHERE ship_id = :id', ['id' => $shipId]) ?? [];
        $units = (int)$row['units'];
        $fine = (int)$row['fine'];
        return [
            'sector' => (int)$row['sector_id'], 'scan' => (string)$row['scan'], 'units' => $units, 'fine' => $fine,
            'scanner' => $this->scannerName((string)$row['scan'], $row['police_name']),
            'bribe' => $this->bribeFor((int)($ship['credits'] ?? 0)), 'flee_chance' => $this->fleeChance($ship),
            'expires_at' => (string)$row['expires_at'],
            'message' => $this->scannerName((string)$row['scan'], $row['police_name']) . " found $units {$this->name()} in your hold.",
        ];
    }

    /**
     * Answer a customs stop.
     *  - submit: the found units are confiscated and the fine taken (never more than the credits you have).
     *  - bribe: pay bribeFor(credits) and keep everything; alignment falls (contraband_bribe).
     *  - flee: fleeChance() to get away with the cargo; you are Wanted, with a Federation bounty, and alignment falls
     *    (contraband_flee) when Alignment & Bounties is on. Caught: confiscated and fined flee_fail_multiplier times over.
     */
    public function resolve(int $shipId, string $choice): array
    {
        if (!in_array($choice, ['submit', 'bribe', 'flee'], true)) {
            return $this->fail('Choose submit, bribe or flee', 'INVALID_CHOICE');
        }
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $stop = $this->db->fetchOne('SELECT * FROM customs_stops WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$stop) {
                throw new TradeRefused('Customs has not stopped your ship', 'NO_CUSTOMS_STOP');
            }
            $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            $who = $this->scannerName((string)$stop['scan'], $stop['police_name']);
            $units = min((int)$stop['units'], (int)$ship['ship_contraband']);
            $credits = (int)$ship['credits'];
            $out = ['success' => true, 'choice' => $choice, 'units' => 0, 'paid' => 0, 'escaped' => null];
            if ($choice === 'bribe') {
                $bribe = $this->bribeFor($credits);
                if ($credits < $bribe) {
                    throw new TradeRefused('You cannot afford the bribe of ' . number_format($bribe) . ' credits', 'INSUFFICIENT_CREDITS');
                }
                $this->db->execute('UPDATE ships SET credits = credits - :c WHERE ship_id = :id', ['c' => $bribe, 'id' => $shipId]);
                $this->alignment->apply($shipId, $this->alignment->rules()->delta('contraband_bribe'), 'contraband_bribe');
                $out['paid'] = $bribe;
                $out['message'] = "$who took " . number_format($bribe) . ' credits and looked the other way.';
            } elseif ($choice === 'flee' && $this->roll($this->fleeChance($ship))) {
                $this->alignment->apply($shipId, $this->alignment->rules()->delta('contraband_flee'), 'contraband_flee');
                $this->alignment->setWanted($shipId, 'fleeing customs', (int)$stop['sector_id']);
                $out['escaped'] = true;
                $out['message'] = "You slipped away from $who with your cargo."
                    . ($this->alignment->enabled() ? ' The Federation has declared you Wanted.' : '');
            } else {
                $fine = (int)$stop['fine'] * ($choice === 'flee' ? max(1, (int)$this->customs('flee_fail_multiplier', 2)) : 1);
                $fine = min($credits, $fine);
                $this->db->execute('UPDATE ships SET ship_contraband = ship_contraband - :u, credits = credits - :f WHERE ship_id = :id',
                    ['u' => $units, 'f' => $fine, 'id' => $shipId]);
                $out['units'] = $units;
                $out['paid'] = $fine;
                $out['escaped'] = $choice === 'flee' ? false : null;
                $out['message'] = ($choice === 'flee' ? "You failed to get away. " : '')
                    . "$who confiscated $units {$this->name()} and fined you " . number_format($fine) . ' credits.';
            }
            $this->db->execute('DELETE FROM customs_stops WHERE ship_id = :id', ['id' => $shipId]);
            if ($own) {
                $pdo->commit();
            }
            return $out;
        } catch (TradeRefused $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return $this->fail($e->getMessage(), $e->errorCode);
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Units of the ship's contraband held as seized evidence (taken from kills and wrecks), never more than it carries. */
    public static function seized(array $ship): int
    {
        return max(0, min((int)($ship['seized_contraband'] ?? 0), (int)($ship['ship_contraband'] ?? 0)));
    }

    /**
     * Who may use the customs drop-off: with Alignment & Bounties only Lawful and Paragon captains, otherwise anyone.
     * Returns null when allowed, or the reason.
     */
    public function dropOffRefusal(array $ship): ?string
    {
        if (!$this->alignment->enabled()) {
            return null;
        }
        $tier = $this->alignment->rules()->tier((int)($ship['alignment'] ?? 0));
        return in_array($tier, [AlignmentRules::LAWFUL, AlignmentRules::PARAGON], true)
            ? null : 'Customs only takes seized ' . $this->name() . ' from Lawful captains';
    }

    /** What the drop-off pays for $units: credits and (with Alignment & Bounties) alignment. */
    public function dropOffQuote(int $units): array
    {
        return ['units' => $units, 'credits' => $units * max(0, (int)$this->customs('dropoff_price', 500)),
            'alignment' => $this->alignment->enabled() ? $units * $this->alignment->rules()->delta('contraband_dropoff') : 0];
    }

    /**
     * Customs drop-off at a starbase: hand in seized contraband (from kills and wrecks) for dropoff_price credits a unit
     * and, with Alignment & Bounties, contraband_dropoff alignment a unit. Lawful captains only when alignment is on.
     */
    public function dropOff(int $shipId, ?int $amount = null): array
    {
        if (!$this->enabled()) {
            return $this->fail('Customs is not taking contraband this round', 'CONTRABAND_DISABLED');
        }
        if ($this->pendingStop($shipId)) {
            return $this->fail('Customs has stopped your ship: submit, bribe or flee first', 'CUSTOMS_STOP');
        }
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$ship) {
                throw new TradeRefused('Ship not found', 'NOT_FOUND');
            }
            if (!$this->sectors->isStarbase((int)$ship['sector'])) {
                throw new TradeRefused('The customs drop-off is at starbases', 'NOT_STARBASE');
            }
            if ($why = $this->dropOffRefusal($ship)) {
                throw new TradeRefused($why, 'NOT_LAWFUL');
            }
            $held = self::seized($ship);
            $units = $amount === null ? $held : $amount;
            if ($units <= 0 || $held <= 0) {
                throw new TradeRefused('You have no seized ' . $this->name() . ' to hand in', 'NOTHING_SEIZED');
            }
            if ($units > $held) {
                throw new TradeRefused("You only hold $held seized " . $this->name(), 'NOTHING_SEIZED');
            }
            $q = $this->dropOffQuote($units);
            $this->db->execute(
                'UPDATE ships SET ship_contraband = ship_contraband - :u, seized_contraband = :left, credits = credits + :c WHERE ship_id = :id',
                ['u' => $units, 'left' => $held - $units, 'c' => $q['credits'], 'id' => $shipId]
            );
            $this->alignment->apply($shipId, $q['alignment'], 'contraband_dropoff');
            if ($own) {
                $pdo->commit();
            }
            return ['success' => true] + $q + ['message' => "Customs took $units seized {$this->name()} and paid you "
                . number_format($q['credits']) . ' credits' . ($q['alignment'] ? ' (alignment +' . $q['alignment'] . ')' : '') . '.'];
        } catch (TradeRefused $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return $this->fail($e->getMessage(), $e->errorCode);
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** A ship carrying contraband was destroyed: the killer takes what fits. @return int units taken */
    public function lootOnKill(int $killerId, int $victimId): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        $victim = $this->db->fetchOne('SELECT ship_contraband FROM ships WHERE ship_id = :id', ['id' => $victimId]);
        $killer = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id', ['id' => $killerId]);
        $loot = (int)($victim['ship_contraband'] ?? 0);
        if ($loot <= 0 || !$killer) {
            return 0;
        }
        $room = min(
            (int)$this->cfg('carry_cap', 50) - (int)$killer['ship_contraband'],
            TradeService::holds((int)$killer['hull'], (string)$killer['ship_type']) - TradeService::usedHolds($killer)
        );
        $take = max(0, min($loot, $room));
        $this->db->execute('UPDATE ships SET ship_contraband = 0, seized_contraband = 0 WHERE ship_id = :id', ['id' => $victimId]);
        if ($take > 0) {
            // Held as seized evidence: customs ignores it and Lawful captains can hand it in at a starbase.
            $this->db->execute('UPDATE ships SET seized_contraband = LEAST(seized_contraband, ship_contraband) + :t2, ship_contraband = ship_contraband + :t WHERE ship_id = :id',
                ['t' => $take, 't2' => $take, 'id' => $killerId]);
        }
        return $take;
    }

    public function regenerate(): int
    {
        $limit = (int)$this->cfg('stock_limit', 200);
        return $this->db->query(
            'UPDATE universe SET port_contraband = LEAST(:lim, port_contraband + CEIL((:lim2 - port_contraband) * CAST(:rate AS NUMERIC)))
             WHERE is_blackmarket AND port_contraband < :lim3',
            ['lim' => $limit, 'lim2' => $limit, 'lim3' => $limit, 'rate' => (float)$this->cfg('regeneration_rate', 0.01)]
        )->rowCount();
    }

    /** Target number of black markets for a universe of $sectorCount sectors. */
    public function targetMarkets(int $sectorCount): int
    {
        return $sectorCount <= 0 ? 0 : max(2, (int)round((float)$this->cfg('markets_per_1000', 7) * $sectorCount / 1000));
    }

    /** Mark black-market sectors (never FedSpace or starbases). Returns how many were added. */
    public function markMarkets(?int $count = null): int
    {
        $total = (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM universe')['c'];
        $have = (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM universe WHERE is_blackmarket')['c'];
        $need = ($count ?? $this->targetMarkets($total)) - $have;
        if ($need <= 0) {
            return 0;
        }
        return $this->db->query(
            "UPDATE universe SET is_blackmarket = TRUE, port_contraband = :stock,
                    port_type = CASE WHEN port_type = 'none' THEN 'special' ELSE port_type END
             WHERE sector_id IN (
                SELECT u.sector_id FROM universe u LEFT JOIN zones z ON z.zone_id = u.zone_id
                WHERE NOT u.is_blackmarket AND NOT u.is_starbase AND NOT COALESCE(z.is_federation, FALSE)
                ORDER BY RANDOM() LIMIT :n)",
            ['stock' => intdiv((int)$this->cfg('stock_limit', 200), 2), 'n' => $need]
        )->rowCount();
    }

    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }
}
