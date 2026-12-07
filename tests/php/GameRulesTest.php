<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\GameRules;

/** Game modes and rounds: presets, the admin's choice, the round record and its settings applied over the config. */
final class GameRulesTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Services as a new request would build them (with the current round applied). */
    private function rebuild(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    public function testPresetsAreCompleteAndUseKnownSettings(): void
    {
        foreach (GameRules::modes() as $key => $m) {
            foreach (['label', 'tagline', 'description', 'win', 'win_condition', 'defaults'] as $field) {
                $this->assertTrue(isset($m[$field]), "$key has $field");
            }
            foreach (array_keys($m['defaults']) as $setting) {
                $this->assertTrue(isset(GameRules::SETTINGS[$setting]), "$key: $setting is a known setting");
            }
        }
        $this->assertTrue(GameRules::modes()['standard']['available']);
        $this->assertTrue(GameRules::modes()['blitz']['available']);
        $this->assertSame(GameRules::COMMON, GameRules::settingsFor('standard'));
        $this->assertSame(array_merge(GameRules::COMMON, ['target_score', 'countdown_minutes']), GameRules::settingsFor('blitz'));
    }

    /** Every game mode is available now: a made-up one marked "coming later" checks that such a mode is refused. */
    private function withComingMode(callable $fn): mixed
    {
        $prop = new \ReflectionProperty(GameRules::class, 'modes');
        $prop->setAccessible(true);
        $saved = GameRules::modes();
        $prop->setValue(null, $saved + ['coming_soon' => ['label' => 'Coming Soon', 'tagline' => '', 'description' => '', 'win' => '',
            'win_condition' => 'net_worth_timer', 'available' => false, 'defaults' => []]]);
        try {
            return $fn();
        } finally {
            $prop->setValue(null, $saved);
        }
    }

    public function testChoicesAreCheckedAndBlanksTakeTheModeOrServerDefault(): void
    {
        $c = self::$config;
        $this->assertSame('INVALID_GAME_MODE', GameRules::normalise('chess', [], $c)['code']);
        $this->assertSame('GAME_MODE_NOT_AVAILABLE', $this->withComingMode(fn() => GameRules::normalise('coming_soon', [], $c)['code']));
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('standard', ['round_hours' => '0'], $c)['code']);
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('standard', ['max_turns' => '2.5'], $c)['code']);
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('standard', ['start_credits' => 'lots'], $c)['code']);
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('standard', ['production_multiplier' => '50'], $c)['code']);

        $std = GameRules::normalise('standard', [], $c)['settings'];
        $this->assertSame(720, $std['round_hours']);
        $this->assertSame((int)$c['game']['max_turns'], $std['max_turns'], 'Standard keeps the server value');
        $this->assertSame((int)$c['scheduler']['turns'], $std['turns_per_tick']);
        $this->assertSame(1.0, $std['production_multiplier']);

        $blitz = GameRules::normalise('blitz', ['round_hours' => '24', 'production_multiplier' => '2.5', 'max_turns' => ''], $c)['settings'];
        $this->assertSame(24, $blitz['round_hours']);
        $this->assertSame(2.5, $blitz['production_multiplier']);
        $this->assertSame(250, $blitz['max_turns'], 'blank takes the preset');
        $this->assertSame(100000, $blitz['target_score']);
        $this->assertFalse(isset($std['target_score']), 'Standard has no target');
    }

    public function testARoundIsStoredAndItsSettingsApplyOverTheConfig(): void
    {
        $gen = $this->svc('universeGenerator');
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $this->assertSame('GAME_MODE_NOT_AVAILABLE', $this->withComingMode(fn() => $gen->create(30, 5, 'random_web', [], ['mode' => 'coming_soon'])['code']));
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe')['c']);

        $r = $gen->create(30, 5, 'random_web', [], ['mode' => 'blitz', 'settings' => ['round_hours' => '48']]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame('blitz', $r['game_mode']);
        $this->assertContains('(Blitz, Random Web (standard map))', $r['message']);
        $round = $gen->status()['round'];
        $this->assertSame('blitz', $round['game_mode']);
        $this->assertSame('running', $round['state']);
        $this->assertSame(50000, $round['settings']['start_credits']);

        $this->rebuild();
        $cfg = self::$svc['config'];
        $this->assertSame(250, $cfg['game']['max_turns']);
        $this->assertSame(250, $cfg['game']['round_start_turns']);
        $this->assertSame(50000, $cfg['game']['round_start_credits']);
        $this->assertSame(4, $cfg['scheduler']['turns']);
        $this->assertSame(round(self::$config['planet_economy']['production_rate'] * 5, 6), round($cfg['planet_economy']['production_rate'], 6));
        $this->assertSame(round(self::$config['trading']['ore']['regeneration_rate'] * 5, 6), round($cfg['trading']['ore']['regeneration_rate'], 6));

        // A captain who signs up this round starts with the round's credits and turns; other ship types in proportion
        // (a Merchant has 5/3 of a Balanced ship's credits and 2/3 of its turns), never past the most turns a ship can bank.
        $id = $this->svc('shipModel')->register('blitzer@example.com', 'password123', 'Blitzer', $cfg['game'], 'balanced');
        $this->assertSame(50000, (int)$this->ship($id)['credits']);
        $this->assertSame(250, (int)$this->ship($id)['turns']);
        $m = $this->svc('shipModel')->register('trader@example.com', 'password123', 'Trader', $cfg['game'], 'merchant');
        $this->assertSame(83333, (int)$this->ship($m)['credits']);
        $this->assertSame(167, (int)$this->ship($m)['turns']);
        $s = $this->svc('shipModel')->register('scout@example.com', 'password123', 'Scout', $cfg['game'], 'scout');
        $this->assertSame(250, (int)$this->ship($s)['turns'], 'capped at max_turns');
        // Without a round the ship types keep their own values.
        $plain = $this->svc('shipModel')->register('plain@example.com', 'password123', 'Plain', self::$config['game'], 'merchant');
        $this->assertSame(5000, (int)$this->ship($plain)['credits']);

        // What players see.
        $s = $this->svc('gameRules')->summary();
        $this->assertSame('Blitz', $s['label']);
        $this->assertSame('Random Web (standard map)', $s['layout_label']);
        $this->assertSame('none', $s['modifiers']);
        $this->assertTrue($s['seconds_left'] > 47 * 3600 && $s['seconds_left'] <= 48 * 3600);
        $this->assertContains('day', $s['time_left']);
        $texts = array_column($s['settings'], 'text', 'key');
        $this->assertSame('5x', $texts['production_multiplier']);
        $this->assertSame('2 days', $texts['round_hours']);
        $this->assertSame('100,000', $texts['target_score']);
    }

    public function testAResetStartsTheNextRoundFromTheServerSettingsNotTheLastRound(): void
    {
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $this->assertTrue($this->svc('universeGenerator')->create(30, 5, 'random_web', [], ['mode' => 'blitz'])['success']);
        $this->rebuild();
        $this->assertSame(250, self::$svc['config']['game']['max_turns']);
        $this->assertSame(250, $this->svc('universeGenerator')->modeDefaults()['blitz']['max_turns']);
        $this->assertSame((int)self::$config['game']['max_turns'], $this->svc('universeGenerator')->modeDefaults()['standard']['max_turns']);

        $r = $this->svc('universeGenerator')->reset('keep_players', 30, 5);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame('standard', $r['game_mode'], 'no choice means Standard');
        $this->assertSame((int)self::$config['game']['max_turns'], $r['round_settings']['max_turns']);
        $rows = $this->db()->fetchAll('SELECT round_id, game_mode, state, ended_at FROM rounds ORDER BY round_id');
        $this->assertSame(['blitz', 'standard'], array_column($rows, 'game_mode'));
        $this->assertSame('ended', $rows[0]['state']);
        $this->assertTrue($rows[0]['ended_at'] !== null);
        $this->assertSame('running', $rows[1]['state']);
        $this->rebuild();
        $this->assertSame((int)self::$config['game']['max_turns'], self::$svc['config']['game']['max_turns']);
        $news = $this->db()->fetchOne("SELECT newstext FROM news WHERE headline = 'The galaxy has been remade' ORDER BY news_id DESC LIMIT 1");
        $this->assertContains('for a round of Standard', $news['newstext']);
    }

    public function testAUniverseFromBeforeRoundsPlaysAsStandardWithNoEnd(): void
    {
        $s = $this->svc('gameRules')->summary();
        $this->assertSame(null, $s['round_id']);
        $this->assertSame('standard', $s['mode']);
        $this->assertSame('no end set', $s['time_left']);
        $this->assertSame(self::$config['game']['max_turns'], GameRules::apply(self::$db, self::$config)['game']['max_turns']);
    }

    public function testTimeLeftAndFormatting(): void
    {
        $this->assertSame('ended', GameRules::timeLeft(0));
        $this->assertSame('less than a minute', GameRules::timeLeft(30));
        $this->assertSame('45 minutes', GameRules::timeLeft(45 * 60 + 10));
        $this->assertSame('2 hours 5 minutes', GameRules::timeLeft(2 * 3600 + 5 * 60));
        $this->assertSame('1 day 3 hours', GameRules::timeLeft(27 * 3600 + 59));
        $this->assertSame('30 days', GameRules::format('round_hours', 720));
        $this->assertSame('36 hours', GameRules::format('round_hours', 36));
        $this->assertSame('1 hour', GameRules::format('round_hours', 1));
        $this->assertSame('2.5x', GameRules::format('production_multiplier', 2.5));
        $this->assertSame('60 minutes', GameRules::format('countdown_minutes', 60));
    }
}
