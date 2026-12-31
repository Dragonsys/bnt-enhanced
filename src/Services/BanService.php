<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Account and IP bans. A ban names a player, an IP address or range (CIDR), or both; it lasts until it expires or an
 * admin lifts it. Enforced by AccessGate (every page and API call), at web and API login, and in the API token check.
 */
class BanService
{
    /** Ban lengths offered in the admin form, in hours (null = permanent). */
    public const DURATIONS = ['24' => '1 day', '72' => '3 days', '168' => '7 days', '720' => '30 days', 'permanent' => 'Permanent'];

    public function __construct(private Database $db) {}

    /**
     * @return array{success: bool, error?: string, code?: string, ban_id?: int, message?: string}
     */
    public function ban(?int $shipId, ?string $ip, string $reason, ?int $hours): array
    {
        // A ban belongs to the account, and the account's live row is the newest one: a ship that its captain replaced
        // (StartOverService) hands the ban to the row that replaced it.
        $requested = $shipId ?: null;
        if ($requested !== null) {
            $shipId = ShipAccount::liveId($this->db, $requested);
        }
        $reason = trim($reason);
        $ip = $ip !== null ? trim($ip) : null;
        $ip = $ip === '' ? null : $ip;
        $shipId = $shipId ?: null;
        if ($reason === '') {
            return ['success' => false, 'error' => 'A reason is required', 'code' => 'REASON_REQUIRED'];
        }
        if (mb_strlen($reason) > 500) {
            return ['success' => false, 'error' => 'The reason can be at most 500 characters', 'code' => 'REASON_TOO_LONG'];
        }
        if ($shipId === null && $ip === null) {
            return ['success' => false, 'error' => 'Name a player, an IP address, or both', 'code' => 'NOTHING_TO_BAN'];
        }
        if ($hours !== null && $hours <= 0) {
            return ['success' => false, 'error' => 'Invalid ban length', 'code' => 'INVALID_DURATION'];
        }
        $name = null;
        if ($shipId !== null) {
            $ship = $this->db->fetchOne('SELECT ship_id, character_name, is_npc FROM ships WHERE ship_id = :id', ['id' => $shipId]);
            if (!$ship) {
                return ['success' => false, 'error' => 'No such player', 'code' => 'PLAYER_NOT_FOUND'];
            }
            if (!empty($ship['is_npc'])) {
                return ['success' => false, 'error' => 'NPCs are managed from the NPC pages, not banned', 'code' => 'NPC_NOT_BANNABLE'];
            }
            $name = $ship['character_name'];
            if ($shipId !== $requested) {
                $was = $this->db->fetchOne('SELECT character_name FROM ships WHERE ship_id = :id', ['id' => $requested]);
                $name .= ' (the account of ' . ($was['character_name'] ?? 'a retired ship') . ', who started over)';
            }
        }
        if ($ip !== null && !self::validIp($ip)) {
            return ['success' => false, 'error' => 'Not a valid IP address or CIDR range', 'code' => 'INVALID_IP'];
        }

        // A new ban replaces any active one on the same player or the same address.
        $this->db->execute(
            "UPDATE bans SET lifted_at = now(), lift_reason = 'Replaced by a new ban'
             WHERE lifted_at IS NULL AND (expires_at IS NULL OR expires_at > now())
               AND ((ship_id IS NOT DISTINCT FROM :sid AND ip_address IS NOT DISTINCT FROM CAST(:ip AS INET)))",
            ['sid' => $shipId, 'ip' => $ip]
        );
        $row = $this->db->fetchOne(
            'INSERT INTO bans (ship_id, ip_address, reason, expires_at)
             VALUES (:sid, CAST(:ip AS INET), :reason, ' . ($hours === null ? 'NULL' : "now() + make_interval(hours => :hours)") . ')
             RETURNING id, expires_at',
            ['sid' => $shipId, 'ip' => $ip, 'reason' => $reason] + ($hours === null ? [] : ['hours' => $hours])
        );
        $who = implode(' and ', array_filter([$name, $ip !== null ? "IP $ip" : null]));
        $until = $row['expires_at'] ? 'until ' . date('M j, g:i A', strtotime((string)$row['expires_at'])) : 'permanently';
        return ['success' => true, 'ban_id' => (int)$row['id'], 'message' => "$who banned $until"];
    }

