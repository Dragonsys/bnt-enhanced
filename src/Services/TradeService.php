<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;
use BNT\Models\ShipCapacity;
use BNT\Models\ShipType;
use BNT\Models\Skill;
use BNT\Models\Universe;
use BNT\Models\Upgrade;

/**
 * Port trading, starbase equipment and upgrades. Shared by the web
 * controllers, the REST API and scripted NPCs so every rule lives in one place.
 */
class TradeService
{
    public const COMMODITIES = ['ore', 'organics', 'goods', 'energy'];

    /** A single trade earns one skill point for every this many credits it is worth. */
    public const TRADE_CREDITS_PER_SKILL_POINT = 50000;

    /** An upgrade earns one skill point each time a component reaches a multiple of this level. */
    public const UPGRADE_LEVELS_PER_SKILL_POINT = 5;

    public function __construct(
        private Database $db,
        private Ship $shipModel,
        private Universe $universe,
        private Skill $skills,
        private AlignmentService $alignment,
        private SectorRules $sectors,
        private array $config,
        private ?ContrabandService $contraband = null
    ) {}

    private ?EventService $events = null;
    private ?KnownPorts $known = null;

    /** Per-ship price snapshots (issue #88). */
    public function setKnownPorts(KnownPorts $known): void
    {
        $this->known = $known;
    }

    public function knownPorts(): ?KnownPorts
    {
        return $this->known;
    }

    /**
     * Save the prices and stock this ship sees at the port in $sectorId, as the port shows them to it (its trading
     * bonus and the starbase's alignment price included). Called when it docks and after each trade.
     */
    public function snapshotPort(array $ship, int $sectorId): void
    {
        $prices = $this->portPricesFor($ship, $sectorId);
        if ($prices === null) {
            return;
        }
        if ($this->known === null) {
            $this->recordKnownPort((int)$ship['ship_id'], $sectorId);
            return;
        }
        $this->known->record((int)$ship['ship_id'], $sectorId, $prices);
    }

    /**
     * The port's prices in $sectorId right now, as it shows them to this ship (trading bonus and starbase alignment
     * price included), or null when there is no trading port there.
     */
    public function portPricesFor(array $ship, int $sectorId): ?array
    {
        $sector = $this->db->fetchOne('SELECT * FROM universe WHERE sector_id = :s', ['s' => $sectorId]);
        if (!$sector || in_array((string)$sector['port_type'], ['none', 'special'], true)) {
            return null;
        }
        $prices = $this->prices($sector, $this->bonusFor($ship));
        foreach ($prices as $c => $pr) {
            if ($pr['buy'] > 0) {
                $prices[$c]['buy'] = $this->adjustPurchase($pr['buy'], $ship);
            }
        }
        return $prices;
    }

    /**
     * This ship's known ports, with the port in its own sector showing live prices instead of the saved ones
     * ('live' => true): the Known Ports page and the API use it.
     */
    public function knownPortsLive(array $ship): array
    {
        $rows = $this->known?->forShip((int)$ship['ship_id']) ?? [];
        $here = (int)$ship['sector'];
        foreach ($rows as $i => $k) {
            $rows[$i]['live'] = false;
            if ($k['sector_id'] === $here && ($live = $this->portPricesFor($ship, $here)) !== null) {
                $snap = [];
                foreach ($live as $c => $pr) {
                    $snap[$c] = ['buy' => (int)$pr['buy'], 'sell' => (int)$pr['sell'], 'stock' => (int)$pr['stock']];
                }
                $rows[$i] = ['prices' => $snap, 'stale' => false, 'live' => true] + $rows[$i];
            }
        }
        return $rows;
    }

    private ?PlayerCounters $counters = null;

    /** Count trades and credits traded for the goal missions (issue #268). */
    public function setCounters(PlayerCounters $counters): void
    {
        $this->counters = $counters;
    }

