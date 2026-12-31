<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Which ship row is an account's live one (GitHub issue #328). A captain whose ship was destroyed for good starts over on
 * a brand-new ship row (StartOverService), and the retired row points at its replacement with ships.replaced_by. A player
 * may do that more than once, so the rows form a chain: retired -> retired -> live. An account's bans belong to the live row,
 * and a ban on any row of the chain still applies to it.
 *
 * Before the database update add_ship_replaced_by there is no link: every row is its own account.
 */
final class ShipAccount
{
    /** Longest chain followed; a loop (which nothing should ever create) ends here too. */
    public const MAX_HOPS = 50;

    /** Whether the database update that adds ships.replaced_by has been applied. */
    public static function available(Database $db): bool
    {
        try {
            return $db->hasColumn('ships', 'replaced_by');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The row the account plays on now: follows replaced_by from this ship until a row has no replacement. */
    public static function liveId(Database $db, int $shipId): int
    {
        if (!self::available($db)) {
            return $shipId;
        }
        $seen = [$shipId => true];
        $id = $shipId;
        for ($i = 0; $i < self::MAX_HOPS; $i++) {
            $row = $db->fetchOne('SELECT replaced_by FROM ships WHERE ship_id = :id', ['id' => $id]);
            $next = $row['replaced_by'] ?? null;
            if ($next === null || isset($seen[(int)$next])) {
                break;   // the live row, or a loop: stop where we are
            }
            $id = (int)$next;
            $seen[$id] = true;
        }
        return $id;
    }

    /**
     * A recursive query (it needs :sid) that leaves `acct`: every row of the account this ship belongs to, the live row and
     * each retired row that leads to it. It first follows replaced_by forward to the live row, then collects every row that
     * leads there. Both steps use UNION, so a loop cannot run away. BanService::activeFor puts it in front of its own query.
     */
    public const ACCOUNT_CTE = 'WITH RECURSIVE fwd(ship_id) AS (
            SELECT CAST(:sid AS INT)
            UNION
            SELECT s.replaced_by FROM ships s JOIN fwd f ON s.ship_id = f.ship_id WHERE s.replaced_by IS NOT NULL
        ), acct(ship_id) AS (
            SELECT ship_id FROM fwd
            UNION
            SELECT s.ship_id FROM ships s JOIN acct a ON s.replaced_by = a.ship_id
        )';

    /**
     * Every row of the account (this ship included, even when it is not linked).
     * @return int[]
     */
    public static function chainIds(Database $db, int $shipId): array
    {
        if (!self::available($db)) {
            return [$shipId];
        }
        $rows = $db->fetchAll(self::ACCOUNT_CTE . ' SELECT ship_id FROM acct', ['sid' => $shipId]);
        $ids = array_map('intval', array_column($rows, 'ship_id'));
        $ids[] = $shipId;
        return array_values(array_unique($ids));
    }

    /** The live row's id and name when this ship has been replaced, otherwise null. @return ?array{ship_id: int, character_name: string} */
    public static function replacement(Database $db, int $shipId): ?array
    {
        $live = self::liveId($db, $shipId);
        if ($live === $shipId) {
            return null;
        }
        $row = $db->fetchOne('SELECT ship_id, character_name FROM ships WHERE ship_id = :id', ['id' => $live]);
        return $row ? ['ship_id' => (int)$row['ship_id'], 'character_name' => (string)$row['character_name']] : null;
    }
}
