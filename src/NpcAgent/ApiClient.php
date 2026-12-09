<?php

declare(strict_types=1);

namespace BNT\NpcAgent;

/**
 * HTTP client for the public BNT API, authenticated as one NPC.
 * This is the worker's only path into game state: every rule check applies.
 */
class ApiClient
{
    /**
     * @param bool $loopback connect to 127.0.0.1 (keeping the real host name, for virtual hosts and TLS) when the API's
     *                       host is a name; if nothing answers there, fall back to the normal address for good
     */
    public function __construct(private string $baseUrl, private int $timeout = 20, private bool $loopback = false, private string $workerKey = '') {}

    /**
     * @return array{status: int, body: array, retry_after: ?int}
     */
    public function request(string $method, string $path, string $token, ?array $json = null, array $query = []): array
    {
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
        if ($query) {
            $url .= '?' . http_build_query($query);
        }
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
        if ($this->workerKey !== '') {
            // Proves the call comes from this server's own worker wherever it connects from (ApiAuth::npcSourceAllowed).
            $headers[] = 'X-NPC-Worker-Key: ' . $this->workerKey;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADER => true,
        ]);
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $resolve = $this->loopbackResolve($url);
        if ($resolve !== null) {
            curl_setopt($ch, CURLOPT_RESOLVE, [$resolve]);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        }
        $raw = curl_exec($ch);
        if ($raw === false && $resolve !== null && in_array(curl_errno($ch), [6, 7, 28, 35, 51, 60], true)) {
            // Nothing (or a different site) answers on loopback here: use the public address from now on.
            $this->loopback = false;
            return $this->request($method, $path, $token, $json, $query);
        }
        if ($raw === false) {
            $err = curl_error($ch);
            return ['status' => 0, 'body' => ['success' => false, 'error' => ['message' => "Game API unreachable: $err", 'code' => 'API_UNREACHABLE']], 'retry_after' => null];
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr((string)$raw, 0, $headerSize);
        $body = json_decode(substr((string)$raw, $headerSize), true);
        if (!is_array($body) && $resolve !== null) {
            // Loopback reached some other site (a default virtual host): use the public address from now on.
            $this->loopback = false;
            return $this->request($method, $path, $token, $json, $query);
        }
        $retry = preg_match('/^Retry-After:\s*(\d+)/mi', $head, $m) ? (int)$m[1] : null;
        return [
            'status' => $status,
            'body' => is_array($body) ? $body : ['success' => false, 'error' => ['message' => "Unexpected response (HTTP $status)", 'code' => 'BAD_RESPONSE']],
            'retry_after' => $retry,
        ];
    }

    /** host:port:127.0.0.1 for CURLOPT_RESOLVE, or null to connect normally. */
    private function loopbackResolve(string $url): ?string
    {
        if (!$this->loopback) {
            return null;
        }
        $parts = parse_url($url);
        $host = (string)($parts['host'] ?? '');
        if ($host === '' || $host === 'localhost' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        $port = (int)($parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80));
        return "$host:$port:127.0.0.1";
    }

    /** Request with one polite retry on HTTP 429. */
    public function call(string $method, string $path, string $token, ?array $json = null, array $query = []): array
    {
        $r = $this->request($method, $path, $token, $json, $query);
        if ($r['status'] === 429 && ($r['retry_after'] ?? 99) <= 10) {
            sleep(max(1, (int)$r['retry_after']));
            $r = $this->request($method, $path, $token, $json, $query);
        }
        return $r;
    }
}
