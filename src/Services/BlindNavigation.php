<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * The Blind Navigation universe modifier (GitHub issue #79), built on each ship's explored-sector record (#92).
 * While it is on, for player ships only (NPCs and their decision code are not affected):
 *
 *  - the galaxy map shows only what the player has charted: a sector they visited or had revealed by a survey probe
 *    shows normally, a sector seen only by a long-range scan shows that it exists and how many links leave it, and
 *    any other sector is drawn as unknown. Links are drawn only out of charted sectors, and the current sector;
 *  - the long-range scan reaches one jump less (at least 1) and shows no port details for sectors that are not charted;
 *  - the course plotter and the autopilot use only the links the player knows, so a course never reveals the way
 *    through sectors they have not seen. Direct warp links from the current sector and realspace jumps still work.
 *
 * A sector is "charted" when the ship has the sector's links on record (ExploredSectors: a visit or a survey probe).
 * Survey probes are sold in every round (DeviceService); they matter most here.
 */
final class BlindNavigation
{
    public function __construct(
        private Database $db,
        private UniverseModifiers $modifiers,
        private ExploredSectors $explored,
        private array $config
    ) {}

    /** Whether the round has the modifier on. */
    public function active(): bool
    {
        try {
            return $this->modifiers->blindNavigation() !== null;
        } catch (\Throwable) {
            return false;   // no settings table yet
        }
    }

    /** Whether the rules apply to this ship: the modifier is on and it is a player's ship. */
    public function appliesTo(array $ship): bool
    {
        return empty($ship['is_npc']) && $this->active();
    }

    /** Jumps a long-range scan loses under the modifier (config modifiers.blind_navigation.scan_range_penalty, 1 by default). */
    public function scanRangePenalty(): int
    {
        return max(0, (int)($this->config['modifiers']['blind_navigation']['scan_range_penalty'] ?? 1));
    }

    /** A long-range scan's range under the modifier: one jump less, but never below 1. */
    public function reducedRange(int $range): int
    {
        return max(1, $range - $this->scanRangePenalty());
    }

    /**
     * The sectors the ship has charted: its own sector, the sectors it visited and the ones a survey probe revealed.
     * @return array<int, true> sector id => true
     */
    public function charted(array $ship): array
    {
        $out = [(int)$ship['sector'] => true];
        foreach ($this->explored->knownLinks((int)$ship['ship_id']) as $sector => $_) {
            $out[$sector] = true;
        }
        return $out;
    }

    /**
     * Every warp link the ship knows: out of its own sector (live: you can always see your exits) and out of each
     * sector it charted (as it saw them).
     * @return array<int, int[]> sector => destinations
     */
    public function knownLinks(array $ship): array
    {
        $links = $this->explored->knownLinks((int)$ship['ship_id']);
        $here = (int)$ship['sector'];
        $links[$here] = array_map(fn(array $r) => (int)$r['link_dest'],
            $this->db->fetchAll('SELECT link_dest FROM links WHERE link_start = :s ORDER BY link_dest', ['s' => $here]));
        return $links;
    }

    /** A sector graph of the known links only, to plot courses on. */
    public function graph(array $ship): SectorGraph
    {
        return SectorGraph::fromArrays($this->knownLinks($ship));
    }

    /**
     * The galaxy map as this player may see it. Each sector gets a 'state': 'charted' (shown as it is), 'scanned' (it
     * exists; 'link_count' says how many links leave it) or 'unknown' (only its number and place in space). Only
     * charted sectors have a name, port, starbase flag or links in the data sent to the page.
     * @param array{sectors: list<array>, links: list<array>} $galaxy Universe::getGalaxyMap()
     */
    public function galaxyMap(array $galaxy, array $ship): array
    {
        $rows = $this->explored->allForShip((int)$ship['ship_id']);
        $links = $this->knownLinks($ship);
        $here = (int)$ship['sector'];
        $sectors = [];
        $charted = 0;
        foreach ($galaxy['sectors'] as $s) {
            $id = (int)$s['id'];
            $row = $rows[$id] ?? null;
            if ($id === $here || ($row !== null && $row['links'] !== null)) {
                $s['state'] = 'charted';
                $charted++;
            } else {
                $s = array_diff_key($s, ['name' => 1, 'port' => 1, 'starbase' => 1]);
                $s = ['id' => $id, 'name' => 'Sector ' . $id, 'port' => 'none', 'starbase' => false] + $s;
                $s['state'] = $row !== null ? 'scanned' : 'unknown';
                if ($row !== null && $row['link_count'] !== null) {
                    $s['link_count'] = $row['link_count'];
                }
            }
            $sectors[] = $s;
        }
        $pairs = [];
        ksort($links);
        foreach ($links as $from => $to) {
            foreach ($to as $dest) {
                $pairs[] = [(int)$from, (int)$dest];
            }
        }
        return ['sectors' => $sectors, 'links' => $pairs, 'blind' => true, 'charted' => $charted] + $galaxy;
    }
}
