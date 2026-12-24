<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * NPC planet claims during play (issue #218). Two ways an NPC faction gains a planet after the universe is built, both
 * switched by npc.planet_claims_enabled (Admin -> Settings -> Planets, on by default) and both stopped by the faction's
 * share cap:
 *
 * - Settling: Merchant Guild and Free Captain traders (NpcScriptedBrain) settle an unowned planet in the sector they are
 *   in, now and then (npc.settle_chance_pct per action, and npc.settle_cooldown_hours between two settlements by the same
 *   NPC). Never in FedSpace, a starbase sector or sector 1, and never the Federation police. The planet goes to the
 *   faction's holder NPC (NpcStartingPlanets, issue #217), so it does not change hands when a trader dies, with modest
 *   values: SETTLED_SHARE of what a starting planet of that faction gets, and no base. A system news item says so.
 * - Raids: when npc.xenobe_raid_planets is on (off by default) Xenobe raiders hunt and attack players' planets outside
 *   Xenobe Swarm rounds, by the normal planet attack, which logs it like any capture (so the "Planet captured" news item
 *   and the journalist's candidates follow by themselves). A planet they take passes to the Xenobe holder.
 *
 * The cap, npc.planet_share_cap_pct (default 15, 0 to 50, 0 = no claims), is the share of ALL planets one faction may
 * hold: the planets of its holder plus those of its NPCs.
 */
class NpcPlanetClaims
{
    /** The factions whose traders settle planets. */
    public const SETTLERS = ['guild', 'free'];

    /** The faction whose raiders may take players' planets. */
    public const RAIDER = 'xenobe';

    /** Turns a settlement costs the NPC (a planet attack costs 5 too). */
    public const SETTLE_TURNS = 5;

    /** A settled planet starts with this share of a starting planet's colonists, fighters, torpedoes and credits (no base). */
    public const SETTLED_SHARE = 0.25;

    public function __construct(private Database $db, private array $config, private NpcStartingPlanets $holders) {}

    private function setting(string $key, int|bool $default): int|bool
    {
        return $this->config['npc'][$key] ?? $default;
    }

    /** The master switch. */
    public function enabled(): bool
    {
        return (bool)$this->setting('planet_claims_enabled', true);
    }

    /** The share of all planets one faction may hold, % (0 = none). */
    public function capPct(): int
    {
        return max(0, min(50, (int)$this->setting('planet_share_cap_pct', 15)));
    }

    /** Seconds before the same NPC settles again. */
    public function settleCooldown(): int
    {
        return max(0, (int)$this->setting('settle_cooldown_hours', 12)) * 3600;
    }

    /** Whether the faction is under its cap and can gain one more planet. */
    public function hasRoom(string $faction): bool
    {
        $row = $this->db->fetchOne(
            'SELECT (SELECT COUNT(*) FROM planets p JOIN npc_profiles n ON n.ship_id = p.owner WHERE n.faction = :f) AS held,
                    (SELECT COUNT(*) FROM planets) AS total',
            ['f' => $faction]
        );
        return (int)$row['held'] < intdiv((int)$row['total'] * $this->capPct(), 100);
    }

    /**
     * Whether this NPC's turn is one to settle on: the switch is on, the faction settles, its cooldown is over
     * ($state is its npc_profiles state) and the chance comes up.
     */
    public function settleWanted(string $faction, array $state): bool
    {
        if (!$this->enabled() || !in_array($faction, self::SETTLERS, true)) {
            return false;
        }
        $next = isset($state['settle']['next_at']) ? strtotime((string)$state['settle']['next_at']) : 0;
        $chance = max(0, min(100, (int)$this->setting('settle_chance_pct', 10)));
        return $next <= time() && $chance > 0 && random_int(1, 100) <= $chance;
    }

    /**
     * Settle an unowned planet in $sector for the faction's holder, unless the sector is one of $off (FedSpace and
     * starbase sectors) or sector 1, the faction is at its cap, or no free planet is there.
     * @param int[] $off
     * @return array{planet_id: int, name: string}|null the planet settled
     */
    public function settle(string $faction, int $sector, array $off): ?array
    {
        if ($sector === 1 || in_array($sector, $off, true) || !in_array($faction, self::SETTLERS, true) || !$this->hasRoom($faction)) {
            return null;
        }
        $planet = $this->db->fetchOne(
            'SELECT planet_id, planet_name FROM planets WHERE sector_id = :s AND owner IS NULL AND NOT derelict AND NOT is_hive
             ORDER BY planet_id LIMIT 1',
            ['s' => $sector]
        );
        if (!$planet) {
            return null;
        }
        $planetId = (int)$planet['planet_id'];
        $holder = $this->holders->holderFor($faction, $sector, $planetId);
        $start = NpcStartingPlanets::PLANETS[$faction];
        $taken = $this->db->query(
            'UPDATE planets SET owner = :o, corp = 0, defeated = FALSE, colonists = :c, fighters = :f, torps = :t, credits = :cr, base = FALSE
             WHERE planet_id = :id AND owner IS NULL',
            ['o' => $holder, 'c' => (int)($start['colonists'] * self::SETTLED_SHARE), 'f' => (int)($start['fighters'] * self::SETTLED_SHARE),
                't' => (int)($start['torps'] * self::SETTLED_SHARE), 'cr' => (int)($start['credits'] * self::SETTLED_SHARE), 'id' => $planetId]
        );
        if ($taken->rowCount() < 1) {
            return null;
        }
        $name = (string)$planet['planet_name'];
        // Names only, never a sector or any resources: the same rule as the other system items.
        $this->db->execute(
            "INSERT INTO news (headline, newstext, user_id, news_type) VALUES ('Planet settled', :t, NULL, 'planet_settled')",
            ['t' => $start['holder'] . ' settled ' . $name . '.']
        );
        return ['planet_id' => $planetId, 'name' => $name];
    }

    /**
     * Whether a Xenobe raider may go after players' planets now: both switches on, the faction under its cap, and no
     * Xenobe Swarm round (the swarm raiders have their own hunt).
     */
    public function raidsAllowed(string $faction): bool
    {
        return $faction === self::RAIDER && $this->enabled() && (bool)$this->setting('xenobe_raid_planets', false)
            && !$this->swarmRound() && $this->hasRoom($faction);
    }

    /** Whether the current (latest) round is a Xenobe Swarm round or one of its variants. */
    private function swarmRound(): bool
    {
        try {
            $row = $this->db->fetchOne('SELECT game_mode FROM rounds ORDER BY round_id DESC LIMIT 1');
        } catch (\Throwable) {
            return false;   // no rounds table yet
        }
        return $row && GameRules::parentOf((string)$row['game_mode']) === 'xenobe_swarm';
    }

    /** A planet the raider just captured passes to the faction's holder, so it stays put when the raider dies. */
    public function handOver(string $faction, int $planetId, int $sector, int $raiderId): void
    {
        $holder = $this->holders->holderFor($faction, $sector, $planetId);
        $this->db->execute('UPDATE planets SET owner = :o WHERE planet_id = :id AND owner = :raider', ['o' => $holder, 'id' => $planetId, 'raider' => $raiderId]);
    }
}
