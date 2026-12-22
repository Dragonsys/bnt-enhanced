<?php

declare(strict_types=1);

namespace BNT\Services;

/** The game list request with PHP's own http stream wrapper, for a server without the curl extension (https needs openssl). */
final class StreamListTransport implements ListTransport
{
    public function post(string $url, string $body, array $headers, int $timeout, int $maxBytes): array
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? (string)($parts['host'] ?? '') : '';
        if ($scheme !== 'https' && !($scheme === 'http' && GameList::isLocalHost($host))) {
            return ['status' => 0, 'body' => '', 'error' => 'only https addresses are used (http only for a list on this computer)'];
        }
        $context = stream_context_create([
            'http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => $timeout,
                'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $data = @file_get_contents($url, false, $context, 0, $maxBytes + 1);
        $status = 0;
        // PHP 8.4 sets $http_response_header; 8.5 and newer deprecate it for http_get_last_response_headers().
        $lines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        foreach ($lines as $line) {
            if (preg_match('#\AHTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        if ($data === false || $status === 0) {
            $last = error_get_last();
            return ['status' => 0, 'body' => '', 'error' => $data === false && $last !== null ? preg_replace('/^[^:]*:\s*/', '', (string)$last['message']) : 'no answer'];
        }
        if (strlen($data) > $maxBytes) {
            return ['status' => $status, 'body' => '', 'error' => 'the answer was larger than ' . intdiv($maxBytes, 1024) . ' KB'];
        }
        return ['status' => $status, 'body' => $data, 'error' => null];
    }
}
