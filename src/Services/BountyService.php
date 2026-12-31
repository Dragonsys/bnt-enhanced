<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Federation and player bounties. The only bounty payout path in the game
 * (Combat::collectBounty delegates here).
 */
class BountyService
{
    /** SQL condition for a bounty that can still be claimed (alias b). */
    public const OPEN = 'b.claimed_by IS NULL AND b.expired_at IS NULL AND (b.expires_at IS NULL OR b.expires_at > now())';

    private ?PlayerAlerts $alerts = null;

    public function __construct(private Database $db, private AlignmentRules $rules) {}

    private ?BadgeService $badges = null;

    /** The first bounty a captain collects earns the Bounty Hunter badge (issue #267). */
    public function setBadges(BadgeService $badges): void
    {
        $this->badges = $badges;
    }

    /** Tell a player when a bounty is placed on them (issue #276). */
    public function setAlerts(PlayerAlerts $alerts): void
    {
        $this->alerts = $alerts;
    }

    /** Days a player bounty stays open (0 = never expires). */
    public function lifetimeDays(): int
    {
        return max(0, (int)$this->rules->config('player_bounty_days', 30));
    }

    /** Percentage of an expired player bounty paid back to the placer's IGB account. */
    public function refundPct(): int
    {
        return min(100, max(0, (int)$this->rules->config('player_bounty_expiry_refund_pct', 50)));
    }

    /** Extra charge, as a percentage of the bounty, for keeping the placer's name hidden. */
    public function anonymousFeePct(): int
    {
        return max(0, (int)$this->rules->config('anonymous_bounty_fee_pct', 10));
    }

    public function anonymousFee(int $amount): int
    {
        return (int)ceil($amount * $this->anonymousFeePct() / 100);
    }

    /** SQL test for a ship held out of play (a retired NPC: planet holder, hive mind, faction command): never Wanted, never reachable. */
    public const RETIRED_NPC_SQL = "EXISTS (SELECT 1 FROM npc_profiles r WHERE r.ship_id = %s AND (r.state ->> 'retired') IS NOT NULL)";

    /** True for a retired NPC: docked and out of play, so it can carry no Federation bounty and take no new player bounty. */
    public function isRetiredNpc(int $shipId): bool
    {
        return (bool)$this->db->fetchOne(
            'SELECT 1 AS x WHERE ' . sprintf(self::RETIRED_NPC_SQL, ':id'),
            ['id' => $shipId]
        );
    }

    /** Create or refresh the single open Federation bounty on a Wanted ship. */
    public function setFederationBounty(int $targetId, int $alignment): int
    {
        $amount = $this->rules->federationBounty($alignment);
        $this->clearFederationBounty($targetId);
        $this->db->execute(
            'INSERT INTO bounties (target_id, placed_by, amount) VALUES (:t, NULL, :a)',
            ['t' => $targetId, 'a' => $amount]
        );
        return $amount;
    }

    public function clearFederationBounty(int $targetId): void
    {
        $this->db->execute(
            'DELETE FROM bounties WHERE target_id = :t AND placed_by IS NULL AND claimed_by IS NULL AND NOT infamy',
            ['t' => $targetId]
        );
    }

