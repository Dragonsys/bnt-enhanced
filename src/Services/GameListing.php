<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Version;

/**
 * The game's listing for the game list (issue #164): GET /.well-known/game-listing.json, format 1 of RealmForge's
 * docs/GAME_LIST.md. It is built from the game's live state on every request and answers before the session starts (see
 * public/index.php), so it never sets a cookie, never waits on the admin's session and never redirects.
 *
 * Listed (the admin turned it on and wrote a description): 200 with the JSON. Otherwise, and for any method but GET or
 * HEAD: a plain 404 "Not found", so an unlisted game looks like any site without the file. When the database cannot be
 * read the answer is 503, which the list counts as a failed read, not as the admin leaving.
 */
final class GameListing
{
    public const PATH = '/.well-known/game-listing.json';
    /** A player counts as active when they played in the last this many days. */
    public const ACTIVE_DAYS = 7;
    public const FORMAT = 1;
    public const COUNT_MAX = 1000000000;
    /** The most the list reads of a listing (16 KB). */
    public const MAX_BYTES = 16384;

    public function __construct(private Database $db, private array $config, private GameList $list) {}

    /**
     * Answer the listing's address, or return false for any other address.
     * @param array<string, mixed> $server $_SERVER
     */
    public static function serve(Database $db, array $config, array $server): bool
    {
        $path = parse_url((string)($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if ($path !== self::PATH) {
            return false;
        }
        $answer = self::answer($db, $config, $server);
        http_response_code($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            header("$name: $value");
        }
        if (($server['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $answer['body'];
        }
        return true;
    }

    /**
     * What the listing's address answers.
     * @param array<string, mixed> $server $_SERVER
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public static function answer(Database $db, array $config, array $server): array
    {
        $plain = ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'];
        $method = (string)($server['REQUEST_METHOD'] ?? 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') {
            return ['status' => 404, 'headers' => $plain, 'body' => 'Not found'];
        }
        try {
            $listing = (new self($db, $config, new GameList($db, $config)))->build($server);
        } catch (\Throwable) {
            return ['status' => 503, 'headers' => $plain + ['Retry-After' => '300'], 'body' => 'Temporarily unavailable'];
        }
        if ($listing === null) {
            return ['status' => 404, 'headers' => $plain, 'body' => 'Not found'];
        }
        return ['status' => 200, 'headers' => [
            'Content-Type' => 'application/json; charset=utf-8', 'Access-Control-Allow-Origin' => '*', 'Cache-Control' => 'public, max-age=300',
        ], 'body' => json_encode($listing, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    }

    /**
     * The listing as it is published now, or null while the game is not listed, has no usable address, or would break one of the
     * list's limits (the list would refuse it, so the file answers 404 rather than publish it; see why()).
     * @param array<string, mixed> $server $_SERVER
     * @return ?array<string, mixed>
     */
    public function build(array $server): ?array
    {
        return $this->attempt($server)['listing'];
    }

    /** Why a game that is set to be listed answers 404: no usable address, or the first limit its listing breaks. Null when it does not. */
    public function why(array $server): ?string
    {
        $r = $this->attempt($server);
        return $r['listing'] === null ? $r['why'] : null;
    }

    /**
     * @param array<string, mixed> $server $_SERVER
     * @return array{listing: ?array<string, mixed>, why: ?string}
     */
    private function attempt(array $server): array
    {
        $settings = $this->list->settings();
        if (!$this->list->isListed($settings)) {
            return ['listing' => null, 'why' => null];
        }
        $url = $this->list->listingUrl($settings, $server);
        if ($url === null) {
            return ['listing' => null, 'why' => 'the game has no address the list can read (https, the host in lower case, no port, no trailing slash); set the game\'s public address'];
        }
        $config = GameRules::apply($this->db, GameSettings::apply($this->db, $this->config));
        $round = $this->round();
        $now = time();

        $players = $active = null;
        if ($settings['show_players']) {
            $players = (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM ships WHERE is_npc = FALSE')['c'];
        }
        if ($settings['show_active']) {
            $active = (int)$this->db->fetchOne(
                "SELECT COUNT(*) AS c FROM ships WHERE is_npc = FALSE AND last_login > now() - make_interval(days => :d)", ['d' => self::ACTIVE_DAYS]
            )['c'];
        }
        [$players, $active] = self::counts($players, $active);

        $listing = [
            'format' => self::FORMAT,
            'url' => $url,
            'name' => self::line((string)($config['game']['name'] ?? ''), 80) ?: Version::NAME,
            'description' => $settings['description'],
            'language' => 'en',
            'engine' => ['key' => GameList::ENGINE_KEY, 'name' => Version::NAME, 'version' => self::engineVersion()],
        ];
        $game = $this->game($round);
        if ($game !== null) {
            $listing['game'] = $game;
        }
        $listing['signup_open'] = $this->signupOpen($round);
        $listing['players'] = $players;
        $listing['active_players'] = $active;
        if ($round !== null) {
            $listing['round'] = [
                'name' => 'Round ' . $round['round_id'],
                'starts_at' => gmdate('Y-m-d\TH:i:s\Z', $round['started']),
                'ends_at' => $round['ends'] !== null ? gmdate('Y-m-d\TH:i:s\Z', $round['ends']) : null,
            ];
        }
        $icon = $this->icon($url);
        if ($icon !== null) {
            $listing['icon'] = $icon;
        }
        $listing['updated_at'] = gmdate('Y-m-d\TH:i:s\Z', $this->updatedAt($settings, $round, $now));
        $extra = $this->extra($config, $round);
        if ($extra !== []) {
            $listing['extra'] = $extra;
        }
        $problems = self::problems($listing);
        return $problems === [] ? ['listing' => $listing, 'why' => null] : ['listing' => null, 'why' => 'the listing breaks the list\'s limits: ' . $problems[0]];
    }

    /**
     * The two player counts as they are published: each a whole number from 0 to 1,000,000,000 or null on its own (null is a count
     * the admin hides), and when both are numbers the active count is never more than the total.
     * @return array{0: ?int, 1: ?int}
     */
    public static function counts(?int $players, ?int $active): array
    {
        $players = $players !== null ? max(0, min(self::COUNT_MAX, $players)) : null;
        $active = $active !== null ? max(0, min(self::COUNT_MAX, $active)) : null;
        if ($players !== null && $active !== null) {
            $active = min($active, $players);
        }
        return [$players, $active];
    }

    /** Text for a one-line field: no control characters or text-direction marks, runs of white space as one space, at most $max characters. */
    public static function line(string $text, int $max): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = trim((string)preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $text));
        return mb_substr($text, 0, $max);
    }

    /**
     * Every limit of format 1 (RealmForge's docs/GAME_LIST.md, the game list protocol handout) that a listing can break, so the game
     * finds out before the list does. Empty means valid.
     * @param array<string, mixed> $l
     * @return list<string>
     */
    public static function problems(array $l): array
    {
        $bad = [];
        $oneLine = static fn(mixed $v, int $min, int $max): bool => is_string($v) && mb_check_encoding($v, 'UTF-8') && mb_strlen($v) >= $min && mb_strlen($v) <= $max
            && trim($v) !== '' && preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $v) !== 1;
        $time = static fn(mixed $v): bool => is_string($v) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $v) === 1 && strtotime($v) !== false;
        $key = static fn(mixed $v): bool => is_string($v) && preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/', $v) === 1;

        if (($l['format'] ?? null) !== 1) {
            $bad[] = 'format must be 1';
        }
        $url = $l['url'] ?? null;
        if (!is_string($url) || strlen($url) > GameList::ADDRESS_MAX || GameList::normaliseAppUrl($url) !== $url) {
            $bad[] = 'url must be an https address with a lower-case host, no port and no trailing slash, at most 255 characters';
        }
        if (!$oneLine($l['name'] ?? null, 1, 80)) {
            $bad[] = 'name must be 1 to 80 characters of plain text';
        }
        $d = $l['description'] ?? null;
        if (!is_string($d) || !mb_check_encoding($d, 'UTF-8') || mb_strlen($d) < 1 || mb_strlen($d) > GameList::DESCRIPTION_MAX || trim($d) === ''
            || preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}](?<![\n\t])/u', $d) === 1) {
            $bad[] = 'description must be 1 to ' . GameList::DESCRIPTION_MAX . ' characters of plain text';
        }
        $lang = $l['language'] ?? null;
        if (!is_string($lang) || preg_match('/\A[A-Za-z0-9-]{2,35}\z/', $lang) !== 1) {
            $bad[] = 'language must be 2 to 35 letters, digits and dashes';
        }
        $e = $l['engine'] ?? null;
        if (!is_array($e) || !$key($e['key'] ?? null) || !$oneLine($e['name'] ?? null, 1, 80)
            || !is_string($e['version'] ?? null) || preg_match('/\A\d{1,6}\.\d{1,6}\.\d{1,6}\z/', $e['version']) !== 1) {
            $bad[] = 'engine needs a key, a name and a version of three numbers (no -dev)';
        }
        if (isset($l['game']) && (!is_array($l['game']) || !$key($l['game']['key'] ?? null) || !$oneLine($l['game']['name'] ?? null, 1, 80))) {
            $bad[] = 'game needs a key and a name';
        }
        if (!is_bool($l['signup_open'] ?? null)) {
            $bad[] = 'signup_open must be true or false';
        }
        foreach (['players', 'active_players'] as $count) {
            if (!array_key_exists($count, $l) || ($l[$count] !== null && (!is_int($l[$count]) || $l[$count] < 0 || $l[$count] > self::COUNT_MAX))) {
                $bad[] = "$count must be a whole number from 0 to 1,000,000,000, or null";
            }
        }
        if (is_int($l['players'] ?? null) && is_int($l['active_players'] ?? null) && $l['active_players'] > $l['players']) {
            $bad[] = 'active_players cannot be more than players';
        }
        if (isset($l['round'])) {
            $r = $l['round'];
            if (!is_array($r) || (isset($r['name']) && !$oneLine($r['name'], 1, 80)) || (isset($r['starts_at']) && !$time($r['starts_at']))
                || (isset($r['ends_at']) && !$time($r['ends_at']))) {
                $bad[] = 'round has a bad name or time';
            }
        }
        if (isset($l['icon'])) {
            $i = $l['icon'];
            if (!is_string($i) || strlen($i) > GameList::ADDRESS_MAX || preg_match('#\Ahttps://[^/\s:]+/\S*\z#', $i) !== 1
                || !is_string($url) || !str_starts_with($i, $url . '/')) {
                $bad[] = 'icon must be a full https address on the game\'s own host, without spaces';
            }
        }
        if (!$time($l['updated_at'] ?? null)) {
            $bad[] = 'updated_at must be a UTC time with a Z';
        }
        if (isset($l['extra'])) {
            $x = $l['extra'];
            if (!is_array($x) || count($x) > 8) {
                $bad[] = 'extra can hold at most 8 facts';
            } else {
                foreach ($x as $name => $value) {
                    if (!$oneLine((string)$name, 1, 32) || !$oneLine($value, 1, 100)) {
                        $bad[] = 'extra names are 1 to 32 characters and values 1 to 100';
                        break;
                    }
                }
            }
        }
        $json = json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::MAX_BYTES) {
            $bad[] = 'the listing is larger than 16 KB';
        }
        return $bad;
    }

    /** The current round's game mode as the list's `game` (key and name), or null when the game has no round. */
    public function game(?array $round = null): ?array
    {
        $round ??= $this->round();
        if ($round === null) {
            return null;
        }
        $key = strtolower(str_replace('_', '-', $round['mode']));
        if (preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/', $key) !== 1) {
            return null;
        }
        return ['key' => $key, 'name' => self::line(GameRules::title($round['mode']), 80)];
    }

    /** The engine's version without a pre-release suffix: 3.3.0-dev is 3.3.0. */
    public static function engineVersion(): string
    {
        return explode('-', Version::CURRENT)[0];
    }

    /**
     * The newest round, with its times as UTC Unix times; null when the game has no round (or no rounds table yet).
     * @return ?array{round_id: int, mode: string, state: string, layout: string, modifiers: array, started: int, ends: ?int}
     */
    private function round(): ?array
    {
        try {
            $row = $this->db->fetchOne(
                "SELECT round_id, game_mode, state, layout, modifiers,
                    CAST(EXTRACT(EPOCH FROM started_at AT TIME ZONE current_setting('TimeZone')) AS BIGINT) AS started,
                    CAST(EXTRACT(EPOCH FROM ends_at AT TIME ZONE current_setting('TimeZone')) AS BIGINT) AS ends
                 FROM rounds ORDER BY round_id DESC LIMIT 1"
            );
        } catch (\Throwable) {
            return null;
        }
        if (!$row) {
            return null;
        }
        $mods = json_decode((string)$row['modifiers'], true);
        return [
            'round_id' => (int)$row['round_id'], 'mode' => (string)$row['game_mode'], 'state' => (string)$row['state'],
            'layout' => (string)$row['layout'], 'modifiers' => is_array($mods) ? $mods : [],
            'started' => (int)$row['started'], 'ends' => $row['ends'] !== null ? (int)$row['ends'] : null,
        ];
    }

    /** Whether a new player can sign up now: the round is not over, and the game is not in maintenance mode. */
    private function signupOpen(?array $round): bool
    {
        if ((new MaintenanceMode($this->db, $this->config))->enabled()) {
            return false;
        }
        if ($round !== null) {
            return $round['state'] !== 'ended';
        }
        return $this->db->fetchOne('SELECT 1 AS found FROM universe LIMIT 1') !== null;   // a universe from before rounds
    }

    /** The game's picture on its own host, with a version that changes when the file does; null where the list would refuse it. */
    private function icon(string $url): ?string
    {
        foreach (['/apple-touch-icon.png', '/favicon.ico'] as $file) {
            $path = dirname(__DIR__, 2) . '/public' . $file;
            $hash = is_file($path) ? md5_file($path) : false;
            if ($hash !== false) {
                $icon = $url . $file . '?v=' . substr($hash, 0, 8);
                return strlen($icon) <= GameList::ADDRESS_MAX ? $icon : null;
            }
        }
        return null;
    }

    /** The later of the admin's last save and the round's start (once it has started); now when neither is known. */
    private function updatedAt(array $settings, ?array $round, int $now): int
    {
        $times = [];
        $saved = $settings['saved_at'] !== null ? strtotime($settings['saved_at']) : false;
        if ($saved !== false) {
            $times[] = $saved;
        }
        if ($round !== null && $round['started'] <= $now) {
            $times[] = $round['started'];
        }
        return $times !== [] ? max($times) : $now;
    }

    /**
     * Facts only bnt has, for the list's "extra" (at most 8; names up to 32 characters, values up to 100).
     * @return array<string, string>
     */
    private function extra(array $config, ?array $round): array
    {
        $facts = [];
        $labels = [];
        foreach (array_keys($round['modifiers'] ?? []) as $key) {
            $labels[] = UniverseModifiers::LABELS[$key] ?? null;
        }
        $labels = array_values(array_filter($labels));
        if ($labels !== []) {
            $facts['Modifiers'] = implode(', ', $labels);
        }
        $sectors = (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM universe')['c'];
        if ($sectors > 0) {
            $facts['Sectors'] = number_format($sectors, 0, '.', ',');
        }
        $perTick = (int)($config['scheduler']['turns'] ?? 0);
        if ($perTick > 0) {
            $facts['Turns a day'] = number_format($perTick * 720, 0, '.', ',');   // turns are added every 2 minutes
        }
        if ($round !== null && isset(UniverseGenerator::LAYOUTS[$round['layout']])) {
            $facts['Map layout'] = UniverseGenerator::LAYOUTS[$round['layout']];
        }
        $out = [];
        foreach ($facts as $name => $value) {
            $name = self::line((string)$name, 32);
            $value = self::line((string)$value, 100);
            if ($name !== '' && $value !== '' && count($out) < 8) {
                $out[$name] = $value;
            }
        }
        return $out;
    }
}
