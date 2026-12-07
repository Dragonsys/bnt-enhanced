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

    private function add(int $shipId, int $points): int
    {
        if ($points > 0) {
            $this->db->execute('UPDATE ships SET infamy = infamy + :p WHERE ship_id = :id AND is_npc = FALSE', ['p' => $points, 'id' => $shipId]);
        }
        return $points;
    }

    /** Set every captain's automatic bounty from their score. @return int bounties now open */
    public function refreshBounties(): int
    {
        $rate = (int)($this->config['infamy']['bounty_per_score'] ?? 100);
        $this->db->execute('DELETE FROM bounties WHERE infamy AND claimed_by IS NULL');
        if ($rate <= 0) {
            return 0;
        }
        $this->db->execute(
            'INSERT INTO bounties (target_id, placed_by, amount, infamy)
             SELECT ship_id, NULL, score * :r, TRUE FROM ships WHERE is_npc = FALSE AND ship_destroyed = FALSE AND score > 0',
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