    /**
     * Fund a player bounty from the placer's IGB balance. Only refunded in part (refundPct) if it expires unclaimed.
     * An anonymous bounty costs anonymousFee() on top and never shows the placer's name to players.
     * @return array{success: bool, error?: string, amount?: int, fee?: int, anonymous?: bool, expires_at?: ?string}
     */
    public function place(int $placerId, int $targetId, int $amount, bool $anonymous = false): array
    {
        $min = (int)$this->rules->config('player_bounty_minimum', 10000);
        if ($placerId === $targetId) {
            return ['success' => false, 'error' => 'You cannot place a bounty on yourself'];
        }
        if ($amount < $min) {
            return ['success' => false, 'error' => 'Minimum bounty is ' . number_format($min) . ' credits'];
        }
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $placer = $this->db->fetchOne('SELECT is_npc FROM ships WHERE ship_id = :id', ['id' => $placerId]);
            if (!$placer || $placer['is_npc']) {
                throw new \DomainException('This account cannot place bounties');
            }
            $target = $this->db->fetchOne(
                'SELECT ship_id FROM ships WHERE ship_id = :id AND ship_destroyed = FALSE',
                ['id' => $targetId]
            );
            if (!$target) {
                throw new \DomainException('Target not found');
            }
            if ($this->isRetiredNpc($targetId)) {
                throw new \DomainException("That captain can't be reached");
            }
            $account = $this->db->fetchOne(
                'SELECT balance FROM ibank_accounts WHERE ship_id = :id FOR UPDATE',
                ['id' => $placerId]
            );
            $fee = $anonymous ? $this->anonymousFee($amount) : 0;
            if (!$account || (int)$account['balance'] < $amount + $fee) {
                throw new \DomainException($fee > 0
                    ? 'Insufficient IGB balance (an anonymous bounty costs ' . number_format($amount + $fee) . ' credits)'
                    : 'Insufficient IGB balance');
            }
            $this->db->execute(
                'UPDATE ibank_accounts SET balance = balance - :a WHERE ship_id = :id',
                ['a' => $amount + $fee, 'id' => $placerId]
            );
            $days = $this->lifetimeDays();
            $row = $this->db->fetchOne(
                'INSERT INTO bounties (target_id, placed_by, amount, anonymous, expires_at)
                 VALUES (:t, :p, :a, :anon, CASE WHEN :d > 0 THEN now() + make_interval(days => :d2) END) RETURNING expires_at',
                ['t' => $targetId, 'p' => $placerId, 'a' => $amount, 'anon' => $anonymous ? 'true' : 'false', 'd' => $days, 'd2' => $days]
            );
            if ($own) {
                $pdo->commit();
            }
            $this->tellTarget($placerId, $targetId, $amount, $anonymous);
            return ['success' => true, 'amount' => $amount, 'fee' => $fee, 'anonymous' => $anonymous, 'expires_at' => $row['expires_at'] ?? null];
        } catch (\DomainException $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** The message to the target. It never carries the placer's name when the bounty is anonymous. */
    private function tellTarget(int $placerId, int $targetId, int $amount, bool $anonymous): void
    {
        if ($this->alerts === null) {
            return;
        }
        $placer = $this->db->fetchOne('SELECT ship_id, character_name FROM ships WHERE ship_id = :id', ['id' => $placerId]);
        if ($placer) {
            $this->alerts->bountyPlaced($targetId, $placer, $amount, $anonymous);
        }
    }

    public function openTotal(int $targetId): int
    {
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(b.amount), 0) AS total FROM bounties b WHERE b.target_id = :t AND ' . self::OPEN,
            ['t' => $targetId]
        );
        return (int)$row['total'];
    }

    /**
     * Pay out all open bounties on a destroyed ship to its killer.
     * Neutral-or-better killers claim every open bounty; Outlaws claim only the Pirate Havens score bounty (bounties.infamy),
     * so Federation and player bounties stay open for a lawful hunter. Never on a team-mate.
     * Returns the credits paid (0 if ineligible; bounties stay open).
     */
    public function claim(int $killerId, int $targetId): int
    {
        $killer = $this->db->fetchOne('SELECT ship_id, alignment, team FROM ships WHERE ship_id = :id', ['id' => $killerId]);
        $target = $this->db->fetchOne('SELECT ship_id, team FROM ships WHERE ship_id = :id', ['id' => $targetId]);
        if (!$killer || !$target || $killerId === $targetId) {
            return 0;
        }
        if ((int)$killer['team'] !== 0 && (int)$killer['team'] === (int)$target['team']) {
            return 0;
        }
        $which = $this->rules->isLawAbiding((int)$killer['alignment']) ? '' : ' AND b.infamy';
        $total = (int)$this->db->fetchOne(
            'SELECT COALESCE(SUM(b.amount), 0) AS total FROM bounties b WHERE b.target_id = :t AND ' . self::OPEN . $which,
            ['t' => $targetId]
        )['total'];
        if ($total <= 0) {
            return 0;
        }
        $paid = (int)floor($total * $this->rules->bountyPayoutFactor((int)$killer['alignment']));
        $this->db->execute(
            'UPDATE bounties b SET claimed_by = :k, claimed_at = now() WHERE b.target_id = :t AND ' . self::OPEN . $which,
            ['k' => $killerId, 't' => $targetId]
        );
        $this->db->execute('UPDATE ships SET credits = credits + :a WHERE ship_id = :id', ['a' => $paid, 'id' => $killerId]);
        $this->badges?->award($killerId, 'bounty_hunter');
        return $paid;
    }

    /**
     * Open bounties on one ship for display to players: anonymous placers are hidden
     * (placed_by and placed_by_name are null, anonymous is true).
     */
    public function openOn(int $targetId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT b.id, b.amount, b.placed_by, b.anonymous, b.infamy, b.created_at, b.expires_at, s.character_name AS placed_by_name
             FROM bounties b LEFT JOIN ships s ON s.ship_id = b.placed_by
             WHERE b.target_id = :t AND ' . self::OPEN . ' ORDER BY b.amount DESC, b.id',
            ['t' => $targetId]
        );
        return array_map([$this, 'publicRow'], $rows);
    }

    /**
     * The public bounty board: one entry per wanted ship, largest total first. A Wanted or Pirate captain seen in the
     * last alignment.last_seen_hours (by police, Federation scanners or a scan) shows where and when.
     * @return list<array{target_id:int, character_name:string, ship_name:?string, tier:string, total:int, federation:int,
     *   player:int, count:int, placers:list<string>, anonymous:int, expires_at:?string, last_seen_sector:?int, last_seen_at:?string}>
     */
    public function board(int $limit = 50): array
    {
        $rows = $this->db->fetchAll(
            'SELECT b.target_id, t.character_name, t.ship_name, t.alignment, b.amount, b.placed_by, b.anonymous, b.expires_at,
                    CASE WHEN (t.wanted_until > now() OR t.alignment < :pirate) AND t.last_known_at > now() - make_interval(hours => :h)
                         THEN t.last_known_sector END AS last_seen_sector,
                    CASE WHEN (t.wanted_until > now() OR t.alignment < :pirate2) AND t.last_known_at > now() - make_interval(hours => :h2)
                         THEN t.last_known_at END AS last_seen_at,
                    p.character_name AS placed_by_name
             FROM bounties b
             JOIN ships t ON t.ship_id = b.target_id AND t.ship_destroyed = FALSE
             LEFT JOIN ships p ON p.ship_id = b.placed_by
             WHERE ' . self::OPEN . '
             ORDER BY b.target_id, b.amount DESC, b.id',
            ['pirate' => $pirate = (int)($this->rules->config('tiers', [])['outlaw'] ?? -999), 'pirate2' => $pirate,
             'h' => $hours = max(1, (int)$this->rules->config('last_seen_hours', 48)), 'h2' => $hours]
        );
        $board = [];
        foreach ($rows as $r) {
            $id = (int)$r['target_id'];
            $board[$id] ??= ['target_id' => $id, 'character_name' => (string)$r['character_name'], 'ship_name' => $r['ship_name'],
                'tier' => $this->rules->label((int)$r['alignment']), 'total' => 0, 'federation' => 0, 'player' => 0, 'count' => 0,
                'placers' => [], 'anonymous' => 0, 'expires_at' => null,
                'last_seen_sector' => $r['last_seen_sector'] === null ? null : (int)$r['last_seen_sector'],
                'last_seen_at' => $r['last_seen_at']];
            $e = &$board[$id];
            $amount = (int)$r['amount'];
            $e['total'] += $amount;
            $e['count']++;
            if ($r['placed_by'] === null) {
                $e['federation'] += $amount;
            } else {
                $e['player'] += $amount;
                if ($r['anonymous']) {
                    $e['anonymous']++;
                } elseif (!in_array($r['placed_by_name'], $e['placers'], true)) {
                    $e['placers'][] = (string)$r['placed_by_name'];
                }
                if ($r['expires_at'] !== null && ($e['expires_at'] === null || $r['expires_at'] < $e['expires_at'])) {
                    $e['expires_at'] = $r['expires_at'];   // soonest expiring player bounty
                }
            }
            unset($e);
        }
        usort($board, fn($a, $b) => [$b['total'], $a['target_id']] <=> [$a['total'], $b['target_id']]);
        return array_slice($board, 0, max(1, $limit));
    }

    /** Bounties a player has placed, newest first, with their state: open, claimed or expired. */
    public function placedBy(int $placerId, int $limit = 25): array
    {
        $rows = $this->db->fetchAll(
            'SELECT b.id, b.target_id, t.character_name AS target_name, b.amount, b.anonymous, b.created_at, b.expires_at,
                    b.claimed_at, b.expired_at, b.refunded, c.character_name AS claimed_by_name
             FROM bounties b
             LEFT JOIN ships t ON t.ship_id = b.target_id
             LEFT JOIN ships c ON c.ship_id = b.claimed_by
             WHERE b.placed_by = :p ORDER BY b.created_at DESC, b.id DESC LIMIT ' . max(1, $limit),
            ['p' => $placerId]
        );
        foreach ($rows as &$r) {
            $r['state'] = $r['claimed_at'] !== null ? 'claimed'
                : ($r['expired_at'] !== null || ($r['expires_at'] !== null && strtotime((string)$r['expires_at']) <= time()) ? 'expired' : 'open');
            $r['anonymous'] = (bool)$r['anonymous'];
            $r['amount'] = (int)$r['amount'];
            $r['refunded'] = (int)$r['refunded'];
        }
        return $rows;
    }

    /**
     * Close player bounties past their expiry and pay refundPct() of each back to the placer's IGB
     * account (or ship credits if they have none). Federation bounties never expire: they follow Wanted status.
     * @return array{expired: int, refunded: int}
     */
    public function expireDue(): array
    {
        $pct = $this->refundPct();
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
        $rows = $this->db->fetchAll(
            'UPDATE bounties SET expired_at = now(), refunded = FLOOR(amount * :pct / 100)
             WHERE placed_by IS NOT NULL AND claimed_by IS NULL AND expired_at IS NULL
               AND expires_at IS NOT NULL AND expires_at <= now()
             RETURNING placed_by, refunded',
            ['pct' => $pct]
        );
        $total = $this->refundPlacers($rows);
        if ($own) {
            $pdo->commit();
        }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['expired' => count($rows), 'refunded' => $total];
    }

    /**
     * Pay each placer the refund their bounty was closed with (to the IGB account, or to the ship's credits when it has
     * none). Returns the credits paid back in all.
     * @param list<array{placed_by: mixed, refunded: mixed}> $rows
     */
    private function refundPlacers(array $rows): int
    {
        $total = 0;
        foreach ($rows as $r) {
            $refund = (int)$r['refunded'];
            if ($refund <= 0) {
                continue;
            }
            $total += $refund;
            $toBank = $this->db->execute('UPDATE ibank_accounts SET balance = balance + :a WHERE ship_id = :id',
                ['a' => $refund, 'id' => (int)$r['placed_by']]);
            if (!$toBank) {
                $this->db->execute('UPDATE ships SET credits = credits + :a WHERE ship_id = :id', ['a' => $refund, 'id' => (int)$r['placed_by']]);
            }
        }
        return $total;
    }

    /**
     * Cancel every open bounty on a ship whose captain scuttled it to start over: nobody collects anything. A player
     * bounty is closed the way an expired one is, so its placer gets the same refund back (refundPct(), 50 percent by
     * default) and nobody can make a bounty vanish for free; Federation and Pirate Havens bounties belong to the Wanted
     * status and the infamy the restart wipes, so they are deleted. Runs in the caller's transaction, or its own.
     * @return array{cancelled: int, refunded: int} the player bounties closed and the credits paid back to their placers
     */
    public function cancelOn(int $targetId): array
    {
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $rows = $this->db->fetchAll(
                'UPDATE bounties SET expired_at = now(), refunded = FLOOR(amount * :pct / 100)
                 WHERE target_id = :t AND placed_by IS NOT NULL AND claimed_by IS NULL AND expired_at IS NULL
                 RETURNING placed_by, refunded',
                ['pct' => $this->refundPct(), 't' => $targetId]
            );
            $refunded = $this->refundPlacers($rows);
            $this->db->execute('DELETE FROM bounties WHERE target_id = :t AND placed_by IS NULL AND claimed_by IS NULL', ['t' => $targetId]);
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['cancelled' => count($rows), 'refunded' => $refunded];
    }

    private function publicRow(array $r): array
    {
        $r['anonymous'] = (bool)$r['anonymous'];
        $r['amount'] = (int)$r['amount'];
        $r['source'] = !empty($r['infamy']) ? 'havens' : ($r['placed_by'] === null ? 'federation' : 'player');   // havens: Pirate Havens' score bounty
        if ($r['anonymous']) {
            $r['placed_by'] = null;
            $r['placed_by_name'] = null;
        }
        return $r;
    }
}
