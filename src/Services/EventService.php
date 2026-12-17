<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Random local events (one planet, port or sector is hit) and server-wide events (a timed modifier that applies to
 * the whole galaxy). Both are rolled by the hourly `random_events` scheduler task and can be started by admins.
 * Every event is logged in game_events and announced in the news; owners of hit planets and defences get a message.
 *
 * Server-wide effects are read by the systems they change through modifier():
 *   sell_bonus_pct        TradeService::prices      ports pay more for what you sell
 *   turn_multiplier       SchedulerTasks::generateTurns
 *   production_multiplier SchedulerTasks::planetProduction
 *   fine_discount_pct     AlignmentService fines
 */
class EventService
{
    /** Kinds of random local events, with the defaults that config events.random.<kind> may override. */
    public const RANDOM = [
        'space_plague' => ['label' => 'Space plague', 'weight' => 3, 'min_colonists' => 10000, 'pct' => [10, 25],
            'about' => 'A plague kills part of a planet\'s colonists.'],
        'plasma_storm' => ['label' => 'Plasma storm', 'weight' => 3, 'min_energy' => 1000, 'pct' => [25, 60],
            'about' => 'A storm drains part of a planet\'s stored energy.'],
        'meteor_swarm' => ['label' => 'Meteor swarm', 'weight' => 2, 'pct' => [20, 50],
            'about' => 'Meteors destroy part of the fighters and mines deployed in one sector.'],
        'colonist_boom' => ['label' => 'Colonist boom', 'weight' => 2, 'min_colonists' => 1000, 'pct' => [5, 15],
            'about' => 'Settlers flock to a planet and its population grows.'],
        'port_windfall' => ['label' => 'Port windfall', 'weight' => 2,
            'about' => 'A port is restocked to the brim, so its product sells at the lowest price.'],
        // Issue #156. Unlike the other harmful kinds this one ignores newbie protection and NPC ownership: rich planets
        // are the target whoever owns them. Defences: repel chance in percent = (fighters + 2 * torpedoes) / repel_scale,
        // at most repel_max. The threshold min_credits is also the admin setting events.pirate_min_credits.
        'pirate_raid' => ['label' => 'Pirate raid', 'weight' => 2, 'min_credits' => 1000000000, 'pct' => [1, 20],
            'repel_scale' => 10000, 'repel_max' => 75, 'fighter_loss_pct' => [1, 10],
            'about' => 'Pirates raid a very rich planet and take part of its credits (half as much if it has a base), unless its fighters and torpedoes drive them off.'],
    ];

    /** Kinds of server-wide events and their effect, overridable under events.global.<kind>. */
    public const GLOBAL = [
        'trade_boom' => ['label' => 'Trade boom', 'weight' => 3, 'effects' => ['sell_bonus_pct' => 20],
            'about' => 'Ports pay %sell_bonus_pct%% more for every commodity they buy from you.'],
        'turn_surge' => ['label' => 'Turn surge', 'weight' => 2, 'effects' => ['turn_multiplier' => 1.5],
            'about' => 'Turns are handed out %turn_multiplier% times as fast.'],
        'harvest_season' => ['label' => 'Harvest season', 'weight' => 3, 'effects' => ['production_multiplier' => 1.5],
            'about' => 'Planets produce %production_multiplier% times as much.'],
        'federation_amnesty' => ['label' => 'Federation amnesty', 'weight' => 2, 'effects' => ['fine_discount_pct' => 50],
            'about' => 'Federation fines cost %fine_discount_pct%% less at every starbase.'],
    ];

    /** The active server-wide event, read once by the front controller for the page banner. */
    public static ?array $banner = null;

    private ?array $activeCache = null;
    private float $activeAt = 0.0;

    public function __construct(
        private Database $db,
        private array $config,
        private ?PressService $press = null
    ) {}

    public function enabled(): bool
    {
        return (bool)($this->config['events']['enabled'] ?? true);
    }

    private function setting(string $key, mixed $default): mixed
    {
        return $this->config['events'][$key] ?? $default;
    }

