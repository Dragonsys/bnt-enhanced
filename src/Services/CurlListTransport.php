<?php

declare(strict_types=1);

namespace BNT\Services;

/**
 * The game list request with the curl extension. It uses only options old libcurl versions have (a server's libcurl may be
 * older than 7.85): the protocol limit is CURLOPT_PROTOCOLS_STR where PHP knows it and CURLOPT_PROTOCOLS otherwise.
 */
final class CurlListTransport implements ListTransport
{
    public function post(string $url, string $body, array $headers, int $timeout, int $maxBytes): array
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? (string)($parts['host'] ?? '') : '';
        if ($scheme !== 'https' && !($scheme === 'http' && GameList::isLocalHost($host))) {
            return ['status' => 0, 'body' => '', 'error' => 'only https addresses are used (http only for a list on this computer)'];
        }
        $http = $scheme === 'http';
        $protocol = defined('CURLOPT_PROTOCOLS_STR')
            ? [CURLOPT_PROTOCOLS_STR => $http ? 'http,https' : 'https']
            : [CURLOPT_PROTOCOLS => $http ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS];
        $received = '';
        $tooBig = false;
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'curl could not start'];
        }
        curl_setopt_array($ch, $protocol + [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => $timeout, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_COOKIEFILE => '', CURLOPT_COOKIESESSION => true,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received, &$tooBig, $maxBytes): int {
                $received .= $chunk;
                if (strlen($received) > $maxBytes) {
                    $tooBig = true;
                    return 0;   // stops the transfer
                }
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        if ($tooBig) {
            return ['status' => $status, 'body' => '', 'error' => 'the answer was larger than ' . intdiv($maxBytes, 1024) . ' KB'];
        }
        if ($ok === false) {
            return ['status' => 0, 'body' => '', 'error' => $error !== '' ? $error : 'no answer'];
        }
        return ['status' => $status, 'body' => $received, 'error' => null];
    }
}
