<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\FeatureSettings;
use BNT\Services\GameSettings;

/** Settings an admin changes on /admin/settings: validation, storage and how they reach the game. */
final class GameSettingsTest extends DbTestCase
{
    public function testEverySettingExistsInTheConfigWithItsType(): void
    {
        $defaults = require dirname(__DIR__, 2) . '/config/config.php';
        foreach (GameSettings::specs() as $key => $spec) {
            $value = GameSettings::get($defaults, $key);
            $this->assertNotNull($value, "$key has a default in config/config.php");
            if ($spec['type'] === 'bool') {
                $this->assertTrue(is_bool($value), "$key is a switch");
            } else {
                $this->assertTrue(is_int($value) || is_float($value), "$key is a number");
                $shown = $spec['type'] === 'pct' ? $value * 100 : $value;
                $this->assertTrue($shown >= $spec['min'] && $shown <= $spec['max'], "$key default is inside its range");
            }
        }
        foreach (FeatureSettings::KEYS as $key) {
            $this->assertTrue(isset(GameSettings::specs()[$key]), "feature switch $key is listed");
        }
    }

    public function testValidation(): void
    {
        $this->assertSame(['ok' => true, 'value' => 0.0005], GameSettings::validate('ibank.interest', '0.05'), 'percent in, fraction out');
        $this->assertSame(['ok' => true, 'value' => 25000], GameSettings::validate('game.start_credits', '25,000'));
        $this->assertSame(['ok' => true, 'value' => false], GameSettings::validate('events.enabled', '0'));
        $this->assertSame(['ok' => true, 'value' => 1.5], GameSettings::validate('realspace.cost_multiplier', '1.5'));
        $this->assertFalse(GameSettings::validate('game.start_turns', 'lots')['ok']);
        $this->assertFalse(GameSettings::validate('game.start_turns', '10.5')['ok'], 'whole numbers only');
        $this->assertContains('between 0 and 100', GameSettings::validate('events.random_chance_pct', '101')['error']);
        $this->assertContains('between 0% and 100%', GameSettings::validate('ibank.transfer_fee', '150')['error']);
        $this->assertFalse(GameSettings::validate('database.password', 'x')['ok'], 'only listed settings');
        $this->assertSame('0.03', GameSettings::display('ibank.interest', 0.0003));
        $this->assertSame('1000000', GameSettings::display('starbase.genesis_price', 1000000));
    }

    public function testChangesReachTheGameAndResetRemovesThem(): void
    {
        GameSettings::set($this->db(), 'ibank.interest', 0.0005);
        GameSettings::set($this->db(), 'game.start_armor', 77);
        GameSettings::set($this->db(), 'events.enabled', false);
        $this->assertCount(3, GameSettings::overrides($this->db()));

        $config = Services::create(self::$config, $this->db())['config'];
        $this->assertSame(0.0005, $config['ibank']['interest']);
        $this->assertSame(77, $config['game']['start_armor']);
        $this->assertFalse($config['events']['enabled']);
        $this->assertSame(self::$config['game']['start_turns'], $config['game']['start_turns'], 'others untouched');

        $id = $this->svc('shipModel')->register('settings@example.com', 'password123', 'Newcomer', $config['game']);
        $this->assertSame(77, (int)$this->ship($id)['armor_pts'], 'a new player starts with the changed value');

        GameSettings::reset($this->db(), 'game.start_armor');
        $config = Services::create(self::$config, $this->db())['config'];
        $this->assertSame(self::$config['game']['start_armor'], $config['game']['start_armor']);
        $this->assertCount(2, GameSettings::overrides($this->db()));

        // Other rows in npc_settings (NPC overrides, maintenance, cron stamp) are not settings.
        $this->db()->execute("INSERT INTO npc_settings (key, value) VALUES ('scheduler.cron_last_run', 'x'), ('llm_enabled', 'true')");
        $this->assertCount(2, GameSettings::overrides($this->db()));
    }

    public function testSchedulerUsesTheChangedValues(): void
    {
        GameSettings::set($this->db(), 'scheduler.turns', 5);
        $this->makeUniverse();
        $id = $this->makePlayer('Waiting', ['turns' => 100]);
        $services = Services::create(self::$config, $this->db());
        $r = \BNT\Core\GameSchedule::build($this->db(), self::$config, $services)->forceRun('turn_generation');
        $this->assertSame('success', $r['status']);
        $this->assertSame(105, (int)$this->ship($id)['turns'], 'turns per cycle from the admin setting');
    }
}
