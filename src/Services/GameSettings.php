<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Game settings an admin can change from /admin/settings. The config file holds the defaults; a change is stored as a
 * row in npc_settings (key "section.name") and applied over the config on every request (Services::create), so it
 * takes effect on the next page load and survives code updates. Resetting a setting deletes its row.
 *
 * Only settings read while the game runs are listed: those used once (universe creation, database, mail, secrets)
 * stay in config/config.php, and NPC settings have their own page (/admin/npcs/global).
 *
 * Types: bool, int, float, and pct (stored as a fraction, e.g. 0.0003, edited as a percentage, e.g. 0.03).
 */
final class GameSettings
{
    /** group => [key => [type, label, min, max]] */
    public const GROUPS = [
        'Features' => [
            'protection.enabled' => ['bool', 'Newbie protection'],
            'events.enabled' => ['bool', 'Random and server-wide events'],
            'realspace.enabled' => ['bool', 'Realspace navigation'],
            'navigation.lrscan_enabled' => ['bool', 'Long-range scan'],
            'combat.sofa_enabled' => ['bool', 'SOFA planet bombing'],
            'teams.treasury_enabled' => ['bool', 'Team treasury'],
            'trade_routes.team_planets' => ['bool', 'Team planets as trade route ends'],
            'trade_routes.ranking' => ['bool', 'Rank trade routes from the prices players saw (always off in Sudden Death / Ironman)'],
            'milestones.enabled' => ['bool', 'Milestone news'],
            'badges.enabled' => ['bool', 'Achievement badges on profiles and in the API (they are still earned while this is off)'],
            'rumours.enabled' => ['bool', 'Rumours at ports'],
            'rumours.require_line_approval' => ['bool', 'New rumour lines wait for an admin'],
            'news.journalist_enabled' => ['bool', 'News journalist (LLM stories)'],
            'news.review_mode' => ['bool', 'Journalist stories wait for an admin'],
            'update_check.enabled' => ['bool', 'Daily check for a new release on GitHub'],
        ],
        'Look' => [
            'ui.deep_space' => ['bool', 'Deep Space page style (a dark panel with a sidebar menu) instead of the classic style'],
            'ui.max_width' => ['int', 'Page width cap in pixels: 0 fills the window; 800 or more caps it (1200 is the old look)', 0, 4000],
        ],
        'New players' => [
            'game.start_turns' => ['int', 'Starting turns', 0, 1000000],
            'game.start_credits' => ['int', 'Starting credits', 0, 1000000000000],
            'game.start_energy' => ['int', 'Starting energy', 0, 1000000],
            'game.start_fighters' => ['int', 'Starting fighters', 0, 1000000],
            'game.start_armor' => ['int', 'Starting armour points', 0, 1000000],
        ],
        'Turns' => [
            'game.max_turns' => ['int', 'Most turns a ship can bank', 1, 1000000],
            'game.turn_warning_pct' => ['int', 'Warn players when stored turns reach this % of the most they can bank', 1, 100],
            'scheduler.turns' => ['int', 'Turns added every 2 minutes', 0, 1000],
        ],
        'Starbase prices' => [
            'starbase.fighter_price' => ['int', 'Fighter', 0, 1000000000],
            'starbase.torpedo_price' => ['int', 'Torpedo', 0, 1000000000],
            'starbase.emergency_warp_price' => ['int', 'Emergency warp drive', 0, 1000000000000],
            'starbase.mine_deflector_price' => ['int', 'Mine deflector', 0, 1000000000000],
            'starbase.escape_pod_price' => ['int', 'Escape pod', 0, 1000000000000],
            'starbase.fuel_scoop_price' => ['int', 'Fuel scoop', 0, 1000000000000],
            'starbase.lssd_price' => ['int', 'Long-range ship detector', 0, 1000000000000],
            'starbase.warp_editor_price' => ['int', 'Warp editor', 0, 1000000000000],
            'starbase.beacon_price' => ['int', 'Space beacon', 0, 1000000000000],
            'starbase.genesis_price' => ['int', 'Genesis torpedo', 0, 1000000000000],
            'starbase.survey_probe_price' => ['int', 'Survey probe', 0, 1000000000000],
            'starbase.max_hull_level' => ['int', 'Ships with hull above this level are towed out of sector 1', 0, 100],
            'starbase.max_score' => ['int', 'Ships with a score above this are towed out of sector 1 too (0 = off; the score counts planets and credits: compare with Rankings)', 0, 2147483647],
            'starbase.tow_wait_minutes' => ['int', 'Minutes the tow waits for a ship docked at the sector 1 starbase to leave before it tows the ship anyway', 1, 1440],
            'starbase.refit_price' => ['int', 'Ship refit (change of ship type): base price', 0, 1000000000000],
            'starbase.refit_price_per_level' => ['int', 'Ship refit: price per total ship level', 0, 1000000000],
            'starbase.refit_cooldown_hours' => ['int', 'Ship refit: hours before the next one (0 = none)', 0, 8760],
        ],
        'Bank' => [
            'ibank.interest' => ['pct', 'Interest on deposits, per tick', 0, 10],
            'ibank.loan_interest' => ['pct', 'Interest on loans, per tick', 0, 10],
            'ibank.transfer_fee' => ['pct', 'Fee on player-to-player transfers', 0, 100],
            'ibank.loan_fee' => ['pct', 'Fee kept back from a new loan', 0, 100],
            'ibank.loan_limit' => ['pct', 'Most a ship may owe, as a share of net worth', 0, 1000],
            'ibank.min_net_worth' => ['int', 'Net worth assumed for the loan limit when a ship has less', 0, 1000000000000],
            'ibank.transfer_min_turns' => ['int', 'Transfers: turns an account must have used before it can send credits (0 = off)', 0, 1000000],
            'ibank.transfer_max_pct' => ['pct', 'Transfers: most one transfer or team treasury deposit may be, as a share of the sender\'s net worth (0 = off)', 0, 100],
            'ibank.transfer_wait_minutes' => ['int', 'Transfers: minutes a sender waits between transfers (0 = off)', 0, 10080],
            'ibank.transfer_receiver_wait_minutes' => ['int', 'Transfers: minutes a sender waits between transfers to the same player or team treasury (0 = off)', 0, 10080],
            'ibank.planet_fee' => ['pct', 'Fee on credits moved between your own planets', 0, 100],
            'ibank.planet_move_turns' => ['int', 'Turns one move between planets costs', 0, 1000],
            'ibank.planet_sweep_turns' => ['int', 'Turns a sweep costs per ten planets it takes from', 0, 1000],
            'ibank.planet_daily_cap' => ['int', 'Credits a ship may move between its planets per day (0 = no limit)', 0, 1000000000000],
        ],
        'Lottery' => [
            'lottery.enabled' => ['bool', 'The galaxy lottery: a weekly draw and a monthly mega draw (players only; never in a Sudden Death / Ironman round)'],
            'lottery.price_pct' => ['float', 'Weekly ticket price, as a % of the captain\'s score', 0, 100],
            'lottery.min_price' => ['int', 'Weekly ticket price: the least it can be, in credits', 1, 1000000000],
            'lottery.mega_multiplier' => ['int', 'A mega ticket costs this many times the weekly price', 1, 1000],
            'lottery.weekly_max_tickets' => ['int', 'Most tickets one captain may hold in a weekly draw', 1, 1000],
            'lottery.mega_max_tickets' => ['int', 'Most tickets one captain may hold in a mega draw', 1, 1000],
            'lottery.payout_pct' => ['int', 'Share of every ticket price that goes into the pot, % (the rest leaves the economy)', 0, 100],
            'lottery.weekly_no_winner_pct' => ['int', 'Chance a weekly draw finds no winner and rolls its pot over, %', 0, 100],
            'lottery.mega_no_winner_pct' => ['int', 'Chance a mega draw finds no winner and rolls its pot over, %', 0, 100],
        ],
        'Planets' => [
            'planet_economy.production_rate' => ['pct', 'Production per colonist, per tick', 0, 100],
            'planet_economy.growth_rate' => ['pct', 'Population growth, per tick', 0, 100],
            'planet_economy.starvation_rate' => ['pct', 'Population lost when starving, per tick', 0, 100],
            'planet_economy.interest_rate' => ['pct', 'Interest on planet credits, per tick', 0, 10],
            'planet_economy.food_per_colonist' => ['float', 'Organics eaten per colonist, per tick', 0, 1],
            'planet_economy.tax_per_colonist' => ['float', 'Credits taxed per colonist, per tick', 0, 1000],
            'planet_scan.turns' => ['int', 'Planet scan: turns per scan', 0, 10],
            'planet_market.enabled' => ['bool', 'Planet markets: owners may open a planet to sell its goods to ships in the sector'],
            'planet_market.max_price' => ['int', 'Planet markets: the most credits per unit an owner may ask', 1, 1000000],
            'planet_independence.enabled' => ['bool', 'Neglected planets declare independence'],
            'planet_independence.days_without_base' => ['int', 'Days untended before a planet without a base may break away', 1, 365],
            'planet_independence.days_with_base' => ['int', 'Days untended before a planet with a base may break away', 1, 365],
            'planet_independence.warning_days' => ['int', 'Days of warning before that (the last warning is always 1 day before)', 1, 30],
            'planet_independence.daily_chance_pct' => ['int', 'Daily chance a neglected planet breaks away, %', 1, 100],
            'universe.npc_planet_pct' => ['int', 'Share of planets given to NPCs at universe creation, %', 0, 50],
            'npc.planet_claims_enabled' => ['bool', 'NPCs claim planets during play (off: they neither settle nor capture any)'],
            'npc.settle_chance_pct' => ['int', 'NPC settling: chance per action that a Guild or Free Captain NPC settles an unowned planet it is at, %', 0, 100],
            'npc.settle_cooldown_hours' => ['int', 'NPC settling: hours before the same NPC settles another planet', 0, 720],
            'npc.xenobe_raid_planets' => ['bool', 'Xenobe raiders attack and capture players\' planets outside Xenobe Swarm rounds'],
            'npc.planet_share_cap_pct' => ['int', 'NPC claims: most of all planets one NPC faction may hold, % (0 = none; stops settling and raids)', 0, 50],
        ],
        'Missions' => [
            'missions.enabled' => ['bool', 'Goal missions with claimable rewards'],
            'missions.trader_min_value' => ['int', 'Trader mission: credits a trade must move to count (also on Admin -> Missions)', 1, 1000000000000],
            'missions.reward_trader' => ['int', 'Trader mission: reward for the first tier (50 trades; tiers 2 and 3 pay 3 and 10 times, unless set on Admin -> Missions)', 0, 1000000000],
            'missions.reward_merchant' => ['int', 'Merchant mission: reward for the first tier (1 million credits traded)', 0, 1000000000],
            'missions.reward_explorer' => ['int', 'Explorer mission: reward for the first tier (50 sectors explored)', 0, 1000000000],
            'missions.reward_builder' => ['int', 'Builder mission: reward for the first tier (1 base built)', 0, 1000000000],
            'missions.reward_bounty_hunter' => ['int', 'Bounty Hunter mission: reward for the first tier (1 bounty collected)', 0, 1000000000],
            'missions.reward_warrior' => ['int', 'Warrior mission: reward for the first tier (1 ship destroyed)', 0, 1000000000],
        ],
        'Law and bounties' => [
            'alignment.wanted_days' => ['int', 'Days a Wanted status lasts', 1, 365],
            'alignment.fine_credits_per_point' => ['int', 'Fine per alignment point below zero', 0, 1000000000],
            'alignment.fine_minimum' => ['int', 'Smallest fine', 0, 1000000000000],
            'alignment.player_bounty_minimum' => ['int', 'Smallest player bounty', 0, 1000000000000],
            'alignment.player_bounty_days' => ['int', 'Days before a player bounty expires (0 = never)', 0, 3650],
            'alignment.player_bounty_expiry_refund_pct' => ['int', 'Share of an expired bounty refunded, %', 0, 100],
            'alignment.anonymous_bounty_fee_pct' => ['int', 'Extra charge for an anonymous bounty, %', 0, 1000],
        ],
        'Newbie protection' => [
            'protection.score_floor' => ['int', 'Protection always lasts until at least this score', 0, 1000000000000],
            'protection.score_fraction' => ['pct', 'Protection ends at this share of the median active score', 0, 1000],
            'protection.max_planets' => ['int', 'Planets covered by protection', 0, 1000],
            'protection.grace_hours' => ['int', 'Warning period before protection ends, hours', 0, 720],
            'protection.respawn_shield_hours' => ['int', 'Shield after being destroyed, hours', 0, 720],
            'protection.transfer_cap' => ['int', 'Credits a day between protected and other accounts', 0, 1000000000000],
        ],
        'Free rebuild' => [
            'rebuild.enabled' => ['bool', 'Free rebuild for small ships (no escape pod needed)'],
            'rebuild.max_average_level' => ['float', 'A destroyed ship qualifies when its average component level is at or below this', 0, 100],
            'rebuild.cooldown_days' => ['int', 'Cooldown: days before the same ship can have another free rebuild', 0, 365],
        ],
        'Rankings' => [
            'rankings.damage.enabled' => ['bool', 'Damage ranking: a Damage tab on the Rankings page, the damage score on a captain\'s profile and in the API (off hides all of it; the totals keep counting)'],
            'rankings.damage.weight_ship' => ['int', 'Damage score: points for each ship destroyed', 0, 1000000],
            'rankings.damage.weight_fighter' => ['int', 'Damage score: points for each enemy fighter destroyed in a ship fight', 0, 1000000],
            'rankings.damage.weight_planet_damage' => ['int', 'Damage score: points for each planet fighter destroyed (attacks and bombing runs)', 0, 1000000],
            'rankings.damage.weight_planet_taken' => ['int', 'Damage score: points for each planet captured', 0, 1000000],
        ],
        'Self-destruct' => [
            'self_destruct.enabled' => ['bool', 'Self-destruct: a captain may scuttle their ship and start over (never in a Sudden Death / Ironman round)'],
            'self_destruct.combat_lockout_hours' => ['int', 'Not allowed for this many hours after the ship attacked or was attacked (0 = no lockout)', 0, 720],
            'self_destruct.cooldown_days' => ['int', 'Cooldown: days before the same account can self-destruct again (0 = none)', 0, 365],
        ],
        'Repairs' => [
            'repairs.armor_price' => ['int', 'Starbase: price of one armour point', 0, 1000000000],
            'repairs.component_pct' => ['int', 'Starbase: what repairing a damaged component level costs, as a % of the price of that upgrade level', 0, 1000],
            'repairs.planet_enabled' => ['bool', 'Own planet: ships in a sector with one of their own planets repair over time (free)'],
            'repairs.planet_armor_pct' => ['pct', 'Own planet: share of the armour maximum restored per tick (every 2 minutes; at least 1 point)', 0, 100],
            'repairs.planet_component_hours' => ['int', 'Own planet: hours for one damaged component level to repair (0 = components do not repair there)', 0, 720],
        ],
        'Chance in combat' => [
            'combat_chance.enabled' => ['bool', 'Chance in ship fights: hit rolls, component damage, lucky hits and escape rolls (off: fights are fixed, as always)'],
            'combat_chance.hit_enabled' => ['bool', 'Roll to hit, with the damage varying either way (needs chance in combat on)'],
            'combat_chance.hit_base_pct' => ['int', 'Hit chance at equal levels (%)', 0, 100],
            'combat_chance.hit_per_beam_pct' => ['int', 'Hit chance gained per level of the shooter\'s beams (%)', 0, 50],
            'combat_chance.hit_per_engine_pct' => ['int', 'Hit chance lost per level of the target\'s engines (%)', 0, 50],
            'combat_chance.hit_min_pct' => ['int', 'Lowest hit chance (%)', 0, 100],
            'combat_chance.hit_max_pct' => ['int', 'Highest hit chance (%)', 0, 100],
            'combat_chance.spread_pct' => ['int', 'A hit does this much more or less damage at random (%)', 0, 90],
            'combat_chance.damage_enabled' => ['bool', 'Hits can knock levels off a component of the ship hit, until it is repaired (needs the Repairs update)'],
            'combat_chance.damage_chance_pct' => ['int', 'Chance that a hit that did damage hurts a component (%)', 0, 100],
            'combat_chance.damage_max_levels' => ['int', 'Most levels one hit takes off a component', 1, 10],
            'combat_chance.lucky_enabled' => ['bool', 'The ship fired at can land a lucky return hit'],
            'combat_chance.lucky_chance_pct' => ['int', 'Chance that a return hit that lands is a lucky one (%)', 0, 100],
            'combat_chance.lucky_multiplier' => ['float', 'A lucky return hit does this many times the damage', 1, 10],
            'combat_chance.escape_enabled' => ['bool', 'Getting away is a roll, using the engines and cloak factors, instead of a fixed check'],
            'combat_chance.escape_base_pct' => ['int', 'Escape chance at equal levels (%)', 0, 100],
            'combat_chance.escape_per_level_pct' => ['int', 'Escape chance gained per level of the better of the engines and cloak advantages (%)', 0, 50],
            'combat_chance.escape_min_pct' => ['int', 'Lowest escape chance (%)', 0, 100],
            'combat_chance.escape_max_pct' => ['int', 'Highest escape chance (%)', 0, 100],
            'combat_chance.escape_damage_pct' => ['int', 'Chance that a successful escape costs a level of the engines, shields or armour (%)', 0, 100],
        ],
        'Travel' => [
            'navigation.lrscan_turns' => ['int', 'Turns a long-range scan costs', 0, 100],
            'realspace.base_speed' => ['float', 'Realspace light-years per turn at engines 0', 0.1, 100000],
            'realspace.engine_factor' => ['float', 'Realspace speed multiplier per engine level', 1, 10],
            'realspace.cost_multiplier' => ['float', 'Realspace turn cost multiplier', 0.01, 100],
            'devices.fuel_scoop_energy' => ['int', 'Fuel scoop energy per warp jump', 0, 1000000],
            'devices.max_survey_probes' => ['int', 'Survey probes a ship can carry', 0, 1000],
            'devices.survey_probe_range' => ['int', 'Jumps a survey probe charts around its sector', 1, 10],
            'dump_cargo.turns' => ['int', 'Dump cargo: turns one dump costs', 0, 10],
            'dump_cargo.colonist_penalty' => ['int', 'Dump cargo: alignment points lost for spacing colonists (0 = none)', 0, 1000],
        ],
        'Trade routes' => [
            'trade_routes.max_routes' => ['int', 'Routes a player can keep', 0, 1000],
            'trade_routes.max_runs_per_request' => ['int', 'Runs one click can make', 1, 1000],
        ],
        'Events and combat' => [
            'events.random_chance_pct' => ['int', 'Chance of a local event each hour, %', 0, 100],
            'events.global_chance_pct' => ['int', 'Chance a server-wide event starts each hour, %', 0, 100],
            'events.pirate_min_credits' => ['int', 'Pirate raids: minimum planet credits to be a target', 1, 1000000000000000],
            'combat.sofa_turn_cost' => ['int', 'Turns per SOFA bombing run', 0, 100],
        ],
        'Player alerts' => [
            'alerts.ship_attacked' => ['bool', 'Message a player when their ship is attacked'],
            'alerts.planet_attacked' => ['bool', 'Message a player when one of their planets is attacked or bombed'],
            'alerts.planet_captured' => ['bool', 'Message a player when one of their planets is captured'],
            'alerts.bounty_placed' => ['bool', 'Message a player when a bounty is placed on them (never names an anonymous placer)'],
            'alerts.planet_scanned' => ['bool', 'Message a player when one of their planets is scanned'],
            'alerts.market_sale' => ['bool', 'Message a player when a ship buys goods at the market of one of their planets'],
            'alerts.bundle_minutes' => ['int', 'Minutes a message stays open to repeats, which are added to it while it is unread (0 = every event gets its own message)', 0, 1440],
            'alerts.email_enabled' => ['bool', 'Let players ask for their alerts by email while they are away (does nothing while the mail driver is none)'],
            'alerts.email_away_minutes' => ['int', 'Alert emails: minutes without a page load before a player counts as away', 1, 1440],
            'alerts.email_min_gap_minutes' => ['int', 'Alert emails: the least minutes between two emails to one player', 5, 10080],
        ],
        'Communication' => [
            'api.player_message_limit_per_hour' => ['int', 'Messages a player can send per hour', 0, 10000],
            'api.max_tokens_per_player' => ['int', 'API tokens a player can hold at once (API Tokens page)', 1, 100],
            'admin_tools.banner_limit' => ['int', 'Announcements shown on game pages at once', 0, 20],
            'contact.daily_limit' => ['int', 'Contact the admin: requests a player may send in 24 hours (0 = the page is closed)', 0, 100],
            'contact.email_admin' => ['bool', 'Contact the admin: also email each new request to the admin address (set in config/local.php; needs working mail)'],
        ],
        'Sign-in limits' => [
            'security.login_ip_failures' => ['int', 'Player sign-in (website and API): wrong passwords one address may give in a burst (0 = no limit)', 0, 1000],
            'security.login_account_failures' => ['int', 'Player sign-in: wrong passwords one account may get in a burst, from any address (0 = no limit)', 0, 1000],
            'security.admin_login_failures' => ['int', 'Admin sign-in: wrong passwords one address may give in a burst (0 = no limit)', 0, 1000],
            'security.login_window_minutes' => ['int', 'Minutes a full burst of wrong passwords takes to be earned back, for all three limits; after a burst, one more try comes back every window / burst minutes', 1, 1440],
        ],
    ];

