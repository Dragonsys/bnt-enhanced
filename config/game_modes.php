<?php

/**
 * Game modes: presets an admin picks from on Admin -> Universe (or `scripts/create_universe.php --mode=`) when a
 * universe is created or reset. Choosing a mode fills in its settings; the admin can change any of them before
 * starting. What was used is stored with the round (the `rounds` table) and applied over config/config.php for the
 * whole round by GameRules. A setting left out of a mode's defaults keeps the server's own value.
 *
 * Settings (see GameRules::SETTINGS):
 *   round_hours           how long the round runs; when it ends the highest team score wins
 *   start_turns           turns a new Balanced ship starts with; other ship types in proportion
 *   max_turns             most turns a ship can bank               (game.max_turns)
 *   start_credits         credits a new Balanced ship starts with; other ship types in proportion
 *   turns_per_tick        turns added every 2 minutes              (scheduler.turns)
 *   production_multiplier planet production and port restocking   (planet_economy.production_rate, trading.*.regeneration_rate)
 *   target_score          Blitz: the team score that starts the countdown. Scores are the square root of net worth
 *                         (Ship::calculateScore), so 100,000 points is a net worth of 10 billion credits.
 *   countdown_minutes     Blitz: how long a team must stay at the target to win
 *   control_hours         Citadel Control: how long a team must hold sector 1, in total, to win
 *   hives                 Xenobe Swarm: hive planets placed when the round starts
 *   hive_fighters         Xenobe Swarm: fighters defending each hive (a planetary base too)
 *   wave_minutes          Xenobe Swarm: minutes between raider waves (one raider from each hive; Last Stand: a wave from the rim)
 *   wave_size             Last Stand: raiders in the first wave; each wave has one more, and better-armed raiders
 *   core_raiders          Last Stand: raiders in the core (the sectors nearest sector 1) at once that overrun it
 *   ceasefire_percent     Cold War: share of the round (from its start) with no fighting between players
 *   upgrade_cost_percent  Cold War: ship upgrade prices, percent of normal
 *   gate_cost_percent     Cold War: Stellar Gate tier costs, percent of normal
 *   gate_tier_hours       Cold War: hours each Stellar Gate tier takes to build
 *   port_percent          Pirate Havens: share of sectors with a port (applied when the universe is built)
 *   infamy_target         Pirate Havens: team Infamy that wins
 *   bounty_per_score      Pirate Havens: credits of automatic bounty on every captain per point of score
 *   bounty_target         Bounty Target: the team bounty (the price on its captains' heads) that wins
 *   bounty_per_infamy     Bounty Target: credits of automatic bounty on a captain per point of Infamy
 *   ascension_target      Ascension: the team's ship upgrade levels (every component of every member's ship) that win
 *
 * 'rules' sets config values for the whole round (dotted paths), e.g. Citadel Control's citadel.sector, which opens
 * sector 1 to combat, sector defences and genesis torpedoes and stops the towing of large ships out of it.
 *
 * 'available' => false lists a mode as coming later: it is shown but cannot be chosen yet.
 *
 * Variants: a mode with more than one way to win names its own 'variant' (and a 'mode_tagline' for the mode as a
 * whole); each other variant is an entry of its own with 'variant_of' => the mode's key. The admin picks the mode, then
 * the variant; the round stores the variant's key, so everything else (settings, rules, win condition) is per entry.
 */
