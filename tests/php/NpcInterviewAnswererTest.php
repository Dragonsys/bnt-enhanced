<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\NpcAgent\NpcInterviewAnswerer;
use BNT\NpcAgent\OpenRouterClient;

/** A model that answers from a script and records what it was asked; it never touches the network. */
final class ScriptedInterviewModel extends OpenRouterClient
{
    /** @var list<array{model: string, fallbacks: array, messages: array}> */
    public array $calls = [];

    public function __construct(private array $reply) {}

    public function chat(string $model, array $fallbackModels, array $messages, array $tools = []): array
    {
        $this->calls[] = ['model' => $model, 'fallbacks' => $fallbackModels, 'messages' => $messages];
        return $this->reply;
    }
}

/**
 * Issue #227: an LLM-controlled NPC answers the Courier's question in its own voice. The answerer needs the same
 * settings as the NPC worker, logs the call under the NPC, and says "no AI answer" (null) whenever it cannot be had,
 * so the Courier falls back to the written answers.
 */
final class NpcInterviewAnswererTest extends DbTestCase
{
    private function npcRow(string $controller = 'llm', ?string $model = null): array
    {
        $npc = $this->svc('npcService')->spawn('xenobe', ['sector' => 8, 'controller' => $controller, 'model' => $model]);
        return ['ship_id' => $npc['ship_id'], 'character_name' => $npc['name'], 'controller' => $controller, 'faction' => 'xenobe',
            'persona' => json_encode(['name' => 'Kor', 'temperament' => 'cruel and opportunistic', 'speech_style' => 'terse, in character'] + ['fallback_models' => ['mock/b']]), 'model' => $model];
    }

    private function settings(array $pairs): void
    {
        foreach ($pairs as $key => $value) {
            $this->db()->execute('INSERT INTO npc_settings (key, value) VALUES (:k, :v) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value', ['k' => $key, 'v' => $value]);
        }
    }

    private function ok(string $text): array
    {
        return ['ok' => true, 'message' => ['content' => $text], 'model' => 'mock/a', 'input_tokens' => 50, 'output_tokens' => 12, 'cost_usd' => 0.0004];
    }

    public function testItAnswersWithTheNpcsOwnModelAndLogsTheCall(): void
    {
        $this->settings(['llm_enabled' => 'true', 'openrouter_api_key' => 'test-key', 'default_model' => 'mock/default']);
        $npc = $this->npcRow('llm', 'mock/raider');
        $model = new ScriptedInterviewModel($this->ok("  *snarls*  \"The hive is patient.\"\n\nIt always wins. "));
        $answer = (new NpcInterviewAnswerer($this->db(), self::$config, $model))->answer($npc, 'Kor, any regrets about Pete?', 25);
        $this->assertSame('The hive is patient. It always wins.', $answer, 'one plain line, no quotation marks or stage directions');
        $this->assertCount(1, $model->calls);
        $this->assertSame('mock/raider', $model->calls[0]['model'], "the NPC's own model");
        $this->assertSame(['mock/b'], $model->calls[0]['fallbacks']);
        $system = $model->calls[0]['messages'][0]['content'];
        $this->assertContains('at most 25 words', $system);
        $this->assertContains('You are Kor', $system);
        $this->assertContains('Xenobe Raiders', $system);
        $this->assertNotContains('{{', $system, 'every placeholder is filled');
        $this->assertContains('<<<Kor, any regrets about Pete?>>>', $model->calls[0]['messages'][1]['content'], 'the question reaches the model as delimited data');
        $log = $this->db()->fetchOne('SELECT * FROM npc_action_log WHERE ship_id = :s', ['s' => $npc['ship_id']]);
        $this->assertSame('courier_interview', $log['tool']);
        $this->assertSame('mock/a', $log['model']);
        $this->assertSame(50, (int)$log['input_tokens']);
        $this->assertSame(12, (int)$log['output_tokens']);
    }

    public function testItUsesTheDefaultModelWhenTheNpcHasNone(): void
    {
        $this->settings(['llm_enabled' => 'true', 'openrouter_api_key' => 'test-key', 'default_model' => 'mock/default']);
        $model = new ScriptedInterviewModel($this->ok('Fine.'));
        (new NpcInterviewAnswerer($this->db(), self::$config, $model))->answer($this->npcRow('llm', null), 'Question?', 25);
        $this->assertSame('mock/default', $model->calls[0]['model']);
    }

    public function testItGivesNoAnswerWhenAnythingIsMissingOrTheCallFails(): void
    {
        $npc = $this->npcRow('llm');
        $model = new ScriptedInterviewModel($this->ok('Never used.'));
        $answerer = new NpcInterviewAnswerer($this->db(), self::$config, $model);
        $this->assertNull($answerer->answer($npc, 'Q?', 25), 'LLM control is off');
        $this->settings(['llm_enabled' => 'true']);
        $this->assertNull($answerer->answer($npc, 'Q?', 25), 'no OpenRouter key');
        $this->settings(['openrouter_api_key' => 'test-key']);
        $this->assertNull($answerer->answer($npc, 'Q?', 25), 'no model anywhere');
        $this->settings(['default_model' => 'mock/default']);
        $this->assertNull($answerer->answer($this->npcRow('scripted'), 'Q?', 25), 'a scripted NPC has no AI voice');
        $this->assertSame(0, count($model->calls), 'none of those reached the model');

        $this->assertSame('Never used.', $answerer->answer($npc, 'Q?', 25), 'everything set: it answers');
        $failing = new ScriptedInterviewModel(['ok' => false, 'error' => 'HTTP 500: boom']);
        $this->assertNull((new NpcInterviewAnswerer($this->db(), self::$config, $failing))->answer($npc, 'Q?', 25), 'a failed call');
        $error = $this->db()->fetchOne("SELECT result FROM npc_action_log WHERE ship_id = :s AND tool = '_error'", ['s' => $npc['ship_id']]);
        $this->assertContains('HTTP 500', (string)$error['result'], 'the failure is in the NPC log');
        $empty = new ScriptedInterviewModel($this->ok(" \n "));
        $this->assertNull((new NpcInterviewAnswerer($this->db(), self::$config, $empty))->answer($npc, 'Q?', 25), 'an empty answer');
    }

    public function testItStopsWhenTheNpcsDailyBudgetIsSpent(): void
    {
        $this->settings(['llm_enabled' => 'true', 'openrouter_api_key' => 'test-key', 'default_model' => 'mock/default', 'daily_budget_usd' => '0.50']);
        $npc = $this->npcRow('llm');
        $this->db()->execute("INSERT INTO npc_action_log (ship_id, wake_id, step, cost_usd) VALUES (:s, '00000000-0000-4000-8000-000000000001', 1, 0.75)", ['s' => $npc['ship_id']]);
        $model = new ScriptedInterviewModel($this->ok('Over budget.'));
        $this->assertNull((new NpcInterviewAnswerer($this->db(), self::$config, $model))->answer($npc, 'Q?', 25));
        $this->assertSame(0, count($model->calls));
    }
}