    private const TRUE = ['1', 't', 'true', 'yes', 'on'];

    /** @return array<string, array{type: string, label: string, min: int|float|null, max: int|float|null, group: string}> */
    public static function specs(): array
    {
        static $specs = null;
        if ($specs === null) {
            $specs = [];
            foreach (self::GROUPS as $group => $items) {
                foreach ($items as $key => $s) {
                    $specs[$key] = ['type' => $s[0], 'label' => $s[1], 'min' => $s[2] ?? null, 'max' => $s[3] ?? null, 'group' => $group];
                }
            }
        }
        return $specs;
    }

    /** @return array the config with the admin's changes applied */
    public static function apply(Database $db, array $config): array
    {
        $specs = self::specs();
        foreach (self::overrides($db) as $key => $row) {
            // A key like rankings.damage.weight_ship is nested: config['rankings']['damage']['weight_ship'].
            $path = explode('.', $key);
            $leaf = array_pop($path);
            $node = &$config;
            foreach ($path as $part) {
                if (!isset($node[$part]) || !is_array($node[$part])) {
                    $node[$part] = [];
                }
                $node = &$node[$part];
            }
            $node[$leaf] = self::parse($specs[$key]['type'], $row['value']);
            unset($node);
        }
        return $config;
    }

    /** @return array<string, array{value: string, updated_at: string}> stored changes, for listed settings only */
    public static function overrides(Database $db): array
    {
        try {
            $rows = $db->fetchAll('SELECT key, value, updated_at FROM npc_settings');
        } catch (\Throwable) {
            return [];   // table not there yet
        }
        $specs = self::specs();
        $out = [];
        foreach ($rows as $r) {
            if (isset($specs[$r['key']])) {
                $out[$r['key']] = ['value' => (string)$r['value'], 'updated_at' => (string)$r['updated_at']];
            }
        }
        return $out;
    }

