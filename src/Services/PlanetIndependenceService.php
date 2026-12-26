<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Neglected planets declare independence (GitHub issue #149). A planet owned by a player that has gone untended for
 * planet_independence.days_without_base days (14), or planet_independence.days_with_base days (30) when it has a
 * base, may break away: those days are the earliest it can happen. From then on the planet rolls once a day
 * (planet_independence.daily_chance_pct, 20 percent by default) and breaks away when the roll succeeds. The size of
 * the owner's empire does not matter.
 *
 * Tending is anything the owner does with the planet: landing on it, opening its manage page, moving cargo, colonists
 * or credits, changing its production, building on it, sharing it, claiming or capturing it. Each of those calls
 * tend(); a ship of the owner parked on the planet counts too (the scheduler task refreshes those). Tending starts the
 * clock again. The owner gets a Galactic Courier message about unrest planet_independence.warning_days before the
 * earliest day (5) and a second one day before it, once each per neglect (planets.neglect_warned: 0 none, 1 first,
 * 2 last), and one when the planet breaks away. Nothing is sent every day after the earliest day. The daily roll is
 * remembered in planets.neglect_rolled_at (NULL = not rolled yet), so a planet rolls once in 24 hours however often
 * the task runs; tending clears both.
 *
 * A planet that breaks away has no owner and no team, is derelict (so landing and colonising need its fighters beaten
 * first, as with an Ironman derelict) and keeps 75-100 percent of its fighters and torpedoes (a random share for each
 * planet); its base stays. planets.independent_since says it broke away, so the pages can tell it from an Ironman
 * derelict. It is never removed.
 *
 * An admin can switch unrest off for one planet (planets.unrest_enabled, set in the admin planet editor): it never gets
 * warnings or rolls and never breaks away; a database without that column treats every planet as enabled.
 * NPC planets and the capitals and relays of Asymmetric Factions never break away. Newbie protection does not spare a
 * planet. Needs the database update add_planet_independence; until it is applied nothing is tracked and the task idles.
 */
final class PlanetIndependenceService
{
    public const DEFAULT_DAYS_WITHOUT_BASE = 14;
    public const DEFAULT_DAYS_WITH_BASE = 30;
    public const DEFAULT_WARNING_DAYS = 5;
    public const DEFAULT_DAILY_CHANCE = 20;

    /** @var null|callable(int): bool rolls the daily chance (a percent) for one planet; tests replace it */
    private $roller = null;

    /** The share of its fighters and torpedoes a planet keeps when it breaks away, in percent. */
    public const KEEP_MIN = 75;
    public const KEEP_MAX = 100;

    public function __construct(private Database $db, private array $config = [], private ?PressService $press = null) {}

    /** Replace the daily roll (tests). The callable gets the percent chance and returns true when the planet breaks away. */
    public function setRoller(?callable $roller): void
    {
        $this->roller = $roller;
    }

    private function roll(int $chance): bool
    {
        return $this->roller ? (bool)($this->roller)($chance) : random_int(1, 100) <= $chance;
    }

    // ------------------------------------------------------------------ settings

    public function enabled(): bool
    {
        return (bool)($this->config['planet_independence']['enabled'] ?? true);
    }

    public function daysWithoutBase(): int
    {
        return $this->days('days_without_base', self::DEFAULT_DAYS_WITHOUT_BASE);
    }

    public function daysWithBase(): int
    {
        return $this->days('days_with_base', self::DEFAULT_DAYS_WITH_BASE);
    }

    /** Days of warning before a planet breaks away (1-30); the last warning always comes one day before. */
    public function warningDays(): int
    {
        return $this->days('warning_days', self::DEFAULT_WARNING_DAYS, 30);
    }

    /** The chance a neglected planet breaks away on each day past its earliest day, in percent (1-100, 20 by default). */
    public function dailyChance(): int
    {
        return $this->days('daily_chance_pct', self::DEFAULT_DAILY_CHANCE, 100);
    }

    private function days(string $key, int $default, int $max = 365): int
    {
        return max(1, min($max, (int)($this->config['planet_independence'][$key] ?? $default)));
    }

    /** Whether the database update add_planet_independence has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasColumn('planets', 'last_tended_at')
                && $this->db->hasColumn('planets', 'neglect_warned')
                && $this->db->hasColumn('planets', 'neglect_rolled_at')
                && $this->db->hasColumn('planets', 'independent_since');
        } catch (\Throwable) {
            return false;
        }
    }

    // ------------------------------------------------------------------ tending

    /**
     * The owner tended these planets: the clock starts again and the warnings are forgotten. A planet that has an owner
     * is not independent any more (claiming a planet that broke away ends that). Does nothing before the database
     * update is applied.
     */
    public static function tend(Database $db, int ...$planetIds): void
    {
        $planetIds = array_values(array_unique(array_filter($planetIds, static fn(int $id): bool => $id > 0)));
        if ($planetIds === [] || !$db->hasColumn('planets', 'last_tended_at') || !$db->hasColumn('planets', 'neglect_rolled_at') || !$db->hasColumn('planets', 'independent_since')) {
            return;
        }
        $db->execute(
            'UPDATE planets SET last_tended_at = now(), neglect_warned = 0, neglect_rolled_at = NULL,
                    independent_since = CASE WHEN owner IS NULL THEN independent_since ELSE NULL END
             WHERE planet_id = ANY(CAST(:ids AS INT[]))',
            ['ids' => '{' . implode(',', $planetIds) . '}']
        );
    }

    /** The planets that count as tended right now: the owner's ship sits on them. */
    private function refreshParked(): int
    {
        $stmt = $this->db->query(
            'UPDATE planets p SET last_tended_at = now(), neglect_warned = 0, neglect_rolled_at = NULL
             WHERE p.owner > 0
               AND EXISTS (SELECT 1 FROM ships s WHERE s.ship_id = p.owner AND s.on_planet = TRUE AND s.planet_id = p.planet_id)'
        );
        return $stmt->rowCount();
    }

    // ------------------------------------------------------------------ the admin's restless switch

    /** The days a planet must go untended before it may break away (the earliest day): 30 with a base, 14 without. */
    public function markDays(bool $base): int
    {
        return $base ? $this->daysWithBase() : $this->daysWithoutBase();
    }

    /**
     * Why unrest cannot apply to a planet, or null when it can: unrest is switched off for the whole game, the database
     * update is missing, nobody owns it, an NPC owns it, it is a faction capital or relay, or the admin switched unrest
     * off for it. $unrestOn replaces the stored per-planet switch (the editor asks with the box as submitted).
     */
    public function unrestBlocker(int $planetId, ?bool $unrestOn = null): ?string
    {
        if (!$this->enabled()) {
            return 'unrest is switched off for the whole game (Admin -> Settings -> Planets)';
        }
        if (!$this->available()) {
            return 'the database update add_planet_independence is not applied';
        }
        $role = $this->db->hasColumn('planets', 'faction_role') ? 'p.faction_role' : 'NULL';
        $unrest = $this->db->hasColumn('planets', 'unrest_enabled') ? 'p.unrest_enabled' : 'TRUE';
        $row = $this->db->fetchOne(
            "SELECT p.owner, s.is_npc, $role AS role, $unrest AS unrest FROM planets p LEFT JOIN ships s ON s.ship_id = p.owner WHERE p.planet_id = :id",
            ['id' => $planetId]
        );
        $isTrue = static fn($v): bool => !empty($v) && $v !== 'f';
        if (!$row) {
            return 'there is no such planet';
        }
        if (empty($row['owner'])) {
            return 'nobody owns it';
        }
        if ($isTrue($row['is_npc'])) {
            return 'an NPC owns it';
        }
        if ((string)($row['role'] ?? '') !== '') {
            return 'it is a faction capital or relay';
        }
        if (!($unrestOn ?? $isTrue($row['unrest']))) {
            return 'unrest is switched off for this planet';
        }
        return null;
    }

    /** Whether the planet has gone untended for as many days as its earliest day (14 without a base, 30 with one). */
    public function isPastMark(int $planetId): bool
    {
        $row = $this->db->fetchOne(
            'SELECT last_tended_at <= now() - make_interval(days => CASE WHEN base THEN ' . $this->daysWithBase() . ' ELSE ' . $this->daysWithoutBase() . ' END) AS past
             FROM planets WHERE planet_id = :id',
            ['id' => $planetId]
        );
        return $row !== null && !empty($row['past']) && $row['past'] !== 'f';
    }

    /**
     * The admin makes a planet restless now: its clock moves back to exactly its earliest day, so the daily roll begins
     * at the next run of the scheduler task. The first warning is not sent late (neglect_warned = 2), but the owner gets
     * the last one ("restless") at once, when press is available. Call unrestBlocker() first.
     */
    public function makeRestless(int $planetId): void
    {
        $p = $this->db->fetchOne('SELECT planet_id, planet_name, sector_id, owner, base FROM planets WHERE planet_id = :id AND owner > 0', ['id' => $planetId]);
        if (!$p) {
            return;
        }
        $days = $this->markDays(!empty($p['base']) && $p['base'] !== 'f');
        $this->db->execute(
            "UPDATE planets SET last_tended_at = now() - make_interval(days => $days), neglect_rolled_at = NULL, neglect_warned = 2 WHERE planet_id = :id",
            ['id' => $planetId]
        );
        $this->warn($p, 2, time());
    }

    // ------------------------------------------------------------------ a captain who starts over

    /**
     * Every planet a player owns breaks away at once, as in breakAway(): no owner, no team, derelict, 75-100 percent of its
     * fighters and torpedoes (a random share for each planet), its base left standing and its market closed. Used when a
     * captain scuttles their ship to start over (issue #273): there is no daily roll, and the planets get no news item of
     * their own (the self-destruct has one) and send no message. On a database without the update add_planet_independence
     * the planets simply turn derelict, as an Ironman wipe does. Runs in the caller's transaction.
     *
     * @return int how many planets broke away
     */
    public function breakAwayAllOf(int $ownerId): int
    {
        if (!$this->available()) {
            $n = $this->db->query('UPDATE planets SET owner = NULL, corp = 0, derelict = TRUE WHERE owner = :id', ['id' => $ownerId])->rowCount();
            PlanetMarketService::closeOwnedBy($this->db, $ownerId);
            return $n;
        }
        $rows = $this->db->fetchAll(
            'SELECT p.planet_id, p.planet_name, p.sector_id, p.owner, p.fighters, p.torps, s.character_name
             FROM planets p JOIN ships s ON s.ship_id = p.owner
             WHERE p.owner = :id ORDER BY p.planet_id FOR UPDATE OF p',
            ['id' => $ownerId]
        );
        foreach ($rows as $p) {
            $this->breakAway($p, 0, false);
        }
        PlanetMarketService::closeOwnedBy($this->db, $ownerId);
        return count($rows);
    }

    // ------------------------------------------------------------------ the scheduler task

    /** The scheduler task: a one-line summary. */
    public function tick(): string
    {
        if (!$this->enabled()) {
            return 'planet independence disabled';
        }
        if (!$this->available()) {
            return 'database update add_planet_independence not applied';
        }
        $r = $this->process();
        return "Planets warned {$r['warned']} (last warning {$r['last_warned']}), rolled {$r['rolled']}, broke away {$r['independent']}, parked ships kept {$r['parked']}";
    }

    /**
     * Send the warnings that are due and roll the daily chance of the planets that are past their earliest day.
     * @return array{warned: int, last_warned: int, rolled: int, independent: int, parked: int}
     */
    public function process(): array
    {
        $out = ['warned' => 0, 'last_warned' => 0, 'rolled' => 0, 'independent' => 0, 'parked' => 0];
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $out['parked'] = $this->refreshParked();
            $plain = $this->daysWithoutBase();
            $based = $this->daysWithBase();
            $faction = $this->db->hasColumn('planets', 'faction_role') ? ' AND p.faction_role IS NULL' : '';
            $faction .= $this->db->hasColumn('planets', 'unrest_enabled') ? ' AND p.unrest_enabled = TRUE' : '';   // the admin can switch unrest off for a planet
            $rows = $this->db->fetchAll(
                "SELECT p.planet_id, p.planet_name, p.sector_id, p.owner, p.base, p.fighters, p.torps, p.neglect_warned, s.character_name,
                        EXTRACT(EPOCH FROM (p.last_tended_at + make_interval(days => CASE WHEN p.base THEN $based ELSE $plain END))) AS breaks_epoch,
                        EXTRACT(EPOCH FROM now()) AS now_epoch, EXTRACT(EPOCH FROM p.last_tended_at) AS tended_epoch,
                        (p.neglect_rolled_at IS NULL OR p.neglect_rolled_at <= now() - interval '24 hours') AS roll_due
                 FROM planets p JOIN ships s ON s.ship_id = p.owner
                 WHERE p.owner > 0 AND s.is_npc = FALSE$faction
                 ORDER BY p.planet_id FOR UPDATE OF p"
            );
            $window = $this->warningDays() * 86400;
            foreach ($rows as $p) {
                $left = (float)$p['breaks_epoch'] - (float)$p['now_epoch'];
                $warned = (int)$p['neglect_warned'];
                if ($left <= 0) {
                    // Past the earliest day: one roll per planet per 24 hours.
                    if (!empty($p['roll_due']) && $p['roll_due'] !== 'f') {
                        $out['rolled']++;
                        if ($this->roll($this->dailyChance())) {
                            $this->breakAway($p, (int)floor(((float)$p['now_epoch'] - (float)$p['tended_epoch']) / 86400));
                            $out['independent']++;
                        } else {
                            $this->db->execute('UPDATE planets SET neglect_rolled_at = now() WHERE planet_id = :id', ['id' => (int)$p['planet_id']]);
                        }
                    }
                } elseif ($left <= 86400 && $warned < 2) {
                    $this->warn($p, 2, (int)round((float)$p['breaks_epoch']));
                    $out['last_warned']++;
                } elseif ($window > 86400 && $left <= $window && $warned < 1) {
                    $this->warn($p, 1, (int)round((float)$p['breaks_epoch']));
                    $out['warned']++;
                }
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
        return $out;
    }

    private function when(int $epoch): string
    {
        return date('Y-m-d H:i T', $epoch);
    }

    /**
     * One of the two warnings (1 first, 2 last), sent once: the planet remembers it in neglect_warned. They speak of
     * unrest and of the earliest day ($earliest), never of a date the planet will go.
     */
    private function warn(array $p, int $level, int $earliest): void
    {
        $this->db->execute('UPDATE planets SET neglect_warned = :w WHERE planet_id = :id', ['w' => $level, 'id' => (int)$p['planet_id']]);
        $name = (string)$p['planet_name'];
        $where = "$name (sector " . (int)$p['sector_id'] . ')';
        $calm = 'To calm it, land on it or open its Manage page, or move cargo, colonists or credits to or from it, or change its production.';
        if ($level === 2) {
            $this->press?->notify((int)$p['owner'], "$name is restless",
                "$where is on the brink. From " . $this->when($earliest) . " it may break away from you on any day.\n\n$calm");
            return;
        }
        $this->press?->notify((int)$p['owner'], "Unrest is growing on $name",
            "Nobody has tended $where lately and unrest is growing. If it stays untended past " . $this->when($earliest)
            . ", it may declare independence and break away from you.\n\n$calm");
    }

    /**
     * The planet breaks away: no owner, no team, derelict, 75-100 percent of its fighters and torpedoes, a news item and a
     * message. With $announce off (a captain who scuttled their ship, see breakAwayAllOf) the planet changes the same way
     * and the news and the message are left out.
     */
    private function breakAway(array $p, int $daysUntended, bool $announce = true): void
    {
        $keep = random_int(self::KEEP_MIN, self::KEEP_MAX);
        $fighters = intdiv((int)$p['fighters'] * $keep, 100);
        $torps = intdiv((int)$p['torps'] * $keep, 100);
        $r = $this->db->query(
            'UPDATE planets SET owner = NULL, corp = 0, defeated = FALSE, derelict = TRUE, fighters = :f, torps = :t,
                    independent_since = now(), neglect_warned = 0, neglect_rolled_at = NULL
             WHERE planet_id = :id AND owner = :o',
            ['f' => $fighters, 't' => $torps, 'id' => (int)$p['planet_id'], 'o' => (int)$p['owner']]
        );
        if ($r->rowCount() < 1) {
            return;
        }
        PlanetMarketService::close($this->db, (int)$p['planet_id']);   // an independent planet sells nothing (issue #158)
        if (!$announce) {
            return;
        }
        $name = (string)$p['planet_name'];
        $captain = (string)$p['character_name'];
        $this->db->execute(
            "INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'planet_independence')",
            ['h' => "Colony of $name breaks away", 't' => "The neglected colony of $name has declared independence from $captain."]
        );
        $this->press?->notify((int)$p['owner'], "$name has broken away",
            "Nobody tended $name in sector " . (int)$p['sector_id'] . " for $daysUntended days, and its unrest has boiled over: it has declared independence. "
            . 'It now belongs to nobody and keeps part of its fighters and torpedoes. Defeat its fighters and you can claim it again.');
    }
}