    /** Server-wide events (a trade boom raises what ports pay). */
    public function setEvents(EventService $events): void
    {
        $this->events = $events;
    }

    // ------------------------------------------------------------ port maths

    /** Port type of the Super-Port at the centre of a Concentric Rings universe: sells everything, buys nothing. */
    public const SUPER_PORT = 'super';

    public static function portSells(string $portType): array
    {
        return match ($portType) {
            'ore', 'organics', 'goods', 'energy' => [$portType],
            self::SUPER_PORT => self::COMMODITIES,
            default => [],
        };
    }

    public static function portBuys(string $portType): array
    {
        return match ($portType) {
            'ore' => ['organics', 'goods', 'energy'],
            'organics' => ['ore', 'goods', 'energy'],
            'goods' => ['ore', 'organics', 'energy'],
            'energy' => ['ore', 'organics', 'goods'],
            default => [],
        };
    }

    /** Units this port can still trade this round (Scarcity), or null when it has no limit. */
    public static function quotaLeft(array $sector): ?int
    {
        $quota = $sector['trade_quota'] ?? null;
        return $quota === null ? null : max(0, (int)$quota - (int)($sector['trade_used'] ?? 0));
    }

    /** The refusal for a trade of $amount units at a port with $left units of its limit left. */
    public static function quotaRefusal(int $left): string
    {
        return $left === 0 ? 'This port has reached its trade limit for this round'
            : sprintf('This port can trade only %s more units this round', number_format($left));
    }

    public static function holds(int $hullLevel, string $shipType): int
    {
        return ShipType::getCargoCapacity($shipType, (int)round(pow(1.5, $hullLevel) * 100));
    }

    public static function usedHolds(array $ship): int
    {
        return (int)$ship['ship_ore'] + (int)$ship['ship_organics'] + (int)$ship['ship_goods']
            + (int)$ship['ship_energy'] + (int)$ship['ship_colonists'] + (int)($ship['ship_contraband'] ?? 0);
    }

    /**
     * Port prices for a sector row. Prices are per unit; 'buy' is what the ship pays,
     * 'sell' is what the ship receives. $tradingBonus is a percentage from the trading skill.
     */
    public function prices(array $sector, float $tradingBonus = 0.0): array
    {
        $portType = $sector['port_type'];
        $canSell = self::portSells($portType);
        $canBuy = self::portBuys($portType);
        $sellBonus = $this->events ? max(0.0, $this->events->modifier('sell_bonus_pct', 0.0)) : 0.0;
        $prices = [];
        foreach (self::COMMODITIES as $commodity) {
            $cfg = $this->config['trading'][$commodity];
            $stock = (int)$sector["port_$commodity"];
            $demand = max(0.0, ($cfg['limit'] - $stock) / $cfg['limit']);
            $base = $cfg['price'] + $cfg['delta'] * $demand;

            $buy = 0;
            if (in_array($commodity, $canSell, true)) {
                $buy = (int)$base;
                if ($tradingBonus > 0) {
                    $buy = (int)($buy * (1.0 - $tradingBonus / 100));
                }
                $buy = max(1, $buy);
            }
            $sell = 0;
            if (in_array($commodity, $canBuy, true)) {
                $sell = (int)$base;
                if ($tradingBonus > 0) {
                    $sell = (int)($sell * (1.0 + $tradingBonus / 100));
                }
                if ($sellBonus > 0) {
                    $sell = (int)($sell * (1.0 + $sellBonus / 100));
                }
                $sell = max(1, $sell);
            }
            $prices[$commodity] = [
                'buy' => $buy, 'sell' => $sell, 'stock' => $stock,
                'canBuy' => in_array($commodity, $canBuy, true),
                'canSell' => in_array($commodity, $canSell, true),
            ];
        }
        return $prices;
    }

    /** Port price bonus (percentage) for a ship row: trading skill plus a teammate's Leadership in the same sector. */
    public function bonusFor(array $ship): float
    {
        return $this->skills->tradeBonusFor($ship);
    }

