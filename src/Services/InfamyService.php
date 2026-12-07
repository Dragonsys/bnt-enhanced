<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Pirate Havens: Infamy, the only thing that wins the round. Trading earns none.
 *
 * - Destroying a ship: KILL_PLAYER plus a tenth of the captain's score, or KILL_NPC for an NPC.
 * - Raiding a planet: CAPTURE_PLAYER for taking a captain's planet (CAPTURE_OTHER for an unowned or NPC one), RAID for
 *   knocking out a planet's base without taking it.
 * - Claiming a bounty: one point per BOUNTY_CREDITS credits paid.
 * - Every captain carries an automatic bounty of `infamy.bounty_per_score` credits per score point, refreshed by the
 *   round check (bounties.infamy; it counts with the Federation's on the bounty board). Any killer claims it, Outlaws
 *   included (BountyService::claim), so pirates keep earning Infamy from bounties.
 *
 * Only in rounds with `infamy.enabled`. A team's Infamy is the sum of its members'.
 *
 * Bounty Target (the variant, `infamy.bounty_basis` = infamy): the automatic bounty is `bounty_per_infamy` credits per
 * point of Infamy, a destroyed captain's Infamy and price are wiped (wipe()), and the team whose open bounties
 * (teamBounties(), not counting its own) reach `bounty_target` wins.
 */
class InfamyService
{
    public const KILL_PLAYER = 100;
    public const KILL_NPC = 25;
    public const CAPTURE_PLAYER = 75;
    public const CAPTURE_OTHER = 25;
    public const RAID = 10;
    public const BOUNTY_CREDITS = 1000;

    public function __construct(private Database $db, private array $config) {}

    public function enabled(): bool
    {
        return !empty($this->config['infamy']['enabled']);
    }

    /** Infamy for destroying $target (and for the bounty paid). @return int points earned */
    public function kill(array $ship, array $target, int $bountyPaid = 0): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        $points = !empty($target['is_npc']) ? self::KILL_NPC : self::KILL_PLAYER + intdiv(max(0, (int)($target['score'] ?? 0)), 10);
        // Bounty Target: a destroyed captain loses their price (the killer has just collected it).
        if ($this->byInfamy() && empty($target['is_npc'])) {
            $this->wipe((int)$target['ship_id']);
        }
        return $this->add((int)$ship['ship_id'], $points + intdiv(max(0, $bountyPaid), self::BOUNTY_CREDITS));
    }

    /** Infamy for a planet attack: captured, or its base knocked out. @return int points earned */
    public function raid(array $ship, int $ownerId, bool $captured): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        if (!$captured) {
            return $this->add((int)$ship['ship_id'], self::RAID);
        }
        $human = $ownerId > 0 && !(bool)($this->db->fetchOne('SELECT is_npc FROM ships WHERE ship_id = :id', ['id' => $ownerId])['is_npc'] ?? true);
        return $this->add((int)$ship['ship_id'], $human ? self::CAPTURE_PLAYER : self::CAPTURE_OTHER);
    }

    /** Bounty Target: a destroyed captain's Infamy and the Havens' open bounty on them are gone. */
    public function wipe(int $shipId): void
    {
        $this->db->execute('UPDATE ships SET infamy = 0 WHERE ship_id = :id', ['id' => $shipId]);
        $this->db->execute('DELETE FROM bounties WHERE infamy AND claimed_by IS NULL AND target_id = :id', ['id' => $shipId]);
    }

    private function add(int $shipId, int $points): int
    {
        if ($points > 0) {
            $this->db->execute('UPDATE ships SET infamy = infamy + :p WHERE ship_id = :id AND is_npc = FALSE', ['p' => $points, 'id' => $shipId]);
        }
        return $points;
    }

    /** Bounty Target: the Havens' bounty follows a captain's Infamy (and is lost when they are destroyed), not their score. */
    public function byInfamy(): bool
    {
        return ($this->config['infamy']['bounty_basis'] ?? 'score') === 'infamy';
    }

    /**
     * Set every captain's automatic bounty: `bounty_per_score` credits per point of score, or in Bounty Target
     * `bounty_per_infamy` per point of Infamy (a destroyed captain's Infamy is wiped first). @return int bounties now open
     */
    public function refreshBounties(): int
    {
        $infamy = $this->byInfamy();
        $rate = $infamy ? (int)($this->config['infamy']['bounty_per_infamy'] ?? 1000) : (int)($this->config['infamy']['bounty_per_score'] ?? 100);
        if ($infamy) {
            $this->db->execute('UPDATE ships SET infamy = 0 WHERE ship_destroyed = TRUE AND is_npc = FALSE AND infamy <> 0');
        }
        $this->db->execute('DELETE FROM bounties WHERE infamy AND claimed_by IS NULL');
        if ($rate <= 0) {
            return 0;
        }
        $basis = $infamy ? 'infamy' : 'score';
        $this->db->execute(
            "INSERT INTO bounties (target_id, placed_by, amount, infamy)
             SELECT ship_id, NULL, $basis * :r, TRUE FROM ships WHERE is_npc = FALSE AND ship_destroyed = FALSE AND $basis > 0",
            ['r' => $rate]
        );
        return (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM bounties WHERE infamy AND claimed_by IS NULL')['c'];
    }

    /** Teams by Infamy, most first: the standings with each team's Infamy. @return list<array> */
    public function teams(array $standings): array
    {
        $by = array_column($this->db->fetchAll('SELECT ship_id, infamy FROM ships WHERE is_npc = FALSE'), 'infamy', 'ship_id');
        foreach ($standings as &$t) {
            $t['infamy'] = 0;
            foreach ($t['members'] as &$m) {
                $m['infamy'] = (int)($by[$m['ship_id']] ?? 0);
                $t['infamy'] += $m['infamy'];
            }
            unset($m);
        }
        unset($t);
        usort($standings, fn($a, $b) => [$b['infamy'], $b['score'], $a['name']] <=> [$a['infamy'], $a['score'], $b['name']]);
        return $standings;
    }

    /**
     * Bounty Target: teams by the price on their captains' heads, most first: every open bounty on a member (the
     * Havens', the Federation's and players'), except those the member's own team (or the member) placed.
     * @return list<array> the standings with each team's and member's bounty
     */
    public function teamBounties(array $standings): array
    {
        $by = array_column($this->db->fetchAll(
            'SELECT s.ship_id, COALESCE(SUM(b.amount), 0) AS bounty FROM ships s
             JOIN bounties b ON b.target_id = s.ship_id AND ' . BountyService::OPEN . '
             LEFT JOIN ships p ON p.ship_id = b.placed_by
             WHERE s.is_npc = FALSE AND (b.placed_by IS NULL OR (b.placed_by <> s.ship_id AND (s.team = 0 OR p.team IS DISTINCT FROM s.team)))
             GROUP BY s.ship_id'
        ), 'bounty', 'ship_id');
        foreach ($standings as &$t) {
            $t['bounty'] = 0;
            foreach ($t['members'] as &$m) {
                $m['bounty'] = (int)($by[$m['ship_id']] ?? 0);
                $t['bounty'] += $m['bounty'];
            }
            unset($m);
        }
        unset($t);
        usort($standings, fn($a, $b) => [$b['bounty'], $b['score'], $a['name']] <=> [$a['bounty'], $a['score'], $b['name']]);
        return $standings;
    }

    /** The Most Wanted board: the most infamous captains and the bounty on each. */
    public function mostWanted(int $limit = 10): array
    {
        return $this->db->fetchAll(
            "SELECT s.ship_id, s.character_name, s.infamy, s.sector, t.team_name,
                    COALESCE((SELECT SUM(b.amount) FROM bounties b WHERE b.target_id = s.ship_id AND " . BountyService::OPEN . '), 0) AS bounty
             FROM ships s LEFT JOIN teams t ON t.id = s.team
             WHERE s.is_npc = FALSE AND s.ship_destroyed = FALSE AND s.infamy > 0
             ORDER BY s.infamy DESC, s.character_name LIMIT :n',
            ['n' => $limit]
        );
    }
}
