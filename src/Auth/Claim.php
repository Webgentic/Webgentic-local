<?php

declare(strict_types=1);

namespace Webgentic\Local\Auth;

use RuntimeException;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Support\Clock;
use Webgentic\Local\Support\Random;

/**
 * The one-time claim code that makes an install belong to its owner.
 *
 * `bin/wgl install` generates 32 random bytes, prints them once, and stores only an HMAC of
 * them. The plaintext is never written to disk and cannot be printed again. `bin/wgl claim:new`
 * makes a replacement and invalidates the old code.
 *
 * A printed code is used instead of "the first visitor owns the install", because a stranger
 * could reach the page first. Only whoever ran the installer has seen the code, so it proves
 * shell access to the server without needing email or a central service.
 *
 * The claim row is deleted in the same transaction that creates the owner. A claimed install
 * has no claim row, so there is no "already claimed" flag that could be wrong.
 */
final class Claim
{
    public function __construct(
        private Database $db,
        private Clock $clock,
        private string $pepper
    ) {
    }

    /**
     * Generate a claim code, replacing any existing one.
     *
     * @return string The plaintext code. It exists nowhere else, so the caller must print it
     *                to the installer's terminal and not log it.
     */
    public function issue(): string
    {
        $code = Random::claimCode(32);

        $this->db->execute('DELETE FROM claim');
        $this->db->execute(
            'INSERT INTO claim (id, code_hash, attempts, created_at) VALUES (1, ?, 0, ?)',
            [$this->hash($code), $this->clock->now()]
        );

        return $code;
    }

    public function isClaimed(): bool
    {
        $install = $this->db->selectOne('SELECT claimed_at FROM install WHERE id = 1');

        return $install !== null && $install['claimed_at'] !== null;
    }

    public function isPending(): bool
    {
        return $this->db->selectOne('SELECT id FROM claim WHERE id = 1') !== null;
    }

    /**
     * Seconds until another attempt is allowed, or 0.
     *
     * Wrong codes are counted per address: 5 an hour from one address, and 100 in total. After
     * 100 the claim locks until `bin/wgl claim:new` makes a fresh code. The code has 160 bits
     * of entropy (52 base32 characters), so the limits are not what protects it. They stop a
     * script retrying in a loop and filling the log. The total is high on purpose: a low global
     * limit would let anyone on the internet use up the attempts and lock the owner out.
     *
     * @param string $ip The caller's address. Without it only the global lock is reported.
     */
    public function lockedFor(string $ip = ''): int
    {
        $row = $this->db->selectOne('SELECT attempts, locked_until FROM claim WHERE id = 1');

        if ($row === null) {
            return 0;
        }

        $lockedUntil = $row['locked_until'] === null ? 0 : (int) $row['locked_until'];
        $remaining = max(0, $lockedUntil - $this->clock->now());

        if ($ip !== '') {
            $remaining = max($remaining, $this->addressLockedFor($ip));
        }

        return $remaining;
    }

    public const MAX_ATTEMPTS_TOTAL = 100;
    public const MAX_ATTEMPTS_ADDRESS = 5;
    public const WINDOW_SECONDS = 3600;

    /** A code nobody used in a day may be sitting in somebody's messages or screen history. */
    public const LIFE_SECONDS = 86400;

    /**
     * Check a code, counting a wrong one against the address and against the total.
     *
     * @param string $ip The caller's address; used only to count and limit wrong codes.
     * @throws RuntimeException when there is nothing to claim, or the claim is locked.
     */
    public function verify(string $submitted, string $ip = ''): bool
    {
        $row = $this->db->selectOne('SELECT * FROM claim WHERE id = 1');

        if ($row === null) {
            throw new RuntimeException('This install has already been claimed.');
        }

        $locked = $this->lockedFor($ip);

        if ($locked > 0) {
            throw new RuntimeException(
                'Too many attempts. Wait ' . ceil($locked / 60) . ' minutes, or run '
                . 'php bin/wgl claim:new on the server for a fresh code.'
            );
        }

        if ((int) $row['created_at'] + self::LIFE_SECONDS < $this->clock->now()) {
            throw new RuntimeException('This code is more than a day old, so it no longer works. Run php bin/wgl claim:new on the server for a fresh one.');
        }

        $expected = (string) $row['code_hash'];
        $actual = $this->hash(Random::normaliseClaimCode($submitted));

        if (hash_equals($expected, $actual)) {
            return true;
        }

        $attempts = (int) $row['attempts'] + 1;
        $lockedUntil = null;

        if ($attempts >= self::MAX_ATTEMPTS_TOTAL) {
            // Locked until a new code is issued, which needs shell access, which is the same
            // proof the claim itself asks for.
            $lockedUntil = $this->clock->now() + (86400 * 365);
        }

        $this->db->execute(
            'UPDATE claim SET attempts = ?, locked_until = ? WHERE id = 1',
            [$attempts, $lockedUntil]
        );
        // Kept in login_attempts as kind 'ip' under a prefix no sign-in key uses, so this
        // needs no table of its own.
        $this->db->execute(
            "INSERT INTO login_attempts (identifier, kind, failed_at) VALUES (?, 'ip', ?)",
            [$this->addressKey($ip), $this->clock->now()]
        );

        return false;
    }

    private function addressKey(string $ip): string
    {
        return 'claim:' . LoginThrottle::normaliseIp($ip);
    }

    private function addressLockedFor(string $ip): int
    {
        $limit = self::MAX_ATTEMPTS_ADDRESS;
        $rows = $this->db->select(
            "SELECT failed_at FROM login_attempts
             WHERE kind = 'ip' AND identifier = ? AND failed_at >= ?
             ORDER BY failed_at DESC LIMIT " . $limit,
            [$this->addressKey($ip), $this->clock->now() - self::WINDOW_SECONDS]
        );

        if (count($rows) < $limit) {
            return 0;
        }

        // Free again when the oldest of the last five wrong codes leaves the window.
        return max(0, (int) $rows[$limit - 1]['failed_at'] + self::WINDOW_SECONDS - $this->clock->now());
    }

    /**
     * Mark the install claimed and delete the claim, in one transaction.
     *
     * $createOwner runs inside the transaction and returns the new owner's id, so a failure
     * creating the account leaves the claim intact and the install still claimable, rather
     * than consuming the code and leaving nobody able to sign in.
     *
     * @param callable():int $createOwner
     */
    public function consume(callable $createOwner): int
    {
        return $this->db->transaction(function () use ($createOwner): int {
            $userId = $createOwner();

            $this->db->execute(
                'UPDATE install SET claimed_at = ? WHERE id = 1',
                [$this->clock->now()]
            );
            $this->db->execute('DELETE FROM claim');

            return $userId;
        });
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', Random::normaliseClaimCode($code), $this->pepper);
    }
}