    /** Price a ship pays at this location (starbase alignment modifiers apply only at starbases). */
    public function adjustPurchase(int $cost, array $ship): int
    {
        if (!$this->alignment->enabled() || !$this->sectors->isStarbase((int)$ship['sector'])) {
            return $cost;
        }
        return (int)ceil($cost * $this->alignment->rules()->starbasePriceFactor((int)$ship['alignment']));
    }

    /** Null if the ship may use starbase services here, otherwise the refusal message. */
    public function starbaseRefusal(array $ship): ?string
    {
        if ($this->alignment->enabled() && $this->sectors->isStarbase((int)$ship['sector'])
            && $this->alignment->rules()->refusedAtStarbase((int)$ship['alignment'])) {
            return 'The starbase refuses to serve Pirates.';
        }
        return null;
    }

    // ------------------------------------------------------------ trading

    /**
     * Buy or sell at the port in the ship's current sector.
     *
     * @return array{success: bool, error?: string, code?: string, message?: string, credits_delta?: int, amount?: int, unit_price?: int}
     */
    public function trade(int $shipId, string $commodity, string $action, int $amount): array
    {
        if ($commodity === 'contraband' && $this->contraband !== null) {
            return $this->contraband->trade($shipId, $action, $amount);
        }
        if (!in_array($action, ['buy', 'sell'], true) || !in_array($commodity, self::COMMODITIES, true) || $amount <= 0) {
            return $this->fail('Invalid trade parameters', 'INVALID_TRADE');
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
            $isStarbase = $sector && ($sector['is_starbase'] ?? false);
            if (!$sector || ($sector['port_type'] === 'none' && !$isStarbase)) {
                throw new TradeRefused('No port in this sector', 'NO_PORT');
            }
            if ($refusal = $this->starbaseRefusal($ship)) {
                throw new TradeRefused($refusal, 'SERVICE_REFUSED');
            }
            $portType = $sector['port_type'];
            $quotaLeft = self::quotaLeft($sector);
            if ($quotaLeft !== null && $amount > $quotaLeft) {
                throw new TradeRefused(self::quotaRefusal($quotaLeft), 'PORT_QUOTA');
            }
            if ($action === 'buy' && !in_array($commodity, self::portSells($portType), true)) {
                throw new TradeRefused(ucfirst($portType) . ' ports do not sell ' . $commodity, 'PORT_WONT_SELL');
            }
            if ($action === 'sell' && !in_array($commodity, self::portBuys($portType), true)) {
                throw new TradeRefused(ucfirst($portType) . ' ports do not buy ' . $commodity
                    . ' (they only buy ' . implode(' and ', self::portBuys($portType)) . ')', 'PORT_WONT_BUY');
            }
            $prices = $this->prices($sector, $this->bonusFor($ship));
            $portCol = "port_$commodity";
            $shipCol = "ship_$commodity";

            if ($action === 'buy') {
                // Alignment price modifiers apply to the whole bill so small unit prices don't round them away.
                $cost = $this->adjustPurchase($amount * $prices[$commodity]['buy'], $ship);
                $unit = round($cost / $amount, 2);
                if ((int)$sector[$portCol] < $amount) {
                    throw new TradeRefused("Port does not have enough $commodity", 'PORT_STOCK');
                }
                if ((int)$ship['credits'] < $cost) {
                    throw new TradeRefused('Not enough credits', 'INSUFFICIENT_CREDITS');
                }
                $max = self::holds((int)$ship['hull'], (string)$ship['ship_type']);
                if (self::usedHolds($ship) + $amount > $max) {
                    throw new TradeRefused('Not enough cargo space', 'NO_CARGO_SPACE');
                }
                $this->db->execute("UPDATE universe SET $portCol = $portCol - :a WHERE sector_id = :s", ['a' => $amount, 's' => (int)$sector['sector_id']]);
                $this->db->execute("UPDATE ships SET credits = credits - :c, $shipCol = $shipCol + :a WHERE ship_id = :id",
                    ['c' => $cost, 'a' => $amount, 'id' => $shipId]);
                $delta = -$cost;
                $message = "Bought $amount $commodity for $cost credits";
            } else {
                $unit = $prices[$commodity]['sell'];
                if ((int)$ship[$shipCol] < $amount) {
                    throw new TradeRefused("You do not have enough $commodity", 'INSUFFICIENT_CARGO');
                }
                $earn = $amount * $unit;
                // A port never holds more than its limit; anything beyond it is processed on the spot (and still paid for).
                $this->db->execute("UPDATE universe SET $portCol = LEAST(:lim, $portCol + :a) WHERE sector_id = :s",
                    ['lim' => (int)$this->config['trading'][$commodity]['limit'], 'a' => $amount, 's' => (int)$sector['sector_id']]);
                $this->db->execute("UPDATE ships SET credits = credits + :c, $shipCol = $shipCol - :a WHERE ship_id = :id",
                    ['c' => $earn, 'a' => $amount, 'id' => $shipId]);
                $delta = $earn;
                $message = "Sold $amount $commodity for $earn credits";
            }
            if ($quotaLeft !== null) {
                $this->db->execute('UPDATE universe SET trade_used = trade_used + :a WHERE sector_id = :s',
                    ['a' => $amount, 's' => (int)$sector['sector_id']]);
            }
            $traded = abs($delta);
            $this->db->execute('UPDATE ships SET trade_volume = trade_volume + :t WHERE ship_id = :id', ['t' => $traded, 'id' => $shipId]);
            $points = (int)floor($traded / self::TRADE_CREDITS_PER_SKILL_POINT);
            if ($points > 0) {
                $this->skills->awardSkillPoints($shipId, $points);
            }
            $this->alignment->recordTrade($shipId, $traded);
            if ($this->counters !== null) {
                $this->counters->increment($shipId, PlayerCounters::CREDITS_TRADED, (int)$traded);
                if ($traded >= max(1, (int)($this->config['missions']['trader_min_value'] ?? PlayerCounters::MIN_TRADE_VALUE))) {
                    $this->counters->increment($shipId, PlayerCounters::TRADES);
                }
            }
            $this->snapshotPort($ship, (int)$sector['sector_id']);   // the prices after this trade (issue #88)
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

    /** Remember that a ship has seen a port (used by find_trade). */
    public function recordKnownPort(int $shipId, int $sectorId, ?string $portType = null): void
    {
        if ($portType === null) {
            $row = $this->db->fetchOne('SELECT port_type FROM universe WHERE sector_id = :s', ['s' => $sectorId]);
            $portType = $row['port_type'] ?? 'none';
        }
        if ($portType === 'none' || $portType === 'special') {
            return;
        }
        $this->db->execute(
            'INSERT INTO ship_known_ports (ship_id, sector_id, seen_at) VALUES (:ship, :sec, now())
             ON CONFLICT (ship_id, sector_id) DO UPDATE SET seen_at = now()',
            ['ship' => $shipId, 'sec' => $sectorId]
        );
    }

    // ------------------------------------------------------------ starbase

    /**
     * What this ship pays for upgrade levels: [engineering discount in percent, starbase alignment price factor].
     * The Upgrades page shows prices with the same terms the purchase uses.
     * @return array{0: float, 1: float}
     */
    public function upgradePriceTerms(array $ship, bool $atStarbase = true): array
    {
        $skills = $this->skills->getSkills((int)$ship['ship_id']);
        $discount = (float)$this->skills->getEngineeringDiscount($skills['engineering']);
        $factor = ($atStarbase || $this->sectors->isStarbase((int)$ship['sector'])) && $this->alignment->enabled()
            ? $this->alignment->rules()->starbasePriceFactor((int)$ship['alignment'])
            : 1.0;
        return [$discount, (float)$factor];
    }

    /** Upgrades, fighters, devices and the like are only sold at a starbase. */
    public function isAtStarbase(array $ship): bool
    {
        return $this->sectors->isStarbase((int)$ship['sector']);
    }

    /**
     * Buy one or more upgrade levels of a component (all or nothing), at a starbase, with the engineering discount and the
     * starbase's alignment prices. Used by the Upgrades page and the API.
     */
    public function buyUpgrade(array $ship, string $component, bool $requireStarbase = true, int $levels = 1): array
    {
        if ($requireStarbase && !$this->sectors->isStarbase((int)$ship['sector'])) {
            return $this->fail('Upgrades can only be purchased at a starbase', 'NOT_STARBASE');
        }
        if ($refusal = $this->starbaseRefusal($ship)) {
            return $this->fail($refusal, 'SERVICE_REFUSED');
        }
        if (!Upgrade::isValidComponent($component)) {
            return $this->fail('Invalid component', 'INVALID_COMPONENT');
        }
        [$discount, $factor] = $this->upgradePriceTerms($ship, $requireStarbase);
        $upgrade = new Upgrade($this->db);
        $result = $upgrade->upgradeComponent((int)$ship['ship_id'], $component, $this->config, $discount, $factor, $levels);
        if (!$result['success']) {
            return $this->fail($result['error'] ?? 'Upgrade failed', $result['code'] ?? 'UPGRADE_FAILED') + ['details' => $result];
        }
        // One skill point for every fifth level reached (UPGRADE_LEVELS_PER_SKILL_POINT), however many levels one order buys.
        $points = intdiv((int)$result['new_level'], self::UPGRADE_LEVELS_PER_SKILL_POINT)
            - intdiv((int)$result['old_level'], self::UPGRADE_LEVELS_PER_SKILL_POINT);
        if ($points > 0) {
            $this->skills->awardSkillPoints((int)$ship['ship_id'], $points);
        }
        return ['success' => true, 'message' => sprintf('%s upgraded from level %d to %d for %s credits',
            $result['component'], $result['old_level'], $result['new_level'], number_format($result['cost'])), 'result' => $result];
    }

    /** Refit settings: [base price, price per total ship level, hours between refits]. */
    public function refitTerms(): array
    {
        $s = $this->config['starbase'] ?? [];
        return [max(0, (int)($s['refit_price'] ?? 100000)), max(0, (int)($s['refit_price_per_level'] ?? 10000)),
            max(0, (int)($s['refit_cooldown_hours'] ?? 24))];
    }

    /** What a refit to another ship type costs this ship here: the base price plus the per-level price, at the starbase's alignment prices. */
    public function refitCost(array $ship): int
    {
        [$base, $perLevel] = $this->refitTerms();
        return $this->adjustPurchase($base + $perLevel * Upgrade::calculateShipLevel($ship), $ship);
    }

    /** When the ship may refit again (Y-m-d H:i:s), or null when it may now. */
    public function refitReadyAt(array $ship): ?string
    {
        [, , $hours] = $this->refitTerms();
        if ($hours === 0 || empty($ship['refit_at'])) {
            return null;
        }
        $row = $this->db->fetchOne(
            "SELECT to_char(CAST(:at AS TIMESTAMP) + make_interval(hours => :h), 'YYYY-MM-DD HH24:MI:SS') AS ready,
                    CAST(:at2 AS TIMESTAMP) + make_interval(hours => :h2) > now() AS waiting",
            ['at' => $ship['refit_at'], 'h' => $hours, 'at2' => $ship['refit_at'], 'h2' => $hours]
        );
        return $row && $row['waiting'] ? (string)$row['ready'] : null;
    }

    /**
     * The other ship types this ship could be refitted as, with what each changes, its price, and why it cannot be
     * bought right now (null when it can). Used by the Upgrades page and GET /api/v1/game/refit.
     */
    public function refitOptions(array $ship): array
    {
        $current = (string)($ship['ship_type'] ?? ShipType::BALANCED);
        $atStarbase = $this->isAtStarbase($ship);
        $refused = $atStarbase ? $this->starbaseRefusal($ship) : null;
        $readyAt = $this->refitReadyAt($ship);
        $cost = $this->refitCost($ship);
        $used = self::usedHolds($ship);
        $options = [];
        foreach (ShipType::TYPES as $type) {
            if ($type === $current) {
                continue;
            }
            $info = ShipType::getInfo($type);
            $trim = ShipClassCaps::plan($ship, $type, $this->config);
            $holds = self::holds((int)($trim['levels']['hull']['to'] ?? $ship['hull']), $type);
            $options[$type] = [
                'type' => $type, 'name' => $info['name'], 'description' => $info['description'], 'icon' => $info['icon'],
                'cargo_multiplier' => $info['cargo_multiplier'], 'turn_cost_multiplier' => $info['turn_cost_multiplier'],
                'combat_multiplier' => $info['combat_multiplier'], 'defense_multiplier' => $info['defense_multiplier'],
                'cloak_bonus' => (int)($info['cloak_bonus'] ?? 0), 'sensor_bonus' => (int)($info['sensor_bonus'] ?? 0),
                'caps' => ShipType::caps($type, $this->config), 'trim' => $trim,
                'holds' => $holds, 'cost' => $cost,
                'blocked' => ($this->refitBlocked($ship, $type, $cost, $used, $holds, $atStarbase, $refused, $readyAt)
                    ?? self::refitOverflow($ship, $type, $trim))[0] ?? null,
            ];
        }
        return ['current' => $current, 'current_name' => ShipType::getInfo($current)['name'],
            'current_holds' => self::holds((int)$ship['hull'], $current), 'used_holds' => $used,
            'at_starbase' => $atStarbase, 'cost' => $cost, 'ready_at' => $readyAt, 'options' => $options];
    }

    /** Why this refit cannot happen now, as [message, code], or null when it can. */
    private function refitBlocked(array $ship, string $type, int $cost, int $used, int $holds, bool $atStarbase, ?string $refused, ?string $readyAt): ?array
    {
        $name = ShipType::getInfo($type)['name'];
        return match (true) {
            !$atStarbase => ['Ships are refitted at a starbase', 'NOT_STARBASE'],
            $refused !== null => [$refused, 'SERVICE_REFUSED'],
            $readyAt !== null => ["Your ship was refitted recently; the shipyard can refit it again at $readyAt", 'REFIT_COOLDOWN'],
            $used > $holds => [sprintf('Your cargo (%s units) does not fit a %s\'s holds (%s): sell or unload some first',
                number_format($used), $name, number_format($holds)), 'CARGO_TOO_LARGE'],
            (int)$ship['credits'] < $cost => [sprintf('A refit costs %s credits; you have %s', number_format($cost), number_format((int)$ship['credits'])), 'INSUFFICIENT_CREDITS'],
            default => null,
        };
    }

    /** The levels a refit sells back, except the hull (cargo is checked against the new holds on its own). */
    private static function trimmedLevels(array $trim): array
    {
        $levels = array_map(static fn(array $l): int => (int)$l['to'], $trim['levels']);
        unset($levels['hull']);
        return $levels;
    }

    /** Why the levels a refit sells back could not hold the ship's energy, fighters, torpedoes or armour, or null. */
    private static function refitOverflow(array $ship, string $type, array $trim): ?array
    {
        $over = ShipCapacity::overflow($ship, self::trimmedLevels($trim));
        return $over ? [sprintf('At a %s\'s limits your ship would carry more than it holds (%s): sell or use some first',
            ShipType::getInfo($type)['name'], ShipCapacity::describeOverflow($over)), 'LOAD_TOO_LARGE'] : null;
    }

    /** Refit the ship as another ship type at a starbase, for the refit price (all checks again inside one guarded UPDATE). */
    public function refit(array $ship, string $type): array
    {
        if (!ShipType::isValid($type)) {
            return $this->fail('Unknown ship type', 'INVALID_SHIP_TYPE');
        }
        $current = (string)($ship['ship_type'] ?? ShipType::BALANCED);
        if ($type === $current) {
            return $this->fail('Your ship is already a ' . ShipType::getInfo($type)['name'], 'SAME_SHIP_TYPE');
        }
        $atStarbase = $this->isAtStarbase($ship);
        $cost = $this->refitCost($ship);
        // Levels above the new class's caps are sold back at the half refund, as part of the refit (issue #84).
        $trim = ShipClassCaps::plan($ship, $type, $this->config);
        $holds = self::holds((int)($trim['levels']['hull']['to'] ?? $ship['hull']), $type);
        if ($why = $this->refitBlocked($ship, $type, $cost, self::usedHolds($ship), $holds, $atStarbase,
            $atStarbase ? $this->starbaseRefusal($ship) : null, $this->refitReadyAt($ship))) {
            return $this->fail($why[0], $why[1]);
        }
        if ($why = self::refitOverflow($ship, $type, $trim)) {
            return $this->fail($why[0], $why[1]);
        }
        [$fits, $fitParams] = ShipCapacity::fitsSql($ship, self::trimmedLevels($trim));
        [, , $hours] = $this->refitTerms();
        $set = '';
        $guard = '';
        $params = ['type' => $type, 'cost' => $cost, 'refund' => $trim['refund'], 'id' => (int)$ship['ship_id'], 'old' => $current,
            'cost2' => $cost, 'holds' => $holds, 'hours' => $hours, 'hours2' => $hours];
        foreach ($trim['levels'] as $component => $l) {
            $set .= ", $component = :to_$component";
            $guard .= " AND $component = :from_$component";
            $params["to_$component"] = $l['to'];
            $params["from_$component"] = $l['from'];
        }
        // Guarded: a second click, a trade or a purchase in between cannot spend the credits twice or overfill the holds.
        $done = $this->db->fetchOne(
            "UPDATE ships SET ship_type = :type, credits = credits - :cost + :refund, refit_at = now()$set
             WHERE ship_id = :id AND ship_type = :old AND credits >= :cost2$guard
               AND COALESCE(ship_ore, 0) + COALESCE(ship_organics, 0) + COALESCE(ship_goods, 0) + COALESCE(ship_energy, 0)
                   + COALESCE(ship_colonists, 0) + COALESCE(ship_contraband, 0) <= :holds
               AND (refit_at IS NULL OR :hours = 0 OR refit_at <= now() - make_interval(hours => :hours2))$fits
             RETURNING ship_id",
            $params + $fitParams
        );
        if (!$done) {
            return $this->fail('Your ship changed during the refit; please try again', 'REFIT_CHANGED');
        }
        $damage = new ComponentDamage($this->db);
        foreach ($trim['levels'] as $component => $l) {
            $damage->clamp((int)$ship['ship_id'], $component, (int)$l['to']);   // damage cannot exceed the levels left (issue #140)
        }
        $name = ShipType::getInfo($type)['name'];
        $message = sprintf('Your ship was refitted as a %s for %s credits', $name, number_format($cost));
        if ($trim['levels']) {
            $message .= sprintf('. Levels above a %s\'s limits were sold back for %s credits: %s', $name,
                number_format($trim['refund']), ShipClassCaps::describe($trim));
        }
        return ['success' => true, 'message' => $message,
            'refit' => ['from' => $current, 'to' => $type, 'cost' => $cost, 'holds' => $holds, 'trimmed' => $trim['levels'], 'refund' => $trim['refund']]];
    }

    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }
}
