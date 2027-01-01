<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\RateLimiter;

/**
 * Slows down password guessing at the three sign-ins (issue #336): the web login, POST /api/v1/auth/login (and start-over,
 * which takes the same credentials) and the admin login.
 *
 * Only wrong passwords count. A sign-in first asks whether the limit is already used up and, if so, is refused without the
 * password being checked at all, so a locked-out guesser gets nothing from further tries. A wrong password is then recorded;
 * a correct one costs nothing. Players are limited per address and per account (the normalised email, whether or not such an
 * account exists), with the same counters for the website and the API. The admin login has its own, tighter limit per address,
 * since there is only one password.
 *
 * Each limit is a token bucket in api_rate_buckets (see RateLimiter): N failures are allowed in a burst, then one more every
 * window / N minutes. The limits are the settings security.login_ip_failures, security.login_account_failures,
 * security.admin_login_failures and security.login_window_minutes (Admin -> Settings); 0 switches a limit off.
 * Addresses come from REMOTE_ADDR, as for the password-reset limits.
 */
class LoginThrottle
{
    public function __construct(private RateLimiter $limiter, private array $config) {}

    private function cfg(string $key, int $default): int
    {
        return (int)($this->config['security'][$key] ?? $default);
    }

    private function windowSeconds(): float
    {
        return max(1, $this->cfg('login_window_minutes', 15)) * 60.0;
    }

    private function keyIp(?string $ip): ?string
    {
        return $ip !== null && $ip !== '' ? 'login:ip:' . $ip : null;
    }

    private function keyAccount(string $email): string
    {
        return 'login:acct:' . hash('sha256', mb_strtolower(trim($email)));
    }

    private function keyAdmin(?string $ip): string
    {
        return 'login:admin:' . (($ip ?? '') !== '' ? $ip : 'unknown');
    }

    /** @return list<array{string, int}> the buckets a player sign-in is checked against: [key, failures allowed] */
    private function playerBuckets(string $email, ?string $ip): array
    {
        $out = [];
        $perIp = $this->cfg('login_ip_failures', 10);
        if ($perIp > 0 && ($key = $this->keyIp($ip)) !== null) {
            $out[] = [$key, $perIp];
        }
        $perAccount = $this->cfg('login_account_failures', 5);
        if ($perAccount > 0 && trim($email) !== '') {
            $out[] = [$this->keyAccount($email), $perAccount];
        }
        return $out;
    }

    /** @param list<array{string, int}> $buckets */
    private function retryAfter(array $buckets): int
    {
        $retry = 0;
        foreach ($buckets as [$key, $allowed]) {
            $state = $this->limiter->peek($key, $allowed, $allowed / $this->windowSeconds());
            $retry = max($retry, $state['retry_after']);
        }
        return $retry;
    }

    /** @param list<array{string, int}> $buckets */
    private function record(array $buckets): void
    {
        foreach ($buckets as [$key, $allowed]) {
            $this->limiter->take($key, $allowed, $allowed / $this->windowSeconds());
        }
    }

    /** Seconds until a player sign-in from this address for this email may be tried again; 0 when it may be tried now. */
    public function playerRetryAfter(string $email, ?string $ip): int
    {
        return $this->retryAfter($this->playerBuckets($email, $ip));
    }

    /** The smallest player burst in force (for the API's X-RateLimit-Limit header); 0 when both limits are off. */
    public function playerLimit(): int
    {
        $limits = array_filter([$this->cfg('login_ip_failures', 10), $this->cfg('login_account_failures', 5)], static fn(int $n): bool => $n > 0);
        return $limits ? min($limits) : 0;
    }

    /** A wrong password was given for a player sign-in. */
    public function playerFailed(string $email, ?string $ip): void
    {
        $this->record($this->playerBuckets($email, $ip));
    }

    /** A player signed in: the account's own count starts over (the address's does not, so one good account cannot wash it). */
    public function playerSucceeded(string $email): void
    {
        if (trim($email) !== '' && $this->cfg('login_account_failures', 5) > 0) {
            $this->limiter->forget($this->keyAccount($email));
        }
    }

    /** @return list<array{string, int}> */
    private function adminBuckets(?string $ip): array
    {
        $allowed = $this->cfg('admin_login_failures', 5);
        return $allowed > 0 ? [[$this->keyAdmin($ip), $allowed]] : [];
    }

    public function adminRetryAfter(?string $ip): int
    {
        return $this->retryAfter($this->adminBuckets($ip));
    }

    public function adminFailed(?string $ip): void
    {
        $this->record($this->adminBuckets($ip));
    }

    public function adminSucceeded(?string $ip): void
    {
        if ($this->adminBuckets($ip) !== []) {
            $this->limiter->forget($this->keyAdmin($ip));
        }
    }

    /** Whole minutes for the "try again in N minutes" message (at least 1). */
    public static function minutes(int $seconds): int
    {
        return max(1, (int)ceil($seconds / 60));
    }

    /** The sentence players and the admin see when the limit is used up. */
    public static function message(int $seconds): string
    {
        $m = self::minutes($seconds);
        return 'Too many failed logins. Please try again in ' . $m . ' minute' . ($m === 1 ? '' : 's') . '.';
    }
}
