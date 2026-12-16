<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * The round's mode and modifier rules, shown where they change what a player is about to do (GitHub issue #95): a
 * small notice at the top of the page they apply to, the full list on the Round page and in GET /api/v1/game/round.
 *
 * all() is the round-wide list: one entry per active rule, with the pages it is shown on. forPage() adds the notices
 * that depend on the ship (contraband in the hold, standing in a contested sector). A new mode or modifier adds its
 * rule to all() with its pages.
 */
final class RuleNotices
{
    /** Page key => label, for the pages that show notices. */
    public const PAGES = ['main' => 'Main', 'combat' => 'Combat', 'defenses' => 'Defenses', 'devices' => 'Devices',
        'upgrades' => 'Upgrades', 'port' => 'Port', 'planet' => 'Planet', 'traderoutes' => 'Trade routes',
        'galaxy' => 'Galaxy map', 'navigation' => 'Navigation', 'scan/long-range' => 'Long-range scan'];

    /** Set by public/index.php so the layout can show the current page's notices (like EventService::$banner). */
    public static ?self $current = null;

    private ?array $all = null;

    public function __construct(
        private Database $db,
        private array $config,
        private GameRules $rules,
        private SectorRules $sectors,
        private ?ContrabandService $contraband = null
    ) {}

    /** The page key for a request path, or null when the page shows no notices. */
    public static function pageFor(string $path): ?string
    {
        $path = '/' . trim((string)parse_url($path, PHP_URL_PATH), '/');
        if (preg_match('#^/planet/(manage/)?\d+$#', $path)) {
            return 'planet';
        }
        $page = ltrim($path, '/');
        return isset(self::PAGES[$page]) ? $page : null;
    }

    /** @return list<array{key: string, pages: list<string>, text: string}> every rule in force this round */
    public function all(): array
    {
        if ($this->all !== null) {
            return $this->all;
        }
        $round = $this->rules->current();
        if ($round === null || ($round['state'] ?? null) === 'ended') {
            return $this->all = [];
        }
        $mods = is_array($round['modifiers'] ?? null) ? $round['modifiers'] : [];
        $preset = GameRules::modes()[$round['game_mode']] ?? [];
        $win = (string)($preset['win_condition'] ?? '');
        $out = [];

        if ($this->sectors->noPvp()) {
            $out[] = $this->rule('no_pvp', ['combat', 'defenses'], $this->sectors->noPvpMessage() . '.');
        }
        $citadel = $this->sectors->contestedSector();
        if ($citadel !== null) {
            $out[] = $this->rule('citadel', ['combat', 'defenses'], "Citadel Control: sector $citadel has no protection this round. "
                . 'Ships there can be attacked, sector defences can be laid there, and whoever has the most sector fighters in it holds it.');
        }
        if ($win === 'destroy_enemy_capital') {
            $out[] = $this->rule('factions', ['combat'], 'Asymmetric Factions: a side\'s Capital cannot be attacked while that side holds any of its relay planets. Take the relays first.');
        }
        if (is_array($mods['ironman'] ?? null)) {
            $i = $mods['ironman'];
            $death = ($i['death_penalty'] ?? 'cooldown_reset') === 'permadeath_spectator'
                ? 'is out for the rest of the round'
                : ((int)($i['cooldown_hours'] ?? 24) > 0 ? 'starts over after ' . GameRules::timeLeft((int)$i['cooldown_hours'] * 3600) : 'starts over at once');
            $out[] = $this->rule('ironman_ranking', ['traderoutes'], 'Sudden Death / Ironman: the route ranking is off this round. Plan your routes from your known ports.');
            $out[] = $this->rule('ironman', ['combat', 'devices'], 'Sudden Death / Ironman: escape pods and emergency warp drives do not work this round. '
                . "A destroyed captain $death, their planets turn derelict and their sector defences turn on everyone.");
            $salvage = (int)($i['salvage_percent'] ?? 0);
            if ($salvage > 0) {
                $out[] = $this->rule('salvage', ['combat'], "Every destroyed ship leaves salvage ($salvage% of its cargo, credits and equipment value). "
                    . 'The ship that destroyed it has the first claim for ' . (int)($i['salvage_claim_minutes'] ?? 30) . ' minutes.');
            }
        }
        if (is_array($mods['wreck_fields'] ?? null) && !is_array($mods['ironman'] ?? null)) {
            $w = $mods['wreck_fields'];
            $out[] = $this->rule('wreck_fields', ['combat'], 'Wreck Fields: every destroyed ship leaves a wreck (' . (int)($w['percent'] ?? 35)
                . '% of its cargo and equipment value) that can be scooped from the sector. The ship that destroyed it has the first claim for '
                . (int)($w['claim_minutes'] ?? 30) . ' minutes; wrecks last ' . (int)($w['hours'] ?? 48) . ' hours.');
        }
        if (!empty($this->config['infamy']['enabled'])) {
            $price = ($this->config['infamy']['bounty_basis'] ?? null) === 'infamy' ? ' and raises the price on your head' : '';
            $out[] = $this->rule('infamy_trade', ['port'], 'Pirate Havens: trading earns no Infamy this round.');
            $out[] = $this->rule('infamy_piracy', ['combat'], "Pirate Havens: destroying ships, raiding planets and claiming bounties earns Infamy$price.");
        }
        $upgrades = (int)($this->config['game']['upgrade_cost_percent'] ?? 100);
        if ($upgrades !== 100) {
            $out[] = $this->rule('upgrade_prices', ['upgrades'], "Ship upgrades cost $upgrades% of the normal price this round.");
        }
        if ($this->contraband?->enabled()) {
            $out[] = $this->rule('smuggling', ['devices'], 'Smuggling: Federation scans look for ' . $this->contraband->name() . ' at starbases ('
                . $this->contraband->detectionChance('starbase', []) . '%), in Federation space (' . $this->contraband->detectionChance('federation', [])
                . '%) and near Federation Police ships (' . $this->contraband->detectionChance('police', []) . '%), less for a cloaked ship. '
                . 'Shielded cargo holds hide ' . $this->contraband->shieldedCapacity(['dev_shieldedholds' => 1]) . ' units each.');
        }
        if (is_array($mods['fuel_starved'] ?? null)) {
            $f = $mods['fuel_starved'];
            $out[] = $this->rule('fuel_starved', ['main', 'port', 'devices'], 'Fuel-Starved: each warp jump uses ' . number_format((int)($f['energy_per_jump'] ?? 10))
                . ' energy, and a realspace jump uses the same for every turn it takes. If you run short of energy, your ship '
                . 'drifts instead and each jump takes ' . (int)($f['drift_multiplier'] ?? 3) . ' times as many turns. '
                . 'Fuel scoops collect nothing this round.');
        }
        if (is_array($mods['blind_navigation'] ?? null)) {
            $penalty = max(0, (int)($this->config['modifiers']['blind_navigation']['scan_range_penalty'] ?? 1));
            $out[] = $this->rule('blind_navigation', ['main', 'galaxy', 'navigation', 'scan/long-range', 'devices'], 'Blind Navigation: sectors you have not explored are hidden on the galaxy map. '
                . 'Your long-range scan reaches ' . $penalty . ($penalty === 1 ? ' jump' : ' jumps') . ' less and shows no ports in sectors you have not charted, '
                . 'and the course plotter uses only the warp links you know. Visit sectors, or buy survey probes at a starbase, to chart the map.');
        }
        if (is_array($mods['scarcity'] ?? null)) {
            $out[] = $this->rule('scarcity', ['port'], 'Scarcity: each port can trade only so many units this round, bought and sold together, and ports restock at '
                . (int)($mods['scarcity']['restock_percent'] ?? 50) . '% of the normal rate.');
        }
        return $this->all = $out;
    }