    /** The value in a config array (with or without overrides). */
    public static function get(array $config, string $key): mixed
    {
        $value = $config;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }
        return $value;
    }

    /**
     * Check a value typed into the form. Percentages are entered as percent.
     * @return array{ok: true, value: bool|int|float}|array{ok: false, error: string}
     */
    public static function validate(string $key, mixed $input): array
    {
        $spec = self::specs()[$key] ?? null;
        if ($spec === null) {
            return ['ok' => false, 'error' => "$key cannot be changed here"];
        }
        if ($spec['type'] === 'bool') {
            return ['ok' => true, 'value' => in_array(strtolower(trim((string)$input)), self::TRUE, true)];
        }
        $text = str_replace([',', ' ', '%'], '', trim((string)$input));
        if ($text === '' || !is_numeric($text)) {
            return ['ok' => false, 'error' => "{$spec['label']}: enter a number"];
        }
        $number = (float)$text;
        if ($spec['type'] === 'int' && floor($number) != $number) {
            return ['ok' => false, 'error' => "{$spec['label']}: enter a whole number"];
        }
        if (($spec['min'] !== null && $number < $spec['min']) || ($spec['max'] !== null && $number > $spec['max'])) {
            $unit = $spec['type'] === 'pct' ? '%' : '';
            return ['ok' => false, 'error' => sprintf('%s: must be between %s%s and %s%s', $spec['label'],
                self::number($spec['min']), $unit, self::number($spec['max']), $unit)];
        }
        return ['ok' => true, 'value' => match ($spec['type']) {
            'int' => (int)$number,
            'pct' => round($number / 100, 12),
            default => $number,
        }];
    }

    /** The value as the form shows it (percentages in percent). */
    public static function display(string $key, mixed $value): string
    {
        $type = self::specs()[$key]['type'];
        return match ($type) {
            'bool' => $value ? 'on' : 'off',
            'pct' => self::number(round((float)$value * 100, 10)),
            default => self::number($value),
        };
    }

    public static function set(Database $db, string $key, bool|int|float $value): void
    {
        if (!isset(self::specs()[$key])) {
            throw new \InvalidArgumentException("$key cannot be changed at runtime");
        }
        $stored = is_bool($value) ? ($value ? 'true' : 'false') : self::number($value);
        // Straight PDO: Database::query() would turn the strings 'true'/'false' into booleans.
        $db->getConnection()->prepare(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
        )->execute(['k' => $key, 'v' => $stored]);
    }

    /** Back to the config file's value. */
    public static function reset(Database $db, string $key): void
    {
        if (isset(self::specs()[$key])) {
            $db->execute('DELETE FROM npc_settings WHERE key = :k', ['k' => $key]);
        }
    }

    private static function parse(string $type, string $raw): bool|int|float
    {
        return match ($type) {
            'bool' => in_array(strtolower($raw), self::TRUE, true),
            'int' => (int)$raw,
            default => (float)$raw,
        };
    }

    /** Plain decimal text: no exponent, no trailing zeros. */
    private static function number(int|float|null $n): string
    {
        if ($n === null) {
            return '';
        }
        if (is_int($n) || (floor($n) == $n && abs($n) < 1e15)) {
            return (string)(int)$n;
        }
        return rtrim(rtrim(sprintf('%.12F', $n), '0'), '.');
    }
}
