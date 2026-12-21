<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * The one search box (GitHub issue #263). One query finds, grouped by kind and each result with the page it opens:
 *
 *  - players: every captain still flying, by name (as the player search always did);
 *  - planets, by name, only the ones this captain may see: their own, the ones teammates share with the team (the same
 *    list as the Planets page), the ones in the sector they are in (the Scan page lists them) and the ones they have
 *    scanned before (planet_scans, issue #159; skipped until the admin applies that database update). No other
 *    player's planet appears, however the name matches;
 *  - sectors, by number ("12", "sector 12") or by name. Everything the galaxy map shows and no more: under Blind
 *    Navigation (issue #79) a sector this ship has not charted has no name to search and is found by its number only,
 *    as "Sector N (not charted)";
 *  - messages, only the captain's own: not deleted by them, found by subject or by the other party's name.
 *
 * Queries use prepared statements; the text is ILIKE with its wildcards (% _ \) escaped so they match themselves, at
 * least MIN_LENGTH characters (one digit finds the sector with that number) and at most MAX_LENGTH, and each kind
 * returns at most PER_KIND rows (it says when there are more).
 */
final class SearchService
{
    public const MIN_LENGTH = 2;
    public const MAX_LENGTH = 50;
    public const PER_KIND = 10;

    public const KINDS = ['players', 'planets', 'sectors', 'messages'];

    public function __construct(private Database $db, private ?BlindNavigation $blind = null) {}

    /** The ILIKE pattern that matches $text anywhere, with the LIKE wildcards in it taken literally. */
    public static function likePattern(string $text): string
    {
        return '%' . strtr($text, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
    }

    /** The query as searched: trimmed, control characters removed, cut to MAX_LENGTH characters. */
    public static function clean(string $query): string
    {
        $query = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $query));
        return mb_substr($query, 0, self::MAX_LENGTH);
    }

    /** Whether the query is long enough to search (one digit also is: it names a sector). */
    public static function searchable(string $query): bool
    {
        $len = mb_strlen($query);
        return $len >= self::MIN_LENGTH || ($len === 1 && ctype_digit($query));
    }

    /**
     * @param array $ship the searching captain's ship row (ship_id, team, sector)
     * @return array{query:string, searched:bool, total:int, players:array, planets:array, sectors:array, messages:array, more:array<string,bool>}
     *   each kind is a list of rows with 'title', 'detail', 'url' (and kind specific fields)
     */
    public function search(array $ship, string $query): array
    {
        $query = self::clean($query);
        $out = ['query' => $query, 'searched' => false, 'total' => 0, 'players' => [], 'planets' => [], 'sectors' => [], 'messages' => [],
            'more' => array_fill_keys(self::KINDS, false)];
        if (!self::searchable($query)) {
            return $out;
        }
        $out['searched'] = true;
        foreach (self::KINDS as $kind) {
            $rows = $this->{$kind}($ship, $query);
            $out['more'][$kind] = count($rows) > self::PER_KIND;
            $out[$kind] = array_slice($rows, 0, self::PER_KIND);
            $out['total'] += count($out[$kind]);
        }
        return $out;
    }

    /** @return list<array> */
    private function players(array $ship, string $query): array
    {
        if (mb_strlen($query) < self::MIN_LENGTH) {
            return [];
        }
        $rows = $this->db->fetchAll(
            "SELECT s.ship_id, s.character_name, s.score, t.team_name,
                    (EXTRACT(EPOCH FROM (NOW() - s.last_login)) <= 300) AS is_online
             FROM ships s LEFT JOIN teams t ON s.team = t.id
             WHERE s.ship_destroyed = FALSE AND s.character_name ILIKE :q
             ORDER BY s.score DESC, s.ship_id
             LIMIT :lim",
            ['q' => self::likePattern($query), 'lim' => self::PER_KIND + 1]
        );
        return array_map(static fn(array $r): array => [
            'title' => (string)$r['character_name'],
            'detail' => 'Score ' . number_format((int)$r['score']) . ($r['team_name'] ? ', team ' . $r['team_name'] : '') . ($r['is_online'] ? ', online' : ''),
            'url' => '/player/' . (int)$r['ship_id'],
            'ship_id' => (int)$r['ship_id'],
        ], $rows);
    }

    /** @return list<array> */
    private function planets(array $ship, string $query): array
    {
        if (mb_strlen($query) < self::MIN_LENGTH) {
            return [];
        }
        $me = (int)$ship['ship_id'];
        $team = (int)($ship['team'] ?? 0);
        $here = (int)($ship['sector'] ?? 0);
        $params = ['q' => self::likePattern($query), 'me' => $me, 'here' => $here, 'team' => $team, 'lim' => self::PER_KIND + 1];
        $allowed = 'p.owner = :me OR p.sector_id = :here';
        if ($team > 0) {
            $allowed .= ' OR (p.corp = :team_corp AND o.team = :team_owner)';   // shared with the team by a member
            $params['team_corp'] = $team;
            $params['team_owner'] = $team;
        }
        if ($this->db->hasTable('planet_scans')) {
            $allowed .= ' OR p.planet_id IN (SELECT ps.planet_id FROM planet_scans ps WHERE ps.ship_id = :scanner)';
            $params['scanner'] = $me;
        }
        unset($params['team']);
        $rows = $this->db->fetchAll(
            "SELECT p.planet_id, p.planet_name, p.sector_id, p.owner, p.corp, o.character_name AS owner_name, o.team AS owner_team
             FROM planets p LEFT JOIN ships o ON o.ship_id = p.owner
             WHERE p.planet_name ILIKE :q AND ($allowed)
             ORDER BY (p.owner = :me2) DESC NULLS LAST, p.planet_name, p.planet_id
             LIMIT :lim",
            $params + ['me2' => $me]
        );
        return array_map(function (array $r) use ($me, $team, $here): array {
            $sector = (int)$r['sector_id'];
            $own = (int)$r['owner'] === $me;
            $mine = $own ? 'yours' : ($team > 0 && (int)$r['corp'] === $team && (int)$r['owner_team'] === $team ? 'team planet of ' . $r['owner_name']
                : ($r['owner_name'] !== null ? 'owned by ' . $r['owner_name'] : 'unowned'));
            return [
                'title' => (string)$r['planet_name'],
                'detail' => "Sector $sector, $mine",
                // The planet's own page needs you in its sector; from elsewhere the map shows where it is.
                'url' => $own ? '/planet/manage/' . (int)$r['planet_id'] : ($sector === $here ? '/planet/' . (int)$r['planet_id'] : '/galaxy?sector=' . $sector),
                'planet_id' => (int)$r['planet_id'],
                'sector_id' => $sector,
            ];
        }, $rows);
    }

    /** @return list<array> */
    private function sectors(array $ship, string $query): array
    {
        $params = ['lim' => self::PER_KIND + 1];
        $where = [];
        // A number, or "sector 12", names that sector and nothing else (12 does not also find 120).
        $number = preg_match('/^(?:sector\s*)?#?(\d{1,9})$/i', $query, $m) === 1;
        if ($number) {
            $where[] = 'u.sector_id = :num';
            $params['num'] = (int)$m[1];
        }
        // A name matches only the real names the map shows (a sector without one is just "Sector N"), and under Blind
        // Navigation only the sectors this ship has charted.
        $charted = $this->blind?->appliesTo($ship) ? $this->blind->charted($ship) : null;
        if (!$number && mb_strlen($query) >= self::MIN_LENGTH) {
            $named = "(u.sector_name IS NOT NULL AND u.sector_name <> '' AND u.sector_name ILIKE :q)";
            if ($charted !== null) {
                $named = "($named AND u.sector_id = ANY(CAST(:charted AS INT[])))";
                $params['charted'] = '{' . implode(',', array_map('intval', array_keys($charted))) . '}';
            }
            $where[] = $named;
            $params['q'] = self::likePattern($query);
        }
        if (!$where) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT u.sector_id, u.sector_name, u.port_type, u.is_starbase FROM universe u WHERE ' . implode(' OR ', $where) . '
             ORDER BY u.sector_id LIMIT :lim',
            $params
        );
        return array_map(function (array $r) use ($charted): array {
            $id = (int)$r['sector_id'];
            $known = $charted === null || isset($charted[$id]);
            $name = trim((string)($r['sector_name'] ?? ''));
            $port = (string)$r['port_type'];
            return [
                'title' => $known && $name !== '' ? $name : 'Sector ' . $id,
                'detail' => $known ? "Sector $id" . ($port !== 'none' ? ', ' . ($r['is_starbase'] ? 'starbase' : "$port port") : '') : 'Sector ' . $id . ' (not charted)',
                'url' => '/galaxy?sector=' . $id,
                'sector_id' => $id,
            ];
        }, $rows);
    }

    /** @return list<array> */
    private function messages(array $ship, string $query): array
    {
        if (mb_strlen($query) < self::MIN_LENGTH) {
            return [];
        }
        $me = (int)$ship['ship_id'];
        $rows = $this->db->fetchAll(
            "SELECT m.message_id, m.subject, m.from_id, m.to_id, m.sent_at, sf.character_name AS sender_name, st.character_name AS recipient_name
             FROM messages m
             JOIN ships sf ON sf.ship_id = m.from_id
             JOIN ships st ON st.ship_id = m.to_id
             WHERE ((m.to_id = :me_in AND m.deleted_by_recipient = FALSE) OR (m.from_id = :me_out AND m.deleted_by_sender = FALSE))
               AND (m.subject ILIKE :q_subject
                    OR (CASE WHEN m.to_id = :me_other THEN sf.character_name ELSE st.character_name END) ILIKE :q_name)
             ORDER BY m.sent_at DESC, m.message_id DESC
             LIMIT :lim",
            ['me_in' => $me, 'me_out' => $me, 'me_other' => $me, 'q_subject' => self::likePattern($query),
                'q_name' => self::likePattern($query), 'lim' => self::PER_KIND + 1]
        );
        return array_map(static function (array $r) use ($me): array {
            $received = (int)$r['to_id'] === $me;
            $subject = trim((string)($r['subject'] ?? ''));
            return [
                'title' => $subject !== '' ? $subject : '(no subject)',
                'detail' => ($received ? 'From ' . $r['sender_name'] : 'To ' . $r['recipient_name']) . ', ' . date('M j, H:i', (int)strtotime((string)$r['sent_at'])),
                'url' => '/messages/view/' . (int)$r['message_id'],
                'message_id' => (int)$r['message_id'],
            ];
        }, $rows);
    }
}
