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
 *
 * 'available' => false lists a mode as coming later: it is shown but cannot be chosen yet.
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
        'label' => 'Blitz / Weekend War',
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
        'description' => 'Sector 1 is open to combat. Hold it, through the strongest planet there or the most sector fighters, for long enough in total to win.',
        'win' => 'Hold sector 1 for the target time in total.',
        'win_condition' => 'citadel_timer',
        'available' => false,
        'defaults' => ['round_hours' => 336],
    ],
    'xenobe_swarm' => [
        'label' => 'Xenobe Swarm',
        'tagline' => 'Co-op extermination',
        'description' => 'Every player against the Xenobe: destroy all of their hive planets before the round ends.',
        'win' => 'Players win together by destroying every hive; the Xenobe win if the round ends first.',
        'win_condition' => 'exterminate_hives',
        'available' => false,
        'defaults' => ['round_hours' => 336],
    ],
    'cold_war' => [
        'label' => 'Cold War',
        'tagline' => 'The wonder project',
        'description' => 'No fighting between players for the first half of the round. Race to build a Stellar Gate to tier 10 on one of your planets.',
        'win' => 'The first team to finish a tier-10 Stellar Gate.',
        'win_condition' => 'wonder_tier',
        'available' => false,
        'defaults' => ['round_hours' => 720],
    ],
    'pirate_havens' => [
        'label' => 'Pirate Havens',
        'tagline' => 'Infamy',
        'description' => 'Few ports and rich production. Infamy comes only from destroying ships, raiding planets and claiming bounties.',
        'win' => 'The first team to the target Infamy.',
        'win_condition' => 'infamy_target',
        'available' => false,
        'defaults' => ['round_hours' => 336],
    ],
    'asymmetric_factions' => [
        'label' => 'Asymmetric Factions',
        'tagline' => 'Empire against Rebels',
        'description' => 'Two locked sides with different ships and bases. Destroy the other side\'s Capital once its relays have fallen.',
        'win' => 'Destroy the enemy Capital planet.',
        'win_condition' => 'destroy_enemy_capital',
        'available' => false,
        'defaults' => ['round_hours' => 720],
    ],
];
