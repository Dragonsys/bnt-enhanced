<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * The short hazard banner before a warp (GitHub issue #92): what the captain already knows about the sector they are
 * about to enter, and nothing more. It reads only what the ship saw itself (ExploredSectors: its own visits and scans,
 * each with its age), plus what the game shows everyone about a sector (Federation space, the round's contested sector).
 *
 *  - hostile defences: mines and sector fighters that are not the captain's or their team's, with their owner;
 *  - dead ends and one-way exits, from the links the captain saw leave the sector (a sector never visited has no
 *    known exits, so nothing is said);
 *  - Federation space and the round's contested sector (Citadel Control).
 *
 * A captain can switch it off (ships.hide_hazard_summary, Status page and the API).
 */
final class HazardSummary
{
    public function __construct(private Database $db, private ExploredSectors $explored, private SectorRules $sectors) {}

    /** Whether this ship's captain wants the summary shown. */
    public static function enabled(array $ship): bool
    {
        return empty($ship['hide_hazard_summary']);
    }

    /** Switch the summary on or off for a ship. False when the server has not applied the migration yet. */
    public function setShown(int $shipId, bool $shown): bool
    {
        try {
            $this->db->execute('UPDATE ships SET hide_hazard_summary = :hide WHERE ship_id = :id', ['hide' => !$shown, 'id' => $shipId]);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The summary for each sector of $targets, keyed by sector id; null when the captain switched it off.
     * @param array<int, ?int> $targets sector id => the sector the ship would come from (null: unknown, e.g. a realspace jump)
     * @return ?array<int, array>
     */
    public function forSectors(array $ship, array $targets): ?array
    {
        if (!self::enabled($ship)) {
            return null;
        }
        $known = $this->explored->forSectors((int)$ship['ship_id'], array_keys($targets));
        $out = [];
        foreach ($targets as $sector => $from) {
            $out[(int)$sector] = $this->build($ship, (int)$sector, $from, $known[(int)$sector] ?? null);
        }
        return $out;
    }

    /** The summary for one sector (see forSectors), or null when switched off. */
    public function forSector(array $ship, int $sector, ?int $from = null): ?array
    {
        return $this->forSectors($ship, [$sector => $from])[$sector] ?? null;
    }

    /**
     * The summary for each sector along a route after its first, each as seen from the sector before it.
     * @param int[] $path sector ids from the start
     * @return ?array<int, array>
     */
    public function forPath(array $ship, array $path): ?array
    {
        $targets = [];
        foreach (array_values($path) as $i => $sector) {
            if ($i > 0) {
                $targets[(int)$sector] = (int)$path[$i - 1];
            }
        }
        return $this->forSectors($ship, $targets);
    }

    /**
     * Only the summaries worth a banner: a hazard, or (when $keepLast is set) the last one even when it is just a note
     * such as Federation space.
     * @param array<int, array> $summaries
     * @return list<array>
     */
    public static function banner(array $summaries, ?int $keepLast = null): array
    {
        return array_values(array_filter($summaries, fn(array $s) => $s['hazard'] || ($s['sector_id'] === $keepLast && $s['notes'])));
    }

    /** One summary's notes as a line of text. */
    public static function line(array $s): string
    {
        return implode(' ', $s['notes']);
    }

    private function build(array $ship, int $sector, ?int $from, ?array $row): array
    {
        $me = (int)$ship['ship_id'];
        $team = (int)($ship['team'] ?? 0);
        $flags = $this->sectors->flags($sector);
        $hostile = [];
        $unknownDefences = false;
        $deadEnd = $oneWay = false;
        $snapshot = [];

        if ($row !== null) {
            foreach ($row['defences'] ?? [] as $d) {
                $rogue = !empty($d['rogue']);
                if (!$rogue && ((int)$d['owner'] === $me || ($team !== 0 && (int)($d['team'] ?? 0) === $team))) {
                    continue;   // the captain's own and their team's defences do not threaten them
                }
                foreach (['mines' => 'mines', 'fighters' => 'fighters'] as $key => $type) {
                    if ((int)($d[$key] ?? 0) > 0) {
                        $hostile[] = ['type' => $type, 'quantity' => (int)$d[$key], 'owner_id' => $rogue ? null : (int)$d['owner'],
                            'owner' => $rogue ? 'rogue' : (string)$d['name'], 'rogue' => $rogue];
                    }
                }
            }
            $unknownDefences = $row['defences'] === null && $row['defended'];
            [$deadEnd, $oneWay, $exitNote] = $this->exits($row, $from);
            foreach (['mines' => 'Hostile mines', 'fighters' => 'Hostile sector fighters'] as $type => $label) {
                $of = array_filter($hostile, fn(array $h) => $h['type'] === $type);
                if ($of) {
                    $snapshot[] = $label . ': ' . implode(', ', array_map(fn(array $h) => number_format($h['quantity']) . ' (' . $h['owner'] . ')', $of)) . '.';
                }
            }
            if ($unknownDefences) {
                $snapshot[] = 'Defences were reported there; their type and owner are unknown.';
            }
            if ($exitNote !== null) {
                $snapshot[] = $exitNote;
            }
        }
        $ago = $row !== null ? KnownPorts::ago($row['last_seen_at']) : null;
        $notes = $snapshot ? array_merge($snapshot, ['As of ' . $ago . '.']) : [];   // what it saw, and how long ago
        if ($flags['federation']) {
            $notes[] = 'Federation space.';
        }
        if ($flags['contested']) {
            $notes[] = 'Contested sector: it has no protection this round.';
        }
        return [
            'sector_id' => $sector,
            'known' => $row !== null,
            'how' => $row['how'] ?? null,
            'seen_at' => $row !== null ? date('c', (int)strtotime($row['last_seen_at'])) : null,
            'seen_ago' => $ago,
            'hostile_defences' => $hostile,
            'defended_unknown' => $unknownDefences,
            'dead_end' => $deadEnd,
            'one_way' => $oneWay,
            'federation' => $flags['federation'],
            'contested' => $flags['contested'],
            'hazard' => $hostile !== [] || $unknownDefences || $deadEnd || $oneWay || $flags['contested'],
            'notes' => $notes,
        ];
    }

    /**
     * Dead end and one-way exits, from the links the captain saw.
     * @return array{0: bool, 1: bool, 2: ?string} dead end, one-way, the note
     */
    private function exits(array $row, ?int $from): array
    {
        $links = $row['links'];
        if ($links === null) {
            // a long-range scan shows how many links leave a sector, not where they go: only "none" is certain
            return $row['link_count'] === 0 ? [true, false, 'No way out: no links leave it, a dead end.'] : [false, false, null];
        }
        if ($links === []) {
            return [true, false, 'No way out: no links leave it, a dead end.'];
        }
        if ($from === null) {
            return [false, false, null];
        }
        if (!in_array($from, $links, true)) {
            return [false, true, "One-way: there is no link back to sector $from."];
        }
        if (array_diff($links, [$from]) === []) {
            return [true, false, "Dead end: the only way out is back to sector $from."];
        }
        return [false, false, null];
    }
}