    /** @return list<array{key: string, text: string}> the notices for one page and ship, round-wide rules first */
    public function forPage(string $page, array $ship): array
    {
        $out = [];
        foreach ($this->all() as $rule) {
            if (in_array($page, $rule['pages'], true)) {
                $out[] = ['key' => $rule['key'], 'text' => $rule['text']];
            }
        }
        if ($page === 'main' && $this->all() !== []) {
            $sector = (int)($ship['sector'] ?? 0);
            if ($this->sectors->contestedSector() === $sector) {
                $out[] = ['key' => 'citadel_here', 'text' => "You are in contested sector $sector: it has no protection this round, and other ships can attack you here."];
            }
            $smuggling = $this->smugglingRisk($ship);
            if ($smuggling !== null) {
                $out[] = $smuggling;
            }
        }
        return $out;
    }

    /** On Main with exposed contraband aboard: the scan risk here and in the sectors linked from here. */
    private function smugglingRisk(array $ship): ?array
    {
        if ($this->contraband === null || !$this->contraband->enabled() || (int)($ship['ship_contraband'] ?? 0) <= 0) {
            return null;
        }
        $exposed = max(0, (int)$ship['ship_contraband'] - ContrabandService::seized($ship) - $this->contraband->shieldedCapacity($ship));
        if ($exposed === 0) {
            return null;
        }
        $risky = [];
        $links = $this->db->fetchAll('SELECT link_dest FROM links WHERE link_start = :s ORDER BY link_dest', ['s' => (int)$ship['sector']]);
        foreach ($links as $l) {
            $f = $this->sectors->flags((int)$l['link_dest']);
            $kind = $f['starbase'] ? 'starbase' : ($f['federation'] ? 'federation' : null);
            if ($kind !== null) {
                $risky[] = (int)$l['link_dest'] . ' (' . ($kind === 'starbase' ? 'starbase' : 'Federation space') . ', '
                    . $this->contraband->detectionChance($kind, $ship) . '%)';
            }
        }
        $text = 'You carry ' . number_format($exposed) . ' ' . $this->contraband->name() . ' that a scan can find. Arriving at a starbase ('
            . $this->contraband->detectionChance('starbase', $ship) . '%) or in Federation space (' . $this->contraband->detectionChance('federation', $ship)
            . '%) risks a customs stop.';
        $text .= $risky === [] ? ' No sector linked from here is scanned.' : ' Scanned sectors linked from here: ' . implode(', ', $risky) . '.';
        return ['key' => 'smuggling_risk', 'text' => $text];
    }

    private function rule(string $key, array $pages, string $text): array
    {
        return ['key' => $key, 'pages' => $pages, 'text' => $text];
    }
}
