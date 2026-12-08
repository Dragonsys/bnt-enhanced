<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Version;

/**
 * The update check: once a day (the update_check scheduled task, or "Check now" on Admin -> Dashboard) it asks the
 * game's GitHub repository for its latest release and keeps the answer. When that release is newer than this server's
 * version (BNT\Version), Admin -> Dashboard says so, with a link to the release. It is a notice only: nothing is
 * downloaded or installed, and upgrading stays the admin's own job (docs/VERSIONING.md).
 *
 * The request is one GET to https://api.github.com/repos/OWNER/REPO/releases/latest with a User-Agent naming the game
 * and its version (GitHub requires one); nothing else about the server is sent. The repository is update_check.repository
 * ("owner/name"), or else the one game.source_url points at when that is a github.com address. The answer is untrusted:
 * only its tag_name (vMAJOR.MINOR.PATCH) and html_url (that release's page in the same repository) are kept.
 *
 * The result is stored in npc_settings under RESULT_KEY as JSON: when it was checked, whether it worked, the latest
 * release and its page (kept from the last good check when a later one fails), and a short error.
 */
final class UpdateCheck
{
    public const RESULT_KEY = 'update_check.last';
    public const TIMEOUT_SECONDS = 5;
    public const MAX_BYTES = 262144;

    /** @var callable(string): array{status: int, body: string} */
    private $fetch;

    /** @param ?callable(string): array{status: int, body: string} $fetch the HTTP GET (tests pass their own) */
    public function __construct(
        private Database $db,
        private array $config,
        ?callable $fetch = null
    ) {
        $this->fetch = $fetch ?? [$this, 'httpGet'];
    }

    public function enabled(): bool
    {
        return (bool)($this->config['update_check']['enabled'] ?? true);
    }

    /** "owner/name" of the repository to ask, or null when there is none on GitHub. */
    public function repository(): ?string
    {
        $repo = trim((string)($this->config['update_check']['repository'] ?? ''));
        if ($repo === '') {
            $source = (string)($this->config['game']['source_url'] ?? '');
            if (preg_match('#\Ahttps://github\.com/([A-Za-z0-9-]{1,39})/([A-Za-z0-9._-]{1,100}?)(?:\.git)?/?\z#', $source, $m) === 1) {
                $repo = $m[1] . '/' . $m[2];
            }
        }
        return preg_match('#\A[A-Za-z0-9-]{1,39}/[A-Za-z0-9._-]{1,100}\z#', $repo) === 1 ? $repo : null;
    }

    /** The scheduled task: check (unless switched off) and say what was found. */
    public function run(): string
    {
        if (!$this->enabled()) {
            return 'Update check is off';
        }
        $r = $this->check();
        if (!$r['ok']) {
            return 'Update check failed: ' . $r['error'];
        }
        if ($r['latest'] === null) {
            return 'No release published yet (running ' . Version::CURRENT . ')';
        }
        return 'Latest release ' . $r['latest'] . ', running ' . Version::CURRENT
            . (Version::isNewer($r['latest']) ? ': an update is available' : ': up to date');
    }

    /**
     * Ask GitHub now and store the answer.
     * @return array{checked_at: string, ok: bool, latest: ?string, url: ?string, error: ?string}
     */
    public function check(): array
    {
        $previous = $this->last();
        $result = ['checked_at' => gmdate('c'), 'ok' => false, 'latest' => $previous['latest'] ?? null,
            'url' => $previous['url'] ?? null, 'error' => null];
        $repo = $this->repository();
        if ($repo === null) {
            $result['error'] = 'no GitHub repository set (update_check.repository or game.source_url)';
            return $this->store($result);
        }
        try {
            $response = ($this->fetch)("https://api.github.com/repos/$repo/releases/latest");
        } catch (\Throwable) {
            $response = null;
        }
        $status = (int)($response['status'] ?? 0);
        if ($status === 404) {
            // The repository has no published release yet.
            return $this->store(['ok' => true, 'latest' => null, 'url' => null] + $result);
        }
        if ($status !== 200) {
            $result['error'] = $status === 0 ? 'could not reach GitHub' : "GitHub answered HTTP $status";
            return $this->store($result);
        }
        $data = json_decode((string)($response['body'] ?? ''), true);
        $latest = is_array($data) && is_string($data['tag_name'] ?? null) ? Version::normalise($data['tag_name']) : null;
        $url = is_array($data) && is_string($data['html_url'] ?? null) ? $data['html_url'] : '';
        $page = 'https://github.com/' . $repo . '/releases/';
        if ($latest === null || !str_starts_with(strtolower($url), strtolower($page))
            || preg_match('#\A[^\s"\'<>\\\\`]+\z#', $url) !== 1) {
            $result['error'] = 'GitHub\'s answer was not a release';
            return $this->store($result);
        }
        return $this->store(['ok' => true, 'latest' => $latest, 'url' => $url] + $result);
    }

    /**
     * The last stored result, or null before the first check.
     * @return ?array{checked_at: string, ok: bool, latest: ?string, url: ?string, error: ?string}
     */
    public function last(): ?array
    {
        try {
            $row = $this->db->fetchOne('SELECT value FROM npc_settings WHERE key = :k', ['k' => self::RESULT_KEY]);
        } catch (\Throwable) {
            return null;
        }
        $data = $row ? json_decode((string)$row['value'], true) : null;
        if (!is_array($data)) {
            return null;
        }
        $latest = is_string($data['latest'] ?? null) ? Version::normalise($data['latest']) : null;
        return [
            'checked_at' => (string)($data['checked_at'] ?? ''),
            'ok' => (bool)($data['ok'] ?? false),
            'latest' => $latest,
            'url' => $latest !== null && is_string($data['url'] ?? null) ? $data['url'] : null,
            'error' => is_string($data['error'] ?? null) ? $data['error'] : null,
        ];
    }

    /** What Admin -> Dashboard shows: the last result plus whether its release is newer than this server. */
    public function status(): array
    {
        $last = $this->last();
        return [
            'enabled' => $this->enabled(),
            'repository' => $this->repository(),
            'current' => Version::CURRENT,
            'last' => $last,
            'newer' => $last !== null && $last['latest'] !== null && Version::isNewer($last['latest']),
        ];
    }

    private function store(array $result): array
    {
        $this->db->execute(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            ['k' => self::RESULT_KEY, 'v' => json_encode($result, JSON_UNESCAPED_SLASHES)]
        );
        return $result;
    }

    /**
     * GET $url over HTTPS (certificate checked), with curl when PHP has it and PHP's own streams otherwise.
     * @return array{status: int, body: string}
     */
    private function httpGet(string $url): array
    {
        $headers = ['Accept: application/vnd.github+json', 'User-Agent: BlackNova-Traders/' . Version::CURRENT];
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS, CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            return ['status' => $body === false ? 0 : $status, 'body' => substr((string)$body, 0, self::MAX_BYTES)];
        }
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => self::TIMEOUT_SECONDS,
                'ignore_errors' => true, 'follow_location' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @file_get_contents($url, false, $context, 0, self::MAX_BYTES);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#\AHTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        return ['status' => $body === false ? 0 : $status, 'body' => (string)$body];
    }
}