    /** @return array{success: bool, error?: string, code?: string, message?: string} */
    public function lift(int $banId, string $note = ''): array
    {
        $ok = $this->db->execute(
            "UPDATE bans SET lifted_at = now(), lift_reason = :note WHERE id = :id AND lifted_at IS NULL",
            ['id' => $banId, 'note' => trim($note) !== '' ? mb_substr(trim($note), 0, 500) : 'Lifted by an admin']
        );
        if (!$ok) {
            return ['success' => false, 'error' => 'No such active ban', 'code' => 'NOT_FOUND'];
        }
        // An account ban is lifted for the whole account: a ban on an earlier row of the chain would go on blocking it.
        $ban = $this->db->fetchOne('SELECT ship_id FROM bans WHERE id = :id', ['id' => $banId]);
        $message = 'Ban lifted';
        if ($ban && $ban['ship_id'] !== null) {
            $shipId = (int)$ban['ship_id'];
            $ids = ShipAccount::chainIds($this->db, $shipId);
            if (count($ids) > 1) {
                $this->db->execute(
                    "UPDATE bans SET lifted_at = now(), lift_reason = 'Lifted with the ban on the same account'
                     WHERE lifted_at IS NULL AND (expires_at IS NULL OR expires_at > now()) AND ship_id = ANY(CAST(:ids AS INT[]))",
                    ['ids' => '{' . implode(',', $ids) . '}']
                );
                $live = $this->db->fetchOne('SELECT character_name FROM ships WHERE ship_id = :id', ['id' => ShipAccount::liveId($this->db, $shipId)]);
                $message = 'Ban lifted for the account of ' . ($live['character_name'] ?? 'this captain');
            }
        }
        return ['success' => true, 'message' => $message];
    }

    /** The active ban covering this player or address, if any (the longest one first). */
    public function activeFor(?int $shipId, ?string $ip): ?array
    {
        $where = [];
        $params = [];
        $with = '';
        if ($shipId) {
            // Any ban on a row of the account counts, the live row's own and those on the rows it replaced.
            if (ShipAccount::available($this->db)) {
                $with = ShipAccount::ACCOUNT_CTE . ' ';
                $where[] = 'b.ship_id IN (SELECT ship_id FROM acct)';
            } else {
                $where[] = 'b.ship_id = :sid';
            }
            $params['sid'] = $shipId;
        }
        if ($ip !== null && $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $where[] = '(b.ip_address IS NOT NULL AND CAST(:ip AS INET) <<= b.ip_address)';
            $params['ip'] = $ip;
        }
        if (!$where) {
            return null;
        }
        try {
            $row = $this->db->fetchOne(
                $with . 'SELECT b.*, s.character_name FROM bans b LEFT JOIN ships s ON s.ship_id = b.ship_id
                 WHERE b.lifted_at IS NULL AND (b.expires_at IS NULL OR b.expires_at > now()) AND (' . implode(' OR ', $where) . ')
                 ORDER BY b.expires_at DESC NULLS FIRST LIMIT 1',
                $params
            );
        } catch (\Throwable) {
            return null;   // migration not applied yet
        }
        return $row ?: null;
    }

    /** Active bans, newest first. */
    public function active(): array
    {
        return $this->db->fetchAll(
            'SELECT b.*, s.character_name FROM bans b LEFT JOIN ships s ON s.ship_id = b.ship_id
             WHERE b.lifted_at IS NULL AND (b.expires_at IS NULL OR b.expires_at > now())
             ORDER BY b.created_at DESC, b.id DESC'
        );
    }

    /** Lifted and expired bans, newest first. */
    public function history(int $limit = 50): array
    {
        return $this->db->fetchAll(
            'SELECT b.*, s.character_name FROM bans b LEFT JOIN ships s ON s.ship_id = b.ship_id
             WHERE b.lifted_at IS NOT NULL OR b.expires_at <= now()
             ORDER BY b.created_at DESC, b.id DESC LIMIT :lim',
            ['lim' => max(1, min($limit, 200))]
        );
    }

    /** Ship ids with an active account ban (for the admin player list). */
    public function bannedShipIds(): array
    {
        return array_map('intval', array_column($this->db->fetchAll(
            'SELECT DISTINCT ship_id FROM bans WHERE ship_id IS NOT NULL AND lifted_at IS NULL AND (expires_at IS NULL OR expires_at > now())'
        ), 'ship_id'));
    }

    /** What the banned player is told. */
    public static function describe(array $ban): string
    {
        $until = $ban['expires_at'] ? 'until ' . date('M j, Y g:i A', strtotime((string)$ban['expires_at'])) : 'permanently';
        $what = $ban['ship_id'] ? 'This account is suspended' : 'Access from your network is suspended';
        return "$what $until. Reason: {$ban['reason']}";
    }

    /** An IPv4/IPv6 address, or a CIDR range of one. */
    public static function validIp(string $ip): bool
    {
        $parts = explode('/', $ip, 2);
        if (!filter_var($parts[0], FILTER_VALIDATE_IP)) {
            return false;
        }
        if (!isset($parts[1])) {
            return true;
        }
        $max = filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : 32;
        return ctype_digit($parts[1]) && (int)$parts[1] <= $max;
    }
}
