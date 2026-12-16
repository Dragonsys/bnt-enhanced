<?php

declare(strict_types=1);

namespace BNT\NpcAgent;

use BNT\Core\Database;
use BNT\Services\UntrustedText;

/**
 * Lets an LLM-controlled NPC answer a Galactic Courier question in its own voice (issue #227).
 *
 * It uses the same settings as the NPC worker and needs nothing new: LLM control on, the OpenRouter key and the budgets
 * from Admin -> NPCs -> Global (npc_settings, else config), and the NPC's own model, else the default model. Whenever
 * anything is missing, or the call fails, answer() returns null and the Courier uses a written answer instead. The call
 * is logged under the NPC in npc_action_log and counts toward its daily budget, like a wake.
 *
 * The question names players, so it goes to the model inside <<< >>> as data. NewsService still cuts the answer to the
 * quote word limit and filters it like any quote.
 */
final class NpcInterviewAnswerer
{
    public function __construct(
        private Database $db,
        private array $config,
        private ?OpenRouterClient $client = null   // tests pass a stub; null builds the real client from the settings
    ) {}

    /**
     * @param array $npc ships row of the NPC joined with its npc_profiles row (ship_id, character_name, controller, faction, persona, model)
     * @return ?string the model's answer, or null when no AI answer can be had
     */
    public function answer(array $npc, string $question, int $maxWords): ?string
    {
        if (($npc['controller'] ?? '') !== 'llm') {
            return null;
        }
        $cfg = $this->config['npc'] ?? [];
        $store = new Store($this->db->getConnection(), $cfg);
        if (!$store->setting('llm_enabled', false)) {
            return null;
        }
        $apiKey = AgentFactory::apiKey($store, $cfg);
        $model = trim((string)($npc['model'] ?? '')) ?: trim((string)$store->setting('default_model', ''));
        $shipId = (int)$npc['ship_id'];
        if ($apiKey === '' || $model === '' || !$this->budgetLeft($store, $shipId)) {
            return null;
        }
        $client = $this->client ?? new OpenRouterClient(
            (string)($cfg['openrouter_url'] ?? ''),
            $apiKey,
            $cfg['price_per_million'] ?? ['input' => 3.0, 'output' => 15.0],
            max(3, (int)($this->config['news']['npc_ai_timeout'] ?? 15))
        );
        $persona = is_array($npc['persona'] ?? null) ? $npc['persona'] : (json_decode((string)($npc['persona'] ?? ''), true) ?: []);
        $fallbacks = $persona['fallback_models'] ?? ($cfg['default_fallback_models'] ?? []);
        $wake = Worker::uuid();
        try {
            $reply = $client->chat($model, is_array($fallbacks) ? $fallbacks : [], [
                ['role' => 'system', 'content' => $this->system($npc, $persona, $maxWords)],
                ['role' => 'user', 'content' => 'The Galactic Courier asks you: ' . UntrustedText::wrap($question, 300)],
            ]);
        } catch (\Throwable $e) {
            $reply = ['ok' => false, 'error' => 'exception: ' . $e->getMessage()];
        }
        if (empty($reply['ok'])) {
            $store->log($shipId, $wake, 1, '_error', null, ['error' => 'courier interview: ' . mb_substr((string)($reply['error'] ?? 'failed'), 0, 300)]);
            return null;
        }
        $text = self::clean((string)($reply['message']['content'] ?? ''));
        $store->log($shipId, $wake, 1, 'courier_interview', ['question' => $question], ['answer' => $text],
            $reply['model'] ?? $model, $reply['input_tokens'] ?? null, $reply['output_tokens'] ?? null, $reply['cost_usd'] ?? null);
        return $text !== '' ? $text : null;
    }

    private function budgetLeft(Store $store, int $shipId): bool
    {
        $spend = $store->spendToday();
        return ($spend['per_npc'][$shipId] ?? 0.0) < (float)$store->setting('daily_budget_usd', 1.0)
            && $spend['global'] < (float)$store->setting('global_daily_budget_usd', 10.0);
    }

    private function system(array $npc, array $persona, int $maxWords): string
    {
        $faction = $this->config['npc']['factions'][$npc['faction'] ?? ''] ?? ['label' => (string)($npc['faction'] ?? 'captain')];
        $file = rtrim((string)($this->config['npc']['prompt_dir'] ?? dirname(__DIR__, 2) . '/config/npc_prompts'), '/\\') . '/interview.md';
        return trim(strtr((string)file_get_contents($file), [
            '{{name}}' => Tools::clean((string)($persona['name'] ?? $npc['character_name'] ?? 'Captain')),
            '{{faction_label}}' => (string)$faction['label'],
            '{{temperament}}' => Tools::clean((string)($persona['temperament'] ?? 'steady')),
            '{{speech_style}}' => Tools::clean((string)($persona['speech_style'] ?? 'brief')),
            '{{max_words}}' => (string)max(1, $maxWords),
        ]));
    }

    /** The model's text as one plain line: no quotation marks, markdown or stage directions. */
    private static function clean(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');
        $text = preg_replace('/\*[^*]*\*/u', '', $text) ?? $text;
        $text = trim(str_replace(['"', '“', '”', '*', '`'], '', $text));
        return trim($text);
    }
}