    /** Definition of a random kind with config overrides applied. */
    public function randomKind(string $kind): ?array
    {
        if (!isset(self::RANDOM[$kind])) {
            return null;
        }
        $def = array_replace(self::RANDOM[$kind], $this->config['events']['random'][$kind] ?? []);
        if ($kind === 'pirate_raid' && isset($this->config['events']['pirate_min_credits'])) {
            // The admin setting (Admin -> Settings -> Events and combat) is a flat key: GameSettings keys are section.name.
            $def['min_credits'] = (int)$this->config['events']['pirate_min_credits'];
        }
        return $def;
    }

    /** Definition of a server-wide kind with config overrides applied. */
    public function globalKind(string $kind): ?array
    {
        if (!isset(self::GLOBAL[$kind])) {
            return null;
        }
        $def = self::GLOBAL[$kind];
        $over = $this->config['events']['global'][$kind] ?? [];
        $def['effects'] = array_replace($def['effects'], $over['effects'] ?? []);
        unset($over['effects']);
        $def = array_replace($def, $over);
        $def['about'] = $this->describe($def['about'], $def['effects']);
        return $def;
    }

    private function describe(string $text, array $effects): string
    {
        foreach ($effects as $k => $v) {
            $text = str_replace("%$k%", rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'), $text);
        }
        return str_replace('%%', '%', $text);
    }

    /** Both catalogues, for the events page, the admin page and the API. */
    public function catalogue(): array
    {
        $random = [];
        foreach (array_keys(self::RANDOM) as $k) {
            $d = $this->randomKind($k);
            $random[$k] = ['label' => $d['label'], 'about' => $d['about'], 'weight' => (int)$d['weight']];
        }
        $global = [];
        foreach (array_keys(self::GLOBAL) as $k) {
            $d = $this->globalKind($k);
            $global[$k] = ['label' => $d['label'], 'about' => $d['about'], 'weight' => (int)$d['weight'], 'effects' => $d['effects']];
        }
        return ['random' => $random, 'global' => $global];
    }

    // ------------------------------------------------------------------ server-wide state

    /** The server-wide event in effect now, or null. Cached for a few seconds per instance. */
    public function active(): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        if (microtime(true) - $this->activeAt < 5.0) {
            return $this->activeCache;
        }
        $row = $this->db->fetchOne(
            "SELECT * FROM game_events WHERE scope = 'global' AND starts_at <= now() AND ends_at > now()
             ORDER BY starts_at DESC, id DESC LIMIT 1"
        );
        $this->activeCache = $row ? $this->decode($row) : null;
        $this->activeAt = microtime(true);
        return $this->activeCache;
    }

    public function forget(): void
    {
        $this->activeAt = 0.0;
        $this->activeCache = null;
    }

    /** A server-wide effect value, or $default when no active event sets it. */
    public function modifier(string $key, float $default): float
    {
        $active = $this->active();
        return isset($active['effects'][$key]) ? (float)$active['effects'][$key] : $default;
    }

    private function decode(array $row): array
    {
        $row['effects'] = is_array($row['effects']) ? $row['effects'] : (json_decode((string)$row['effects'], true) ?: []);
        $row['id'] = (int)$row['id'];
        foreach (['sector_id', 'planet_id', 'ship_id'] as $k) {
            $row[$k] = $row[$k] === null ? null : (int)$row[$k];
        }
        $row['label'] = (self::GLOBAL[$row['kind']]['label'] ?? null) ?? (self::RANDOM[$row['kind']]['label'] ?? $row['kind']);
        return $row;
    }

