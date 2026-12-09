<?php

declare(strict_types=1);

namespace BNT\NpcAgent;

/**
 * Builds the LLM worker (NPC wakes plus the Courier's stories and rumour lines) from the game's own settings, so it
 * needs no environment variables: the OpenRouter key and the game's API address come from Admin -> NPCs -> Global
 * (npc_settings), else from config (config/local.php or an environment variable).
 * Used by bin/npc-agent.php and by the llm_worker task that webcron runs (LlmWorkerTask).
 */
final class AgentFactory
{
    /** The OpenRouter API key, or '' when none is set anywhere. */
    public static function apiKey(Store $store, array $npc): string
    {
        return trim((string)$store->setting('openrouter_api_key', (string)($npc['openrouter_api_key'] ?? '')));
    }

    /**
     * The game's REST API, as the worker should call it: the admin's setting, else npc.api_base_url, else app_url,
     * else the address this request came in on (webcron), else a local development server.
     */
    public static function apiBaseUrl(Store $store, array $config, ?string $requestBase = null): string
    {
        $npc = $config['npc'] ?? [];
        $url = trim((string)$store->setting('api_base_url', (string)($npc['api_base_url'] ?? '')));
        if ($url === '' && ($config['app_url'] ?? '') !== '') {
            $url = rtrim((string)$config['app_url'], '/') . '/api/v1';
        }
        if ($url === '' && $requestBase !== null) {
            $url = $requestBase . '/api/v1';
        }
        return rtrim($url !== '' ? $url : 'http://localhost:8000/api/v1', '/');
    }

    /** scheme://host[:port] of the current HTTP request, or null outside one (CLI). */
    public static function requestBase(): ?string
    {
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '' || !preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) {
            return null;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    /** @param callable(string):void $log */
    public static function build(array $config, Store $store, string $apiKey, string $apiBaseUrl, callable $log): Worker
    {
        $npc = $config['npc'];
        $prompts = new Prompts($npc['prompt_dir']);
        $prices = $npc['price_per_million'] ?? ['input' => 3.0, 'output' => 15.0];
        // Reach the game over loopback where the server answers there: the API only takes NPC tokens from the worker's
        // own machine (npc.worker_ips), and a public address may route through a proxy such as Cloudflare.
        // The worker key lets the API accept the NPC tokens even when the call reaches it from another address
        // (through a proxy such as Cloudflare, or a host whose loopback serves a different site).
        $workerKey = $store->workerKey();
        $api = static fn() => new ApiClient($apiBaseUrl, 20, true, $workerKey);
        $worker = new Worker(
            $store,
            $api(),
            new OpenRouterClient($npc['openrouter_url'], $apiKey, $prices),
            new Tools($api(), new PromptGuard($prompts->allText())),
            $prompts,
            $npc,
            (string)$npc['tokens_file'],
            $log
        );
        $worker->setContentWorker(new ContentWorker(
            $store,
            $api(),
            new OpenRouterClient($npc['openrouter_url'], $apiKey, $prices),
            $config,
            (string)$npc['tokens_file'],
            $npc['prompt_dir'],
            $log
        ));
        return $worker;
    }
}
