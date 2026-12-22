<?php

declare(strict_types=1);

namespace BNT\Services;

/**
 * How the game sends its one small request to the game list (GameListRegistrar). Two implementations send it for real:
 * CurlListTransport (when the curl extension is loaded) and StreamListTransport (PHP's own http streams); the tests
 * use a fake.
 *
 * An implementation POSTs $body (application/x-www-form-urlencoded) to $url with $headers, over https only (plain http
 * only when the host is this computer, see GameList::isLocalHost), follows no redirect, gives up after $timeout seconds
 * and reads at most $maxBytes of the answer. It never throws for a network problem: it says so in `error`.
 */
interface ListTransport
{
    /** @return array{status: int, body: string, error: ?string} status 0 and an error text when there was no answer */
    public function post(string $url, string $body, array $headers, int $timeout, int $maxBytes): array;
}
