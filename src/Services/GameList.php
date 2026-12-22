<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * The game list (issue #164): the admin's opt-in to the public directory of games (default https://games.dragonsys.org),
 * its settings, the game's public address and the result of the last registration. The protocol is RealmForge's
 * docs/GAME_LIST.md (format 1); bnt-enhanced is the engine `bnt-enhanced`.
 *
 * Both are rows of npc_settings, so no database update is needed, and neither is a setting on Admin -> Settings, so the
 * Settings page's reset never touches them:
 *   - game_list.settings: JSON {enabled, description, show_players, show_active, list_url, app_url, saved_at}. list_url and app_url are
 *     empty while the default list and the config's app_url are meant. saved_at (UTC) is when the admin last saved.
 *   - game_list.result: JSON of the last request to the list (see GameListRegistrar::send()).
 *
 * GameListing builds the listing file from this, GameListRegistrar sends the requests.
 */
final class GameList
{
    public const SETTINGS_KEY = 'game_list.settings';
    public const RESULT_KEY = 'game_list.result';
    public const DEFAULT_LIST = 'https://games.dragonsys.org';
    /** The engine's key on the list: its page is <list>/bnt-enhanced. Never change it: the list groups games by it. */
    public const ENGINE_KEY = 'bnt-enhanced';
    public const DESCRIPTION_MAX = 500;
    /** The list's own words are cut to this many characters before they are kept or shown. */
    public const REASON_MAX = 300;
    public const ADDRESS_MAX = 255;

    /** Set for each request by public/index.php: the list's page for this engine while the game is listed (the page footer links to it). */
    public static ?string $footerLink = null;

    public function __construct(private Database $db, private array $config) {}

    /**
     * The admin's settings (defaults when none are saved). Throws when the database cannot be read.
     * @return array{enabled: bool, description: string, show_players: bool, show_active: bool, list_url: string, app_url: string, saved_at: ?string}
     */
    public function settings(): array
    {
        $row = $this->db->fetchOne('SELECT value FROM npc_settings WHERE key = :k', ['k' => self::SETTINGS_KEY]);
        $d = $row ? json_decode((string)$row['value'], true) : null;
        $d = is_array($d) ? $d : [];
        return [
            'enabled' => ($d['enabled'] ?? false) === true,
            'description' => is_string($d['description'] ?? null) ? $d['description'] : '',
            'show_players' => ($d['show_players'] ?? true) !== false,
            'show_active' => ($d['show_active'] ?? true) !== false,
            'list_url' => is_string($d['list_url'] ?? null) ? $d['list_url'] : '',
            'app_url' => is_string($d['app_url'] ?? null) ? $d['app_url'] : '',
            'saved_at' => is_string($d['saved_at'] ?? null) ? $d['saved_at'] : null,
        ];
    }

    /** The list's address to use: the saved one, else the default. */
    public function listUrl(array $settings): string
    {
        return self::normaliseListUrl($settings['list_url']) ?? self::DEFAULT_LIST;
    }

    /** Whether the listing file answers: the admin turned it on and wrote a description. */
    public function isListed(array $settings): bool
    {
        return $settings['enabled'] && trim($settings['description']) !== '';
    }

    /** The listing's page for this engine on the list while the game is listed, else null (the footer link). */
    public function footerLink(): ?string
    {
        $s = $this->settings();
        return $this->isListed($s) ? $this->listUrl($s) . '/' . self::ENGINE_KEY : null;
    }

    /**
     * The address registered with the list: the page's setting, else config app_url, and only when it is an https address
     * with no port and no path. Without one nothing is sent and the page says why.
     * @return array{url: ?string, source: string, reason: ?string}   source: page, config or none
     */
    public function address(array $settings): array
    {
        $page = trim($settings['app_url']);
        $source = $page !== '' ? 'page' : 'config';
        $raw = $page !== '' ? $page : trim((string)($this->config['app_url'] ?? ''));
        if ($raw === '') {
            return ['url' => null, 'source' => 'none', 'reason' => 'The game has no public address yet. Set it below (or app_url in config/local.php): the list is told the address players use, and a guess from this request could register the wrong one.'];
        }
        $url = self::normaliseAppUrl($raw);
        if ($url === null) {
            return ['url' => null, 'source' => $source, 'reason' => 'The game\'s address is not one the list can read: it has to be an https:// address with a lower-case host, no port and no trailing slash (a sub-folder path may use letters, digits and . _ ~ - only), such as https://bnt.example.com.'];
        }
        return ['url' => $url, 'source' => $source, 'reason' => null];
    }

    /**
     * The address the listing file gives as `url`: the set address when it is good, the request's own address when none is set
     * (https, the host in lower case, port 443 dropped), and null (the listing answers 404) when the set address is not good or the
     * request's address is not one the list reads (plain http, another port, a host that is not a plain name).
     * @param array<string, mixed> $server $_SERVER
     */
    public function listingUrl(array $settings, array $server): ?string
    {
        $address = $this->address($settings);
        if ($address['source'] !== 'none') {
            return $address['url'];
        }
        $host = strtolower(trim((string)($server['HTTP_HOST'] ?? '')));
        $https = in_array(strtolower((string)($server['HTTPS'] ?? '')), ['on', '1'], true)
            || strtolower(trim((string)($server['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https';
        if (!$https || preg_match('/\A([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::443)?\z/', $host, $m) !== 1) {
            return null;
        }
        return self::normaliseAppUrl('https://' . $m[1]);
    }

    /**
     * Check the admin's form. A form with any bad value saves nothing.
     * @param array<string, mixed> $post
     * @return array{ok: bool, errors: list<string>, values: array{enabled: bool, description: string, show_players: bool, show_active: bool, list_url: string, app_url: string}}
     */
    public function validate(array $post): array
    {
        $errors = [];
        $enabled = ($post['enabled'] ?? '') === '1';
        $showPlayers = ($post['show_players'] ?? '') === '1';
        $showActive = ($post['show_active'] ?? '') === '1';

        $description = $post['description'] ?? '';
        $description = is_string($description) ? trim(str_replace(["\r\n", "\r"], "\n", $description)) : '';
        if (!mb_check_encoding($description, 'UTF-8')) {
            $errors[] = 'The description is not valid text (UTF-8).';
        } elseif (preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}](?<![\n\t])/u', $description) === 1) {
            $errors[] = 'The description can only have line breaks as control characters (no other control characters or text-direction marks).';
        } elseif (mb_strlen($description) > self::DESCRIPTION_MAX) {
            $errors[] = 'The description can be at most ' . self::DESCRIPTION_MAX . ' characters (it is ' . mb_strlen($description) . ').';
        } elseif ($enabled && $description === '') {
            $errors[] = 'Write a description: the list shows it, and the game is only listed with one.';
        }

        $listRaw = $post['list_url'] ?? '';
        $listRaw = is_string($listRaw) ? trim($listRaw) : '';
        $list = '';
        if ($listRaw !== '') {
            $list = self::normaliseListUrl($listRaw) ?? '';
            if ($list === '') {
                $errors[] = 'The list\'s address has to be an https:// address (a port is fine) with no path, query or sign-in details, such as ' . self::DEFAULT_LIST . '. Plain http:// is only for a list on this computer (localhost, *.localhost, *.test or 127.x.x.x).';
            } elseif ($list === self::DEFAULT_LIST) {
                $list = '';
            }
        }

        $appRaw = $post['app_url'] ?? '';
        $appRaw = is_string($appRaw) ? trim($appRaw) : '';
        $app = '';
        if ($appRaw !== '') {
            $app = self::normaliseAppUrl($appRaw) ?? '';
            if ($app === '') {
                $errors[] = 'The game\'s address has to be an https:// address with a lower-case host, no port, query or sign-in details and no trailing slash (a sub-folder path may only use letters, digits and . _ ~ -), such as https://bnt.example.com.';
            }
        }

        return ['ok' => $errors === [], 'errors' => $errors, 'values' => [
            'enabled' => $enabled, 'description' => $description, 'show_players' => $showPlayers, 'show_active' => $showActive, 'list_url' => $list, 'app_url' => $app,
        ]];
    }

    /** Store checked values (one statement, so a save is all or nothing). The save time is when the listing last changed. */
    public function save(array $values): void
    {
        $data = [
            'enabled' => (bool)$values['enabled'], 'description' => (string)$values['description'], 'show_players' => (bool)$values['show_players'], 'show_active' => (bool)$values['show_active'],
            'list_url' => (string)$values['list_url'], 'app_url' => (string)$values['app_url'], 'saved_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $this->put(self::SETTINGS_KEY, $data);
    }

    /**
     * The result of the last request to the list, or null before the first (or when it cannot be read).
     * @return ?array{action: string, at: string, list: string, ok: bool, kind: string, status: string, name: string, reason: string}
     */
    public function result(): ?array
    {
        try {
            $row = $this->db->fetchOne('SELECT value FROM npc_settings WHERE key = :k', ['k' => self::RESULT_KEY]);
        } catch (\Throwable) {
            return null;
        }
        $d = $row ? json_decode((string)$row['value'], true) : null;
        if (!is_array($d) || !in_array($d['action'] ?? null, ['register', 'unregister'], true)
            || !in_array($d['kind'] ?? null, ['answered', 'refused', 'unreachable', 'skipped'], true) || !is_string($d['at'] ?? null)) {
            return null;
        }
        return [
            'action' => $d['action'], 'at' => $d['at'], 'list' => is_string($d['list'] ?? null) ? $d['list'] : '', 'ok' => ($d['ok'] ?? false) === true,
            'kind' => $d['kind'], 'status' => is_string($d['status'] ?? null) ? $d['status'] : '',
            'name' => self::cleanText($d['name'] ?? ''), 'reason' => self::cleanText($d['reason'] ?? ''),
        ];
    }

    /** Keep the result of a request. Never throws: a result that cannot be kept must not turn a save into an error. */
    public function saveResult(array $result): void
    {
        try {
            $this->put(self::RESULT_KEY, $result);
        } catch (\Throwable) {
        }
    }

    /**
     * What the page says about a result (plain text: escape it). The list's own text is cleaned to one line and cut.
     * @param array{action: string, at: string, list: string, ok: bool, kind: string, status: string, name: string, reason: string} $r
     */
    public static function describe(array $r): string
    {
        $host = self::hostOf($r['list']);
        $when = '(' . self::when($r['at']) . ')';
        return match (true) {
            $r['kind'] === 'skipped' => $r['reason'],
            $r['kind'] === 'refused' => 'The list refused it: ' . $r['reason'] . ' ' . $when,
            $r['kind'] === 'unreachable' => 'Could not reach the list: ' . $r['reason'] . ' ' . $when,
            $r['action'] === 'register' && $r['status'] === 'added' => "Listed on $host (added " . self::when($r['at']) . ')',
            $r['action'] === 'register' => "Listed on $host (updated " . self::when($r['at']) . ')',
            $r['status'] === 'removed' => "Removed from $host (" . self::when($r['at']) . ')',
            $r['status'] === 'still-listed' => "$host still lists the game, because its listing still answers $when",
            default => "The game was not on $host $when",
        };
    }

    /** Whether the result says the list holds the game now (a successful register). */
    public static function isListedOnList(array $r): bool
    {
        return $r['action'] === 'register' && $r['kind'] === 'answered';
    }

    /** "games.dragonsys.org" (with a port when there is one) for a list address. */
    public static function hostOf(string $listUrl): string
    {
        $p = parse_url($listUrl);
        return is_array($p) && isset($p['host']) ? $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') : self::cleanText($listUrl);
    }

    /** "2026-12-18 05:10 UTC" for a stored time. */
    public static function when(string $at): string
    {
        $t = strtotime($at);
        return $t === false ? 'time unknown' : gmdate('Y-m-d H:i', $t) . ' UTC';
    }

    /** Text from outside the game: one line (control characters and runs of spaces become one space), at most REASON_MAX characters. */
    public static function cleanText(mixed $text): string
    {
        if (!is_string($text)) {
            return '';
        }
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = trim((string)preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $text));
        return mb_strlen($text) > self::REASON_MAX ? rtrim(mb_substr($text, 0, self::REASON_MAX - 1)) . '…' : $text;
    }

    /**
     * A list's address as it is kept, or null when it is not one: https with an optional port and no path beyond "/", no
     * query, fragment or sign-in details; plain http only for a list on this computer. A closing slash is dropped. Empty
     * input is the default list.
     */
    public static function normaliseListUrl(string $input): ?string
    {
        $input = trim($input);
        if ($input === '') {
            return self::DEFAULT_LIST;
        }
        $parts = self::parseOrigin($input);
        if ($parts === null || !in_array($parts['scheme'], ['https', 'http'], true)) {
            return null;
        }
        if ($parts['scheme'] === 'http' && !self::isLocalHost($parts['host'])) {
            return null;
        }
        return $parts['scheme'] . '://' . $parts['host'] . ($parts['port'] !== null ? ':' . $parts['port'] : '');
    }

    /**
     * The game's address as it is kept, or null when the list would refuse it: https, the host in lower case, no port (443 is
     * dropped), no query, fragment or sign-in details, no trailing slash, at most 255 characters, and a path (a game in a
     * sub-folder) only of segments made of letters, digits and . _ ~ - (never "." or "..").
     */
    public static function normaliseAppUrl(string $input): ?string
    {
        $input = trim($input);
        if ($input === '' || strlen($input) > self::ADDRESS_MAX * 2
            || preg_match('#\Ahttps://([A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?)(?::443)?((?:/[A-Za-z0-9._~-]+)*)/?\z#', $input, $m) !== 1) {
            return null;
        }
        if (!str_contains($m[1], '.')) {
            return null;   // a plain internal name is not an address the list can reach
        }
        foreach (explode('/', $m[2]) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }
        $url = 'https://' . strtolower($m[1]) . $m[2];
        return strlen($url) <= self::ADDRESS_MAX ? $url : null;
    }

    /** Whether a host name is this computer: localhost, *.localhost, *.test or an address in 127.0.0.0/8. */
    public static function isLocalHost(string $host): bool
    {
        $host = strtolower($host);
        return $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.test')
            || preg_match('/\A127\.(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){2}(?:25[0-5]|2[0-4]\d|1?\d?\d)\z/', $host) === 1;
    }

    /** @return ?array{scheme: string, host: string, port: ?int} an origin with nothing after it but an optional "/" */
    private static function parseOrigin(string $input): ?array
    {
        if ($input === '' || strlen($input) > self::ADDRESS_MAX || preg_match('/[\x00-\x20\x7F\\\\?#@]|[^\x21-\x7E]/', $input) === 1) {
            return null;
        }
        if (preg_match('#\A(https?)://([A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?)(?::([0-9]{1,5}))?/?\z#', $input, $m) !== 1) {
            return null;
        }
        $port = isset($m[3]) && $m[3] !== '' ? (int)$m[3] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }
        return ['scheme' => strtolower($m[1]), 'host' => strtolower($m[2]), 'port' => $port];
    }

    private function put(string $key, array $data): void
    {
        $this->db->execute(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            ['k' => $key, 'v' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]
        );
    }
}
