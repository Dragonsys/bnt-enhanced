<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Planet markets (GitHub issue #158). The owner of a planet can open it as a market: ships in the same sector may then
 * buy its ore, organics, goods and energy, and the credits go into the planet. For each good the owner sets a price per
 * unit (0 or blank = not for sale) and a reserve, the units kept back and never sold. The owner also chooses who may buy
 * (everyone, or only members of the owner's team) and whether ships with an open bounty on them are refused.
 *
 * A purchase is capped by what the planet holds above its reserve, the buyer's free cargo holds and the buyer's credits,
 * and runs in one transaction with the planet and the buyer's ship locked, so two buyers cannot sell the same units
 * twice. Like a port trade it costs no turns. The owner gets a player alert for each sale (PlayerAlerts::marketSale),
 * sent after the sale is committed.
 *
 * The settings live in planet_markets and planet_market_goods (database update add_planet_markets); until it is applied
 * nothing can be set or bought and the pages simply show no market. A market is open only while the owner who set it up
 * still owns the planet (planet_markets.owner_id), and close() clears it explicitly wherever a planet changes hands
 * (capture, a claim, independence, an Ironman wipe, the admin's planet editor), so a new owner always starts with a
 * closed market and no prices. The whole feature has an admin switch (config planet_market.enabled).
 */
final class PlanetMarketService
{
    /** The goods a planet market can sell: the same four a port trades. */
    public const GOODS = TradeService::COMMODITIES;

    public const ACCESS_ALL = 'all';
    public const ACCESS_TEAM = 'team';

    public const DEFAULT_MAX_PRICE = 1000;
    public const MAX_PRICE_LIMIT = 1000000;

    /** The most a reserve can be: more than any planet stores (PlanetEconomy::STOCK), so it is never the thing that fails. */
    public const MAX_RESERVE = 1000000000000;

    public function __construct(
        private Database $db,
        private array $config,
        private ?BountyService $bounties = null,
        private ?PlayerAlerts $alerts = null
    ) {}

    // ------------------------------------------------------------------ switches and settings

    /** The admin's on/off switch (Admin -> Settings -> Planets). */
    public function enabled(): bool
    {
        return (bool)($this->config['planet_market']['enabled'] ?? true);
    }

    /** Whether the database update add_planet_markets has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasTable('planet_markets') && $this->db->hasTable('planet_market_goods');
        } catch (\Throwable) {
            return false;
        }
    }

    /** True when planet markets work: switched on and the database update is there. */
    public function active(): bool
    {
        return $this->enabled() && $this->available();
    }

    /** Why planet markets are closed, or null when they work. */
    public function closedReason(): ?string
    {
        if (!$this->enabled()) {
            return 'Planet markets are switched off on this server.';
        }
        if (!$this->available()) {
            return 'Planet markets are not ready yet: the server admin has to apply the database update add_planet_markets in Admin -> Database.';
        }
        return null;
    }

    /** The highest price per unit an owner may set (planet_market.max_price, 1 to 1,000,000). */
    public function maxPrice(): int
    {
        $v = $this->config['planet_market']['max_price'] ?? self::DEFAULT_MAX_PRICE;
        return max(1, min(self::MAX_PRICE_LIMIT, is_numeric($v) ? (int)$v : self::DEFAULT_MAX_PRICE));
    }

    /** What a port asks for this good at its lowest: the starting price the settings form suggests. */
    public function suggestedPrice(string $commodity): int
    {
        return max(1, (int)($this->config['trading'][$commodity]['price'] ?? 1));
    }

    // ------------------------------------------------------------------ ownership changes

    /**
     * A planet changed hands: close its market and forget its prices. Does nothing before the database update. Call it
     * wherever a planet's owner changes (Planet::capture and the others).
     */
    public static function close(Database $db, int ...$planetIds): void
    {
        $planetIds = array_values(array_filter(array_map('intval', $planetIds), fn(int $id) => $id > 0));
        if (!$planetIds || !self::tablesExist($db)) {
            return;
        }
        $db->execute('DELETE FROM planet_markets WHERE planet_id = ANY(CAST(:ids AS INT[]))', ['ids' => '{' . implode(',', $planetIds) . '}']);
    }

    /** Every market this ship had set up is closed: it lost its planets (Ironman). */
    public static function closeOwnedBy(Database $db, int $shipId): void
    {
        if ($shipId > 0 && self::tablesExist($db)) {
            $db->execute('DELETE FROM planet_markets WHERE owner_id = :id', ['id' => $shipId]);
        }
    }

    private static function tablesExist(Database $db): bool
    {
        try {
            return $db->hasTable('planet_markets') && $db->hasTable('planet_market_goods');
        } catch (\Throwable) {
            return false;
        }
    }

    // ------------------------------------------------------------------ the owner's settings

    /**
     * The settings of a planet as the owner's form shows them. A planet that was never set up shows a closed market and
     * the port's base price as each good's starting price, with no reserve.
     * @return array{open: bool, access: string, refuse_bounty: bool, configured: bool, max_price: int,
     *     goods: array<string, array{price: int, reserve: int, suggested: int}>}
     */
    public function settings(array $planet): array
    {
        $out = ['open' => false, 'access' => self::ACCESS_ALL, 'refuse_bounty' => false, 'configured' => false, 'max_price' => $this->maxPrice(), 'goods' => []];
        $saved = [];
        $head = null;
        if ($this->available()) {
            $head = $this->db->fetchOne('SELECT * FROM planet_markets WHERE planet_id = :p', ['p' => (int)$planet['planet_id']]);
            if ($head && (int)$head['owner_id'] !== (int)($planet['owner'] ?? 0)) {
                $head = null;   // set up by an earlier owner: it is not this owner's market
            }
            if ($head) {
                foreach ($this->db->fetchAll('SELECT commodity, price, reserve FROM planet_market_goods WHERE planet_id = :p', ['p' => (int)$planet['planet_id']]) as $g) {
                    $saved[(string)$g['commodity']] = ['price' => (int)$g['price'], 'reserve' => (int)$g['reserve']];
                }
            }
        }
        if ($head) {
            $out['open'] = self::truthy($head['is_open']);
            $out['access'] = self::truthy($head['team_only']) ? self::ACCESS_TEAM : self::ACCESS_ALL;
            $out['refuse_bounty'] = self::truthy($head['refuse_bounty']);
            $out['configured'] = true;
        }
        foreach (self::GOODS as $good) {
            $out['goods'][$good] = [
                'price' => $head ? ($saved[$good]['price'] ?? 0) : $this->suggestedPrice($good),
                'reserve' => $saved[$good]['reserve'] ?? 0,
                'suggested' => $this->suggestedPrice($good),
            ];
        }
        return $out;
    }

    /**
     * Check market settings the way a save does, without saving anything: the error messages (empty when every value is
     * fine) and the cleaned-up values, 'access' (null when it was neither 'all' nor 'team'), 'open', 'refuse_bounty' and
     * 'goods' (good => ['price' => int, 'reserve' => int]). The owner's save and the admin's planet editor both use it, so
     * the rules are written once.
     * @return array{errors: string[], access: ?string, open: bool, refuse_bounty: bool, goods: array<string, array{price: int, reserve: int}>}
     */
    public function check(array $input): array
    {
        $access = (string)($input['access'] ?? self::ACCESS_ALL);
        $out = ['errors' => [], 'access' => $access, 'open' => self::truthy($input['open'] ?? false),
            'refuse_bounty' => self::truthy($input['refuse_bounty'] ?? false), 'goods' => []];
        if (!in_array($access, [self::ACCESS_ALL, self::ACCESS_TEAM], true)) {
            $out['access'] = null;
            $out['errors'][] = 'Choose who may buy: everyone or your team only';
            return $out;
        }
        foreach (self::GOODS as $good) {
            $row = (array)($input['goods'][$good] ?? []);
            $price = self::wholeNumber($row['price'] ?? '');
            $reserve = self::wholeNumber($row['reserve'] ?? '');
            $name = ucfirst($good);
            if ($price === null || $price < 0 || $price > $this->maxPrice()) {
                $out['errors'][] = "$name price must be a whole number from 1 to " . number_format($this->maxPrice()) . ' credits per unit, or blank if it is not for sale.';
            }
            if ($reserve === null || $reserve < 0 || $reserve > self::MAX_RESERVE) {
                $out['errors'][] = "$name reserve must be a whole number of units, 0 or more.";
            }
            $out['goods'][$good] = ['price' => (int)$price, 'reserve' => (int)$reserve];
        }
        return $out;
    }

    /**
     * Save the owner's settings. $input has 'open' (bool), 'access' ('all' or 'team'), 'refuse_bounty' (bool) and 'goods'
     * (good => ['price' => ..., 'reserve' => ...]); a missing or blank price is 0 (not for sale) and a blank reserve is 0.
     * Everything is checked first and nothing is saved when any value is wrong. $tend is false when somebody other than the
     * owner saves it (the admin's planet editor), which must not count as the owner tending the planet.
     * @return array{success: bool, error?: string, code?: string, message?: string, data?: array, errors?: string[]}
     */
    public function save(int $shipId, int $planetId, array $input, bool $tend = true): array
    {
        if (($reason = $this->closedReason()) !== null) {
            return $this->fail($reason, $this->enabled() ? 'UPDATE_NEEDED' : 'MARKET_OFF');
        }
        $planet = $this->db->fetchOne('SELECT planet_id, planet_name, owner FROM planets WHERE planet_id = :id', ['id' => $planetId]);
        if (!$planet) {
            return $this->fail('Planet not found', 'PLANET_NOT_FOUND');
        }
        if ((int)$planet['owner'] !== $shipId) {
            return $this->fail('You do not own this planet', 'NOT_OWNER');
        }
        $checked = $this->check($input);
        if ($checked['errors']) {
            return ['success' => false, 'error' => implode(' ', $checked['errors']), 'errors' => $checked['errors'], 'code' => 'INVALID'];
        }
        $access = (string)$checked['access'];
        $goods = $checked['goods'];
        $open = $checked['open'];
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $this->db->fetchOne('SELECT planet_id FROM planets WHERE planet_id = :id FOR UPDATE', ['id' => $planetId]);
            $this->db->execute(
                'INSERT INTO planet_markets (planet_id, owner_id, is_open, team_only, refuse_bounty, updated_at)
                 VALUES (:p, :o, :open, :team, :bounty, now())
                 ON CONFLICT (planet_id) DO UPDATE SET owner_id = EXCLUDED.owner_id, is_open = EXCLUDED.is_open,
                    team_only = EXCLUDED.team_only, refuse_bounty = EXCLUDED.refuse_bounty, updated_at = now()',
                ['p' => $planetId, 'o' => $shipId, 'open' => $open ? 'true' : 'false', 'team' => $access === self::ACCESS_TEAM ? 'true' : 'false',
                    'bounty' => self::truthy($input['refuse_bounty'] ?? false) ? 'true' : 'false']
            );
            foreach ($goods as $good => $g) {
                $this->db->execute(
                    'INSERT INTO planet_market_goods (planet_id, commodity, price, reserve) VALUES (:p, :c, :price, :reserve)
                     ON CONFLICT (planet_id, commodity) DO UPDATE SET price = EXCLUDED.price, reserve = EXCLUDED.reserve',
                    ['p' => $planetId, 'c' => $good, 'price' => $g['price'], 'reserve' => $g['reserve']]
                );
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
        if ($tend) {
            PlanetIndependenceService::tend($this->db, $planetId);   // the owner tended the planet (issue #149)
        }
        $forSale = count(array_filter($goods, fn(array $g) => $g['price'] > 0));
        $name = (string)$planet['planet_name'];
        $message = match (true) {
            !$open => "The market on $name is closed. Your prices are saved.",
            $forSale === 0 => "The market on $name is open, but no price is set yet, so nothing is for sale.",
            default => "The market on $name is open with $forSale " . ($forSale === 1 ? 'good' : 'goods') . ' for sale.',
        };
        return ['success' => true, 'message' => $message, 'data' => ['market' => $this->settings($planet + ['owner' => $shipId])]];
    }

    // ------------------------------------------------------------------ what a visitor sees

    /**
     * What this ship can see and do at the planet's market, or null when there is nothing to show (the feature is off, the
     * planet is unowned or its owner's, or its market is closed). A ship that is refused still gets the market with a
     * `reason`, so the page can say why nothing can be bought.
     * @return null|array{open: bool, access: string, refuse_bounty: bool, allowed: bool, reason: ?string,
     *     goods: list<array{commodity: string, price: int, available: int, max: int}>}
     */
    public function offer(array $ship, array $planet): ?array
    {
        $ownerId = (int)($planet['owner'] ?? 0);
        if ($ownerId <= 0 || $ownerId === (int)$ship['ship_id'] || !$this->active()) {
            return null;
        }
        $market = $this->openMarket((int)$planet['planet_id'], $ownerId);
        if ($market === null) {
            return null;
        }
        $refused = $this->refusal($ship, $ownerId, $market);
        $goods = [];
        $room = max(0, TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']) - TradeService::usedHolds($ship));
        foreach ($this->goodsFor((int)$planet['planet_id']) as $good => $g) {
            if ($g['price'] <= 0) {
                continue;
            }
            $available = max(0, (int)($planet[$good] ?? 0) - $g['reserve']);
            $goods[] = ['commodity' => $good, 'price' => $g['price'], 'available' => $available,
                'max' => max(0, min($available, $room, intdiv(max(0, (int)$ship['credits']), $g['price'])))];
        }
        return ['open' => true, 'access' => $market['team_only'] ? self::ACCESS_TEAM : self::ACCESS_ALL, 'refuse_bounty' => $market['refuse_bounty'],
            'allowed' => $refused === null, 'reason' => $refused[1] ?? null, 'goods' => $goods];
    }

    /** The open market of a planet for its current owner, or null. @return null|array{team_only: bool, refuse_bounty: bool} */
    private function openMarket(int $planetId, int $ownerId): ?array
    {
        $row = $this->db->fetchOne('SELECT owner_id, is_open, team_only, refuse_bounty FROM planet_markets WHERE planet_id = :p', ['p' => $planetId]);
        if (!$row || (int)$row['owner_id'] !== $ownerId || !self::truthy($row['is_open'])) {
            return null;
        }
        return ['team_only' => self::truthy($row['team_only']), 'refuse_bounty' => self::truthy($row['refuse_bounty'])];
    }

    /** @return array<string, array{price: int, reserve: int}> */
    private function goodsFor(int $planetId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT commodity, price, reserve FROM planet_market_goods WHERE planet_id = :p', ['p' => $planetId]) as $g) {
            $out[(string)$g['commodity']] = ['price' => (int)$g['price'], 'reserve' => (int)$g['reserve']];
        }
        return array_replace(array_fill_keys(self::GOODS, ['price' => 0, 'reserve' => 0]), $out);
    }

    /**
     * Why this ship may not buy at the market (the owner's access rules): the error code and the message, or null when it may.
     * @return null|array{0: string, 1: string}
     */
    private function refusal(array $ship, int $ownerId, array $market): ?array
    {
        if (self::truthy($ship['ship_destroyed'] ?? false)) {
            return ['FORBIDDEN', 'A destroyed ship cannot buy anything.'];
        }
        if ($market['team_only']) {
            $owner = $this->db->fetchOne('SELECT team FROM ships WHERE ship_id = :id', ['id' => $ownerId]);
            $team = (int)($ship['team'] ?? 0);
            if ($team <= 0 || !$owner || (int)$owner['team'] !== $team) {
                return ['TEAM_ONLY', 'This market sells to members of the owner\'s team only.'];
            }
        }
        if ($market['refuse_bounty'] && $this->bounties !== null && $this->bounties->openTotal((int)$ship['ship_id']) > 0) {
            return ['BOUNTY_REFUSED', 'The owner of this market will not sell to ships with a bounty on them.'];
        }
        return null;
    }

    // ------------------------------------------------------------------ buying

    /**
     * Buy $amount units of a good from the market of a planet in the ship's sector. All or nothing: it fails with a
     * message when the amount is more than the planet holds above its reserve, than the free holds take, or than the
     * credits pay for. The planet and the ship are locked for the whole sale.
     * @return array{success: bool, error?: string, code?: string, message?: string, data?: array}
     */
    public function buy(int $shipId, int $planetId, string $commodity, int $amount): array
    {
        if (($reason = $this->closedReason()) !== null) {
            return $this->fail($reason, $this->enabled() ? 'UPDATE_NEEDED' : 'MARKET_OFF');
        }
        if (!in_array($commodity, self::GOODS, true)) {
            return $this->fail('Choose ore, organics, goods or energy', 'INVALID_COMMODITY');
        }
        if ($amount <= 0) {
            return $this->fail('Choose how many units to buy', 'INVALID_AMOUNT');
        }
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            // Always the planet first, then the ship: the same order the other planet actions lock in.
            $planet = $this->db->fetchOne('SELECT * FROM planets WHERE planet_id = :id FOR UPDATE', ['id' => $planetId]);
            $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$planet) {
                throw new TradeRefused('Planet not found', 'PLANET_NOT_FOUND');
            }
            if (!$ship) {
                throw new TradeRefused('Ship not found', 'NOT_FOUND');
            }
            if ((int)$planet['sector_id'] !== (int)$ship['sector']) {
                throw new TradeRefused('You must be in the same sector as the planet', 'WRONG_SECTOR');
            }
            $ownerId = (int)($planet['owner'] ?? 0);
            if ($ownerId <= 0) {
                throw new TradeRefused('Nobody owns this planet, so nobody is selling here', 'MARKET_CLOSED');
            }
            if ($ownerId === $shipId) {
                throw new TradeRefused('This is your own planet: take what you need from it with a transfer', 'OWN_PLANET');
            }
            $market = $this->openMarket($planetId, $ownerId);
            if ($market === null) {
                throw new TradeRefused('This planet has no market open', 'MARKET_CLOSED');
            }
            if (($refusal = $this->refusal($ship, $ownerId, $market)) !== null) {
                throw new TradeRefused($refusal[1], $refusal[0]);
            }
            $g = $this->goodsFor($planetId)[$commodity];
            if ($g['price'] <= 0) {
                throw new TradeRefused('This market does not sell ' . $commodity, 'NOT_FOR_SALE');
            }
            $available = max(0, (int)$planet[$commodity] - $g['reserve']);
            if ($amount > $available) {
                throw new TradeRefused($available === 0
                    ? "This planet has no $commodity to sell right now"
                    : 'This planet can sell only ' . number_format($available) . " $commodity right now", 'PLANET_STOCK');
            }
            $room = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']) - TradeService::usedHolds($ship);
            if ($amount > $room) {
                throw new TradeRefused('Not enough cargo space: you have room for ' . number_format(max(0, $room)) . ' more units', 'NO_CARGO_SPACE');
            }
            $cost = $amount * $g['price'];
            if ((int)$ship['credits'] < $cost) {
                throw new TradeRefused('You need ' . number_format($cost) . ' credits for that and have ' . number_format((int)$ship['credits']), 'INSUFFICIENT_CREDITS');
            }
            $this->db->execute("UPDATE planets SET $commodity = $commodity - :a, credits = credits + :c WHERE planet_id = :id",
                ['a' => $amount, 'c' => $cost, 'id' => $planetId]);
            $this->db->execute("UPDATE ships SET credits = credits - :c, ship_$commodity = ship_$commodity + :a WHERE ship_id = :id",
                ['c' => $cost, 'a' => $amount, 'id' => $shipId]);
            if ($own) {
                $pdo->commit();
            }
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
        // Told once the sale is stored (when this call opened the transaction): a failure in the message must never undo it.
        $this->alerts?->marketSale($ownerId, ['ship_id' => $shipId, 'character_name' => (string)$ship['character_name']],
            (string)$planet['planet_name'], (int)$planet['sector_id'], $commodity, $amount, $cost);
        return ['success' => true,
            'message' => 'You bought ' . number_format($amount) . " $commodity at {$planet['planet_name']} for " . number_format($cost) . ' credits.',
            'data' => ['commodity' => $commodity, 'amount' => $amount, 'unit_price' => $g['price'], 'cost' => $cost, 'credits_delta' => -$cost]];
    }

    // ------------------------------------------------------------------ small helpers

    /** @return array{success: false, error: string, code: string} */
    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }

    /** A whole number from a form field or a JSON value: '' is 0, anything that is not digits is null. */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return $value === floor($value) && abs($value) < 1e15 ? (int)$value : null;
        }
        $text = trim(str_replace(',', '', (string)$value));
        if ($text === '') {
            return 0;
        }
        return preg_match('/^\d{1,15}$/', $text) ? (int)$text : null;
    }

    /** A flag from a checkbox, a JSON boolean or a Postgres 't'/'f'. */
    private static function truthy(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 't' || $v === 'true' || $v === 'on';
    }
}
