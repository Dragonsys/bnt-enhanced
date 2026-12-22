<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Version;

/**
 * Tells the game list (issue #164) that this game is there or gone: one POST with the game's address to the list's /register
 * or /unregister (RealmForge's docs/GAME_LIST.md). The list reads the game's own listing file (GameListing) and trusts only that,
 * so the request carries nothing but the address: no cookie, no token, no key.
 *
 * The request goes out from the game's server, https only (plain http only to a list on this computer), follows no redirect,
 * gives up after 10 seconds and reads at most 16 KB of the answer. It never throws and never blocks a save: whatever happens
 * becomes the stored result (GameList::RESULT_KEY), which Admin -> Game list shows.
 */
final class GameListRegistrar
{
    public const TIMEOUT_SECONDS = 10;
    public const MAX_BYTES = 16384;

    /** The statuses the list gives for a good answer, by action. */
    private const STATUSES = [
        'register' => ['added', 'updated'],
        'unregister' => ['removed', 'still-listed', 'not-listed'],
    ];

    public function __construct(private GameList $list, private ?ListTransport $transport = null) {}

    /** curl when the extension is loaded, PHP's own streams otherwise. */
    public static function defaultTransport(): ListTransport
    {
        return function_exists('curl_init') ? new CurlListTransport() : new StreamListTransport();
    }

    /**
     * Send one request and keep what came of it.
     *
     * @param string  $action     register or unregister
     * @param string  $listUrl    the list's address (GameList::normaliseListUrl form)
     * @param ?string $address    the game's address, or null when there is no good one (nothing is sent)
     * @param ?string $skipReason what to say when $address is null
     * @return array{action: string, at: string, list: string, ok: bool, kind: string, status: string, name: string, reason: string}
     */
    public function send(string $action, string $listUrl, ?string $address, ?string $skipReason = null): array
    {
        $result = ['action' => $action, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'list' => $listUrl, 'ok' => false, 'kind' => 'skipped',
            'status' => '', 'name' => '', 'reason' => ''];
        if (!isset(self::STATUSES[$action])) {
            throw new \InvalidArgumentException("Unknown game list action $action");
        }
        if ($listUrl === '' || GameList::normaliseListUrl($listUrl) !== $listUrl) {
            return $this->keep($result, 'skipped', 'Nothing sent: the list\'s address is not valid.');
        }
        if ($address === null) {
            return $this->keep($result, 'skipped', $skipReason ?? 'Nothing sent: the game has no public address.');
        }

        $headers = ['User-Agent: bnt-enhanced/' . Version::CURRENT . ' (+' . $address . ')', 'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded'];
        try {
            $answer = ($this->transport ?? self::defaultTransport())->post(
                $listUrl . '/' . $action, http_build_query(['url' => $address]), $headers, self::TIMEOUT_SECONDS, self::MAX_BYTES
            );
        } catch (\Throwable $e) {
            $answer = ['status' => 0, 'body' => '', 'error' => $e->getMessage()];
        }
        $status = (int)($answer['status'] ?? 0);
        $body = (string)($answer['body'] ?? '');
        if (!empty($answer['error']) || $status === 0) {
            return $this->keep($result, 'unreachable', GameList::cleanText($answer['error'] ?? '') ?: 'no answer');
        }

        $data = strlen($body) <= self::MAX_BYTES ? json_decode($body, true) : null;
        if (!is_array($data) || !is_bool($data['ok'] ?? null)) {
            return $this->keep($result, 'unreachable', $status >= 300 && $status < 400
                ? "the list answered HTTP $status (a redirect; none is followed)"
                : "the answer was not the list's JSON (HTTP $status)");
        }
        if ($data['ok'] === false) {
            $reason = GameList::cleanText($data['error'] ?? '');
            return $this->keep($result, 'refused', $reason !== '' ? $reason : "no reason given (HTTP $status)");
        }
        $listStatus = is_string($data['status'] ?? null) ? $data['status'] : '';
        if (!in_array($listStatus, self::STATUSES[$action], true)) {
            return $this->keep($result, 'unreachable', 'the list answered with a status this game does not know (' . (GameList::cleanText($listStatus) ?: 'none') . ')');
        }
        $result['ok'] = true;
        $result['status'] = $listStatus;
        $result['name'] = GameList::cleanText($data['name'] ?? '');
        return $this->keep($result, 'answered', '');
    }

    /** @return array{action: string, at: string, list: string, ok: bool, kind: string, status: string, name: string, reason: string} */
    private function keep(array $result, string $kind, string $reason): array
    {
        $result['kind'] = $kind;
        $result['reason'] = GameList::cleanText($reason);
        $this->list->saveResult($result);
        return $result;
    }
}