return [
    'standard' => [
        'label' => 'Standard',
        'tagline' => 'The classic game',
        'description' => 'Trade, build and fight for the whole round. When the round ends, the team with the highest score wins.',
        'win' => 'The highest team score when the round ends.',
        'win_condition' => 'net_worth_timer',
        'available' => true,
        'defaults' => [
            'round_hours' => 720,
        ],
    ],
    'blitz' => [
        'label' => 'Blitz',
        'tagline' => 'First to the billions',
        'description' => 'A short, fast round: more turns, five times the production and a bigger starting purse. The first team to reach the target score starts a countdown that everyone is told about; stay above the target until it runs out to win.',
        'win' => 'Reach the target team score and hold it until the countdown ends; otherwise the highest team score when the round ends.',
        'win_condition' => 'target_networth_countdown',
        'available' => true,
        'defaults' => [
            'round_hours' => 48,
            'start_turns' => 250,
            'max_turns' => 250,
            'start_credits' => 50000,
            'turns_per_tick' => 4,
            'production_multiplier' => 5.0,
            'target_score' => 100000,
            'countdown_minutes' => 60,
        ],
    ],
    'citadel_control' => [
        'label' => 'Citadel Control',
        'tagline' => 'King of the hill',
        'description' => 'Sector 1 loses its protection: ships and planets there can be attacked, sector defences can be laid, genesis torpedoes can make planets in it and large ships are no longer towed away. Its starbase still trades and sells devices. Whoever owns the strongest planet in sector 1 holds it (with no planet, whoever has the most sector fighters there); every minute held counts for their team.',
        'win' => 'Hold sector 1 for the target time in total; otherwise the highest team score when the round ends.',
        'win_condition' => 'citadel_timer',
        'available' => true,
        'defaults' => ['round_hours' => 336, 'control_hours' => 24],
        'rules' => ['citadel.sector' => 1],
    ],
    'xenobe_swarm' => [
        'label' => 'Xenobe Swarm',
        'variant' => 'Extermination',
        'mode_tagline' => 'Co-op against the Xenobe',
        'tagline' => 'Co-op extermination',
        'description' => 'Every captain against the Xenobe. Heavily defended hive planets launch raider waves that hunt players\' planets; captains cannot attack each other this round. Capture every hive to win together. Living Galaxy is always on, with three times the usual Xenobe Raiders.',
        'win' => 'The captains win together by capturing every hive; the Xenobe win if the round ends first, or if the captains lose every planet they held (after the first day).',
        'win_condition' => 'exterminate_hives',
        'available' => true,
        'defaults' => ['round_hours' => 336, 'hives' => 5, 'hive_fighters' => 20000, 'wave_minutes' => 60],
        'rules' => ['coop.no_pvp' => true, 'swarm.raider_multiplier' => 3],
    ],
    'xenobe_last_stand' => [
        'label' => 'Xenobe Swarm',
        'variant_of' => 'xenobe_swarm',
        'variant' => 'Last Stand',
        'tagline' => 'Co-op defence',
        'description' => 'Every captain against the Xenobe, on the defensive. There are no hives: raider waves come in from the rim of the map, each bigger and better armed than the last. Some hunt the captains\' planets, the rest march on the core, the sectors nearest sector 1. Captains cannot attack each other this round. Living Galaxy is always on.',
        'win' => 'The captains win together by holding out until time runs out with at least one planet; the Xenobe win if enough raiders reach the core at once, or if the captains lose every planet (after the first day).',
        'win_condition' => 'survive_waves',
        'available' => true,
        'defaults' => ['round_hours' => 168, 'wave_minutes' => 60, 'wave_size' => 3, 'core_raiders' => 10],
        'rules' => ['coop.no_pvp' => true],
    ],
    'cold_war' => [
        'label' => 'Cold War',
        'variant' => 'Wonder Project',
        'mode_tagline' => 'The tech race',
        'tagline' => 'The wonder project',
        'description' => 'No fighting between players for the first half of the round, and ship upgrades cost twice as much. Race to build a Stellar Gate to tier 10 on one of your planets: every tier costs planet stock and credits, takes time, and tells everyone where you are building. Recommended map: Dead-End Tycoon.',
        'win' => 'The first team to finish a tier-10 Stellar Gate; if nobody does, the highest team score when time runs out.',
        'win_condition' => 'wonder_tier',
        'available' => true,
        'defaults' => ['round_hours' => 720, 'ceasefire_percent' => 50, 'upgrade_cost_percent' => 200, 'gate_cost_percent' => 100, 'gate_tier_hours' => 12],
        'rules' => ['wonder.enabled' => true],
    ],
    'cold_war_ascension' => [
        'label' => 'Cold War',
        'variant_of' => 'cold_war',
        'variant' => 'Ascension',
        'tagline' => 'The upgrade race',
        'description' => 'No fighting between players for the first half of the round, and ship upgrades cost twice as much. Race your team\'s ships up the upgrade levels: every level of every component (hull, engines, power, computer, sensors, beams, torpedo launchers, shields, armor and cloak) on every member\'s ship counts, and a team passing a quarter, half, three quarters or 90% of the way is announced in the news. A captain who is destroyed starts over in a new ship. Recommended map: Dead-End Tycoon.',
        'win' => 'The first team whose ships reach the target total upgrade level; if nobody does, the team with the most upgrade levels when time runs out.',
        'win_condition' => 'ascension_level',
        'available' => true,
        'defaults' => ['round_hours' => 720, 'ceasefire_percent' => 50, 'upgrade_cost_percent' => 200, 'ascension_target' => 750],
    ],
    'pirate_havens' => [
        'label' => 'Pirate Havens',
        'variant' => 'Infamy',
        'mode_tagline' => 'The no-port economy',
        'tagline' => 'Infamy',
        'description' => 'Ports in only one sector in ten and three times the production. Infamy comes only from destroying ships, raiding planets and claiming bounties; trading earns none. Every captain carries a bounty that grows with their score. Recommended modifiers: Living Galaxy, Alignment & Bounties, Smuggling.',
        'win' => 'The first team to the target Infamy; if nobody gets there, the most infamous team when time runs out.',
        'win_condition' => 'infamy_target',
        'available' => true,
        'defaults' => ['round_hours' => 336, 'production_multiplier' => 3.0, 'port_percent' => 10, 'infamy_target' => 2500, 'bounty_per_score' => 100],
        'rules' => ['infamy.enabled' => true],
    ],
    'pirate_bounty_target' => [
        'label' => 'Pirate Havens',
        'variant_of' => 'pirate_havens',
        'variant' => 'Bounty Target',
        'tagline' => 'Most wanted',
        'description' => 'Ports in only one sector in ten and three times the production. Every act of piracy (destroying ships, raiding planets, claiming bounties) earns Infamy, and the Havens put a price on each captain\'s head that grows with it. A captain who is destroyed loses their price: the killer collects it. Bounties placed by a captain\'s own team do not count. Recommended modifiers: Living Galaxy, Alignment & Bounties, Smuggling.',
        'win' => 'The first team whose combined bounty reaches the target; if nobody gets there, the most wanted team when time runs out.',
        'win_condition' => 'bounty_target',
        'available' => true,
        'defaults' => ['round_hours' => 336, 'production_multiplier' => 3.0, 'port_percent' => 10, 'bounty_target' => 5000000, 'bounty_per_infamy' => 1000],
        'rules' => ['infamy.enabled' => true, 'infamy.bounty_basis' => 'infamy'],
    ],
    'asymmetric_factions' => [
        'label' => 'Asymmetric Factions',
        'tagline' => 'Empire against Rebels',
        'description' => 'Two locked sides: every captain flies for the Empire or the Rebellion, whichever has fewer players, and teams cannot be changed. The Empire\'s ships are tougher and start in the core near its Capital; the Rebellion\'s are faster and harder to see and start at its Capital far out on the rim. Each Capital cannot be attacked while its side holds any of its relay planets. Recommended map: Concentric Rings.',
        'win' => 'Take the enemy Capital once its relays have fallen; if neither side does, the side with the higher score when time runs out.',
        'win_condition' => 'destroy_enemy_capital',
        'available' => true,
        'defaults' => ['round_hours' => 720, 'relays' => 3, 'capital_fighters' => 50000, 'relay_fighters' => 10000],
    ],
];
