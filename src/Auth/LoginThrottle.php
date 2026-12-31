<?php

declare(strict_types=1);

namespace Webgentic\Local\Auth;

use Webgentic\Local\Storage\Database;
use Webgentic\Local\Support\Clock;

/**
 * Lockout for password sign-in. There are three independent limits.
 *
 * 1. The pair of email and address. After 5 failures in 15 minutes that pair is locked.
 *    Locking the whole account instead would let anyone lock the owner out from anywhere. The
 *    delay doubles with each further 5 failures (15, 30, 60 minutes) and then stops growing.
 *    IPv6 addresses count by their /64, because one subscriber controls the whole range.
 *
 * 2. A per-email ceiling of 100 failures an hour, which locks the account for every address,
 *    but only while nobody has ever signed in to it. This stops guesses spread across many
 *    addresses against an unused account, and does not let a stranger lock out an account that
 *    is in use.
 *
 * 3. A per-address ceiling of 30 failures in 15 minutes over all emails, because every try costs
 *    a password hash. The address may be a shared proxy's, so only failures count and it locks
 *    that address, never an account.
 *
 * The counters live in login_attempts: pairs as kind 'ip' with a hashed identifier, addresses as
 * kind 'ip' under 'address:', accounts as kind 'email'.
 */
final class LoginThrottle
{
    public function __construct(
        private Database $db,
        private Clock $clock,
        private int $threshold = 5,
        private int $windowSeconds = 900,
        private int $maxSeconds = 3600,
        private int $accountCeiling = 100,
        private int $accountWindowSeconds = 3600,
        private int $addressCeiling = 30
    ) {
    }

    /**
     * Seconds until this email and address may try again, or 0 when they may try now.
     */
    public function retryAfter(string $email, string $ip): int
    {
        $email = UserStore::normaliseEmail($email);

        return max(0, $this->pairRetryAfter($email, $ip), $this->accountRetryAfter($email));
    }

    /** Seconds until this address may try any email again, or 0. */
    public function addressRetryAfter(string $ip): int
    {
        $row = $this->db->selectOne(
            "SELECT COUNT(*) AS c, MIN(failed_at) AS t FROM login_attempts
             WHERE kind = 'ip' AND identifier = ? AND failed_at > ?",
            ['address:' . self::normaliseIp($ip), $this->clock->now() - $this->windowSeconds]
        );

        if ((int) ($row['c'] ?? 0) < $this->addressCeiling) {
            return 0;
        }

        return max(0, (int) ($row['t'] ?? 0) + $this->windowSeconds - $this->clock->now());
    }

    /** One wrong password from this address, whichever email it named. */
    public function recordAddressFailure(string $ip): void
    {
        $this->db->execute(
            "INSERT INTO login_attempts (identifier, kind, failed_at) VALUES (?, 'ip', ?)",
            ['address:' . self::normaliseIp($ip), $this->clock->now()]
        );
    }

    /** @param bool $countAccount False once the account ceiling is reached, so that its hour can end. */
    public function recordFailure(string $email, string $ip, bool $countAccount = true): void
    {
        $now = $this->clock->now();
        $email = UserStore::normaliseEmail($email);

        $this->db->execute(
            "INSERT INTO login_attempts (identifier, kind, failed_at) VALUES (?, 'ip', ?)",
            [$this->pairKey($email, $ip), $now]
        );

        if ($email !== '' && $countAccount) {
            $this->db->execute(
                "INSERT INTO login_attempts (identifier, kind, failed_at) VALUES (?, 'email', ?)",
                [$email, $now]
            );
        }
    }

    /** Clear the counters for a successful sign-in. */
    public function recordSuccess(string $email, string $ip): void
    {
        $email = UserStore::normaliseEmail($email);

        $this->db->execute(
            "DELETE FROM login_attempts WHERE kind = 'ip' AND identifier = ?",
            [$this->pairKey($email, $ip)]
        );

        if ($email !== '') {
            $this->db->execute(
                "DELETE FROM login_attempts WHERE kind = 'email' AND identifier = ?",
                [$email]
            );
        }
    }

    /** Discard counters older than the longest lock. Housekeeping, off the request path. */
    public function prune(): int
    {
        $keep = max($this->maxSeconds, $this->accountWindowSeconds) * 4;

        return $this->db->execute(
            'DELETE FROM login_attempts WHERE failed_at < ?',
            [$this->clock->now() - $keep]
        );
    }

    /**
     * The address as it should be counted: IPv4 as is, IPv6 reduced to its /64, an
     * IPv4-mapped IPv6 address as the IPv4 address it wraps.
     */
    public static function normaliseIp(string $ip): string
    {
        $ip = trim($ip);
        $packed = $ip === '' ? false : @inet_pton($ip);

        if ($packed === false) {
            return strtolower($ip);
        }

        if (strlen($packed) === 16) {
            if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
                $v4 = inet_ntop(substr($packed, 12));

                return $v4 === false ? strtolower($ip) : $v4;
            }

            return bin2hex(substr($packed, 0, 8)) . '/64';
        }

        $text = inet_ntop($packed);

        return $text === false ? strtolower($ip) : $text;
    }

    private function pairKey(string $email, string $ip): string
    {
        return 'pair:' . hash('sha256', $email . "\n" . self::normaliseIp($ip));
    }

    /** The limit on this email and address alone. */
    public function pairRetryAfter(string $email, string $ip): int
    {
        $email = UserStore::normaliseEmail($email);
        $key = $this->pairKey($email, $ip);

        // Count over the maximum lock window, not the base one, so waiting out the base window
        // between bursts does not reset the escalation.
        $row = $this->db->selectOne(
            "SELECT COUNT(*) AS c, MAX(failed_at) AS t FROM login_attempts
             WHERE kind = 'ip' AND identifier = ? AND failed_at >= ?",
            [$key, $this->clock->now() - $this->maxSeconds]
        );

        $failures = (int) ($row['c'] ?? 0);

        if ($failures < $this->threshold) {
            return 0;
        }

        // Each full multiple of the threshold doubles the window: 5 failures = 15 min,
        // 10 = 30 min, 15 = 60 min, then capped.
        $multiplier = 2 ** min(intdiv($failures, $this->threshold) - 1, 20);
        $lock = min($this->windowSeconds * $multiplier, $this->maxSeconds);

        return (int) ($row['t'] ?? 0) + $lock - $this->clock->now();
    }

    private function accountRetryAfter(string $email): int
    {
        if ($email === '') {
            return 0;
        }

        $user = $this->db->selectOne('SELECT last_login_at FROM users WHERE email = ?', [$email]);

        if ($user !== null && $user['last_login_at'] !== null) {
            return 0;
        }

        return $this->ceilingRetryAfter($email);
    }

    /**
     * Seconds left on the account ceiling by the count alone, whoever the address belongs to and
     * whether or not anybody does. What a wrong guess is told must not depend on either.
     */
    public function ceilingRetryAfter(string $email): int
    {
        $email = UserStore::normaliseEmail($email);

        if ($email === '') {
            return 0;
        }

        $since = $this->clock->now() - $this->accountWindowSeconds;
        $row = $this->db->selectOne(
            "SELECT COUNT(*) AS c, MIN(failed_at) AS t FROM login_attempts
             WHERE kind = 'email' AND identifier = ? AND failed_at >= ?",
            [$email, $since]
        );

        if ((int) ($row['c'] ?? 0) < $this->accountCeiling) {
            return 0;
        }

        // Clear once the oldest failure still counted has aged out of the window.
        return (int) ($row['t'] ?? 0) + $this->accountWindowSeconds - $this->clock->now();
    }
}