    /** Recent events, newest first: local ones from the last $days days plus every server-wide one in that window. */
    public function recent(int $limit = 25, int $days = 7): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM game_events WHERE created_at > now() - make_interval(days => :d)
             ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min($limit, 100)),
            ['d' => max(1, $days)]
        );
        return array_map([$this, 'decode'], $rows);
    }

    // ------------------------------------------------------------------ scheduler

    /** Hourly task: close finished server-wide events, maybe start one, maybe fire a random local event. */
    public function tick(): string
    {
        if (!$this->enabled()) {
            return 'events disabled';
        }
        $out = [];
        $closed = $this->closeFinished();
        if ($closed) {
            $out[] = "ended $closed server-wide";
        }
        if ($this->active() === null && $this->roll((int)$this->setting('global_chance_pct', 4))) {
            $r = $this->startGlobal(null);
            $out[] = $r['success'] ? 'started ' . $r['event']['kind'] : 'no server-wide event: ' . $r['error'];
        }
        if ($this->roll((int)$this->setting('random_chance_pct', 25))) {
            $r = $this->triggerRandom(null);
            $out[] = $r['success'] ? 'random ' . $r['event']['kind'] : 'no random event: ' . $r['error'];
        }
        return $out ? implode('; ', $out) : 'quiet hour';
    }

    private function roll(int $pct): bool
    {
        return $pct > 0 && random_int(1, 100) <= min(100, $pct);
    }

    /** Announce server-wide events whose time is up. Returns how many were closed. */
    public function closeFinished(): int
    {
        $rows = $this->db->fetchAll(
            "UPDATE game_events SET closed = TRUE WHERE scope = 'global' AND NOT closed AND ends_at <= now() RETURNING kind, headline"
        );
        foreach ($rows as $r) {
            $label = self::GLOBAL[$r['kind']]['label'] ?? $r['kind'];
            $this->news("$label is over", 'The ' . strtolower($label) . ' has ended across the galaxy. Business is back to normal.');
        }
        if ($rows) {
            $this->forget();
        }
        return count($rows);
    }

    /** @param array<string,array> $defs kind => definition with a weight */
    private function pick(array $defs): ?string
    {
        $total = 0;
        foreach ($defs as $d) {
            $total += max(0, (int)$d['weight']);
        }
        if ($total <= 0) {
            return null;
        }
        $n = random_int(1, $total);
        foreach ($defs as $kind => $d) {
            $n -= max(0, (int)$d['weight']);
            if ($n <= 0) {
                return $kind;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ server-wide events

    /**
     * Start a server-wide event. $kind null picks one by weight; $hours null picks a length in events.global_hours.
     * Only one runs at a time.
     * @return array{success: bool, error?: string, code?: string, event?: array}
     */
    public function startGlobal(?string $kind, ?int $hours = null, string $by = 'scheduler'): array
    {
        if ($this->active() !== null || $this->db->fetchOne("SELECT 1 AS x FROM game_events WHERE scope = 'global' AND ends_at > now()")) {
            return ['success' => false, 'error' => 'A server-wide event is already running', 'code' => 'EVENT_RUNNING'];
        }
        if ($kind === null) {
            $defs = [];
            foreach (array_keys(self::GLOBAL) as $k) {
                $defs[$k] = $this->globalKind($k);
            }
            $kind = $this->pick($defs);
        }
        $def = $kind !== null ? $this->globalKind($kind) : null;
        if ($def === null) {
            return ['success' => false, 'error' => 'Unknown event', 'code' => 'INVALID_EVENT'];
        }
        [$min, $max] = array_map('intval', $this->setting('global_hours', [12, 48]));
        $hours ??= random_int(max(1, $min), max(1, $min, $max));
        if ($hours < 1 || $hours > 24 * 14) {
            return ['success' => false, 'error' => 'An event lasts between 1 hour and 14 days', 'code' => 'INVALID_DURATION'];
        }
        $headline = $def['label'] . ' across the galaxy';
        $text = $def['about'] . ' It lasts ' . $hours . ' hour' . ($hours === 1 ? '' : 's') . '.';
        $row = $this->db->fetchOne(
            "INSERT INTO game_events (kind, scope, headline, description, effects, ends_at, created_by)
             VALUES (:k, 'global', :h, :t, CAST(:e AS JSONB), now() + make_interval(hours => :hrs), :by) RETURNING *",
            ['k' => $kind, 'h' => $headline, 't' => $text, 'e' => json_encode($def['effects']), 'hrs' => $hours, 'by' => $by]
        );
        $this->news($headline, $text);
        $this->forget();
        return ['success' => true, 'event' => $this->decode($row)];
    }

    /** End the running server-wide event now (admin). */
    public function endGlobal(): bool
    {
        $ok = $this->db->execute("UPDATE game_events SET ends_at = now() WHERE scope = 'global' AND ends_at > now()");
        $this->forget();
        if ($ok) {
            $this->closeFinished();
        }
        return $ok;
    }

    // ------------------------------------------------------------------ random local events

    /**
     * Fire a random local event. $kind null picks one by weight among the kinds that have a target right now.
     * @return array{success: bool, error?: string, code?: string, event?: array}
     */
    public function triggerRandom(?string $kind, string $by = 'scheduler'): array
    {
        if ($kind !== null && !isset(self::RANDOM[$kind])) {
            return ['success' => false, 'error' => 'Unknown event', 'code' => 'INVALID_EVENT'];
        }
        $candidates = [];
        foreach ($kind !== null ? [$kind] : array_keys(self::RANDOM) as $k) {
            $def = $this->randomKind($k);
            $target = $this->target($k, $def);
            if ($target !== null) {
                $candidates[$k] = $def + ['target' => $target];
            }
        }
        $chosen = $this->pick($candidates);
        if ($chosen === null) {
            return ['success' => false, 'error' => 'Nothing in the galaxy for that event to hit', 'code' => 'NO_TARGET'];
        }
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $event = $this->apply($chosen, $candidates[$chosen], $by);
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        if ($event === null) {
            return ['success' => false, 'error' => 'The event fizzled out', 'code' => 'NO_TARGET'];
        }
        return ['success' => true, 'event' => $event];
    }

    /** A random target for an event kind, or null if there is none. Players under newbie protection are spared harm. */
    private function target(string $kind, array $def): ?array
    {
        $safe = "o.is_npc = FALSE AND o.protection_state = 'none'";
        return match ($kind) {
            'space_plague' => $this->db->fetchOne(
                "SELECT p.planet_id FROM planets p JOIN ships o ON o.ship_id = p.owner
                 WHERE o.ship_destroyed = FALSE AND p.colonists >= :m AND ($safe OR o.is_npc) ORDER BY random() LIMIT 1",
                ['m' => (int)$def['min_colonists']]),
            'plasma_storm' => $this->db->fetchOne(
                "SELECT p.planet_id FROM planets p JOIN ships o ON o.ship_id = p.owner
                 WHERE o.ship_destroyed = FALSE AND p.energy >= :m AND ($safe OR o.is_npc) ORDER BY random() LIMIT 1",
                ['m' => (int)$def['min_energy']]),
            // Issue #156: pirates go for the money, so neither newbie protection nor NPC ownership spares a planet.
            'pirate_raid' => $this->db->fetchOne(
                'SELECT p.planet_id FROM planets p JOIN ships o ON o.ship_id = p.owner
                 WHERE o.ship_destroyed = FALSE AND p.credits >= :m ORDER BY random() LIMIT 1',
                ['m' => max(1, (int)$def['min_credits'])]),
            'meteor_swarm' => $this->db->fetchOne(
                'SELECT sector_id FROM sector_defence WHERE quantity > 0 GROUP BY sector_id ORDER BY random() LIMIT 1'),
            'colonist_boom' => $this->db->fetchOne(
                'SELECT p.planet_id FROM planets p JOIN ships o ON o.ship_id = p.owner
                 WHERE o.ship_destroyed = FALSE AND p.colonists >= :m ORDER BY random() LIMIT 1',
                ['m' => (int)$def['min_colonists']]),
            'port_windfall' => $this->db->fetchOne(
                "SELECT sector_id FROM universe WHERE port_type IN ('ore', 'organics', 'goods', 'energy') ORDER BY random() LIMIT 1"),
            default => null,
        } ?: null;
    }

    private function percent(array $def): int
    {
        [$lo, $hi] = array_map('intval', $def['pct'] ?? [10, 10]);
        return random_int(max(0, min($lo, $hi)), max(0, $lo, $hi));
    }

    /**
     * Chance in percent (0 to repel_max, default 75) that a planet's defences repel pirates:
     * (fighters + 2 * torpedoes) / repel_scale, so by default every 10,000 points of strength is worth 1%.
     */
    public function repelChance(array $def, int $fighters, int $torps): int
    {
        $scale = max(1, (int)($def['repel_scale'] ?? 10000));
        $max = max(0, min(100, (int)($def['repel_max'] ?? 75)));
        return min($max, intdiv(max(0, $fighters) + 2 * max(0, $torps), $scale));
    }

    private function apply(string $kind, array $def, string $by): ?array
    {
        $t = $def['target'];
        $pct = isset($def['pct']) ? $this->percent($def) : 0;
        switch ($kind) {
            case 'space_plague':
            case 'plasma_storm':
            case 'colonist_boom':
                $field = $kind === 'plasma_storm' ? 'energy' : 'colonists';
                $p = $this->db->fetchOne(
                    "SELECT p.planet_id, p.planet_name, p.sector_id, p.owner, p.$field AS amount, s.character_name
                     FROM planets p JOIN ships s ON s.ship_id = p.owner WHERE p.planet_id = :id FOR UPDATE OF p",
                    ['id' => (int)$t['planet_id']]
                );
                if (!$p) {
                    return null;
                }
                $before = (int)$p['amount'];
                if ($kind === 'colonist_boom') {
                    $change = min((int)floor($before * $pct / 100), max(0, 100000000 - $before));
                    $this->db->execute('UPDATE planets SET colonists = colonists + :c WHERE planet_id = :id', ['c' => $change, 'id' => (int)$p['planet_id']]);
                } else {
                    $change = (int)floor($before * $pct / 100);
                    $this->db->execute("UPDATE planets SET $field = GREATEST($field - :c, 0) WHERE planet_id = :id", ['c' => $change, 'id' => (int)$p['planet_id']]);
                }
                $name = (string)$p['planet_name'];
                $sector = (int)$p['sector_id'];
                [$headline, $text, $notice] = match ($kind) {
                    'space_plague' => ["Space plague strikes $name",
                        "A plague swept through $name in sector $sector. " . number_format($change) . " colonists died ($pct%).",
                        'Space plague on ' . $name],
                    'plasma_storm' => ["Plasma storm hits $name",
                        "A plasma storm over $name in sector $sector drained " . number_format($change) . " units of stored energy ($pct%).",
                        'Plasma storm over ' . $name],
                    default => ["Settlers flock to $name",
                        "News of good harvests drew " . number_format($change) . " new colonists to $name in sector $sector (+$pct%).",
                        'Colonist boom on ' . $name],
                };
                $event = $this->record($kind, $headline, $text, $sector, (int)$p['planet_id'], (int)$p['owner'],
                    ['pct' => $pct, 'before' => $before, 'change' => $kind === 'colonist_boom' ? $change : -$change], $by);
                $this->press?->notify((int)$p['owner'], $notice, $text);
                return $event;

            case 'pirate_raid':
                $p = $this->db->fetchOne(
                    'SELECT p.planet_id, p.planet_name, p.sector_id, p.owner, p.credits, p.fighters, p.torps, p.base
                     FROM planets p WHERE p.planet_id = :id FOR UPDATE OF p',
                    ['id' => (int)$t['planet_id']]
                );
                if (!$p) {
                    return null;
                }
                $planetId = (int)$p['planet_id'];
                $name = (string)$p['planet_name'];
                $sector = (int)$p['sector_id'];
                $credits = (int)$p['credits'];
                $fighters = (int)$p['fighters'];
                $torps = (int)$p['torps'];
                $chance = $this->repelChance($def, $fighters, $torps);
                if ($chance > 0 && random_int(1, 100) <= $chance) {
                    // Repelled: nothing is stolen, the defenders lose a small share of the fighters.
                    $share = $this->percent(['pct' => $def['fighter_loss_pct'] ?? [1, 10]]);
                    $lost = $fighters > 0 ? min($fighters, max(1, (int)ceil($fighters * $share / 100))) : 0;
                    if ($lost > 0) {
                        $this->db->execute('UPDATE planets SET fighters = GREATEST(fighters - :l, 0) WHERE planet_id = :id', ['l' => $lost, 'id' => $planetId]);
                    }
                    $text = "Pirates raided $name in sector $sector but its defences drove them off. The planet lost "
                        . number_format($lost) . ' fighters and no credits.';
                    $event = $this->record($kind, "Pirates repelled at $name", $text, $sector, $planetId, (int)$p['owner'],
                        ['repelled' => true, 'chance' => $chance, 'before' => $credits, 'change' => 0, 'fighters_lost' => $lost], $by);
                    $this->press?->notify((int)$p['owner'], 'Pirates repelled at ' . $name, $text);
                    return $event;
                }
                // Credits * pct / 100 without overflowing an integer, halved when the planet has a base.
                $stolen = intdiv($credits, 100) * $pct + intdiv(($credits % 100) * $pct, 100);
                if (!empty($p['base'])) {
                    $stolen = intdiv($stolen, 2);
                }
                $this->db->execute('UPDATE planets SET credits = GREATEST(credits - :c, 0) WHERE planet_id = :id', ['c' => $stolen, 'id' => $planetId]);
                $text = "Pirates raided $name in sector $sector and made off with " . number_format($stolen) . ' credits ('
                    . $pct . '%' . (!empty($p['base']) ? ', halved by the planet\'s base' : '') . ').';
                $event = $this->record($kind, "Pirates raid $name", $text, $sector, $planetId, (int)$p['owner'],
                    ['repelled' => false, 'chance' => $chance, 'pct' => $pct, 'before' => $credits, 'change' => -$stolen], $by);
                $this->press?->notify((int)$p['owner'], 'Pirate raid on ' . $name, $text);
                return $event;

            case 'meteor_swarm':
                $sector = (int)$t['sector_id'];
                $rows = $this->db->fetchAll(
                    'SELECT defence_id, ship_id, defence_type, quantity FROM sector_defence WHERE sector_id = :s AND quantity > 0 FOR UPDATE',
                    ['s' => $sector]
                );
                $lost = ['F' => 0, 'M' => 0];
                $owners = [];
                foreach ($rows as $r) {
                    $loss = (int)ceil((int)$r['quantity'] * $pct / 100);
                    $lost[$r['defence_type']] = ($lost[$r['defence_type']] ?? 0) + $loss;
                    $owners[(int)$r['ship_id']] = true;
                    $this->db->execute('UPDATE sector_defence SET quantity = quantity - :l WHERE defence_id = :id', ['l' => $loss, 'id' => (int)$r['defence_id']]);
                }
                $this->db->execute('DELETE FROM sector_defence WHERE sector_id = :s AND quantity <= 0', ['s' => $sector]);
                $parts = [];
                if ($lost['F']) {
                    $parts[] = number_format($lost['F']) . ' fighters';
                }
                if ($lost['M']) {
                    $parts[] = number_format($lost['M']) . ' mines';
                }
                $text = "A meteor swarm tore through sector $sector, destroying " . ($parts ? implode(' and ', $parts) : 'nothing of note') . " ($pct% of the defences there).";
                $event = $this->record($kind, "Meteor swarm in sector $sector", $text, $sector, null, null,
                    ['pct' => $pct, 'fighters_lost' => $lost['F'], 'mines_lost' => $lost['M']], $by);
                foreach (array_keys($owners) as $owner) {
                    $this->press?->notify($owner, "Meteor swarm in sector $sector", $text);
                }
                return $event;

            case 'port_windfall':
                $u = $this->db->fetchOne('SELECT sector_id, port_type FROM universe WHERE sector_id = :s FOR UPDATE', ['s' => (int)$t['sector_id']]);
                if (!$u || !in_array($u['port_type'], ['ore', 'organics', 'goods', 'energy'], true)) {
                    return null;
                }
                $c = (string)$u['port_type'];
                $limit = (int)($this->config['trading'][$c]['limit'] ?? 100000);
                $before = (int)$this->db->fetchOne("SELECT port_$c AS s FROM universe WHERE sector_id = :s", ['s' => (int)$u['sector_id']])['s'];
                $this->db->execute("UPDATE universe SET port_$c = GREATEST(port_$c, :l) WHERE sector_id = :s", ['l' => $limit, 's' => (int)$u['sector_id']]);
                $sector = (int)$u['sector_id'];
                $text = "A convoy of freighters unloaded at the $c port in sector $sector. Its warehouses are full and $c is selling at rock-bottom prices.";
                return $this->record($kind, "Windfall at the $c port in sector $sector", $text, $sector, null, null,
                    ['commodity' => $c, 'before' => $before, 'after' => max($before, $limit)], $by);
        }
        return null;
    }

    private function record(string $kind, string $headline, string $text, ?int $sector, ?int $planet, ?int $ship, array $effects, string $by): array
    {
        $row = $this->db->fetchOne(
            "INSERT INTO game_events (kind, scope, headline, description, sector_id, planet_id, ship_id, effects, created_by, closed)
             VALUES (:k, 'local', :h, :t, :s, :p, :o, CAST(:e AS JSONB), :by, TRUE) RETURNING *",
            ['k' => $kind, 'h' => $headline, 't' => $text, 's' => $sector, 'p' => $planet, 'o' => $ship, 'e' => json_encode($effects), 'by' => $by]
        );
        $this->news($headline, $text);
        return $this->decode($row);
    }

    private function news(string $headline, string $text): void
    {
        $this->db->execute(
            "INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'event')",
            ['h' => mb_substr($headline, 0, 200), 't' => $text]
        );
    }
}
